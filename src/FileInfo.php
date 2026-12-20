<?php

namespace zhangzhangzui\yii2storage;

use yii\base\BaseObject;

/**
 * 不可变的值对象，描述已检查的文件信息。
 *
 * @property-read bool $isImage 是否为图片文件
 * @property-read bool $isVideo 是否为视频文件
 */
class FileInfo extends BaseObject
{
    /** @var string 文件路径 */
    public string $path = '';
    /** @var string 原始文件名 */
    public string $originalName = '';
    /** @var string 文件扩展名 */
    public string $extension = '';
    /** @var string MIME 类型 */
    public string $mimeType = '';
    /** @var int 文件大小（字节） */
    public int $size = 0;
    /** @var string SHA256 哈希值 */
    public string $sha256 = '';
    /** @var string 文件魔数（magic bytes） */
    public string $magicBytes = '';

    /** @var bool 是否为去重命中（秒传）：true 表示未实际上传，复用了存储中已有的同内容文件 */
    public bool $deduplicated = false;

    // 上传后回填字段
    /** @var string 存储时生成的文件名（不含路径前缀） */
    public string $fileName = '';
    /** @var string 完整可访问 URL（domain + 存储路径） */
    public string $url = '';
    /** @var string 存储路径（相对于存储桶根目录） */
    public string $storagePath = '';

    // 图片相关属性
    /** @var int|null 图片宽度 */
    public ?int $imageWidth = null;
    /** @var int|null 图片高度 */
    public ?int $imageHeight = null;
    /** @var int|null 图片方向 */
    public ?int $imageOrientation = null;

    // 视频相关属性
    /** @var float|null 视频时长（秒） */
    public ?float $videoDuration = null;
    /** @var int|null 视频宽度 */
    public ?int $videoWidth = null;
    /** @var int|null 视频高度 */
    public ?int $videoHeight = null;

    /**
     * 根据 MIME 类型判断文件是否为图片。
     * @return bool
     */
    public function isImage(): bool
    {
        return strpos($this->mimeType, 'image/') === 0;
    }

    /**
     * 根据 MIME 类型判断文件是否为视频。
     * @return bool
     */
    public function isVideo(): bool
    {
        return strpos($this->mimeType, 'video/') === 0;
    }

    /**
     * 序列化为数组，用于存储或日志记录。
     * @param array $fields 指定字段
     * @param array $expand 展开字段
     * @param bool $recursive 是否递归
     * @return array
     */
    public function toArray(array $fields = [], array $expand = [], bool $recursive = true): array
    {
        $data = [
            'path'           => $this->path,
            'originalName'   => $this->originalName,
            'fileName'       => $this->fileName,
            'extension'      => $this->extension,
            'mimeType'       => $this->mimeType,
            'size'           => $this->size,
            'sha256'         => $this->sha256,
            'magicBytes'     => $this->magicBytes,
            'url'            => $this->url,
            'storagePath'    => $this->storagePath,
            'deduplicated'   => $this->deduplicated,
        ];

        if ($this->isImage()) {
            $data['imageWidth']       = $this->imageWidth;
            $data['imageHeight']      = $this->imageHeight;
            $data['imageOrientation'] = $this->imageOrientation;
        }

        if ($this->isVideo()) {
            $data['videoDuration'] = $this->videoDuration;
            $data['videoWidth']    = $this->videoWidth;
            $data['videoHeight']   = $this->videoHeight;
        }

        return $data;
    }
}
