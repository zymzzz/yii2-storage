<?php

/**
 * PHPUnit 测试引导文件。
 *
 * 创建最小化 Yii console 应用（无数据库、无网络），
 * 供 Storage / LocalDriver / UrlGuard / MalwareScanner 等组件测试使用。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.1
 */

defined('YII_DEBUG') or define('YII_DEBUG', true);
defined('YII_ENV') or define('YII_ENV', 'test');

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

// 测试专用临时根目录（每个测试类自行创建子目录，tearDown 清理）
define('TEST_TMP_ROOT', sys_get_temp_dir() . '/yii2-storage-tests');
if (!is_dir(TEST_TMP_ROOT)) {
    mkdir(TEST_TMP_ROOT, 0777, true);
}

new yii\console\Application([
    'id' => 'yii2-storage-test',
    'basePath' => __DIR__,
    'vendorPath' => __DIR__ . '/../vendor',
    'components' => [
        'cache' => [
            'class' => yii\caching\FileCache::class,
            'cachePath' => TEST_TMP_ROOT . '/cache',
        ],
        'log' => [
            'traceLevel' => 0,
            'targets' => [],
        ],
    ],
]);
