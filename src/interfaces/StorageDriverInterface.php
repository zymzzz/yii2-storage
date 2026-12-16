<?php

namespace zhangzhangzui\yii2storage\interfaces;

/**
 * 统一存储驱动契约。
 *
 * 所有驱动（本地、云存储、FTP）都实现此接口，
 * 使 Storage 管理器可以对它们进行互换操作。
 */
interface StorageDriverInterface
{
    /**
     * 将本地文件存储到指定的存储路径。
     *
     * @param string $localPath  源文件的绝对磁盘路径
     * @param string $storagePath 存储桶/根目录内的相对路径
     * @return string 最终存储路径（驱动可能会修改）
     */
    public function put(string $localPath, string $storagePath): string;

    /**
     * 从存储下载文件到本地路径。
     *
     * @param string $storagePath 存储内的相对路径
     * @param string $localPath   本地保存的绝对路径
     * @return bool 是否成功
     */
    public function get(string $storagePath, string $localPath): bool;

    /**
     * 检查指定存储路径是否存在文件。
     */
    public function exists(string $storagePath): bool;

    /**
     * 从存储中删除文件。
     */
    public function delete(string $storagePath): bool;

    /**
     * 在驱动内复制文件。
     *
     * @return string 目标存储路径
     */
    public function copy(string $from, string $to): string;

    /**
     * 生成限时签名的私有访问URL。
     *
     * @param string $storagePath 相对存储路径
     * @param int    $expire      URL过期时间（秒）
     */
    public function getSignedUrl(string $storagePath, int $expire = 3600): string;

    /**
     * 获取文件的公开访问URL（可能需要存储桶为公共读权限）。
     */
    public function getUrl(string $storagePath): string;

    /**
     * 列出存储目录中的条目。
     *
     * @return array<int, array{path: string, size: int, isDir: bool}> 目录条目列表
     */
    public function listDir(string $prefix = ''): array;

    /**
     * 获取已存储文件的元数据。
     *
     * @return array{size: int, mimeType: string, lastModified: int, etag?: string} 文件元数据
     */
    public function getMetadata(string $storagePath): array;

    /**
     * 获取驱动注册名称（如 "cos"、"oss"）。
     */
    public function getDriverName(): string;
}
