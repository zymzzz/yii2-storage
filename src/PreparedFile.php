<?php

namespace zhangzhangzui\yii2storage;

use zhangzhangzui\yii2storage\exceptions\UploadException;
use zhangzhangzui\yii2storage\interfaces\StorageDriverInterface;

/**
 * 两阶段上传对象：prepare() 返回 PreparedFile，然后调用 commit() 提交或 discard() 放弃。
 * 通过 try/finally + __destruct 保证临时文件一定被清理。
 */
class PreparedFile
{
    /** @var string 临时文件路径 */
    public string $tempPath;
    /** @var FileInfo 文件信息对象 */
    public FileInfo $fileInfo;
    /** @var string 文件来源类型：'web'、'url'、'base64'、'local' */
    public string $source;
    /** @var bool 是否已提交上传 */
    public bool $isCommitted = false;
    /** @var string 使用的驱动名称 */
    public string $driverName;

    /** @var StorageDriverInterface 存储驱动实例 */
    private StorageDriverInterface $driver;
    /** @var string 远程存储路径 */
    private string $remotePath;
    /** @var string|null 上传成功后的文件 URL */
    private ?string $uploadedUrl = null;

    public function __construct(
        string $tempPath,
        FileInfo $fileInfo,
        string $source,
        StorageDriverInterface $driver,
        string $driverName,
        string $remotePath = ''
    ) {
        $this->tempPath = $tempPath;
        $this->fileInfo = $fileInfo;
        $this->source = $source;
        $this->driver = $driver;
        $this->driverName = $driverName;
        $this->remotePath = $remotePath;
    }

    /**
     * 执行上传到存储驱动并清理临时文件。
     * @return FileInfo 包含上传后 URL/路径的文件信息
     * @throws UploadException
     */
    public function commit(): FileInfo
    {
        if ($this->isCommitted) {
            return $this->fileInfo;
        }

        try {
            $this->uploadedUrl = $this->driver->put($this->tempPath, $this->remotePath);
            $this->isCommitted = true;

            // 回填生成的文件名、存储路径和完整访问 URL
            $this->fileInfo->fileName = basename($this->remotePath);
            $this->fileInfo->storagePath = $this->remotePath;
            $this->fileInfo->url = $this->driver->getUrl($this->remotePath);

            return $this->fileInfo;
        } finally {
            $this->cleanupTemp();
        }
    }

    /**
     * 放弃上传，仅清理临时文件。
     */
    public function discard(): void
    {
        $this->cleanupTemp();
    }

    /**
     * 析构函数，垃圾回收时的兜底清理。
     */
    public function __destruct()
    {
        $this->cleanupTemp();
    }

    /**
     * 清理临时文件（如果存在）。
     */
    private function cleanupTemp(): void
    {
        if ($this->tempPath !== '' && is_file($this->tempPath)) {
            @unlink($this->tempPath);
        }
        $this->tempPath = '';
    }
}
