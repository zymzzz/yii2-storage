<?php

namespace zhangzhangzui\yii2storage;

use zhangzhangzui\yii2storage\exceptions\ConnectionException;
use zhangzhangzui\yii2storage\exceptions\UploadException;
use zhangzhangzui\yii2storage\interfaces\StorageDriverInterface;

/**
 * 两阶段上传对象：prepare() 返回 PreparedFile，然后调用 commit() 提交或 discard() 放弃。
 *
 * 临时文件归属（ownsTempFile）：
 * - url/base64 来源：临时文件由本组件创建，commit/discard/析构时必定清理；
 * - web 来源：由 PHP 自行管理；local 来源：是用户原始文件 —— 两者都不得删除。
 *
 * 上传可靠性：
 * - retryCount：put() 失败后的重试次数（不含首次），指数退避（retryBaseDelay * 1/2/4...），
 *   仅对瞬时异常（UploadException/ConnectionException）重试；
 * - deduplicated：去重命中（秒传）时 commit() 跳过实际上传，直接复用已存在文件。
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

    /** @var bool 是否拥有临时文件所有权（仅 url/base64 来源为 true，清理时只删自己创建的文件） */
    public bool $ownsTempFile;

    /** @var bool 去重命中（秒传）：commit() 跳过实际上传，直接复用存储中已存在的同内容文件 */
    public bool $deduplicated = false;

    /** @var int 上传失败后的重试次数（不含首次）；总尝试次数 = retryCount + 1 */
    public int $retryCount = 0;

    /** @var int 重试指数退避基础延迟（毫秒）：依次等待 base*1、base*2、base*4 ... */
    public int $retryBaseDelay = 200;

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
        string $remotePath = '',
        bool $ownsTempFile = false
    ) {
        $this->tempPath = $tempPath;
        $this->fileInfo = $fileInfo;
        $this->source = $source;
        $this->driver = $driver;
        $this->driverName = $driverName;
        $this->remotePath = $remotePath;
        $this->ownsTempFile = $ownsTempFile;
    }

    /**
     * 执行上传到存储驱动并清理临时文件。
     *
     * 去重命中（deduplicated）时跳过实际上传；上传失败按 retryCount 指数退避重试，
     * 重试全部耗尽后抛出最后一次异常（上层可据此触发跨驱动故障转移）。
     *
     * @return FileInfo 包含上传后 URL/路径的文件信息
     * @throws UploadException
     * @throws ConnectionException
     */
    public function commit(): FileInfo
    {
        if ($this->isCommitted) {
            return $this->fileInfo;
        }

        // 去重命中（秒传）：存储中已有同内容文件，直接回填访问信息，不执行实际上传
        if ($this->deduplicated) {
            $this->isCommitted = true;
            $this->fileInfo->deduplicated = true;
            $this->fillUploadResult();
            $this->cleanupTemp();

            \Yii::info(
                "Storage dedup hit: reused existing file '{$this->remotePath}' on '{$this->driverName}'",
                'yii2-storage'
            );

            return $this->fileInfo;
        }

        try {
            $this->putWithRetry();
            $this->isCommitted = true;
            $this->fillUploadResult();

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
     * 执行驱动 put()，失败时按指数退避重试。
     *
     * 仅对瞬时异常（UploadException / ConnectionException）重试；
     * PathSecurityException 等永久性异常立即向上抛出，不浪费重试。
     *
     * @throws UploadException
     * @throws ConnectionException
     */
    private function putWithRetry(): void
    {
        $attempts = max(0, $this->retryCount) + 1;
        $lastException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $this->uploadedUrl = $this->driver->put($this->tempPath, $this->remotePath);
                return;
            } catch (UploadException | ConnectionException $e) {
                $lastException = $e;

                if ($attempt < $attempts) {
                    // 指数退避：base*1、base*2、base*4 ...
                    $delayMs = $this->retryBaseDelay * (1 << ($attempt - 1));
                    \Yii::warning(
                        "Storage upload attempt {$attempt}/{$attempts} failed on '{$this->driverName}': "
                        . $e->getMessage() . "; retrying in {$delayMs}ms",
                        'yii2-storage'
                    );
                    if ($delayMs > 0) {
                        usleep($delayMs * 1000);
                    }
                }
            }
        }

        throw $lastException;
    }

    /**
     * 回填生成的文件名、存储路径和完整访问 URL。
     */
    private function fillUploadResult(): void
    {
        $this->fileInfo->fileName = basename($this->remotePath);
        $this->fileInfo->storagePath = $this->remotePath;
        $this->fileInfo->url = $this->driver->getUrl($this->remotePath);
    }

    /**
     * 清理临时文件（仅在拥有所有权且文件存在时删除）。
     */
    private function cleanupTemp(): void
    {
        if ($this->ownsTempFile && $this->tempPath !== '' && is_file($this->tempPath)) {
            @unlink($this->tempPath);
        }
        $this->tempPath = '';
    }
}
