<?php

namespace zhangzhangzui\yii2storage\drivers;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\DownloadException;

/**
 * 腾讯云 COS（对象存储）驱动。
 * 使用 HMAC-SHA1 签名方式调用 REST API v5。
 */
class CosDriver extends AbstractDriver
{
    /** @var string 应用 ID */
    public string $appId = '';

    /**
     * 上传本地文件到 COS 存储。
     *
     * @param string $localPath 本地文件路径
     * @param string $remotePath 远程存储路径
     * @return string 上传后的文件访问 URL
     * @throws ConnectionException 上传失败时抛出
     */
    public function put(string $localPath, string $remotePath): string
    {
        $remotePath = $this->normalizePath($remotePath);
        $url = $this->buildObjectUrl($remotePath);

        $headers = [
            'Content-Type' => mime_content_type($localPath) ?: 'application/octet-stream',
        ];

        $this->signRequest('PUT', $remotePath, $headers);

        $fileContent = file_get_contents($localPath);
        $response = $this->sendRequest('PUT', $url, $headers, null, ['rawContent' => $fileContent]);

        if (!$response->isOk) {
            throw new ConnectionException("COS upload failed: HTTP {$response->statusCode}");
        }

        return $this->getUrl($remotePath);
    }

    /**
     * 从 COS 存储下载文件到本地。
     *
     * @param string $remotePath 远程存储路径
     * @param string $localPath 本地保存路径
     * @return bool 下载成功返回 true
     * @throws DownloadException 下载失败时抛出
     */
    public function get(string $remotePath, string $localPath): bool
    {
        $remotePath = $this->normalizePath($remotePath);
        $url = $this->buildObjectUrl($remotePath);

        $headers = [];
        $this->signRequest('GET', $remotePath, $headers);

        $response = $this->sendRequest('GET', $url, $headers);

        if (!$response->isOk) {
            throw new DownloadException("COS download failed: HTTP {$response->statusCode}");
        }

        file_put_contents($localPath, $response->content);
        return true;
    }

    /**
     * 检查远程文件是否存在。
     *
     * @param string $remotePath 远程存储路径
     * @return bool 文件存在返回 true，否则返回 false
     */
    public function exists(string $remotePath): bool
    {
        $remotePath = $this->normalizePath($remotePath);
        $url = $this->buildObjectUrl($remotePath);

        $headers = [];
        $this->signRequest('HEAD', $remotePath, $headers);

        try {
            $response = $this->sendRequest('HEAD', $url, $headers);
            return $response->isOk;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 删除远程文件。
     *
     * @param string $remotePath 远程存储路径
     * @return bool 删除成功或文件不存在返回 true
     */
    public function delete(string $remotePath): bool
    {
        $remotePath = $this->normalizePath($remotePath);
        $url = $this->buildObjectUrl($remotePath);

        $headers = [];
        $this->signRequest('DELETE', $remotePath, $headers);

        $response = $this->sendRequest('DELETE', $url, $headers);
        return $response->isOk || $response->statusCode === 404;
    }

    /**
     * 在 COS 存储内复制文件。
     *
     * @param string $fromPath 源文件路径
     * @param string $toPath 目标文件路径
     * @return string 目标文件路径
     * @throws StorageException 复制失败时抛出
     */
    public function copy(string $fromPath, string $toPath): string
    {
        $fromPath = $this->normalizePath($fromPath);
        $toPath = $this->normalizePath($toPath);

        $url = $this->buildObjectUrl($toPath);
        $copySource = $this->buildObjectUrl($fromPath);

        $headers = [
            'x-cos-copy-source' => $copySource,
        ];

        $this->signRequest('PUT', $toPath, $headers);

        $response = $this->sendRequest('PUT', $url, $headers);
        if (!$response->isOk) {
            throw new StorageException("COS copy failed [{$response->statusCode}]: " . $response->getContent());
        }
        return $toPath;
    }

    /**
     * 获取带签名的临时访问 URL。
     *
     * @param string $remotePath 远程存储路径
     * @param int $expire 签名有效期（秒），默认 3600
     * @return string 带签名的访问 URL
     */
    public function getSignedUrl(string $remotePath, int $expire = 3600): string
    {
        $remotePath = $this->normalizePath($remotePath);
        $url = $this->buildObjectUrl($remotePath);

        $headers = [];
        $this->signRequest('GET', $remotePath, $headers, $expire);

        // 将签名信息追加为查询参数
        $queryParts = [];
        foreach ($headers as $key => $value) {
            if (str_starts_with($key, 'q-')) {
                $queryParts[] = urlencode($key) . '=' . urlencode($value);
            }
        }

        return $url . '?' . implode('&', $queryParts);
    }

    /**
     * 获取文件的公开访问 URL。
     *
     * @param string $remotePath 远程存储路径
     * @return string 文件访问 URL
     */
    public function getUrl(string $remotePath): string
    {
        $remotePath = $this->normalizePath($remotePath);
        return $this->buildUrl($remotePath);
    }

    /**
     * 列出指定前缀下的文件列表。
     *
     * @param string $prefix 路径前缀
     * @return array 文件名列表
     */
    public function listDir(string $prefix = ''): array
    {
        $prefix = $prefix !== '' ? $this->normalizePath($prefix) : '';
        $url = $this->buildBucketUrl();

        $params = [
            'prefix' => $prefix,
            'max-keys' => $maxKeys,
        ];

        $headers = [];
        $this->signRequest('GET', '/', $headers);

        $queryString = http_build_query($params);
        $response = $this->sendRequest('GET', $url . '?' . $queryString, $headers);

        if (!$response->isOk) {
            return [];
        }

        $xml = simplexml_load_string($response->content);
        $files = [];

        if ($xml && isset($xml->Contents)) {
            foreach ($xml->Contents as $content) {
                $files[] = (string)$content->Key;
            }
        }

        return $files;
    }

    /**
     * 获取远程文件的元数据信息。
     *
     * @param string $remotePath 远程存储路径
     * @return array 包含 size、lastModified、mimeType 的元数据数组
     * @throws DownloadException 文件不存在时抛出
     */
    public function getMetadata(string $remotePath): array
    {
        $remotePath = $this->normalizePath($remotePath);
        $url = $this->buildObjectUrl($remotePath);

        $headers = [];
        $this->signRequest('HEAD', $remotePath, $headers);

        $response = $this->sendRequest('HEAD', $url, $headers);

        if (!$response->isOk) {
            throw new DownloadException("File not found: {$remotePath}");
        }

        $responseHeaders = $response->headers;
        return [
            'size' => (int)($responseHeaders['content-length'] ?? 0),
            'lastModified' => strtotime($responseHeaders['last-modified'] ?? 'now'),
            'mimeType' => $responseHeaders['content-type'] ?? 'application/octet-stream',
        ];
    }

    /**
     * 获取默认的 COS 访问域名。
     *
     * @return string COS Bucket 域名
     */
    protected function getDefaultDomain(): string
    {
        return "https://{$this->bucketName}-{$this->appId}.cos.{$this->region}.myqcloud.com";
    }

    /**
     * 构建对象的完整访问 URL。
     *
     * @param string $remotePath 远程存储路径
     * @return string 对象完整 URL
     */
    private function buildObjectUrl(string $remotePath): string
    {
        return $this->getDefaultDomain() . '/' . ltrim($remotePath, '/');
    }

    /**
     * 构建 Bucket 根路径 URL。
     *
     * @return string Bucket 根路径 URL
     */
    private function buildBucketUrl(): string
    {
        return $this->getDefaultDomain() . '/';
    }

    /**
     * 使用 COS V5 HMAC-SHA1 签名方式对请求进行签名。
     *
     * @param string $method HTTP 请求方法
     * @param string $path 请求路径
     * @param array $headers 请求头数组（引用传递，签名信息会追加到此数组）
     * @param int $expire 签名有效期（秒）
     */
    private function signRequest(string $method, string $path, array &$headers, int $expire = 3600): void
    {
        $now = time();
        $qSignTime = $now . ';' . ($now + $expire);

        // 构建规范请求
        $httpMethod = strtolower($method);
        $httpUri = '/' . ltrim($path, '/');
        $httpParameters = '';
        $httpHeaders = '';
        $signedParameters = '';
        $signedHeaders = '';

        // 对请求头排序
        ksort($headers);
        $headerParts = [];
        $headerKeys = [];
        foreach ($headers as $key => $value) {
            $lowerKey = strtolower($key);
            $headerParts[] = urlencode($lowerKey) . '=' . urlencode($value);
            $headerKeys[] = $lowerKey;
        }
        $httpHeaders = implode('&', $headerParts);
        $signedHeaders = implode(';', $headerKeys);

        // 规范请求字符串
        $canonicalRequest = implode("\n", [
            $httpMethod,
            $httpUri,
            $httpParameters,
            $httpHeaders,
        ]);

        // 待签名字符串
        $sha1Hash = sha1($canonicalRequest);
        $stringToSign = implode("\n", [
            'sha1',
            $qSignTime,
            $sha1Hash,
            '',
        ]);

        // 签名密钥
        $signKey = hash_hmac('sha1', $qSignTime, $this->secretKey);
        $signature = hash_hmac('sha1', $stringToSign, $signKey);

        // 构建 Authorization 请求头
        $auth = "q-sign-algorithm=sha1&q-ak={$this->secretId}&q-sign-time={$qSignTime}&q-key-time={$qSignTime}&q-header-list={$signedHeaders}&q-url-param-list={$signedParameters}&q-signature={$signature}";

        $headers['Authorization'] = $auth;

        // 同时添加到查询参数中，用于生成签名 URL
        $headers['q-sign-algorithm'] = 'sha1';
        $headers['q-ak'] = $this->secretId;
        $headers['q-sign-time'] = $qSignTime;
        $headers['q-key-time'] = $qSignTime;
        $headers['q-header-list'] = $signedHeaders;
        $headers['q-url-param-list'] = $signedParameters;
        $headers['q-signature'] = $signature;
    }
}
