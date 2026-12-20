<?php

namespace zhangzhangzui\yii2storage;

use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\web\UploadedFile;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\DriverNotFoundException;
use zhangzhangzui\yii2storage\exceptions\MalwareDetectedException;
use zhangzhangzui\yii2storage\exceptions\StorageException;
use zhangzhangzui\yii2storage\exceptions\UploadException;
use zhangzhangzui\yii2storage\inspectors\FileInfoInspector;
use zhangzhangzui\yii2storage\interfaces\FileInspectorInterface;
use zhangzhangzui\yii2storage\interfaces\StorageDriverInterface;
use zhangzhangzui\yii2storage\security\MalwareScanner;
use zhangzhangzui\yii2storage\security\UrlGuard;

/**
 * Yii2 统一文件存储管理器。
 *
 * 提供两阶段上传 API：
 *   1. prepare() — 验证、检查、恶意软件扫描，返回 PreparedFile
 *   2. commit()  — 上传到指定驱动（支持重试 + 故障转移）
 *
 * 配置示例：
 * ```php
 * 'storage' => [
 *     'class'    => 'zhangzhangzui\yii2storage\Storage',
 *     'default'  => 'cos',
 *     'hashSalt' => 'your-secret-salt',
 *     'maxSize'  => 52428800, // 50 MB
 *     'drivers'  => [
 *         'cos' => [
 *             'class'      => 'zhangzhangzui\yii2storage\drivers\CosDriver',
 *             'secretId'   => '...',
 *             'secretKey'  => '...',
 *             'region'     => 'ap-beijing',
 *             'bucketName' => 'my-bucket-1250000000',
 *             'domain'     => 'https://cdn.example.com',
 *         ],
 *         'local' => [
 *             'class' => 'zhangzhangzui\yii2storage\drivers\LocalDriver',
 *             'basePath' => '@webroot/uploads',
 *             'domain' => 'https://example.com/uploads',
 *         ],
 *     ],
 * ]
 * ```
 *
 * @property-read FileInspectorInterface $inspector 文件检查器实例
 * @property-read MalwareScanner $scanner 恶意软件扫描器实例
 */
class Storage extends Component
{
    /** @var string 默认驱动名称 */
    public string $default = 'local';

    /** @var array 驱动配置列表 */
    public array $drivers = [];

    /** @var string 全局哈希盐值，用于文件去重（所有驱动共享） */
    public string $hashSalt = '';

    /** @var int 允许的最大文件大小（字节），0 表示不限制 */
    public int $maxSize = 0;

    /** @var string 下载/base64解码用的临时目录 */
    public string $tempDir = '';

    /** @var int 上传失败后的重试次数（不含首次，指数退避）；总尝试次数 = retryCount + 1，耗尽后触发跨驱动故障转移 */
    public int $retryCount = 3;

    /** @var int 重试指数退避基础延迟（毫秒）：依次等待 base*1、base*2、base*4 ... */
    public int $retryBaseDelay = 200;

    /** @var bool 是否启用文件去重（秒传）：同内容文件在目标驱动已存在时直接复用，跳过实际上传 */
    public bool $deduplicate = true;

    /** @var array 扩展名白名单（如 ['jpg','png','pdf']）；空数组 = 不限制，仅靠 MalwareScanner 黑名单扫描 */
    public array $allowedExtensions = [];

    /** @var bool 是否允许 URL 上传访问内网地址（SSRF 防护开关，默认禁止；仅在完全可信内网环境开启） */
    public bool $allowPrivateNetwork = false;

    /** @var UrlGuard|null URL 安全校验器（懒加载） */
    private ?UrlGuard $_urlGuard = null;

    /** @var FileInspectorInterface|null 自定义文件检查器 */
    private ?FileInspectorInterface $_inspector = null;

    /** @var MalwareScanner|null 恶意软件扫描器 */
    private ?MalwareScanner $_scanner = null;

    /** @var array<string, StorageDriverInterface> 已实例化的驱动缓存 */
    private array $_driverInstances = [];

    /** @var int|null 临时文件大小上限覆盖值（支持链式调用） */
    private ?int $_tempMaxSize = null;

    /** @var string|null 临时路径前缀覆盖值（支持链式调用） */
    private ?string $_tempPrefix = null;

    /**
     * {@inheritdoc}
     * 初始化存储组件，验证驱动配置，确保临时目录存在。
     */
    public function init(): void
    {
        parent::init();

        if (empty($this->drivers)) {
            throw new InvalidConfigException('Storage component requires at least one driver configuration.');
        }

        if ($this->tempDir === '') {
            $this->tempDir = sys_get_temp_dir() . '/yii2-storage';
        } elseif (strpos($this->tempDir, '@') === 0) {
            // 支持 Yii 路径别名（如 @runtime/yii2-storage）
            $this->tempDir = \Yii::getAlias($this->tempDir);
        }

        if (!is_dir($this->tempDir)) {
            if (!mkdir($this->tempDir, 0700, true) && !is_dir($this->tempDir)) {
                throw new InvalidConfigException("Failed to create temp directory: {$this->tempDir}");
            }
            // mkdir 权限受 umask 影响，显式收紧为 0700：
            // 临时目录中可能短暂存放用户上传的敏感文件，不应对同机其他用户开放
            @chmod($this->tempDir, 0700);
        }

        if ($this->deduplicate && $this->hashSalt === '') {
            Yii::warning(
                'Storage deduplication is enabled without hashSalt: storage paths are derived from plain SHA256, '
                . 'which allows URL guessing for known file contents. Set a hashSalt in production.',
                'yii2-storage'
            );
        }
    }

    /**
     * 获取文件检查器实例（懒加载）。
     * @return FileInspectorInterface
     */
    public function getInspector(): FileInspectorInterface
    {
        if ($this->_inspector === null) {
            $this->_inspector = new FileInfoInspector();
        }

        return $this->_inspector;
    }

    /**
     * 设置自定义文件检查器。
     * @param FileInspectorInterface $inspector 文件检查器实例
     */
    public function setInspector(FileInspectorInterface $inspector): void
    {
        $this->_inspector = $inspector;
    }

    /**
     * 获取恶意软件扫描器实例（懒加载）。
     * @return MalwareScanner
     */
    public function getScanner(): MalwareScanner
    {
        if ($this->_scanner === null) {
            $this->_scanner = new MalwareScanner();
        }

        return $this->_scanner;
    }

    /**
     * 获取 URL 安全校验器（懒加载，SSRF 防护）。
     * @return UrlGuard
     */
    public function getUrlGuard(): UrlGuard
    {
        if ($this->_urlGuard === null) {
            $this->_urlGuard = new UrlGuard();
            $this->_urlGuard->allowPrivateNetwork = $this->allowPrivateNetwork;
        }

        return $this->_urlGuard;
    }

    /**
     * 根据名称获取驱动实例（带缓存）。
     *
     * @param string|null $name 驱动名称；null 表示使用默认驱动
     * @return StorageDriverInterface
     * @throws DriverNotFoundException
     */
    public function driver(?string $name = null): StorageDriverInterface
    {
        $name = $name ?? $this->default;

        if (isset($this->_driverInstances[$name])) {
            return $this->_driverInstances[$name];
        }

        if (!isset($this->drivers[$name])) {
            throw new DriverNotFoundException("Storage driver not configured: {$name}");
        }

        $config = $this->drivers[$name];

        if (!isset($config['class'])) {
            throw new InvalidConfigException("Driver '{$name}' must have a 'class' configuration.");
        }

        // 注入共享属性
        $config['hashSalt'] = $this->hashSalt;
        $config['name'] = $name;

        $driver = Yii::createObject($config);

        if (!$driver instanceof StorageDriverInterface) {
            throw new InvalidConfigException("Driver '{$name}' must implement StorageDriverInterface.");
        }

        $this->_driverInstances[$name] = $driver;

        return $driver;
    }

    /**
     * 准备文件上传（两阶段 API 入口）。
     *
     * 支持的来源类型：
     * - UploadedFile（Web 上传）
     * - 字符串 URL（http/https）
     * - base64 编码字符串（data:image/png;base64,...）
     * - 本地文件路径
     *
     * @param mixed  $source  文件来源
     * @param array  $options 选项：driver（驱动名）、storagePath（存储路径，显式指定时视为覆盖上传、跳过去重）、maxSize（最大文件大小）、prefix（业务前缀）、allowedExtensions（本次调用的扩展名白名单，覆盖组件配置）、deduplicate（本次调用是否去重，覆盖组件配置）、filename（base64 来源文件名）、skipMalwareScan（跳过恶意软件扫描）
     * @return PreparedFile
     * @throws UploadException
     * @throws MalwareDetectedException
     */
    public function prepare($source, array $options = []): PreparedFile
    {
        $driverName = $options['driver'] ?? $this->default;
        $storagePath = $options['storagePath'] ?? null;
        $maxSize = $this->_tempMaxSize ?? $options['maxSize'] ?? $this->maxSize;
        $prefix = $this->_tempPrefix ?? $options['prefix'] ?? '';
        $skipMalwareScan = $options['skipMalwareScan'] ?? false;

        // 重置链式调用状态
        $this->_tempMaxSize = null;
        $this->_tempPrefix = null;

        $tempPath = '';
        $sourceType = '';

        try {
            // 第一步：将来源解析为本地临时文件
            if ($source instanceof UploadedFile) {
                $tempPath = $source->tempName;
                $sourceType = 'web';
                $originalName = $source->name;
            } elseif (is_string($source) && preg_match('#^https?://#i', $source)) {
                $tempPath = $this->downloadToTemp($source);
                $sourceType = 'url';
                $originalName = basename(parse_url($source, PHP_URL_PATH) ?? 'download');
            } elseif (
                is_string($source)
                // 拒绝带流包装器协议的字符串（如 file:///etc/passwd —— is_file() 会识别
                // PHP 流包装器，否则任意本地文件可被当作上传源读取）
                && !preg_match('#^[a-z][a-z0-9+.\-]*://#i', $source)
                && is_file($source)
            ) {
                // 本地文件判定先于 base64：纯 base64 字符集命名的真实文件（如 DSC0001234）
                // 必须按 local 处理，不能被误解码成 base64
                $tempPath = $source;
                $sourceType = 'local';
                $originalName = basename($source);
            } elseif (is_string($source) && $this->isBase64($source)) {
                $tempPath = $this->decodeBase64ToTemp($source);
                $sourceType = 'base64';
                $originalName = $options['filename'] ?? 'base64_' . time();
            } else {
                throw new UploadException('Invalid source: must be UploadedFile, URL, base64 string, or local path');
            }

            // 第二步：检查文件大小
            $fileSize = (int)filesize($tempPath);
            if ($maxSize > 0 && $fileSize > $maxSize) {
                $this->cleanupTempIfNeeded($tempPath, $sourceType);
                throw new UploadException(
                    sprintf('File size %d bytes exceeds maximum %d bytes', $fileSize, $maxSize)
                );
            }

            // 第三步：检查文件信息（通过单次 hash_file 调用提取 SHA256）
            $fileInfo = $this->getInspector()->inspect($tempPath);
            $fileInfo->originalName = $originalName;

            // 修正扩展名：inspect() 对临时文件路径取扩展名会为空（如 /tmp/phpXXXXXX），
            // 这里从原始文件名中补全
            if ($fileInfo->extension === '' && $originalName !== '') {
                $fileInfo->extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            }

            // 第四步：扩展名白名单校验（配置了 allowedExtensions 才生效，黑名单扫描之外的第一道闸）
            $allowedExtensions = $options['allowedExtensions'] ?? $this->allowedExtensions;
            if (!empty($allowedExtensions)) {
                $ext = strtolower($fileInfo->extension);
                $allowed = array_map('strtolower', $allowedExtensions);
                if (!in_array($ext, $allowed, true)) {
                    $this->cleanupTempIfNeeded($tempPath, $sourceType);
                    throw new UploadException(sprintf(
                        'File extension "%s" is not in the allowed list: %s',
                        $ext,
                        implode(', ', $allowed)
                    ));
                }
            }

            // 第五步：恶意软件扫描（传完整原始文件名，供扩展名/双扩展名检测）
            // scan() 检测到恶意内容时直接抛出 MalwareDetectedException，无需检查返回值
            if (!$skipMalwareScan) {
                $this->getScanner()->scan($tempPath, $originalName);
            }

            // 第六步：如果未提供存储路径，则自动生成（基于内容哈希的确定性路径，含业务前缀）
            $autoGeneratedPath = false;
            if ($storagePath === null) {
                $storagePath = $this->generateStoragePath($fileInfo, $prefix);
                $autoGeneratedPath = true;
            }

            // 第七步：文件去重（秒传）—— 仅对自动生成的路径检查同内容文件是否已存在。
            // 用户显式指定 storagePath 时视为「覆盖上传」语义，跳过去重检查。
            $deduplicate = $options['deduplicate'] ?? $this->deduplicate;
            $deduplicated = false;
            if ($deduplicate && $autoGeneratedPath) {
                try {
                    $deduplicated = $this->driver($driverName)->exists($storagePath);
                } catch (\Throwable $e) {
                    // exists() 探测失败（网络抖动等）不应阻塞上传，按未命中处理
                    Yii::warning('Storage dedup check failed: ' . $e->getMessage(), 'yii2-storage');
                }
            }

            // 第八步：构建 PreparedFile 对象（url/base64 来源的临时文件由本组件创建并负责清理；
            // web 上传由 PHP 管理、local 来源是用户原始文件，均不得删除）
            $prepared = new PreparedFile(
                $tempPath,
                $fileInfo,
                $sourceType,
                $this->driver($driverName),
                $driverName,
                $storagePath,
                in_array($sourceType, ['url', 'base64'], true)
            );
            $prepared->deduplicated = $deduplicated;
            $prepared->retryCount = $this->retryCount;
            $prepared->retryBaseDelay = $this->retryBaseDelay;

            return $prepared;
        } catch (MalwareDetectedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // 发生错误时清理临时文件（Web 上传由 PHP 自行管理）
            $this->cleanupTempIfNeeded($tempPath, $sourceType);
            throw $e;
        }
    }

    /**
     * 快捷上传：一次调用完成准备 + 提交。
     *
     * 支持自动驱动故障转移：如果主驱动在所有重试后仍失败，
     * 则自动切换到下一个可用驱动。
     *
     * @param mixed       $source  文件来源（UploadedFile/URL/base64/本地路径）
     * @param string|null $driver  驱动名称；null 表示使用默认驱动
     * @param array       $options 额外选项
     * @return FileInfo
     */
    public function upload($source, ?string $driver = null, array $options = []): FileInfo
    {
        $options['driver'] = $driver ?? $this->default;
        $prepared = $this->prepare($source, $options);

        try {
            return $prepared->commit();
        } catch (UploadException | ConnectionException $e) {
            // 单驱动重试耗尽后：故障转移到其他驱动（仅瞬时异常；
            // PathSecurity/Malware 等确定性失败直接上抛，不浪费其他驱动尝试）
            $failoverResult = $this->tryFailover($source, $options, $prepared->fileInfo);
            if ($failoverResult !== null) {
                return $failoverResult;
            }
            throw $e;
        }
    }

    /**
     * 从 URL 上传的快捷方法。
     * @param string $url 文件 URL
     * @param string|null $driver 驱动名称
     * @param array $options 额外选项
     * @return FileInfo
     */
    public function uploadFromUrl(string $url, ?string $driver = null, array $options = []): FileInfo
    {
        return $this->upload($url, $driver, $options);
    }

    /**
     * 从 base64 字符串上传的快捷方法。
     * @param string $base64 base64 编码的文件数据
     * @param string $filename 文件名
     * @param string|null $driver 驱动名称
     * @param array $options 额外选项
     * @return FileInfo
     */
    public function uploadFromBase64(string $base64, string $filename, ?string $driver = null, array $options = []): FileInfo
    {
        $options['filename'] = $filename;
        return $this->upload($base64, $driver, $options);
    }

    /**
     * 检查指定存储路径的文件是否已存在于驱动中。
     *
     * @param string $storagePath 文件的存储路径（upload 返回的 storagePath）
     * @param string|null $driver 驱动名称
     * @return bool
     *
     * 用法：
     *   $result = Yii::$app->storage->upload($file, 'cos', ['prefix' => 'avatar']);
     *   $exists = Yii::$app->storage->exists($result->storagePath, 'cos');
     */
    public function exists(string $storagePath, ?string $driver = null): bool
    {
        return $this->driver($driver)->exists($storagePath);
    }

    /**
     * 在驱动内复制文件。
     * @param string $from 源路径
     * @param string $to 目标路径
     * @param string|null $driver 驱动名称
     * @return bool 是否成功
     */
    public function copy(string $from, string $to, ?string $driver = null): bool
    {
        try {
            $this->driver($driver)->copy($from, $to);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 从存储中删除文件。
     * @param string $path 文件存储路径
     * @param string|null $driver 驱动名称
     * @return bool 是否成功
     */
    public function delete(string $path, ?string $driver = null): bool
    {
        return $this->driver($driver)->delete($path);
    }

    /**
     * 获取文件的公开访问 URL。
     * @param string $path 文件存储路径
     * @param string|null $driver 驱动名称
     * @return string
     */
    public function getUrl(string $path, ?string $driver = null): string
    {
        return $this->driver($driver)->getUrl($path);
    }

    /**
     * 获取文件的限时签名 URL。
     * @param string $path 文件存储路径
     * @param int $expire 过期时间（秒），默认 3600
     * @param string|null $driver 驱动名称
     * @return string
     */
    public function getSignedUrl(string $path, int $expire = 3600, ?string $driver = null): string
    {
        return $this->driver($driver)->getSignedUrl($path, $expire);
    }

    /**
     * 在驱动之间迁移文件。
     *
     * @param string   $fromDriver 源驱动名称
     * @param string   $toDriver   目标驱动名称
     * @param string[] $paths      需要迁移的存储路径列表
     * @return array{success: string[], failed: array<string, string>}
     */
    public function transfer(string $fromDriver, string $toDriver, array $paths): array
    {
        $src = $this->driver($fromDriver);
        $dest = $this->driver($toDriver);

        $result = [
            'success' => [],
            'failed'  => [],
        ];

        foreach ($paths as $path) {
            $tempFile = tempnam($this->tempDir, 'transfer_');
            if ($tempFile === false) {
                $result['failed'][$path] = 'Failed to create temp file';
                continue;
            }

            try {
                // 从源驱动下载（云驱动使用 HTTP GET）
                $url = $src->getUrl($path);
                if (preg_match('#^https?://#i', $url)) {
                    $this->downloadToFile($url, $tempFile);
                } else {
                    // 本地驱动：直接复制
                    $localPath = $src instanceof \zhangzhangzui\yii2storage\drivers\LocalDriver
                        ? $src->basePath . DIRECTORY_SEPARATOR . $path
                        : $tempFile;
                    if ($localPath !== $tempFile && is_file($localPath)) {
                        copy($localPath, $tempFile);
                    }
                }

                $dest->put($tempFile, $path);
                $result['success'][] = $path;
            } catch (\Throwable $e) {
                $result['failed'][$path] = $e->getMessage();
            } finally {
                @unlink($tempFile);
            }
        }

        return $result;
    }

    /**
     * 临时设置下一次 prepare/upload 调用的最大文件大小。
     * 返回 $this 以支持链式调用。
     *
     * 用法：$storage->maxSize(10485760)->upload($source);
     *
     * @param int $bytes 最大文件大小（字节）
     * @return self
     */
    public function maxSize(int $bytes): self
    {
        $this->_tempMaxSize = $bytes;
        return $this;
    }

    /**
     * 临时设置下一次 prepare/upload 调用的业务路径前缀。
     * 返回 $this 以支持链式调用。
     *
     * 用法：
     *   $storage->prefix('avatar')->upload($source);        // → avatar/2026-12/xxx.jpg
     *   $storage->prefix('business/license')->upload($src);  // → business/license/2026-12/xxx.jpg
     *   $storage->upload($source, null, ['prefix' => 'logo']); // 也可通过 options 传入
     *
     * @param string $prefix 业务前缀（如 avatar、logo、business/license）
     * @return self
     */
    public function prefix(string $prefix): self
    {
        $this->_tempPrefix = $prefix;
        return $this;
    }

    /**
     * 将 URL 下载到临时文件。
     * @param string $url 下载地址
     * @return string 临时文件路径
     * @throws UploadException
     */
    private function downloadToTemp(string $url): string
    {
        $tempFile = tempnam($this->tempDir, 'dl_');
        if ($tempFile === false) {
            throw new UploadException('Failed to create temporary file');
        }

        try {
            $this->downloadToFile($url, $tempFile);
        } catch (\Throwable $e) {
            // 下载失败（含 SSRF 拦截）时清理已创建的临时文件，避免泄漏
            @unlink($tempFile);
            throw $e;
        }

        return $tempFile;
    }

    /**
     * 将 URL 下载到指定文件路径。
     * @param string $url 下载地址
     * @param string $destPath 目标文件路径
     * @throws UploadException
     */
    private function downloadToFile(string $url, string $destPath): void
    {
        $maxRedirects = 5;
        $currentUrl = $url;
        $httpCode = 0;
        $error = '';

        for ($attempt = 0; $attempt <= $maxRedirects; $attempt++) {
            // 逐跳 SSRF 校验；返回钉住的 IP，防止 DNS rebinding
            $pinnedIp = $this->getUrlGuard()->validate($currentUrl);

            $parts = parse_url($currentUrl);
            $host = trim($parts['host'], '[]');
            $scheme = strtolower($parts['scheme']);
            $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

            $location = '';
            $ch = curl_init($currentUrl);
            $fp = fopen($destPath, 'wb');

            if ($fp === false) {
                curl_close($ch);
                throw new UploadException("Failed to open temp file for writing: {$destPath}");
            }

            curl_setopt_array($ch, [
                CURLOPT_FILE            => $fp,
                // 手动跟随重定向：每一跳都经过 UrlGuard 校验，阻断重定向链跳向内网
                CURLOPT_FOLLOWLOCATION  => false,
                CURLOPT_TIMEOUT         => 60,
                CURLOPT_CONNECTTIMEOUT  => 10,
                CURLOPT_SSL_VERIFYPEER  => true,
                CURLOPT_SSL_VERIFYHOST  => 2,
                // 钉住校验过的 IP，防止校验后 DNS 记录被切换成内网地址（DNS rebinding）
                CURLOPT_RESOLVE         => ["{$host}:{$port}:{$pinnedIp}"],
                CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION  => function ($ch, $header) use (&$location) {
                    if (stripos($header, 'location:') === 0) {
                        $location = trim(substr($header, 9));
                    }
                    return strlen($header);
                },
            ]);

            $result = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            fclose($fp);

            if ($result === false) {
                @unlink($destPath);
                throw new UploadException("Failed to download URL [{$httpCode}]: {$currentUrl} — {$error}");
            }

            if ($httpCode >= 300 && $httpCode < 400) {
                if ($location === '') {
                    @unlink($destPath);
                    throw new UploadException("Redirect without Location header [{$httpCode}]: {$currentUrl}");
                }
                $currentUrl = $this->resolveUrl($location, $currentUrl);
                continue;
            }

            if ($httpCode >= 400) {
                @unlink($destPath);
                throw new UploadException("Failed to download URL [{$httpCode}]: {$currentUrl} — {$error}");
            }

            return; // 2xx 下载成功
        }

        @unlink($destPath);
        throw new UploadException("Too many redirects (max {$maxRedirects}): {$url}");
    }

    /**
     * 将可能为相对地址的重定向目标解析为绝对 URL。
     *
     * @param string $location Location 响应头的值
     * @param string $baseUrl 当前请求的 URL
     * @return string 绝对 URL
     * @throws UploadException 无法解析时抛出
     */
    private function resolveUrl(string $location, string $baseUrl): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if ($base === false || !isset($base['scheme'], $base['host'])) {
            throw new UploadException("Cannot resolve redirect location: {$location}");
        }

        $origin = $base['scheme'] . '://' . $base['host'];
        if (isset($base['port'])) {
            $origin .= ':' . $base['port'];
        }

        if (strpos($location, '/') === 0) {
            return $origin . $location; // 绝对路径
        }

        // 相对路径：基于当前 URL 所在目录解析
        $basePath = isset($base['path']) ? preg_replace('#/[^/]*$#', '/', $base['path']) : '/';
        return $origin . $basePath . $location;
    }

    /**
     * 将 base64 数据解码到临时文件。
     *
     * 支持原始 base64 和 data URI 格式（data:image/png;base64,...）
     *
     * @param string $base64 base64 编码的字符串
     * @return string 临时文件路径
     * @throws UploadException
     */
    private function decodeBase64ToTemp(string $base64): string
    {
        // 如果存在 data URI 前缀，则去除
        $data = $base64;
        if (preg_match('#^data:[^;]+;base64,(.+)$#i', $base64, $matches)) {
            $data = $matches[1];
        }

        $decoded = base64_decode($data, true);
        if ($decoded === false) {
            throw new UploadException('Invalid base64 data');
        }

        $tempFile = tempnam($this->tempDir, 'b64_');
        if ($tempFile === false) {
            throw new UploadException('Failed to create temporary file');
        }

        if (file_put_contents($tempFile, $decoded) === false) {
            @unlink($tempFile);
            throw new UploadException('Failed to write decoded base64 to temp file');
        }

        return $tempFile;
    }

    /**
     * 检查字符串是否为 base64 格式数据。
     * @param string $str 待检查的字符串
     * @return bool
     */
    private function isBase64(string $str): bool
    {
        // data URI 格式
        if (strpos($str, 'data:') === 0) {
            return preg_match('#^data:[^;]+;base64,#i', $str) === 1;
        }

        // 原始 base64：字符集有效 + 长度（去除空白后）为 4 的倍数。
        // 门槛从 100 降到 12 以支持小文件上传；倍数校验防止把短文件名
        //（如 DSC0001234）误判为 base64。要求标准填充（padding）。
        if (strlen($str) < 12) {
            return false;
        }

        if (preg_match('#^[A-Za-z0-9+/=\r\n]+$#', $str) !== 1) {
            return false;
        }

        $stripped = str_replace(["\r", "\n"], '', $str);

        return strlen($stripped) % 4 === 0;
    }

    /**
     * 根据文件信息生成存储路径。
     *
     * 格式：{prefix}/{hashKey前2位}/{hashKey}.{扩展名}
     *
     * 确定性路径：同内容（+同 hashSalt+同前缀+同扩展名）→ 同路径，
     * 这是文件去重（秒传）的基础。hashKey 由 SHA256 + hashSalt 派生，
     * 不暴露原始文件名；配置 hashSalt 可防止通过公开文件哈希猜测 URL。
     *
     * @param FileInfo $fileInfo 文件信息对象
     * @param string $prefix 业务前缀
     * @return string 生成的存储路径
     */
    private function generateStoragePath(FileInfo $fileInfo, string $prefix = ''): string
    {
        $hashKey = $this->generateHashKey($fileInfo->sha256);
        $extension = $fileInfo->extension !== '' ? '.' . $fileInfo->extension : '';

        // 前 2 位作分片目录，避免单目录条目过多
        $path = substr($hashKey, 0, 2) . '/' . $hashKey . $extension;

        // 拼接业务前缀（如 avatar → avatar/ab/ab34...{hash}.png）
        if ($prefix !== '') {
            $path = rtrim($prefix, '/') . '/' . $path;
        }

        return $path;
    }

    /**
     * 生成用于文件去重的哈希键。
     * @param string $sha256 文件的 SHA256 哈希值
     * @return string
     */
    private function generateHashKey(string $sha256): string
    {
        if ($this->hashSalt === '') {
            return $sha256;
        }

        return hash('sha256', $this->hashSalt . ':' . $sha256);
    }

    /**
     * 主驱动上传失败后，尝试使用备用驱动上传。
     * @param mixed $source 文件来源
     * @param array $options 上传选项
     * @param FileInfo $fileInfo 文件信息
     * @return FileInfo|null 成功返回 FileInfo，所有驱动均失败返回 null
     */
    private function tryFailover($source, array $options, FileInfo $fileInfo): ?FileInfo
    {
        $failedDriver = $options['driver'] ?? $this->default;
        $excludeDrivers = [$failedDriver];

        foreach ($this->drivers as $name => $config) {
            if (in_array($name, $excludeDrivers, true)) {
                continue;
            }

            try {
                $options['driver'] = $name;
                $prepared = $this->prepare($source, $options);
                $result = $prepared->commit();

                Yii::info(
                    "Storage failover: uploaded to '{$name}' after '{$failedDriver}' failed",
                    'yii2-storage'
                );

                return $result;
            } catch (\Throwable $e) {
                $excludeDrivers[] = $name;
                Yii::warning(
                    "Storage failover failed for '{$name}': " . $e->getMessage(),
                    'yii2-storage'
                );
            }
        }

        return null;
    }

    /**
     * 仅在临时文件由本组件创建时进行清理（不适用于 Web 上传）。
     * @param string $tempPath 临时文件路径
     * @param string $sourceType 来源类型
     */
    private function cleanupTempIfNeeded(string $tempPath, string $sourceType): void
    {
        // 仅清理由本组件创建的临时文件（URL 下载、base64 解码）
        // Web 上传由 PHP 管理，本地文件不应被删除
        if (in_array($sourceType, ['url', 'base64'], true) && $tempPath !== '' && is_file($tempPath)) {
            @unlink($tempPath);
        }
    }
}
