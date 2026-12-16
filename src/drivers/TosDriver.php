<?php

namespace zhangzhangzui\yii2storage\drivers;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\DownloadException;
use zhangzhangzui\yii2storage\exceptions\StorageException;
use zhangzhangzui\yii2storage\exceptions\UploadException;

/**
 * 火山引擎 TOS（对象存储）驱动。
 * 使用 AWS Signature V4 风格签名。
 * 授权格式：TOS Credential=AccessKeyId/.../tos/request, SignedHeaders=..., Signature=...
 */
class TosDriver extends AbstractDriver
{
    /** @var string TOS 端点地址（如 tos-cn-beijing.volces.com） */
    public string $endpoint = '';

    /**
     * 初始化 TOS 驱动，设置默认名称和端点。
     */
    public function init(): void
    {
        parent::init();

        if ($this->name === '') {
            $this->name = 'tos';
        }

        if ($this->endpoint === '') {
            $this->endpoint = 'tos-' . $this->region . '.volces.com';
        }
    }

    /**
     * 获取默认的 TOS Bucket 访问域名。
     *
     * @return string TOS Bucket 域名
     */
    protected function getDefaultDomain(): string
    {
        return "https://{$this->bucketName}.{$this->endpoint}";
    }

    /**
     * 构建 TOS 签名（兼容 AWS V4 签名方式）。
     *
     * @param string $method HTTP 请求方法
     * @param string $objectKey 对象键名
     * @param array $headers 请求头数组
     * @param string $payloadHash 请求体哈希值
     * @return array 包含 Authorization、x-date、Host 的签名请求头数组
     */
    private function buildSignature(
        string $method,
        string $objectKey,
        array $headers,
        string $payloadHash = 'UNSIGNED-PAYLOAD'
    ): array {
        $now = gmdate('Ymd\THis\Z');
        $date = substr($now, 0, 8);
        $host = parse_url($this->getDefaultDomain(), PHP_URL_HOST);

        // 构建规范化请求头
        $canonicalHeaders = '';
        $signedHeadersList = [];
        ksort($headers);
        foreach ($headers as $k => $v) {
            $lowerKey = strtolower($k);
            $canonicalHeaders .= $lowerKey . ':' . trim($v) . "\n";
            $signedHeadersList[] = $lowerKey;
        }
        $signedHeaders = implode(';', $signedHeadersList);

        // 规范请求字符串
        $canonicalRequest = implode("\n", [
            strtoupper($method),
            '/' . ltrim($objectKey, '/'),
            '',  // query string
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        // 待签名字符串
        $credentialScope = $date . '/' . $this->region . '/tos/request';
        $stringToSign = implode("\n", [
            'HMAC-SHA256',
            $now,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        // 签名密钥
        $kDate = hash_hmac('sha256', $date, $this->secretKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 'tos', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'request', $kService, true);

        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = sprintf(
            'TOS Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $this->secretId,
            $credentialScope,
            $signedHeaders,
            $signature
        );

        return [
            'Authorization' => $authorization,
            'x-date' => $now,
            'Host' => $host,
        ];
    }

    /**
     * 上传本地文件到 TOS 存储。
     *
     * @param string $localPath 本地文件路径
     * @param string $storagePath 远程存储路径
     * @return string 上传后的存储路径
     * @throws UploadException 文件不存在或上传失败时抛出
     */
    public function put(string $localPath, string $storagePath): string
    {
        if (!is_file($localPath)) {
            throw new UploadException("Source file not found: {$localPath}");
        }

        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);
        $contentLength = (int)filesize($localPath);

        $contentType = 'application/octet-stream';
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $result = $finfo->file($localPath);
            if ($result !== false) {
                $contentType = $result;
            }
        }

        $headers = [
            'Content-Type' => $contentType,
            'Content-Length' => (string)$contentLength,
        ];

        $authHeaders = $this->buildSignature('PUT', $objectKey, $headers, 'UNSIGNED-PAYLOAD');
        $headers = array_merge($headers, $authHeaders);

        $rawContent = file_get_contents($localPath);
        if ($rawContent === false) {
            throw new UploadException("Failed to read source file: {$localPath}");
        }

        $response = $this->sendRequest('PUT', $url, $headers, null, ['rawContent' => $rawContent]);

        if (!$response->isOk) {
            throw new UploadException(
                "TOS upload failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        return $storagePath;
    }

    /**
     * 从 TOS 存储下载文件到本地。
     *
     * @param string $storagePath 远程存储路径
     * @param string $localPath 本地保存路径
     * @return bool 下载成功返回 true
     * @throws StorageException 下载失败时抛出
     */
    public function get(string $storagePath, string $localPath): bool
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);

        $headers = [];
        $authHeaders = $this->buildSignature('GET', $objectKey, $headers);
        $headers = array_merge($headers, $authHeaders);

        $response = $this->sendRequest('GET', $url, $headers);

        if (!$response->isOk) {
            throw new StorageException(
                "TOS download failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        $dir = dirname($localPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents($localPath, $response->getContent());

        return true;
    }

    /**
     * 检查远程文件是否存在。
     *
     * @param string $storagePath 远程存储路径
     * @return bool 文件存在返回 true，否则返回 false
     */
    public function exists(string $storagePath): bool
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);

        $headers = [];
        $authHeaders = $this->buildSignature('HEAD', $objectKey, $headers);
        $headers = array_merge($headers, $authHeaders);

        try {
            $response = $this->sendRequest('HEAD', $url, $headers);
            return $response->statusCode === 200;
        } catch (ConnectionException $e) {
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
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);

        $headers = [];
        $authHeaders = $this->buildSignature('DELETE', $objectKey, $headers);
        $headers = array_merge($headers, $authHeaders);

        try {
            $response = $this->sendRequest('DELETE', $url, $headers);
            return $response->isOk || $response->statusCode === 204;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 在 TOS 存储内复制文件。
     *
     * @param string $from 源文件路径
     * @param string $to 目标文件路径
     * @return string 目标文件路径
     * @throws StorageException 复制失败时抛出
     */
    public function copy(string $from, string $to): string
    {
        $srcKey = $this->normalizePath($from);
        $destKey = $this->normalizePath($to);
        $url = $this->buildUrl($destKey);

        $copySource = '/' . $this->bucketName . '/' . $srcKey;

        $headers = [
            'x-tos-copy-source' => $copySource,
        ];

        $authHeaders = $this->buildSignature('PUT', $destKey, $headers);
        $headers = array_merge($headers, $authHeaders);

        $response = $this->sendRequest('PUT', $url, $headers);

        if (!$response->isOk) {
            throw new StorageException(
                "TOS copy failed [{$response->statusCode}]: " . $response->getContent()
            );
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
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);
        $now = gmdate('Ymd\THis\Z');
        $date = substr($now, 0, 8);

        $credentialScope = $date . '/' . $this->region . '/tos/request';

        // 预签名 URL：签名信息放在查询参数中
        $canonicalRequest = implode("\n", [
            'GET',
            '/' . ltrim($objectKey, '/'),
            'X-Tos-Algorithm=HMAC-SHA256&X-Tos-Credential=' . urlencode($this->secretId . '/' . $credentialScope) . '&X-Tos-Date=' . $now . '&X-Tos-Expires=' . $expire,
            'host:' . parse_url($url, PHP_URL_HOST) . "\n",
            'host',
            'UNSIGNED-PAYLOAD',
        ]);

        $stringToSign = implode("\n", [
            'HMAC-SHA256',
            $now,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $date, $this->secretKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 'tos', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'request', $kService, true);

        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return $url . '?' . http_build_query([
            'X-Tos-Algorithm' => 'HMAC-SHA256',
            'X-Tos-Credential' => $this->secretId . '/' . $credentialScope,
            'X-Tos-Date' => $now,
            'X-Tos-Expires' => $expire,
            'X-Tos-Signature' => $signature,
        ]);
    }

    /**
     * 获取文件的公开访问 URL。
     *
     * @param string $storagePath 远程存储路径
     * @return string 文件访问 URL
     */
    public function getUrl(string $storagePath): string
    {
        return $this->buildUrl($this->normalizePath($storagePath));
    }

    /**
     * 列出指定前缀下的文件和目录列表。
     *
     * @param string $prefix 路径前缀
     * @return array 包含 path、size、isDir 的文件信息数组
     * @throws StorageException 列出目录失败时抛出
     */
    public function listDir(string $prefix = ''): array
    {
        $normalizedPrefix = $prefix !== '' ? $this->normalizePath($prefix) : '';
        $url = $this->buildUrl('');

        $params = [
            'prefix' => $normalizedPrefix,
            'max-keys' => '1000',
            'delimiter' => '/',
        ];

        $queryUrl = $url . '?' . http_build_query($params);

        $headers = [];
        $authHeaders = $this->buildSignature('GET', '', $headers);
        $headers = array_merge($headers, $authHeaders);

        $response = $this->sendRequest('GET', $queryUrl, $headers);

        if (!$response->isOk) {
            throw new StorageException(
                "TOS listDir failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        $xml = @simplexml_load_string($response->getContent());
        if ($xml === false) {
            return [];
        }

        $entries = [];

        if (isset($xml->Contents)) {
            foreach ($xml->Contents as $item) {
                $key = (string)$item->Key;
                $entries[] = [
                    'path' => $this->stripPrefix($key),
                    'size' => (int)$item->Size,
                    'isDir' => false,
                ];
            }
        }

        if (isset($xml->CommonPrefixes)) {
            foreach ($xml->CommonPrefixes as $item) {
                $p = (string)$item->Prefix;
                $entries[] = [
                    'path' => $this->stripPrefix(rtrim($p, '/')),
                    'size' => 0,
                    'isDir' => true,
                ];
            }
        }

        return $entries;
    }

    /**
     * 获取远程文件的元数据信息（大小、类型、修改时间等）。
     *
     * @param string $storagePath 远程存储路径
     * @return array 包含 size、mimeType、lastModified、etag 的元数据数组
     * @throws StorageException 获取元数据失败时抛出
     */
    public function getMetadata(string $storagePath): array
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);

        $headers = [];
        $authHeaders = $this->buildSignature('HEAD', $objectKey, $headers);
        $headers = array_merge($headers, $authHeaders);

        $response = $this->sendRequest('HEAD', $url, $headers);

        if (!$response->isOk) {
            throw new StorageException(
                "TOS getMetadata failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        $rh = $response->getHeaders();

        return [
            'size' => (int)($rh['content-length'] ?? 0),
            'mimeType' => (string)($rh['content-type'] ?? 'application/octet-stream'),
            'lastModified' => isset($rh['last-modified']) ? strtotime($rh['last-modified']) : 0,
            'etag' => (string)($rh['etag'] ?? ''),
        ];
    }

    /**
     * 从键名中去除路径前缀。
     *
     * @param string $key 对象键名
     * @return string 去除前缀后的键名
     */
    private function stripPrefix(string $key): string
    {
        if ($this->pathPrefix !== '') {
            $prefix = rtrim($this->pathPrefix, '/') . '/';
            if (str_starts_with($key, $prefix)) {
                return substr($key, strlen($prefix));
            }
        }
        return $key;
    }
}
