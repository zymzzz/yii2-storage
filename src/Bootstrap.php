<?php

namespace zhangzhangzui\yii2storage;

use Yii;
use yii\base\BootstrapInterface;
use yii\base\Application;

/**
 * yii2-storage 扩展的引导类。
 *
 * 注册命名空间别名，使存储组件可以通过 Yii::$app->storage 在全局范围内访问。
 *
 * 此类通过 composer.json 的 "extra.bootstrap" 字段自动加载。
 */
class Bootstrap implements BootstrapInterface
{
    /**
     * {@inheritdoc}
     * 执行扩展引导：注册路径别名并确保 storage 组件配置正确。
     */
    public function bootstrap($app): void
    {
        // 注册扩展的源路径别名
        if (!isset(Yii::$aliases['@zhangzhangzui/yii2storage'])) {
            Yii::setAlias('@zhangzhangzui/yii2storage', __DIR__);
        }

        // 如果配置了 'storage' 组件，确保其使用正确的 Storage 类
        if ($app instanceof Application) {
            if (isset($app->components['storage']) && !isset($app->components['storage']['class'])) {
                $app->components['storage']['class'] = Storage::class;
            }
        }
    }
}
