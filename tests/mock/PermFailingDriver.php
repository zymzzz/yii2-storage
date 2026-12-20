<?php

/**
 * 永久失败 mock 驱动：put() 抛 PathSecurityException（非瞬时异常）。
 * 用于验证重试与故障转移不对确定性失败做无谓尝试。零网络。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.1
 */

namespace zhangzhangzui\yii2storage\tests\mock;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\PathSecurityException;

class PermFailingDriver extends AbstractDriver
{
    /** @var int put() 调用次数 */
    public int $putCalls = 0;

    public function put(string $localPath, string $storagePath): string
    {
        $this->putCalls++;
        throw new PathSecurityException('Permanent failure: path rejected');
    }

    public function get(string $storagePath, string $localPath): bool
    {
        return false;
    }

    public function exists(string $storagePath): bool
    {
        return false;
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
        return $this->getUrl($storagePath);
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
        return [];
    }

    protected function getDefaultDomain(): string
    {
        return 'http://perm.local';
    }
}
