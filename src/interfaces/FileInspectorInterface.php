<?php

namespace zhangzhangzui\yii2storage\interfaces;

use zhangzhangzui\yii2storage\FileInfo;

/**
 * 文件检查器接口 — 定义从本地文件提取元数据的契约。
 */
interface FileInspectorInterface
{
    /**
     * 检查本地文件，返回包含完整元数据的 FileInfo 值对象。
     *
     * @param string $path 文件的绝对磁盘路径
     * @return FileInfo 文件元数据值对象
     */
    public function inspect(string $path): FileInfo;
}
