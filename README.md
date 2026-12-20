# yii2-storage

#### 介绍

Yii2.0 框架的统一文件上传存储组件，支持多种存储驱动，提供安全扫描、文件去重、两阶段上传等企业级能力。

**核心特性：**

- 7 种存储驱动：本地存储、阿里云 OSS、腾讯云 COS、华为云 OBS、火山引擎 TOS、七牛云、FTP
- 多来源上传：Web 表单上传、URL 远程抓取、Base64 解码、本地文件路径
- 两阶段上传 API：`prepare()` 验证 + `commit()` 提交，支持故障转移
- SHA256 文件去重（秒传）：确定性哈希路径，同内容文件已存在时直接复用，跳过重复上传
- URL 上传 SSRF 防护：内网/保留地址拦截、重定向逐跳校验、DNS rebinding 防护
- 两层上传可靠性：单驱动指数退避重试 + 跨驱动故障转移
- 业务路径前缀：调用时按场景指定 prefix（如 `avatar`、`business/license`），不同功能存不同目录
- 安全扫描：空字节注入、双扩展名攻击、PHP 代码注入、GIFAR 攻击、魔数不匹配检测
- 文件元数据提取：MIME 双重验证、图片尺寸/EXIF、视频时长/分辨率（通过 ffprobe）
- 目录穿越防护 + 8 个细分异常类，错误定位精准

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
│   │   ├── MalwareScanner.php          # 恶意软件启发式扫描器
│   │   └── UrlGuard.php                # URL 安全校验器（SSRF 防护）
│   ├── interfaces/
│   │   ├── StorageDriverInterface.php  # 存储驱动统一契约
│   │   └── FileInspectorInterface.php  # 文件检查器契约
│   └── exceptions/
│       ├── StorageException.php        # 基础异常
│       ├── UploadException.php         # 上传失败
│       ├── DownloadException.php       # 下载失败
│       ├── FileNotFoundException.php   # 文件不存在（继承 DownloadException，向后兼容）
│       ├── ConnectionException.php     # 连接失败
│       ├── PathSecurityException.php   # 路径安全（目录穿越）
│       ├── DriverNotFoundException.php # 驱动未配置
│       └── MalwareDetectedException.php# 恶意文件检测
├── tests/
│   ├── bootstrap.php                   # PHPUnit 引导（最小 Yii console 应用）
│   ├── mock/                           # 零网络 mock 驱动（成功/失败/永久失败）
│   ├── unit/                           # 单元测试（7 个测试类）
│   └── StorageTestController.php       # 集成冒烟控制器（需真实驱动配置）
├── phpunit.xml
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
        'hashSalt' => 'your-secret-salt',   // 哈希盐值（去重路径派生 + 防 URL 猜测，生产必配）
        'maxSize'  => 52428800,             // 最大文件大小 50MB，0 表示不限制
        'retryCount' => 3,                  // 单驱动上传重试次数（指数退避），耗尽后跨驱动故障转移
        'retryBaseDelay' => 200,            // 重试退避基础延迟（毫秒）：200 → 400 → 800 ...
        'deduplicate' => true,              // 文件去重（秒传）开关：同内容已存在时跳过上传
        'allowedExtensions' => [],          // 扩展名白名单（如 ['jpg','png','pdf']），空 = 不限制
        'allowPrivateNetwork' => false,     // URL 上传是否允许内网地址（SSRF 防护，生产保持 false）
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

#### 存储路径格式（确定性路径 + 秒传去重）

自动生成的存储路径格式：`{prefix}/{hashKey前2位}/{hashKey}.{扩展名}`

`hashKey` 由文件 SHA256 与 `hashSalt` 派生（未配置 hashSalt 时即纯 SHA256，64 位十六进制），前 2 位作分片目录避免单目录条目过多。

| 场景 | prefix | 示例路径（哈希截断示意） |
|------|--------|----------|
| 头像上传 | `avatar` | `avatar/a1/a1b2c3d4…（64位）.jpg` |
| 营业执照 | `business/license` | `business/license/a1/a1b2c3d4…（64位）.jpg` |
| 不指定前缀 | _(空)_ | `a1/a1b2c3d4…（64位）.jpg` |

**去重（秒传）工作原理**：路径由内容哈希确定性生成——同一文件（同 hashSalt、同 prefix、同扩展名）永远得到同一路径。`prepare()` 时组件检查目标驱动上该路径是否已存在，命中则 `commit()` 直接返回已有文件的 URL，**跳过实际上传**（返回的 `FileInfo::deduplicated === true`）。

> ⚠️ **安全提示**：不配置 `hashSalt` 时，存储路径可由公开的文件 SHA256 推算，攻击者可用已知内容的哈希猜测 URL、探测文件是否存在。**生产环境务必配置 hashSalt**（未配置时组件会记录警告日志）。
>
> 显式传入 `storagePath` 时视为「覆盖上传」语义，自动跳过去重检查；去重探测失败（如网络抖动）不会阻塞上传，按未命中处理。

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

#### URL 上传的 SSRF 防护

`uploadFromUrl()` / URL 来源的 `prepare()` 默认启用 `UrlGuard` 校验，每一跳（含 302 重定向）都会经过：

| 防护项 | 说明 |
|--------|------|
| 协议白名单 | 仅允许 http/https，拒绝 `file://`、`gopher://`、`dict://` 等 |
| 内网地址拦截 | IPv4（10/8、172.16/12、192.168/16、169.254/16 含云元数据、127/8、CGNAT、组播、保留段）+ IPv6（回环、ULA、链路本地、组播、IPv4 映射） |
| DNS rebinding 防护 | 校验通过的 IP 通过 `CURLOPT_RESOLVE` 钉住，防止校验后 DNS 记录被切换 |
| 重定向逐跳校验 | 手动跟随重定向，每一跳重新校验，阻断「公网 → 内网」跳转链 |
| TLS 验证 | 开启 `SSL_VERIFYPEER`/`VERIFYHOST`，防中间人篡改下载内容 |

完全可信的内网环境可设 `'allowPrivateNetwork' => true` 放行内网地址（默认禁止）。

#### 上传可靠性：重试 + 故障转移

两层兜底，互不冲突：

1. **单驱动重试**：`put()` 失败后按 `retryCount`（默认 3）指数退避重试（`retryBaseDelay` 200ms → 400ms → 800ms），仅对瞬时异常（UploadException/ConnectionException）生效；
2. **跨驱动故障转移**：重试耗尽后，`upload()` 自动切换到配置列表中的下一个可用驱动：

```
主驱动(cos) 失败×重试耗尽 → 备用驱动(oss) → 备用驱动(local) → 全部失败则抛出异常
```

`PathSecurityException`、`MalwareDetectedException` 等确定性失败**不重试、不转移**，直接抛出。

#### 注意事项

- **服务器时钟**：COS/OSS/OBS/TOS 等驱动的签名基于本地时间（`time()`），云厂商通常拒绝时间偏差超过 15 分钟的请求。生产服务器请确保启用 NTP 时钟同步（`timedatectl` / `chrony` / `ntpd`）。
- **临时目录**：组件临时目录以 0700 权限创建（仅属主可读写），避免多用户服务器上其他用户读取上传中的敏感文件。
- **调试输出**：所有驱动的 `__debugInfo()` 已屏蔽 `secretId`/`secretKey`/FTP 密码，`var_dump()`/日志序列化不会泄漏凭据。

#### 测试

```bash
composer install
vendor/bin/phpunit          # 单元测试：零网络、零真实云 API，全部使用 mock 驱动
```

单元测试覆盖 SSRF 拦截、恶意扫描、路径安全、去重秒传、重试退避、故障转移、两阶段 API 等核心行为；`tests/StorageTestController.php` 为需真实驱动配置的集成冒烟入口。

#### 参与贡献

1. Fork 本仓库
2. 新建 Feat_xxx 分支
3. 提交代码
4. 新建 Pull Request

## License

BSD 3-Clause License. See [LICENSE](LICENSE).
