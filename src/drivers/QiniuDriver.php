<?php

namespace zhangzhangzui\yii2storage\drivers;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\StorageException;
use zhangzhangzui\yii2storage\exceptions\UploadException;

/**
 * 七牛云存储驱动。
 *
 * 使用 yii2-httpclient 配合七牛特有的签名方式：
 * - 上传凭证：AccessKey:EncodedSign:EncodedPolicy
 * - 管理凭证：QBox AccessKey:EncodedSign
 * - 下载 URL 签名
 *
 * @see https://developer.qiniu.com/kodo/1208/upload-signature
 */
class QiniuDriver extends AbstractDriver
{
    /** @var string 上传域名（如华东区域为 upload.qiniup.com） */
    public string $uploadDomain = '';

    /** @var string 管理操作 RS 域名 */
    public string $rsDomain = 'rs.qbox.me';

    /** @var string 列表操作 RSF 域名 */
    public string $rsfDomain = 'rsf.qbox.me';

    /**
     * 初始化七牛驱动，设置默认名称和上传域名。
     *
     * {@inheritdoc}
     */
    public function init(): void
    {
        parent::init();

        if ($this->name === '') {
            $this->name = 'qiniu';
        }

        if ($this->uploadDomain === '') {
            $this->uploadDomain = 'upload.qiniup.com';
        }
    }

    /**
     * 获取默认的七牛 Bucket 访问域名。
     *
     * {@inheritdoc}
     */
    protected function getDefaultDomain(): string
    {
        if ($this->domain !== '') {
            return rtrim($this->domain, '/');
        }
        // 七牛默认域名格式
        return "https://{$this->bucketName}.qiniucs.com";
    }

    /**
     * URL 安全的 Base64 编码。
     *
     * @param string $data 待编码的数据
     * @return string URL 安全的 Base64 编码结果
     */
    private function base64UrlSafeEncode(string $data): string
    {
        return str_replace(['+', '/'], ['-', '_'], base64_encode($data));
    }

    /**
     * URL 安全的 Base64 解码。
     *
     * @param string $data 待解码的数据
     * @return string 解码后的原始数据
     */
    private function base64UrlSafeDecode(string $data): string
    {
        $data = str_replace(['-', '_'], ['+', '/'], $data);
        $mod4 = strlen($data) % 4;
        if ($mod4) {
            $data .= substr('====', $mod4);
        }
        return base64_decode($data);
    }

    /**
     * 生成七牛上传凭证。
     *
     * 凭证格式：AccessKey:EncodedSign:EncodedPolicy
     *
     * @param int $expire 凭证有效期（秒）
     * @return string 上传凭证
     */
    public function generateUploadToken(int $expire = 3600): string
    {
        $policy = [
            'scope'      => $this->bucketName,
            'deadline'   => time() + $expire,
            'returnBody' => '{"name":$(key),"hash":$(etag),"fsize":$(fsize)}',
        ];

        $policyJson = json_encode($policy, JSON_UNESCAPED_UNICODE);
        $encodedPolicy = $this->base64UrlSafeEncode($policyJson);

        // 签名 = HMAC-SHA1(SecretKey, EncodedPolicy)
        $sign = hash_hmac('sha1', $encodedPolicy, $this->secretKey, true);
        $encodedSign = $this->base64UrlSafeEncode($sign);

        return "{$this->secretId}:{$encodedSign}:{$encodedPolicy}";
    }

    /**
     * 生成 QBox 管理凭证，用于 API 操作。
     *
     * @param string $url 请求 URL
     * @param string $body 请求体（GET 请求为空）
     * @param string $contentType Content-Type 请求头
     * @return string Authorization: QBox <token>
     */
    private function generateManagementToken(string $url, string $body = '', string $contentType = 'application/x-www-form-urlencoded'): string
    {
        $parsedUrl = parse_url($url);
        $path = $parsedUrl['path'] ?? '/';
        $query = isset($parsedUrl['query']) ? '?' . $parsedUrl['query'] : '';

        $data = $path . $query . "\nHost: " . ($parsedUrl['host'] ?? '') . "\n";

        if ($body !== '' && in_array($contentType, ['application/x-www-form-urlencoded', 'application/json'], true)) {
            $data .= "Content-Type: {$contentType}\n\n{$body}";
        } else {
            $data .= "\n";
        }

        $sign = hash_hmac('sha1', $data, $this->secretKey, true);
        $encodedSign = $this->base64UrlSafeEncode($sign);

        return "QBox {$this->secretId}:{$encodedSign}";
    }

    /**
     * 上传本地文件到七牛存储。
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
        $token = $this->generateUploadToken();
        $uploadUrl = "https://{$this->uploadDomain}";

        // 七牛表单上传：multipart/form-data，包含 token、key、file
        $headers = [];
        $data = [
            'token' => $token,
            'key'   => $objectKey,
        ];

        // 直接使用 curl 进行 multipart 上传
        $ch = curl_init();
        $postData = [
            'token' => $token,
            'key'   => $objectKey,
            'file'  => new \CURLFile($localPath),
        ];

        curl_setopt_array($ch, [
            CURLOPT_URL            => $uploadUrl,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postData,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $responseBody = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($responseBody === false) {
            throw new UploadException("Qiniu upload failed: cURL error - {$curlError}");
        }

        if ($httpCode !== 200) {
            throw new UploadException(
                "Qiniu upload failed [{$httpCode}]: {$responseBody}"
            );
        }

        return $storagePath;
    }

    /**
     * 从七牛存储下载文件到本地。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 下载失败时抛出
     */
    public function get(string $storagePath, string $localPath): bool
    {
        $objectKey = $this->normalizePath($storagePath);
        $url = $this->getUrl($objectKey);

        // 使用签名 URL 进行下载
        $signedUrl = $this->getSignedUrl($objectKey);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $signedUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $responseBody = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($responseBody === false) {
            throw new StorageException("Qiniu download failed: cURL error - {$curlError}");
        }

        if ($httpCode !== 200) {
            throw new StorageException("Qiniu download failed [{$httpCode}]: {$responseBody}");
        }

        $dir = dirname($localPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents($localPath, $responseBody);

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
        $encodedKey = $this->base64UrlSafeEncode($this->bucketName . ':' . $objectKey);
        $url = "https://{$this->rsDomain}/stat/{$encodedKey}";

        $authToken = $this->generateManagementToken($url);

        try {
            $response = $this->sendRequest('GET', $url, [
                'Authorization' => $authToken,
            ]);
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
        $encodedKey = $this->base64UrlSafeEncode($this->bucketName . ':' . $objectKey);
        $url = "https://{$this->rsDomain}/delete/{$encodedKey}";

        $authToken = $this->generateManagementToken($url);

        try {
            $response = $this->sendRequest('POST', $url, [
                'Authorization' => $authToken,
                'Content-Type'  => 'application/x-www-form-urlencoded',
            ], '');
            return $response->isOk || $response->statusCode === 204;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 在七牛存储内复制文件。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 复制失败时抛出
     */
    public function copy(string $from, string $to): string
    {
        $srcKey = $this->normalizePath($from);
        $destKey = $this->normalizePath($to);

        $encodedSrc = $this->base64UrlSafeEncode($this->bucketName . ':' . $srcKey);
        $encodedDest = $this->base64UrlSafeEncode($this->bucketName . ':' . $destKey);

        $url = "https://{$this->rsDomain}/copy/{$encodedSrc}/{$encodedDest}";
        $authToken = $this->generateManagementToken($url);

        $response = $this->sendRequest('POST', $url, [
            'Authorization' => $authToken,
            'Content-Type'  => 'application/x-www-form-urlencoded',
        ], '');

        if (!$response->isOk) {
            throw new StorageException(
                "Qiniu copy failed [{$response->statusCode}]: " . $response->getContent()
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
        $baseUrl = $this->getUrl($storagePath);
        $deadline = time() + $expire;

        // 追加 e= 参数用于签名 URL
        $separator = str_contains($baseUrl, '?') ? '&' : '?';
        $urlWithDeadline = $baseUrl . $separator . 'e=' . $deadline;

        // 签名 = HMAC-SHA1(SecretKey, URL)
        $sign = hash_hmac('sha1', $urlWithDeadline, $this->secretKey, true);
        $encodedSign = $this->base64UrlSafeEncode($sign);

        $token = "{$this->secretId}:{$encodedSign}";

        return $urlWithDeadline . '&token=' . $token;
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
     * 列出指定前缀下的文件列表。
     *
     * {@inheritdoc}
     *
     * @throws StorageException 列出目录失败时抛出
     */
    public function listDir(string $prefix = ''): array
    {
        $normalizedPrefix = $prefix !== '' ? $this->normalizePath($prefix) : '';

        $params = [
            'bucket' => $this->bucketName,
            'prefix' => $normalizedPrefix,
            'limit'  => '1000',
        ];

        $url = "https://{$this->rsfDomain}/list?" . http_build_query($params);
        $authToken = $this->generateManagementToken($url);

        $response = $this->sendRequest('GET', $url, [
            'Authorization' => $authToken,
        ]);

        if (!$response->isOk) {
            throw new StorageException(
                "Qiniu listDir failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        $data = $response->getData();
        if (!is_array($data) || !isset($data['items'])) {
            return [];
        }

        $entries = [];
        foreach ($data['items'] as $item) {
            $entries[] = [
                'path'  => $this->stripPrefix($item['key'] ?? ''),
                'size'  => (int)($item['fsize'] ?? 0),
                'isDir' => false,
            ];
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
        $encodedKey = $this->base64UrlSafeEncode($this->bucketName . ':' . $objectKey);
        $url = "https://{$this->rsDomain}/stat/{$encodedKey}";

        $authToken = $this->generateManagementToken($url);

        $response = $this->sendRequest('GET', $url, [
            'Authorization' => $authToken,
        ]);

        if (!$response->isOk) {
            throw new StorageException(
                "Qiniu getMetadata failed [{$response->statusCode}]: " . $response->getContent()
            );
        }

        $data = $response->getData();

        return [
            'size'         => (int)($data['fsize'] ?? 0),
            'mimeType'     => (string)($data['mimeType'] ?? 'application/octet-stream'),
            'lastModified' => isset($data['putTime']) ? (int)($data['putTime'] / 10000000) : 0,
            'etag'         => (string)($data['hash'] ?? ''),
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
