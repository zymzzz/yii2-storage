<?php

namespace zhangzhangzui\yii2storage\drivers;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\StorageException;
use zhangzhangzui\yii2storage\exceptions\UploadException;

/**
 * 华为云 OBS（对象存储服务）驱动。
 *
 * 使用 yii2-httpclient 配合 AWS Signature V2 风格签名。
 * 授权格式：OBS AccessKeyId:Signature
 *
 * @see https://support.huaweicloud.com/api-obs/obs_04_0009.html
 */
class ObsDriver extends AbstractDriver
{
    /** @var string OBS 端点地址（如 obs.cn-north-4.myhuaweicloud.com） */
    public string $endpoint = '';

    /**
     * 初始化 OBS 驱动，设置默认名称和端点。
     *
     * {@inheritdoc}
     */
    public function init(): void
    {
        parent::init();

        if ($this->name === '') {
            $this->name = 'obs';
        }

        if ($this->endpoint === '') {
            $this->endpoint = 'obs.' . $this->region . '.myhuaweicloud.com';
        }
    }

    /**
     * 获取默认的 OBS Bucket 访问域名。
     *
     * {@inheritdoc}
     */
    protected function getDefaultDomain(): string
    {
        return "https://{$this->bucketName}.{$this->endpoint}";
    }

    /**
     * 构建 OBS 签名（兼容 AWS V2 签名方式）。
     *
     * 待签名字符串 = HTTP-Verb + "\n"
     *              + Content-MD5 + "\n"
     *              + Content-Type + "\n"
     *              + Date + "\n"
     *              + CanonicalizedHeaders
     *              + CanonicalizedResource
     *
     * @param string $method HTTP 请求方法
     * @param string $objectKey 对象键名
     * @param array $headers 请求头数组
     * @param string $contentMd5 内容 MD5 值
     * @param string $contentType 内容类型
     * @return string Base64 编码的 HMAC-SHA1 签名
     */
    private function buildSignature(
        string $method,
        string $objectKey,
        array $headers,
        string $contentMd5 = '',
        string $contentType = ''
    ): string {
        $date = $headers['Date'] ?? gmdate('D, d M Y H:i:s \G\M\T');

        // 规范化的 x-obs- 请求头
        $canonicalHeaders = $this->buildCanonicalHeaders($headers);

        // 规范化资源路径
        $canonicalResource = '/' . $this->bucketName . '/' . ltrim($objectKey, '/');

        $stringToSign = implode("\n", [
            strtoupper($method),
            $contentMd5,
            $contentType,
            $date,
            $canonicalHeaders . $canonicalResource,
        ]);

        return base64_encode(hash_hmac('sha1', $stringToSign, $this->secretKey, true));
    }

    /**
     * 构建规范化的 OBS 请求头（x-obs-* 前缀，小写键名，按字母排序）。
     *
     * @param array $headers 请求头数组
     * @return string 规范化后的请求头字符串
     */
    private function buildCanonicalHeaders(array $headers): string
    {
        $obsHeaders = [];
        foreach ($headers as $k => $v) {
            $kLower = strtolower($k);
            if (str_starts_with($kLower, 'x-obs-')) {
                $obsHeaders[$kLower] = trim($v);
            }
        }

        if (empty($obsHeaders)) {
            return '';
        }

        ksort($obsHeaders);

        $canonical = '';
        foreach ($obsHeaders as $k => $v) {
            $canonical .= $k . ':' . $v . "\n";
        }

        return $canonical;
    }

    /**
     * 构建 Authorization 请求头的值。
     *
     * @param string $signature 签名值
     * @return string Authorization 头部值
     */
    private function buildAuthHeader(string $signature): string
    {
        return "OBS {$this->secretId}:{$signature}";
    }

    /**
     * 上传本地文件到 OBS 存储。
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

        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);
        $contentLength = (int)filesize($localPath);
        $date = gmdate('D, d M Y H:i:s \G\M\T');

        $contentType = 'application/octet-stream';
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $result = $finfo->file($localPath);
            if ($result !== false) {
                $contentType = $result;
            }
        }

        $contentMd5 = base64_encode(md5_file($localPath, true));

        $headers = [
            'Date'           => $date,
            'Content-Type'   => $contentType,
            'Content-MD5'    => $contentMd5,
            'Content-Length' => (string)$contentLength,
            'Host'           => parse_url($url, PHP_URL_HOST),
        ];

        $signature = $this->buildSignature('PUT', $objectKey, $headers, $contentMd5, $contentType);
        $headers['Authorization'] = $this->buildAuthHeader($signature);

        $rawContent = file_get_contents($localPath);
        if ($rawContent === false) {
            throw new UploadException("Failed to read source file: {$localPath}");
        }

        $response = $this->sendRequest('PUT', $url, $headers, null, ['rawContent' => $rawContent]);

        if (!$response->isOk) {
            throw new UploadException(
                "OBS upload failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        return $storagePath;
    }

    /**
     * 从 OBS 存储下载文件到本地。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 下载失败时抛出
     */
    public function get(string $storagePath, string $localPath): bool
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);
        $date = gmdate('D, d M Y H:i:s \G\M\T');

        $headers = [
            'Date' => $date,
            'Host' => parse_url($url, PHP_URL_HOST),
        ];

        $signature = $this->buildSignature('GET', $objectKey, $headers);
        $headers['Authorization'] = $this->buildAuthHeader($signature);

        $response = $this->sendRequest('GET', $url, $headers);

        if (!$response->isOk) {
            throw new StorageException(
                "OBS download failed [{$response->statusCode}]: " . $response->getContent()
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
     * {@inheritdoc}
     */
    public function exists(string $storagePath): bool
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);
        $date = gmdate('D, d M Y H:i:s \G\M\T');

        $headers = [
            'Date' => $date,
            'Host' => parse_url($url, PHP_URL_HOST),
        ];

        $signature = $this->buildSignature('HEAD', $objectKey, $headers);
        $headers['Authorization'] = $this->buildAuthHeader($signature);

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
     * {@inheritdoc}
     */
    public function delete(string $storagePath): bool
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);
        $date = gmdate('D, d M Y H:i:s \G\M\T');

        $headers = [
            'Date' => $date,
            'Host' => parse_url($url, PHP_URL_HOST),
        ];

        $signature = $this->buildSignature('DELETE', $objectKey, $headers);
        $headers['Authorization'] = $this->buildAuthHeader($signature);

        try {
            $response = $this->sendRequest('DELETE', $url, $headers);
            return $response->isOk || $response->statusCode === 204;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 在 OBS 存储内复制文件。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 复制失败时抛出
     */
    public function copy(string $from, string $to): string
    {
        $srcKey = $this->normalizePath($from);
        $destKey = $this->normalizePath($to);
        $url = $this->buildUrl($destKey);
        $date = gmdate('D, d M Y H:i:s \G\M\T');

        $copySource = '/' . $this->bucketName . '/' . $srcKey;

        $headers = [
            'Date'              => $date,
            'Host'              => parse_url($url, PHP_URL_HOST),
            'x-obs-copy-source' => $copySource,
        ];

        $signature = $this->buildSignature('PUT', $destKey, $headers);
        $headers['Authorization'] = $this->buildAuthHeader($signature);

        $response = $this->sendRequest('PUT', $url, $headers);

        if (!$response->isOk) {
            throw new StorageException(
                "OBS copy failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        return $to;
    }

    /**
     * 获取带签名的临时访问 URL。
     *
     * {@inheritdoc}
     */
    public function getSignedUrl(string $storagePath, int $expire = 3600): string
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);
        $expires = (string)(time() + $expire);

        $canonicalResource = '/' . $this->bucketName . '/' . ltrim($objectKey, '/');

        $stringToSign = implode("\n", [
            'GET',
            '',  // Content-MD5（留空）
            '',  // Content-Type（留空）
            $expires,
            $canonicalResource,
        ]);

        $signature = base64_encode(hash_hmac('sha1', $stringToSign, $this->secretKey, true));

        return $url . '?' . http_build_query([
            'AccessKeyId' => $this->secretId,
            'Expires'     => $expires,
            'Signature'   => $signature,
        ]);
    }

    /**
     * 获取文件的公开访问 URL。
     *
     * {@inheritdoc}
     */
    public function getUrl(string $storagePath): string
    {
        return $this->buildUrl($this->normalizePath($storagePath));
    }

    /**
     * 列出指定前缀下的文件和目录列表。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 列出目录失败时抛出
     */
    public function listDir(string $prefix = ''): array
    {
        $normalizedPrefix = $prefix !== '' ? $this->normalizePath($prefix) : '';
        $url = $this->buildUrl('');
        $date = gmdate('D, d M Y H:i:s \G\M\T');

        $params = [
            'prefix'    => $normalizedPrefix,
            'max-keys'  => '1000',
            'delimiter' => '/',
        ];

        $headers = [
            'Date' => $date,
            'Host' => parse_url($url, PHP_URL_HOST),
        ];

        $signature = $this->buildSignature('GET', '', $headers);
        $headers['Authorization'] = $this->buildAuthHeader($signature);

        $queryUrl = $url . '?' . http_build_query($params);
        $response = $this->sendRequest('GET', $queryUrl, $headers);

        if (!$response->isOk) {
            throw new StorageException(
                "OBS listDir failed [{$response->statusCode}]: " . $response->getContent()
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
                    'path'  => $this->stripPrefix($key),
                    'size'  => (int)$item->Size,
                    'isDir' => false,
                ];
            }
        }

        if (isset($xml->CommonPrefixes)) {
            foreach ($xml->CommonPrefixes as $item) {
                $p = (string)$item->Prefix;
                $entries[] = [
                    'path'  => $this->stripPrefix(rtrim($p, '/')),
                    'size'  => 0,
                    'isDir' => true,
                ];
            }
        }

        return $entries;
    }

    /**
     * 获取远程文件的元数据信息（大小、类型、修改时间等）。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 获取元数据失败时抛出
     */
    public function getMetadata(string $storagePath): array
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->buildUrl($objectKey);
        $date = gmdate('D, d M Y H:i:s \G\M\T');

        $headers = [
            'Date' => $date,
            'Host' => parse_url($url, PHP_URL_HOST),
        ];

        $signature = $this->buildSignature('HEAD', $objectKey, $headers);
        $headers['Authorization'] = $this->buildAuthHeader($signature);

        $response = $this->sendRequest('HEAD', $url, $headers);

        if (!$response->isOk) {
            throw new StorageException(
                "OBS getMetadata failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        $rh = $response->getHeaders();

        return [
            'size'         => (int)($rh['content-length'] ?? 0),
            'mimeType'     => (string)($rh['content-type'] ?? 'application/octet-stream'),
            'lastModified' => isset($rh['last-modified']) ? strtotime($rh['last-modified']) : 0,
            'etag'         => (string)($rh['etag'] ?? ''),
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
