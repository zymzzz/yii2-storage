<?php

/**
 * 成功 mock 驱动：所有操作成功，put 计数用于断言。零网络。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.1
 */

namespace zhangzhangzui\yii2storage\tests\mock;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\ConnectionException;

class SuccessDriver extends AbstractDriver
{
    /** @var int put() 调用次数 */
    public int $putCalls = 0;

    /** @var bool exists() 返回值（模拟存储中是否已存在该文件，去重测试用） */
    public bool $existsResult = false;

    /** @var bool 为 true 时 exists() 抛 ConnectionException（模拟去重探测网络故障） */
    public bool $existsThrows = false;

    public function put(string $localPath, string $storagePath): string
    {
        $this->putCalls++;
        return $this->getUrl($storagePath);
    }

    public function get(string $storagePath, string $localPath): bool
    {
        return true;
    }

    public function exists(string $storagePath): bool
    {
        if ($this->existsThrows) {
            throw new ConnectionException('Mock exists probe failed');
        }
        return $this->existsResult;
    }

    public function delete(string $storagePath): bool
    {
        return true;
    }

    public function copy(string $from, string $to): string
    {
        return $to;
    }

    public function getSignedUrl(string $storagePath, int $expire = 3600): string
    {
        return $this->getUrl($storagePath) . '?sign=mock';
    }

    public function getUrl(string $storagePath): string
    {
        return $this->buildUrl($this->normalizePath($storagePath));
    }

    public function listDir(string $prefix = ''): array
    {
        return [];
    }

    public function getMetadata(string $storagePath): array
    {
        return ['size' => 0, 'lastModified' => time(), 'mimeType' => 'application/octet-stream'];
    }

    protected function getDefaultDomain(): string
    {
        return 'http://mock.local';
    }
}
