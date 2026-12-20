<?php

namespace zhangzhangzui\yii2storage\drivers;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\StorageException;
use zhangzhangzui\yii2storage\exceptions\UploadException;

/**
 * FTP 存储驱动。
 *
 * 使用 PHP 原生的 ftp_* 函数，采用被动模式。
 * 自动按需创建目录。
 */
class FtpDriver extends AbstractDriver
{
    /** @var string FTP 主机地址 */
    public string $host = '';

    /** @var int FTP 端口 */
    public int $port = 21;

    /** @var string FTP 用户名 */
    public string $username = '';

    /** @var string FTP 密码 */
    public string $password = '';

    /** @var bool 是否使用 FTPS（FTP over SSL） */
    public bool $ssl = false;

    /** @var bool 是否使用被动模式（大多数场景推荐开启） */
    public bool $passive = true;

    /** @var int 连接超时时间（秒） */
    public int $timeout = 30;

    /** @var resource|null FTP 连接句柄 */
    private $_connection = null;

    /**
     * 初始化 FTP 驱动，设置默认名称。
     *
     * {@inheritdoc}
     */
    public function init(): void
    {
        parent::init();

        if ($this->name === '') {
            $this->name = 'ftp';
        }
    }

    /**
     * var_dump/print_r 时额外屏蔽 FTP 密码与连接句柄。
     * @return array
     */
    public function __debugInfo(): array
    {
        $vars = parent::__debugInfo();
        if (isset($vars['password']) && $vars['password'] !== '') {
            $vars['password'] = '******';
        }
        // 父类作用域看不到本类私有属性，这里补充掩码
        $vars['_connection'] = is_resource($this->_connection) ? '[ftp resource]' : null;
        return $vars;
    }

    /**
     * 获取默认域名（FTP 不使用域名访问）。
     *
     * {@inheritdoc}
     */
    protected function getDefaultDomain(): string
    {
        return '';
    }

    /**
     * 建立 FTP 连接（懒加载初始化）。
     *
     * @return resource FTP 连接句柄
     * @throws ConnectionException 连接或登录失败时抛出
     */
    private function getConnection()
    {
        if ($this->_connection !== null && is_resource($this->_connection)) {
            return $this->_connection;
        }

        // 根据是否启用 SSL 选择连接方式
        if ($this->ssl && function_exists('ftp_ssl_connect')) {
            $this->_connection = @ftp_ssl_connect($this->host, $this->port, $this->timeout);
        } else {
            $this->_connection = @ftp_connect($this->host, $this->port, $this->timeout);
        }

        if ($this->_connection === false) {
            throw new ConnectionException("Failed to connect to FTP server: {$this->host}:{$this->port}");
        }

        $loginResult = @ftp_login($this->_connection, $this->username, $this->password);
        if (!$loginResult) {
            @ftp_close($this->_connection);
            $this->_connection = null;
            throw new ConnectionException("FTP login failed for user: {$this->username}");
        }

        if ($this->passive) {
            @ftp_pasv($this->_connection, true);
        }

        return $this->_connection;
    }

    /**
     * 在 FTP 服务器上递归创建目录。
     *
     * @param resource $ftp FTP 连接句柄
     * @param string $dir 要创建的目录路径
     */
    private function mkdirRecursive($ftp, string $dir): void
    {
        $parts = explode('/', $dir);
        $current = '';

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            $current .= '/' . $part;

            // 尝试切换到该目录；如果失败则创建它
            if (!@ftp_chdir($ftp, $current)) {
                @ftp_mkdir($ftp, $current);
            }
        }

        // 返回根目录
        @ftp_chdir($ftp, '/');
    }

    /**
     * 将存储路径解析为 FTP 路径。
     *
     * @param string $storagePath 存储路径
     * @return string FTP 绝对路径
     */
    private function resolvePath(string $storagePath): string
    {
        $normalized = $this->normalizePath($storagePath);

        return '/' . ltrim($normalized, '/');
    }

    /**
     * 上传本地文件到 FTP 服务器。
     *
     * {@inheritdoc}
     *
     * @throws UploadException 文件不存在或上传失败时抛出
     */
    public function put(string $localPath, string $storagePath): string
    {
        if (!is_file($localPath)) {
            throw new UploadException("Source file not found: {$localPath}");
        }

        $ftpPath = $this->resolvePath($storagePath);
        $ftp = $this->getConnection();

        // 确保父目录存在
        $dir = dirname($ftpPath);
        if ($dir !== '/' && $dir !== '.') {
            $this->mkdirRecursive($ftp, $dir);
        }

        // 根据文件类型确定传输模式
        $mode = FTP_BINARY;
        $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
        $textExtensions = ['txt', 'csv', 'html', 'htm', 'xml', 'json', 'css', 'js'];
        if (in_array($extension, $textExtensions, true)) {
            $mode = FTP_ASCII;
        }

        $result = @ftp_put($ftp, $ftpPath, $localPath, $mode);

        if (!$result) {
            throw new UploadException("FTP upload failed: {$localPath} -> {$ftpPath}");
        }

        return $storagePath;
    }

    /**
     * 从 FTP 服务器下载文件到本地。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 下载失败时抛出
     */
    public function get(string $storagePath, string $localPath): bool
    {
        $ftpPath = $this->resolvePath($storagePath);
        $ftp = $this->getConnection();

        // 确保本地目录存在
        $localDir = dirname($localPath);
        if (!is_dir($localDir)) {
            @mkdir($localDir, 0755, true);
        }

        // 确定传输模式
        $mode = FTP_BINARY;
        $extension = strtolower(pathinfo($storagePath, PATHINFO_EXTENSION));
        $textExtensions = ['txt', 'csv', 'html', 'htm', 'xml', 'json', 'css', 'js'];
        if (in_array($extension, $textExtensions, true)) {
            $mode = FTP_ASCII;
        }

        $result = @ftp_get($ftp, $localPath, $ftpPath, $mode);

        if (!$result) {
            throw new StorageException("FTP download failed: {$ftpPath} -> {$localPath}");
        }

        return true;
    }

    /**
     * 检查远程文件是否存在。
     *
     * {@inheritdoc}
     */
    public function exists(string $storagePath): bool
    {
        try {
            $ftpPath = $this->resolvePath($storagePath);
            $ftp = $this->getConnection();

            // 尝试获取文件大小；文件不存在时返回 -1
            $size = @ftp_size($ftp, $ftpPath);

            return $size !== -1;
        } catch (ConnectionException $e) {
            return false;
        }
    }

    /**
     * 删除远程文件。
     *
     * {@inheritdoc}
     */
    public function delete(string $storagePath): bool
    {
        try {
            $ftpPath = $this->resolvePath($storagePath);
            $ftp = $this->getConnection();

            return @ftp_delete($ftp, $ftpPath);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 在 FTP 服务器内复制文件。
     * FTP 不支持服务端复制，因此先下载再上传。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 复制失败时抛出
     */
    public function copy(string $from, string $to): string
    {
        // FTP 不支持服务端复制；先下载再上传
        $srcPath = $this->resolvePath($from);
        $destPath = $this->resolvePath($to);
        $ftp = $this->getConnection();

        // 下载到临时文件
        $tempFile = tempnam(sys_get_temp_dir(), 'ftp_copy_');
        if ($tempFile === false) {
            throw new StorageException('Failed to create temporary file for FTP copy');
        }

        try {
            if (!@ftp_get($ftp, $tempFile, $srcPath, FTP_BINARY)) {
                throw new StorageException("FTP copy failed: cannot download {$from}");
            }

            // 确保目标目录存在
            $dir = dirname($destPath);
            if ($dir !== '/' && $dir !== '.') {
                $this->mkdirRecursive($ftp, $dir);
            }

            if (!@ftp_put($ftp, $destPath, $tempFile, FTP_BINARY)) {
                throw new StorageException("FTP copy failed: cannot upload to {$to}");
            }

            return $to;
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * 获取带签名的临时访问 URL。
     * FTP 不支持签名 URL，直接返回公开访问 URL。
     *
     * {@inheritdoc}
     */
    public function getSignedUrl(string $storagePath, int $expire = 3600): string
    {
        // FTP 不支持签名 URL；如果配置了域名则返回公开 URL
        return $this->getUrl($storagePath);
    }

    /**
     * 获取文件的访问 URL。
     * 如果配置了自定义域名则使用 HTTP URL，否则返回 FTP 协议 URL。
     *
     * {@inheritdoc}
     */
    public function getUrl(string $storagePath): string
    {
        $normalized = $this->normalizePath($storagePath);

        if ($this->domain !== '') {
            return rtrim($this->domain, '/') . '/' . $normalized;
        }

        // 返回 FTP URL 格式
        $protocol = $this->ssl ? 'ftps' : 'ftp';
        return "{$protocol}://{$this->host}:{$this->port}/{$normalized}";
    }

    /**
     * 列出指定前缀下的文件和目录列表。
     *
     * {@inheritdoc}
     */
    public function listDir(string $prefix = ''): array
    {
        $ftpPath = $prefix !== '' ? $this->resolvePath($prefix) : '/';
        $ftp = $this->getConnection();

        $list = @ftp_rawlist($ftp, $ftpPath);
        if ($list === false) {
            return [];
        }

        $entries = [];

        foreach ($list as $item) {
            if (trim($item) === '') {
                continue;
            }

            // 解析 FTP 目录列表格式（Unix 风格）
            // 示例：-rw-r--r--  1 user group  1234 Jan 01 12:00 filename.txt
            $parsed = $this->parseFtpListLine($item);
            if ($parsed === null) {
                continue;
            }

            $fullPath = $prefix !== '' ? $prefix . '/' . $parsed['name'] : $parsed['name'];

            $entries[] = [
                'path'  => $fullPath,
                'size'  => $parsed['size'],
                'isDir' => $parsed['isDir'],
            ];
        }

        return $entries;
    }

    /**
     * 解析单行 FTP 目录列表。
     *
     * @param string $line FTP 列表中的一行
     * @return array{name: string, size: int, isDir: bool}|null 解析结果，无法解析时返回 null
     */
    private function parseFtpListLine(string $line): ?array
    {
        // Unix 风格格式
        if (preg_match('/^([d-])([rwxst-]{9})\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\w+\s+\d+\s+[\d:]+\s+(.+)$/', $line, $matches)) {
            return [
                'name'  => $matches[4],
                'size'  => (int)$matches[3],
                'isDir' => $matches[1] === 'd',
            ];
        }

        // Windows 风格格式
        if (preg_match('/^(\d{2}-\d{2}-\d{2}\s+\d{2}:\d{2}[AP]M)\s+<DIR>\s+(.+)$/', $line, $matches)) {
            return [
                'name'  => $matches[2],
                'size'  => 0,
                'isDir' => true,
            ];
        }

        if (preg_match('/^(\d{2}-\d{2}-\d{2}\s+\d{2}:\d{2}[AP]M)\s+(\d+)\s+(.+)$/', $line, $matches)) {
            return [
                'name'  => $matches[3],
                'size'  => (int)$matches[2],
                'isDir' => false,
            ];
        }

        return null;
    }

    /**
     * 获取远程文件的元数据信息（大小、类型、修改时间）。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 文件不存在时抛出
     */
    public function getMetadata(string $storagePath): array
    {
        $ftpPath = $this->resolvePath($storagePath);
        $ftp = $this->getConnection();

        $size = @ftp_size($ftp, $ftpPath);
        if ($size === -1) {
            throw new StorageException("FTP getMetadata failed: file not found {$storagePath}");
        }

        $mtime = @ftp_mdtm($ftp, $ftpPath);

        // 根据文件扩展名确定 MIME 类型
        $extension = strtolower(pathinfo($storagePath, PATHINFO_EXTENSION));
        $mimeTypes = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'pdf'  => 'application/pdf',
            'zip'  => 'application/zip',
            'mp4'  => 'video/mp4',
        ];
        $mimeType = $mimeTypes[$extension] ?? 'application/octet-stream';

        return [
            'size'         => $size,
            'mimeType'     => $mimeType,
            'lastModified' => $mtime !== -1 ? $mtime : 0,
        ];
    }

    /**
     * 析构时关闭 FTP 连接。
     */
    public function __destruct()
    {
        if ($this->_connection !== null && is_resource($this->_connection)) {
            @ftp_close($this->_connection);
        }
    }
}
