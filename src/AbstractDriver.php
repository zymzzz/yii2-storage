<?php

namespace zhangzhangzui\yii2storage;

use yii\base\BaseObject;
use yii\httpclient\Client;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\PathSecurityException;
use zhangzhangzui\yii2storage\interfaces\StorageDriverInterface;

/**
 * 所有存储驱动的基类。
 *
 * 提供通用逻辑：
 * - 路径验证（防止目录遍历攻击）
 * - 路径规范化
 * - 哈希键生成（盐值 + 前缀）
 * - HTTP 客户端管理（yii2-httpclient，支持连接复用）
 */
abstract class AbstractDriver extends BaseObject implements StorageDriverInterface
{
    /** @var string 云服务访问密钥 / ID */
    public string $secretId = '';

    /** @var string 云服务密钥 */
    public string $secretKey = '';

    /** @var string 区域标识符 */
    public string $region = '';

    /** @var string 存储桶 / 容器名称 */
    public string $bucketName = '';

    /** @var string 公开访问 URL 的自定义域名（例如 https://cdn.example.com） */
    public string $domain = '';

    /** @var string 来自 Storage 管理器的哈希盐值（所有驱动共享） */
    public string $hashSalt = '';

    /** @var string 驱动名称，由 Storage 管理器设置 */
    public string $name = '';

    /** @var Client|null 缓存的 HTTP 客户端，用于连接复用 */
    private ?Client $_httpClient = null;

    /**
     * 获取 HTTP 客户端（懒加载，跨请求复用）。
     * @return Client
     */
    protected function getHttpClient(): Client
    {
        if ($this->_httpClient === null) {
            $this->_httpClient = new Client([
                'transport' => 'yii\httpclient\CurlTransport',
            ]);
        }

        return $this->_httpClient;
    }

    /**
     * {@inheritdoc}
     * 获取驱动名称。
     */
    public function getDriverName(): string
    {
        return $this->name;
    }

    /**
     * var_dump/print_r 时屏蔽敏感凭据，防止密钥泄漏到调试输出或日志。
     * 子类如有额外敏感字段（如 FTP 密码）应覆写并先调 parent。
     * @return array
     */
    public function __debugInfo(): array
    {
        $vars = get_object_vars($this);
        foreach (['secretId', 'secretKey'] as $field) {
            if (isset($vars[$field]) && $vars[$field] !== '') {
                $vars[$field] = '******';
            }
        }
        unset($vars['_httpClient']);
        return $vars;
    }

    /**
     * 验证存储路径，防止目录遍历攻击。
     *
     * @param string $path 待验证的路径
     * @return string 验证后的安全路径
     * @throws PathSecurityException
     */
    protected function validatePath(string $path): string
    {
        // 检查空字节注入
        if (strpos($path, "\0") !== false) {
            throw new PathSecurityException('Path contains null byte');
        }

        // 规范化路径分隔符
        $path = str_replace('\\', '/', $path);

        // 合并多个连续斜杠
        $path = preg_replace('#/+#', '/', $path);

        // 检查目录遍历
        if (strpos($path, '..') !== false) {
            throw new PathSecurityException('Path contains directory traversal: ' . $path);
        }

        // 路径不能以 / 开头
        $path = ltrim($path, '/');

        if ($path === '' || $path === '.') {
            throw new PathSecurityException('Empty or invalid path');
        }

        return $path;
    }

    /**
     * 规范化存储路径（仅做安全校验，不再拼接前缀）。
     * 前缀由调用方在 Storage::prepare()/upload() 中通过 prefix 参数指定。
     * @param string $path 原始路径
     * @return string 规范化后的安全路径
     */
    protected function normalizePath(string $path): string
    {
        return $this->validatePath($path);
    }

    /**
     * 生成用于文件去重的哈希键。
     * 将全局 hashSalt 与文件的 SHA256 组合。
     * @param string $sha256 文件的 SHA256 哈希值
     * @return string 去重哈希键
     */
    protected function generateHashKey(string $sha256): string
    {
        if ($this->hashSalt === '') {
            return $sha256;
        }

        return hash('sha256', $this->hashSalt . ':' . $sha256);
    }

    /**
     * 构建存储对象的完整 URL。
     * @param string $storagePath 存储路径
     * @return string 完整的公开访问 URL
     */
    protected function buildUrl(string $storagePath): string
    {
        if ($this->domain !== '') {
            $base = rtrim($this->domain, '/');
        } else {
            $base = $this->getDefaultDomain();
        }

        return $base . '/' . ltrim($storagePath, '/');
    }

    /**
     * 获取未配置自定义域名时的默认域名。
     * 子类必须实现此方法。
     * @return string 默认域名
     */
    abstract protected function getDefaultDomain(): string;

    /**
     * 执行 HTTP 请求并处理错误。
     *
     * @param string $method HTTP 方法（GET、POST 等）
     * @param string $url 请求 URL
     * @param array $headers 请求头
     * @param mixed $data 请求数据
     * @param array $options 额外选项：
     *   - rawContent: string —— 原始请求体（二进制 PUT 上传）
     *   - multipart: array —— multipart/form-data 内容，格式
     *     ['field' => ['content' => '...'], 'file' => ['fileName' => 'a.jpg', 'content' => '...']]
     *   - outputFile: resource —— 响应体直接流式写入该文件句柄（大文件下载防内存爆）
     *   - 其余键透传 cURL（timeout/connectTimeout/followLocation 等）
     * @return \yii\httpclient\Response
     * @throws ConnectionException
     */
    protected function sendRequest(
        string $method,
        string $url,
        array $headers = [],
        $data = null,
        array $options = []
    ): \yii\httpclient\Response {
        $request = $this->getHttpClient()->createRequest()
            ->setMethod($method)
            ->setUrl($url)
            ->setHeaders($headers);

        if ($data !== null) {
            $request->setData($data);
        }

        if (isset($options['rawContent'])) {
            $request->setContent($options['rawContent']);
            unset($options['rawContent']);
        }

        // multipart/form-data：content 为数组时 Request::prepare() 自动构造 boundary
        if (isset($options['multipart'])) {
            $request->setContent($options['multipart']);
            unset($options['multipart']);
        }

        // 响应流式写入文件句柄
        if (isset($options['outputFile'])) {
            $request->setOutputFile($options['outputFile']);
            unset($options['outputFile']);
        }

        // 剩余选项透传 cURL（CurlTransport::composeCurlOptions 映射为 CURLOPT_* 常量）
        if (!empty($options)) {
            $request->setOptions($options);
        }

        try {
            $response = $request->send();
        } catch (\Throwable $e) {
            throw new ConnectionException(
                "HTTP request failed [{$method}] {$url}: " . $e->getMessage(),
                0,
                $e
            );
        }

        return $response;
    }
}
