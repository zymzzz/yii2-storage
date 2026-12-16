<?php

namespace zhangzhangzui\yii2storage\exceptions;

/**
 * 路径安全异常
 *
 * 当文件路径存在安全风险（如目录穿越攻击）时抛出此异常。
 */
class PathSecurityException extends StorageException
{
}
