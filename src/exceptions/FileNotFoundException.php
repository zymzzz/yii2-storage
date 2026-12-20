<?php

namespace zhangzhangzui\yii2storage\exceptions;

/**
 * 文件不存在异常
 *
 * 当存储中的目标文件不存在时抛出此异常（get/copy/getMetadata 等读取操作）。
 *
 * 继承自 DownloadException：现有 `catch (DownloadException)` 的用户代码
 * 无需修改即可继续捕获此异常（向后兼容）。
 */
class FileNotFoundException extends DownloadException
{
}
