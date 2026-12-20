<?php

namespace zhangzhangzui\yii2storage\drivers;

use zhangzhangzui\yii2storage\AbstractDriver;
use zhangzhangzui\yii2storage\exceptions\FileNotFoundException;
use zhangzhangzui\yii2storage\exceptions\PathSecurityException;
use zhangzhangzui\yii2storage\exceptions\StorageException;
use zhangzhangzui\yii2storage\exceptions\UploadException;

/**
 * 本地文件系统存储驱动
 *
 * 将文件存储在服务器本地磁盘，支持上传、下载、复制、删除等基本操作。
 */
class LocalDriver extends AbstractDriver
{
    /** @var string 存储根目录的绝对路径 */
    public string $basePath = '';

    /** @var int 目录创建权限模式 */
    public int $dirMode = 0755;

    /** @var int 文件创建权限模式 */
    public int $fileMode = 0644;

    /** @var int listDir() 单次返回的最大文件数（防止大目录无限遍历） */
    public int $maxKeys = 1000;

    /**
     * 初始化驱动
     *
     * 验证 basePath 配置，规范化路径，并确保存储根目录存在。
     */
    public function init()
    {
        parent::init();

        if ($this->basePath === '') {
            throw new \InvalidArgumentException('LocalDriver requires basePath configuration');
        }

        // 支持 Yii 路径别名（如 @webroot/uploads、@runtime/uploads）
        if (strpos($this->basePath, '@') === 0) {
            $this->basePath = \Yii::getAlias($this->basePath);
        }

        // 移除路径末尾的目录分隔符
        $this->basePath = rtrim($this->basePath, DIRECTORY_SEPARATOR);

        // 如果存储根目录不存在则自动创建（失败时显式报错，不再静默）
        if (!is_dir($this->basePath) && !@mkdir($this->basePath, $this->dirMode, true) && !is_dir($this->basePath)) {
            throw new \RuntimeException("Failed to create storage base path: {$this->basePath}");
        }
    }

    /**
     * 上传文件到本地存储
     *
     * 将本地文件复制到存储目录，自动创建父目录并设置文件权限。
     *
     * @param string $localPath 源文件的本地路径
     * @param string $remotePath 存储中的目标路径
     * @return string 文件的访问 URL
     * @throws UploadException 当文件复制失败时抛出
     */
    public function put(string $localPath, string $remotePath): string
    {
        $remotePath = $this->normalizePath($remotePath);
        $fullPath = $this->getFullPath($remotePath);

        // 确保父目录存在（失败时显式报错，不再静默）
        $dir = dirname($fullPath);
        if (!is_dir($dir) && !@mkdir($dir, $this->dirMode, true) && !is_dir($dir)) {
            throw new UploadException("Failed to create directory: {$dir}");
        }

        if (!copy($localPath, $fullPath)) {
            throw new UploadException("Failed to copy file to: {$fullPath}");
        }

        @chmod($fullPath, $this->fileMode);

        return $this->getUrl($remotePath);
    }

    /**
     * 从本地存储下载文件
     *
     * 将存储中的文件复制到指定的本地路径。
     *
     * @param string $remotePath 存储中的文件路径
     * @param string $localPath 下载目标本地路径
     * @return bool 下载是否成功
     * @throws FileNotFoundException 当文件不存在时抛出
     */
    public function get(string $remotePath, string $localPath): bool
    {
        $remotePath = $this->normalizePath($remotePath);
        $fullPath = $this->getFullPath($remotePath);

        if (!is_file($fullPath)) {
            throw new FileNotFoundException("File not found: {$remotePath}");
        }

        return copy($fullPath, $localPath);
    }

    /**
     * 检查文件是否存在
     *
     * @param string $remotePath 存储中的文件路径
     * @return bool 文件是否存在
     */
    public function exists(string $remotePath): bool
    {
        $remotePath = $this->normalizePath($remotePath);
        return is_file($this->getFullPath($remotePath));
    }

    /**
     * 删除文件
     *
     * @param string $remotePath 存储中的文件路径
     * @return bool 删除是否成功（文件不存在也返回 true）
     */
    public function delete(string $remotePath): bool
    {
        $remotePath = $this->normalizePath($remotePath);
        $fullPath = $this->getFullPath($remotePath);

        if (!is_file($fullPath)) {
            return true; // 文件不存在视为已删除
        }

        return @unlink($fullPath);
    }

    /**
     * 复制文件
     *
     * 在存储内部复制文件，自动创建目标目录。
     *
     * @param string $from 源文件路径
     * @param string $to 目标文件路径
     * @return string 目标路径
     * @throws FileNotFoundException 当源文件不存在时抛出
     * @throws StorageException 当复制操作失败时抛出
     */
    public function copy(string $from, string $to): string
    {
        $fromPath = $this->normalizePath($from);
        $toPath = $this->normalizePath($to);

        $fromFull = $this->getFullPath($fromPath);
        $toFull = $this->getFullPath($toPath);

        if (!is_file($fromFull)) {
            throw new FileNotFoundException("Source file not found: {$fromPath}");
        }

        // 确保目标目录存在（失败时显式报错，不再静默）
        $toDir = dirname($toFull);
        if (!is_dir($toDir) && !@mkdir($toDir, $this->dirMode, true) && !is_dir($toDir)) {
            throw new StorageException("Failed to create directory: {$toDir}");
        }

        if (!copy($fromFull, $toFull)) {
            throw new StorageException("Failed to copy file: {$fromPath} -> {$toPath}");
        }

        return $to;
    }

    /**
     * 获取签名 URL
     *
     * 本地驱动不支持签名 URL，直接返回公开访问 URL。
     *
     * @param string $remotePath 存储中的文件路径
     * @param int $expire 过期时间（秒），本地驱动忽略此参数
     * @return string 文件的访问 URL
     */
    public function getSignedUrl(string $remotePath, int $expire = 3600): string
    {
        // 本地驱动不支持签名 URL，返回公开 URL
        return $this->getUrl($remotePath);
    }

    /**
     * 获取文件的访问 URL
     *
     * @param string $remotePath 存储中的文件路径
     * @return string 文件的完整访问 URL
     */
    public function getUrl(string $remotePath): string
    {
        $remotePath = $this->normalizePath($remotePath);
        return $this->buildUrl($remotePath);
    }

    /**
     * 列出目录下的所有文件
     *
     * 递归遍历指定前缀目录，返回所有文件的相对路径列表。
     *
     * @param string $prefix 目录前缀路径，为空时列出整个存储根目录
     * @return array 文件相对路径数组
     */
    public function listDir(string $prefix = ''): array
    {
        $prefix = $prefix !== '' ? $this->normalizePath($prefix) : '';
        $fullPath = $prefix !== '' ? $this->getFullPath($prefix) : $this->basePath;

        if (!is_dir($fullPath)) {
            return [];
        }

        $files = [];
        // 使用递归迭代器遍历目录，仅获取叶子节点（文件）
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($fullPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            if (count($files) >= $this->maxKeys) {
                break;
            }

            // 将绝对路径转换为相对于 basePath 的相对路径，统一使用正斜杠
            $relativePath = substr($file->getPathname(), strlen($this->basePath) + 1);
            $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
            $files[] = $relativePath;
        }

        return $files;
    }

    /**
     * 获取文件元数据
     *
     * 返回文件的大小、最后修改时间和 MIME 类型。
     *
     * @param string $remotePath 存储中的文件路径
     * @return array 包含 size、lastModified、mimeType 的元数据数组
     * @throws FileNotFoundException 当文件不存在时抛出
     */
    public function getMetadata(string $remotePath): array
    {
        $remotePath = $this->normalizePath($remotePath);
        $fullPath = $this->getFullPath($remotePath);

        if (!is_file($fullPath)) {
            throw new FileNotFoundException("File not found: {$remotePath}");
        }

        return [
            'size' => filesize($fullPath),
            'lastModified' => filemtime($fullPath),
            'mimeType' => mime_content_type($fullPath),
        ];
    }

    /**
     * 获取默认域名
     *
     * 返回本地驱动的 file:// 协议 URI 作为默认域名。
     *
     * @return string 默认域名
     */
    protected function getDefaultDomain(): string
    {
        return 'file://' . $this->basePath;
    }

    /**
     * 获取远程路径对应的完整文件系统路径
     *
     * 将存储中的相对路径拼接为绝对路径，并检测目录穿越攻击。
     *
     * @param string $remotePath 存储中的相对路径
     * @return string 完整的文件系统路径
     * @throws PathSecurityException 当路径试图逃逸存储根目录时抛出
     */
    private function getFullPath(string $remotePath): string
    {
        $fullPath = $this->basePath . DIRECTORY_SEPARATOR . $remotePath;

        // 解析为绝对路径并检测目录穿越
        $realBase = realpath($this->basePath);
        if ($realBase === false) {
            return $fullPath; // 基础目录尚不存在（init 已尝试创建）
        }

        // 边界比较必须带分隔符，防止 /uploads_evil 被误判为 /uploads 的子路径
        $basePrefix = $realBase . DIRECTORY_SEPARATOR;

        if (file_exists($fullPath)) {
            // 文件已存在：验证真实路径在 basePath 范围内（防符号链接逃逸）
            $realFull = realpath($fullPath);
            if ($realFull === false || strpos($realFull, $basePrefix) !== 0) {
                throw new PathSecurityException('Path escapes storage root: ' . $remotePath);
            }
        } else {
            // 文件不存在：验证其父目录在 basePath 范围内
            $realParent = realpath(dirname($fullPath));
            if ($realParent !== false && $realParent !== $realBase && strpos($realParent, $basePrefix) !== 0) {
                throw new PathSecurityException('Path escapes storage root: ' . $remotePath);
            }
        }

        return $fullPath;
    }
}
