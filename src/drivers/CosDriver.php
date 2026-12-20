<?php

namespace zhangzhangzui\yii2storage\drivers;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\DownloadException;
use zhangzhangzui\yii2storage\exceptions\FileNotFoundException;

/**
 * 腾讯云 COS（对象存储）驱动。
 *
 * 纯 HTTP 实现，使用 HMAC-SHA1 签名调用 COS REST API v5，
 * 不依赖 qcloud/cos-sdk-v5 官方 SDK。
 */
class CosDriver extends AbstractDriver
{
    /** @var string 应用 ID（用于拼接 Bucket 名称：{bucketName}-{appId}） */
    public string $appId = '';

    /**
     * 获取完整的 Bucket 名称（{bucketName}-{appId}）。
     *
     * @return string
     */
    private function getFullBucket(): string
    {
        return $this->appId !== ''
            ? "{$this->bucketName}-{$this->appId}"
            : $this->bucketName;
    }

    /**
     * 获取 COS 默认域名。
     *
     * @return string
     */
    protected function getDefaultDomain(): string
    {
        return "https://{$this->getFullBucket()}.cos.{$this->region}.myqcloud.com";
    }

    /**
     * 上传本地文件到 COS 存储。
     *
     * @param string $localPath 本地文件路径
     * @param string $storagePath 远程存储路径
     * @return string 上传后的文件访问 URL
     * @throws ConnectionException 上传失败时抛出
     */
    public function put(string $localPath, string $storagePath): string
    {
        $storagePath = $this->normalizePath($storagePath);
        $uri = '/' . ltrim($storagePath, '/');
        $url = $this->getDefaultDomain() . $uri;

        $fileContent = file_get_contents($localPath);
        if ($fileContent === false) {
            throw new ConnectionException("Failed to read local file: {$localPath}");
        }

        $contentType = mime_content_type($localPath) ?: 'application/octet-stream';

        // 签名只用 host 头，不签 Content-Type/Content-Length
        // yii2-httpclient 可能修改这些值导致签名不匹配
        $signedHeaders = [
            'host' => parse_url($url, PHP_URL_HOST),
        ];

        $authorization = $this->buildAuthorization('PUT', $uri, $signedHeaders);

        $headers = [
            'Content-Type' => $contentType,
            'Content-Length' => (string)strlen($fileContent),
            'host' => parse_url($url, PHP_URL_HOST),
            'Authorization' => $authorization,
        ];

        $response = $this->sendRequest('PUT', $url, $headers, null, ['rawContent' => $fileContent]);

        if (!$response->isOk) {
            $body = $response->getContent();
            throw new ConnectionException("COS upload failed: HTTP {$response->statusCode} — {$body}");
        }

        return $this->getUrl($storagePath);
    }

    /**
     * 从 COS 存储下载文件到本地。
     *
     * @param string $storagePath 远程存储路径
     * @param string $localPath 本地保存路径
     * @return bool 下载成功返回 true
     * @throws DownloadException 文件不存在或下载失败时抛出
     */
    public function get(string $storagePath, string $localPath): bool
    {
        $storagePath = $this->normalizePath($storagePath);
        $uri = '/' . ltrim($storagePath, '/');
        $url = $this->getDefaultDomain() . $uri;

        $headers = [];
        $authorization = $this->buildAuthorization('GET', $uri, $headers);
        $headers['Authorization'] = $authorization;

        $response = $this->sendRequest('GET', $url, $headers);

        if (!$response->isOk) {
            throw new DownloadException("COS download failed: HTTP {$response->statusCode}");
        }

        file_put_contents($localPath, $response->getContent());
        return true;
    }

    /**
     * 检查远程文件是否存在。
     *
     * @param string $storagePath 远程存储路径
     * @return bool 文件存在返回 true
     */
    public function exists(string $storagePath): bool
    {
        $storagePath = $this->normalizePath($storagePath);
        $uri = '/' . ltrim($storagePath, '/');
        $url = $this->getDefaultDomain() . $uri;

        $headers = [];
        $authorization = $this->buildAuthorization('HEAD', $uri, $headers);
        $headers['Authorization'] = $authorization;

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
     * @param string $storagePath 远程存储路径
     * @return bool 删除成功或文件不存在返回 true
     */
    public function delete(string $storagePath): bool
    {
        $storagePath = $this->normalizePath($storagePath);
        $uri = '/' . ltrim($storagePath, '/');
        $url = $this->getDefaultDomain() . $uri;

        $headers = [];
        $authorization = $this->buildAuthorization('DELETE', $uri, $headers);
        $headers['Authorization'] = $authorization;

        try {
            $response = $this->sendRequest('DELETE', $url, $headers);
            return $response->isOk || $response->statusCode === 404;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 在 COS 存储内复制文件。
     *
     * @param string $from 源文件路径
     * @param string $to 目标文件路径
     * @return string 目标文件路径
     * @throws ConnectionException 复制失败时抛出
     */
    public function copy(string $from, string $to): string
    {
        $from = $this->normalizePath($from);
        $to = $this->normalizePath($to);

        $toUri = '/' . ltrim($to, '/');
        $url = $this->getDefaultDomain() . $toUri;

        // CopySource 格式：{bucket}.cos.{region}.myqcloud.com/{key}
        $copySource = "{$this->getFullBucket()}.cos.{$this->region}.myqcloud.com/" . ltrim($from, '/');

        $headers = [
            'x-cos-copy-source' => $copySource,
        ];

        $authorization = $this->buildAuthorization('PUT', $toUri, $headers);
        $headers['Authorization'] = $authorization;

        $response = $this->sendRequest('PUT', $url, $headers);

        if (!$response->isOk) {
            $body = $response->getContent();
            throw new ConnectionException("COS copy failed: HTTP {$response->statusCode} — {$body}");
        }

        return $to;
    }

    /**
     * 获取带签名的临时访问 URL。
     *
     * @param string $storagePath 远程存储路径
     * @param int $expire 签名有效期（秒），默认 3600
     * @return string 带签名的访问 URL
     */
    public function getSignedUrl(string $storagePath, int $expire = 3600): string
    {
        $storagePath = $this->normalizePath($storagePath);
        $uri = '/' . ltrim($storagePath, '/');
        $url = $this->getDefaultDomain() . $uri;

        $now = time();
        $qSignTime = $now . ';' . ($now + $expire);
        $qKeyTime = $qSignTime;

        // 计算签名密钥
        $signKey = hash_hmac('sha1', $qKeyTime, $this->secretKey);

        // GET 请求无参数和头
        $stringToSign = "sha1\n{$qSignTime}\n" . hash('sha1', "get\n{$uri}\n\n\n") . "\n";
        $signature = hash_hmac('sha1', $stringToSign, $signKey);

        // 构建查询参数
        $query = http_build_query([
            'q-sign-algorithm' => 'sha1',
            'q-ak' => $this->secretId,
            'q-sign-time' => $qSignTime,
            'q-key-time' => $qKeyTime,
            'q-header-list' => '',
            'q-url-param-list' => '',
            'q-signature' => $signature,
        ]);

        return $url . '?' . $query;
    }

    /**
     * 获取文件的公开访问 URL。
     *
     * @param string $storagePath 远程存储路径
     * @return string 文件访问 URL
     */
    public function getUrl(string $storagePath): string
    {
        $storagePath = $this->normalizePath($storagePath);

        // 如果配置了自定义域名，优先使用
        if ($this->domain !== '') {
            $domain = rtrim($this->domain, '/');
            return $domain . '/' . ltrim($storagePath, '/');
        }

        return $this->getDefaultDomain() . '/' . ltrim($storagePath, '/');
    }

    /**
     * 列出指定前缀下的文件列表。
     *
     * @param string $prefix 路径前缀
     * @return array<int, array{path: string, size: int, isDir: bool}> 目录条目列表
     */
    public function listDir(string $prefix = ''): array
    {
        $prefix = $prefix !== '' ? $this->normalizePath($prefix) : '';
        $url = $this->getDefaultDomain() . '/';

        $params = [];
        if ($prefix !== '') {
            $params['prefix'] = $prefix;
        }
        $params['max-keys'] = 1000;

        $queryString = http_build_query($params);
        $uri = '/' . ($queryString !== '' ? '?' . $queryString : '');

        $headers = [];
        $authorization = $this->buildAuthorization('GET', '/', $headers);
        $headers['Authorization'] = $authorization;

        $response = $this->sendRequest('GET', $url . '?' . $queryString, $headers);

        if (!$response->isOk) {
            return [];
        }

        $xml = @simplexml_load_string($response->getContent());
        if ($xml === false) {
            return [];
        }

        $files = [];
        if (isset($xml->Contents)) {
            foreach ($xml->Contents as $content) {
                $key = (string)$content->Key;
                $files[] = [
                    'path' => $key,
                    'size' => (int)($content->Size ?? 0),
                    'isDir' => substr($key, -1) === '/',
                ];
            }
        }

        return $files;
    }

    /**
     * 获取远程文件的元数据信息。
     *
     * @param string $storagePath 远程存储路径
     * @return array{size: int, mimeType: string, lastModified: int, etag?: string} 文件元数据
     * @throws DownloadException 文件不存在时抛出
     */
    public function getMetadata(string $storagePath): array
    {
        $storagePath = $this->normalizePath($storagePath);
        $uri = '/' . ltrim($storagePath, '/');
        $url = $this->getDefaultDomain() . $uri;

        $headers = [];
        $authorization = $this->buildAuthorization('HEAD', $uri, $headers);
        $headers['Authorization'] = $authorization;

        $response = $this->sendRequest('HEAD', $url, $headers);

        if (!$response->isOk) {
            throw new FileNotFoundException("File not found: {$storagePath}");
        }

        $responseHeaders = $response->headers;
        return [
            'size' => (int)($responseHeaders['content-length'] ?? 0),
            'mimeType' => $responseHeaders['content-type'] ?? 'application/octet-stream',
            'lastModified' => strtotime($responseHeaders['last-modified'] ?? 'now'),
            'etag' => $responseHeaders['etag'] ?? '',
        ];
    }

    /**
     * 获取驱动注册名称。
     *
     * @return string
     */
    public function getDriverName(): string
    {
        return $this->name !== '' ? $this->name : 'cos';
    }

    /**
     * 构建 COS V5 HMAC-SHA1 Authorization 头。
     *
     * 参考文档：https://cloud.tencent.com/document/product/436/7778
     *
     * @param string $method HTTP 方法（GET/PUT/POST/DELETE/HEAD）
     * @param string $uri 请求路径（以 / 开头，如 /test/2026-12/photo.jpg）
     * @param array $headers 请求头（签名时需要参与的头）
     * @param int $expire 签名有效期（秒）
     * @return string Authorization 头的值
     */
    private function buildAuthorization(string $method, string $uri, array $headers, int $expire = 3600): string
    {
        $now = time();
        $qSignTime = $now . ';' . ($now + $expire);
        $qKeyTime = $qSignTime;

        $httpMethod = strtolower($method);

        // 1. 对参与签名的头进行排序和编码
        $signedHeaders = [];
        $headerList = [];
        foreach ($headers as $key => $value) {
            $lowerKey = strtolower($key);
            $signedHeaders[] = $lowerKey;
            $headerList[] = urlencode($lowerKey) . '=' . urlencode($value);
        }
        sort($signedHeaders);
        sort($headerList);
        $qHeaderList = implode(';', $signedHeaders);
        $httpHeaders = implode('&', $headerList);

        // 2. 构建规范请求字符串
        // 格式：{method}\n{uri}\n{parameters}\n{headers}\n
        $httpParameters = ''; // PUT 不带 query 参数到签名
        $canonicalRequest = "{$httpMethod}\n{$uri}\n{$httpParameters}\n{$httpHeaders}\n";

        // 3. 生成待签名字符串
        $sha1 = hash('sha1', $canonicalRequest);
        $stringToSign = "sha1\n{$qSignTime}\n{$sha1}\n";

        // 4. 计算签名
        $signKey = hash_hmac('sha1', $qKeyTime, $this->secretKey);
        $signature = hash_hmac('sha1', $stringToSign, $signKey);

        // 5. 组装 Authorization 头
        return "q-sign-algorithm=sha1"
            . "&q-ak={$this->secretId}"
            . "&q-sign-time={$qSignTime}"
            . "&q-key-time={$qKeyTime}"
            . "&q-header-list={$qHeaderList}"
            . "&q-url-param-list="
            . "&q-signature={$signature}";
    }
}
