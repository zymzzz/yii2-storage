<?php

namespace zhangzhangzui\yii2storage\inspectors;

use yii\base\BaseObject;
use zhangzhangzui\yii2storage\FileInfo;
use zhangzhangzui\yii2storage\interfaces\FileInspectorInterface;

/**
 * 从本地文件中提取全面的文件元数据。
 *
 * 功能特性：
 * - 扩展名 + 魔数 MIME 类型检测（双重验证）
 * - 单次 SHA256 哈希计算（hash_file 仅调用一次）
 * - 图片尺寸和 EXIF 方向信息
 * - 可选的视频元数据（通过 ffprobe，失败时不阻塞）
 * - 魔数字节十六进制签名
 */
class FileInfoInspector extends BaseObject implements FileInspectorInterface
{
    /** @var string|false|null ffprobe 路径缓存（false=已探测未找到，null=尚未探测） */
    private static $ffprobeCache = null;

    /**
     * 检查本地文件，返回包含完整元数据的 FileInfo 值对象。
     *
     * @param string $path 文件的绝对磁盘路径
     * @return FileInfo 文件元数据值对象
     * @throws \InvalidArgumentException 文件不可读时抛出
     */
    public function inspect(string $path): FileInfo
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException("File not readable: {$path}");
        }

        $info = new FileInfo();
        $info->path = $path;
        $info->originalName = basename($path);
        $info->extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $info->size = (int)filesize($path);

        // SHA256 哈希 — 单次调用
        $info->sha256 = hash_file('sha256', $path);

        // 魔数字节（前16字节的十六进制表示）
        $info->magicBytes = $this->readMagicBytes($path);

        // MIME 类型：双重验证（扩展名 + finfo）
        $info->mimeType = $this->detectMimeType($path, $info->extension);

        // 图片专用元数据
        if ($info->isImage()) {
            $this->extractImageInfo($path, $info);
        }

        // 视频专用元数据（可选，失败不阻塞）
        if ($info->isVideo()) {
            $this->extractVideoInfo($path, $info);
        }

        return $info;
    }

    /**
     * 读取文件的前16字节并返回十六进制字符串。
     *
     * @param string $path 文件路径
     * @return string 十六进制字符串，读取失败时返回空字符串
     */
    private function readMagicBytes(string $path): string
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }

        try {
            $bytes = fread($handle, 16);
            return $bytes !== false ? bin2hex($bytes) : '';
        } finally {
            fclose($handle);
        }
    }

    /**
     * 使用扩展名映射和 finfo 两种方式检测 MIME 类型。
     *
     * 优先级：finfo（魔数）> 扩展名映射 > 默认值。
     *
     * @param string $path 文件路径
     * @param string $extension 文件扩展名
     * @return string 检测到的 MIME 类型
     */
    private function detectMimeType(string $path, string $extension): string
    {
        // 1. finfo 检测（基于魔数）
        $finfoMime = '';
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $result = $finfo->file($path);
            if ($result !== false && $result !== 'application/octet-stream') {
                $finfoMime = $result;
            }
        }

        // 2. 基于扩展名的常见类型映射
        $extensionMap = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'bmp'  => 'image/bmp',
            'svg'  => 'image/svg+xml',
            'pdf'  => 'application/pdf',
            'zip'  => 'application/zip',
            'mp4'  => 'video/mp4',
            'mov'  => 'video/quicktime',
            'avi'  => 'video/x-msvideo',
            'webm' => 'video/webm',
            'mp3'  => 'audio/mpeg',
            'wav'  => 'audio/wav',
        ];
        $extMime = $extensionMap[$extension] ?? '';

        // 优先使用 finfo 结果（如果可用且明确）
        if ($finfoMime !== '') {
            return $finfoMime;
        }
        if ($extMime !== '') {
            return $extMime;
        }

        return 'application/octet-stream';
    }

    /**
     * 提取图片尺寸和 EXIF 方向信息。
     *
     * @param string $path 文件路径
     * @param FileInfo $info 文件信息对象（引用修改）
     */
    private function extractImageInfo(string $path, FileInfo $info): void
    {
        // getimagesize 是轻量级操作，不会加载完整图片
        $imageInfo = @getimagesize($path);
        if ($imageInfo !== false) {
            $info->imageWidth = $imageInfo[0];
            $info->imageHeight = $imageInfo[1];
        }

        // EXIF 方向信息（仅适用于 JPEG）
        if ($info->extension === 'jpg' || $info->extension === 'jpeg') {
            if (function_exists('exif_read_data')) {
                $exif = @exif_read_data($path);
                if ($exif !== false && isset($exif['Orientation'])) {
                    $info->imageOrientation = (int)$exif['Orientation'];
                }
            }
        }
    }

    /**
     * 通过 ffprobe 提取视频元数据（可选，失败不阻塞）。
     *
     * 如果 ffprobe 不可用或执行失败，视频相关字段保持为 null。
     *
     * @param string $path 文件路径
     * @param FileInfo $info 文件信息对象（引用修改）
     */
    private function extractVideoInfo(string $path, FileInfo $info): void
    {
        $ffprobe = $this->findFfprobe();
        if ($ffprobe === null) {
            return;
        }

        $cmd = sprintf(
            '%s -v quiet -print_format json -show_format -show_streams %s 2>/dev/null',
            escapeshellarg($ffprobe),
            escapeshellarg($path)
        );

        $output = @shell_exec($cmd);
        if ($output === null || $output === '') {
            return;
        }

        $data = @json_decode($output, true);
        if (!is_array($data)) {
            return;
        }

        // 从 format 信息中获取时长
        if (isset($data['format']['duration'])) {
            $info->videoDuration = (float)$data['format']['duration'];
        }

        // 从第一个视频流中获取尺寸
        if (isset($data['streams']) && is_array($data['streams'])) {
            foreach ($data['streams'] as $stream) {
                if (isset($stream['codec_type']) && $stream['codec_type'] === 'video') {
                    $info->videoWidth = isset($stream['width']) ? (int)$stream['width'] : null;
                    $info->videoHeight = isset($stream['height']) ? (int)$stream['height'] : null;
                    break;
                }
            }
        }
    }

    /**
     * 在系统中定位 ffprobe 可执行文件的路径（结果静态缓存，只探测一次）。
     *
     * @return string|null ffprobe 的绝对路径，未找到时返回 null
     */
    private function findFfprobe(): ?string
    {
        if (self::$ffprobeCache !== null) {
            return self::$ffprobeCache === false ? null : self::$ffprobeCache;
        }

        $paths = ['/usr/bin/ffprobe', '/usr/local/bin/ffprobe', '/opt/homebrew/bin/ffprobe'];

        foreach ($paths as $p) {
            if (is_executable($p)) {
                self::$ffprobeCache = $p;
                return $p;
            }
        }

        // 尝试通过 PATH 环境变量查找
        $which = trim((string)@shell_exec('which ffprobe 2>/dev/null'));
        if ($which !== '' && is_executable($which)) {
            self::$ffprobeCache = $which;
            return $which;
        }

        self::$ffprobeCache = false;
        return null;
    }
}
