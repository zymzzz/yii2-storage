<?php

namespace zhangzhangzui\yii2storage\exceptions;

/**
 * 驱动未找到异常
 *
 * 当指定的存储驱动不存在或无法加载时抛出此异常。
 */
class DriverNotFoundException extends StorageException
{
}
