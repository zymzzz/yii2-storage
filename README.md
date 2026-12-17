# yii2-storage

#### 介绍

Yii2.0 框架的统一文件上传存储组件，支持多种存储驱动，提供安全扫描、文件去重、两阶段上传等企业级能力。

**核心特性：**

- 7 种存储驱动：本地存储、阿里云 OSS、腾讯云 COS、华为云 OBS、火山引擎 TOS、七牛云、FTP
- 多来源上传：Web 表单上传、URL 远程抓取、Base64 解码、本地文件路径
- 两阶段上传 API：`prepare()` 验证 + `commit()` 提交，支持故障转移
- SHA256 文件去重：单次哈希计算，已存在文件直接复用，避免重复上传
- 业务路径前缀：调用时按场景指定 prefix（如 `avatar`、`business/license`），不同功能存不同目录
- 安全扫描：空字节注入、双扩展名攻击、PHP 代码注入、GIFAR 攻击、魔数不匹配检测
- 文件元数据提取：MIME 双重验证、图片尺寸/EXIF、视频时长/分辨率（通过 ffprobe）
- 目录穿越防护 + 7 个细分异常类，错误定位精准

#### 软件架构

```
zhangzhangzui/yii2-storage/
├── src/
│   ├── Storage.php                     # 核心管理器（两阶段上传 + 故障转移）
│   ├── PreparedFile.php                # 两阶段上传对象（commit/discard）
│   ├── FileInfo.php                    # 文件元数据值对象（不可变）
│   ├── AbstractDriver.php              # 驱动基类（路径安全 + HTTP 客户端复用）
│   ├── Bootstrap.php                   # Yii2 扩展引导类
│   ├── drivers/
│   │   ├── LocalDriver.php             # 本地文件系统驱动
│   │   ├── CosDriver.php               # 腾讯云 COS 驱动
│   │   ├── OssDriver.php               # 阿里云 OSS 驱动
│   │   ├── ObsDriver.php               # 华为云 OBS 驱动
│   │   ├── TosDriver.php               # 火山引擎 TOS 驱动
│   │   ├── QiniuDriver.php             # 七牛云驱动
│   │   └── FtpDriver.php               # FTP 驱动
│   ├── inspectors/
│   │   └── FileInfoInspector.php       # 文件检查器（MIME/哈希/元数据提取）
│   ├── security/
│   │   └── MalwareScanner.php          # 恶意软件启发式扫描器
│   ├── interfaces/
│   │   ├── StorageDriverInterface.php  # 存储驱动统一契约
│   │   └── FileInspectorInterface.php  # 文件检查器契约
│   └── exceptions/
│       ├── StorageException.php        # 基础异常
│       ├── UploadException.php         # 上传失败
│       ├── DownloadException.php       # 下载失败
│       ├── ConnectionException.php     # 连接失败
│       ├── PathSecurityException.php   # 路径安全（目录穿越）
│       ├── DriverNotFoundException.php # 驱动未配置
│       └── MalwareDetectedException.php# 恶意文件检测
├── tests/
│   └── StorageTestController.php       # 测试控制器
├── composer.json
├── LICENSE
└── README.md
```

#### 环境要求

- PHP >= 7.4
- Yii2 ~2.0.0
- yii2-httpclient ~2.0.0
- PHP 扩展：`json`、`curl`、`fileinfo`、`hash`

#### 安装教程

1. 通过 Composer 安装：

```bash
composer require zhangzhangzui/yii2-storage
```

2. 在 Yii2 应用的 `config/main.php`（或 `config/web.php`）中注册组件：

```php
'components' => [
    'storage' => [
        'class'    => 'zhangzhangzui\yii2storage\Storage',
        'default'  => 'local',              // 默认驱动名称
        'hashSalt' => 'your-secret-salt',   // 哈希盐值（文件去重用，多项目隔离）
        'maxSize'  => 52428800,             // 最大文件大小 50MB，0 表示不限制
        'retryCount' => 3,                 // 上传重试次数
        'drivers'  => [
            'local' => [
                'class'  => 'zhangzhangzui\yii2storage\drivers\LocalDriver',
                'basePath' => '@webroot/uploads',  // 本地存储路径
                'domain' => 'https://example.com/uploads', // 访问域名
            ],
            'cos' => [
                'class'      => 'zhangzhangzui\yii2storage\drivers\CosDriver',
                'secretId'   => 'YOUR_SECRET_ID',
                'secretKey'  => 'YOUR_SECRET_KEY',
                'region'     => 'ap-beijing',
                'bucketName' => 'my-bucket-1250000000',
                'domain'     => 'https://cdn.example.com',
            ],
            'oss' => [
                'class'      => 'zhangzhangzui\yii2storage\drivers\OssDriver',
                'secretId'   => 'YOUR_ACCESS_KEY_ID',
                'secretKey'  => 'YOUR_ACCESS_KEY_SECRET',
                'region'     => 'oss-cn-hangzhou',
                'bucketName' => 'my-oss-bucket',
                'domain'     => 'https://cdn-oss.example.com',
            ],
        ],
    ],
],
```

3. （可选）如果需要对本地驱动启用 Yii2 路径别名解析，确保 `Bootstrap` 类已通过 `composer.json` 的 `extra.bootstrap` 自动加载（默认已配置）。

#### 使用说明

**1. 基础上传（Web 表单文件）**

```php
use yii\web\UploadedFile;

$file = UploadedFile::getInstanceByName('avatar');
$result = Yii::$app->storage->upload($file);

echo $result->sha256;        // 文件哈希
echo $result->mimeType;      // MIME 类型
echo $result->size;          // 文件大小（字节）
echo $result->storagePath;   // 存储路径
echo $result->url;           // 完整访问 URL
```

**2. 指定驱动上传**

```php
// 上传到腾讯云 COS
$result = Yii::$app->storage->upload($file, 'cos');

// 上传到阿里云 OSS
$result = Yii::$app->storage->upload($file, 'oss');
```

**3. 从 URL 上传**

```php
$result = Yii::$app->storage->uploadFromUrl('https://example.com/photo.jpg', 'cos');
```

**4. 从 Base64 上传**

```php
// 支持 data URI 格式
$base64 = 'data:image/png;base64,iVBORw0KGgo...';
$result = Yii::$app->storage->uploadFromBase64($base64, 'avatar.png', 'cos');

// 也支持原始 base64 字符串
$result = Yii::$app->storage->uploadFromBase64($rawBase64, 'photo.jpg');
```

**5. 两阶段上传（高级用法）**

适用于需要在提交前做额外判断的场景：

```php
$prepared = Yii::$app->storage->prepare($file, [
    'driver' => 'cos',
    'skipMalwareScan' => false,  // 是否跳过恶意软件扫描
]);

// 此时文件已通过验证和扫描，可以检查元数据
if ($prepared->fileInfo->size > 10485760) {
    $prepared->discard(); // 放弃上传，自动清理临时文件
    throw new \Exception('文件太大');
}

// 确认上传
$result = $prepared->commit();
```

**6. 临时限制文件大小（链式调用）**

```php
// 仅对本次上传生效，不影响全局 maxSize 配置
$result = Yii::$app->storage->maxSize(10485760)->upload($file); // 10MB
```

**7. 按业务场景指定路径前缀**

```php
// 链式调用
$result = Yii::$app->storage->prefix('avatar')->upload($file);
// → avatar/2026-12/a1b2c3d4_xxxx.jpg

$result = Yii::$app->storage->prefix('business/license')->upload($file);
// → business/license/2026-12/a1b2c3d4_xxxx.jpg

// 也可通过 options 传入
$result = Yii::$app->storage->upload($file, null, ['prefix' => 'logo']);
// → logo/2026-12/a1b2c3d4_xxxx.jpg

// 链式组合
$result = Yii::$app->storage->prefix('avatar')->maxSize(5242880)->upload($file);

// 不传 prefix 时直接从日期目录开始
$result = Yii::$app->storage->upload($file);
// → 2026-12/a1b2c3d4_xxxx.jpg
```

> 注意：如果手动指定了 `storagePath`，prefix 会被忽略（因为你自己控制完整路径）。

**8. 文件操作**

```php
$storage = Yii::$app->storage;

// 检查文件是否存在（传入 upload 返回的 storagePath）
$exists = $storage->exists($result->storagePath, 'cos');

// 复制文件
$storage->copy('avatar/2026-12/abc12345/photo.jpg', 'avatar/2026-12/abc12345/photo_copy.jpg', 'cos');

// 删除文件
$storage->delete('avatar/2026-12/abc12345/photo.jpg', 'cos');

// 获取公开 URL（配置了 domain 则返回 domain 拼接的链接）
$url = $storage->getUrl('avatar/2026-12/abc12345/photo.jpg', 'cos');

// 获取限时签名 URL（私有桶使用，过期后自动失效）
$signedUrl = $storage->getSignedUrl('avatar/2026-12/abc12345/photo.jpg', 3600, 'cos');
```

**9. 跨驱动迁移**

```php
// 将 COS 上的文件批量迁移到 OSS
$result = Yii::$app->storage->transfer('cos', 'oss', [
    'avatar/2026-12/abc12345/photo1.jpg',
    'avatar/2026-12/abc12345/photo2.jpg',
]);

// $result['success'] => 成功迁移的路径列表
// $result['failed']  => 失败的路径及原因
```

**10. 自定义文件检查器**

```php
use zhangzhangzui\yii2storage\interfaces\FileInspectorInterface;
use zhangzhangzui\yii2storage\FileInfo;

class MyInspector implements FileInspectorInterface
{
    public function inspect(string $path): FileInfo
    {
        // 自定义检查逻辑
    }
}

// 替换默认检查器
Yii::$app->storage->setInspector(new MyInspector());
```

#### 驱动配置参数

所有驱动继承 `AbstractDriver`，共享以下基础配置：

| 参数 | 类型 | 说明 |
|------|------|------|
| `secretId` | string | 云服务访问密钥 ID |
| `secretKey` | string | 云服务访问密钥 |
| `region` | string | 区域标识符 |
| `bucketName` | string | 存储桶名称 |
| `domain` | string | CDN 或公开访问域名（配了则 getUrl 返回此域名拼接的链接） |

`LocalDriver` 额外参数：

| 参数 | 类型 | 说明 |
|------|------|------|
| `basePath` | string | 本地存储根目录（支持 Yii2 别名如 `@webroot`） |
| `dirMode` | int | 目录创建权限模式（默认 0755） |
| `fileMode` | int | 文件创建权限模式（默认 0644） |

#### 存储路径格式

自动生成的存储路径格式：`{prefix}/{YYYY-MM}/{SHA256前8位}/{文件名}.{扩展名}`

| 场景 | prefix | 示例路径 |
|------|--------|----------|
| 头像上传 | `avatar` | `avatar/2026-12/a1b2c3d4/photo.jpg` |
| 公司 Logo | `logo` | `logo/2026-12/a1b2c3d4/logo.png` |
| 营业执照 | `business/license` | `business/license/2026-12/a1b2c3d4/cert.jpg` |
| 不指定前缀 | _(空)_ | `2026-12/a1b2c3d4/photo.jpg` |

#### 安全机制

`MalwareScanner` 在每次上传前自动执行以下检测：

| 检测项 | 说明 |
|--------|------|
| 空字节注入 | 文件名或文件头中存在 `\0` + PHP 标签 |
| 双扩展名 | `shell.jpg.php`、`shell.gif.phtml` 等 |
| 魔数不匹配 | `.jpg` 文件中包含 `<?php` 标签 |
| PHP 代码注入 | `eval(base64_decode(...))`、`assert($_GET...)` 等危险模式 |
| GIFAR 攻击 | GIF 文件中嵌入 ZIP/JAR 签名 |

检测到恶意内容时抛出 `MalwareDetectedException`，文件不会被上传。

#### 故障转移

调用 `upload()` 时，如果主驱动上传失败（所有重试耗尽），组件会自动切换到配置列表中的下一个可用驱动继续尝试，直到成功或所有驱动均失败。

```
主驱动(cos) 失败 → 备用驱动(oss) → 备用驱动(local) → 全部失败则抛出异常
```

#### 参与贡献

1. Fork 本仓库
2. 新建 Feat_xxx 分支
3. 提交代码
4. 新建 Pull Request
