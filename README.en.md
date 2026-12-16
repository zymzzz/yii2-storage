# yii2-storage

#### Description

A unified file upload and storage component for Yii2.0 framework, supporting multiple storage drivers with enterprise-grade capabilities including security scanning, file deduplication, and two-phase upload API.

**Key Features:**

- 7 Storage Drivers: Local, Aliyun OSS, Tencent COS, Huawei OBS, Volcano TOS, Qiniu, FTP
- Multi-source Upload: Web form upload, URL remote fetch, Base64 decode, local file path
- Two-phase Upload API: `prepare()` for validation + `commit()` for submission, with failover support
- SHA256 File Deduplication: Single hash computation, reuse existing files to avoid duplicate uploads
- Security Scanning: Null byte injection, double extension attacks, PHP code injection, GIFAR attacks, magic byte mismatch detection
- File Metadata Extraction: Dual MIME verification, image dimensions/EXIF, video duration/resolution (via ffprobe)
- Directory Traversal Protection + 7 fine-grained exception classes for precise error handling

#### Software Architecture

```
zhangzhangzui/yii2-storage/
├── src/
│   ├── Storage.php                     # Core manager (two-phase upload + failover)
│   ├── PreparedFile.php                # Two-phase upload object (commit/discard)
│   ├── FileInfo.php                    # Immutable file metadata value object
│   ├── AbstractDriver.php              # Base driver (path security + HTTP client reuse)
│   ├── Bootstrap.php                   # Yii2 extension bootstrap class
│   ├── drivers/
│   │   ├── LocalDriver.php             # Local filesystem driver
│   │   ├── CosDriver.php               # Tencent COS driver
│   │   ├── OssDriver.php               # Aliyun OSS driver
│   │   ├── ObsDriver.php               # Huawei OBS driver
│   │   ├── TosDriver.php               # Volcano TOS driver
│   │   ├── QiniuDriver.php             # Qiniu driver
│   │   └── FtpDriver.php               # FTP driver
│   ├── inspectors/
│   │   └── FileInfoInspector.php       # File inspector (MIME/hash/metadata extraction)
│   ├── security/
│   │   └── MalwareScanner.php          # Heuristic malware scanner
│   ├── interfaces/
│   │   ├── StorageDriverInterface.php  # Unified storage driver contract
│   │   └── FileInspectorInterface.php  # File inspector contract
│   └── exceptions/
│       ├── StorageException.php        # Base exception
│       ├── UploadException.php         # Upload failure
│       ├── DownloadException.php       # Download failure
│       ├── ConnectionException.php     # Connection failure
│       ├── PathSecurityException.php   # Path security (directory traversal)
│       ├── DriverNotFoundException.php # Driver not configured
│       └── MalwareDetectedException.php# Malicious file detected
├── tests/
│   └── StorageTestController.php       # Test controller
├── composer.json
├── LICENSE
└── README.en.md
```

#### Requirements

- PHP >= 7.4
- Yii2 ~2.0.0
- yii2-httpclient ~2.0.0
- PHP Extensions: `json`, `curl`, `fileinfo`, `hash`

#### Installation

1. Install via Composer:

```bash
composer require zhangzhangzui/yii2-storage
```

2. Register the component in your Yii2 application's `config/main.php` (or `config/web.php`):

```php
'components' => [
    'storage' => [
        'class'    => 'zhangzhangzui\yii2storage\Storage',
        'default'  => 'local',       // Default driver name
        'hashSalt' => 'your-secret-salt', // Hash salt for file deduplication
        'maxSize'  => 52428800,      // Max file size 50MB, 0 for unlimited
        'retryCount' => 3,          // Upload retry count
        'drivers'  => [
            'local' => [
                'class'  => 'zhangzhangzui\yii2storage\drivers\LocalDriver',
                'path'   => '@webroot/uploads',  // Local storage path
                'domain' => 'https://example.com/uploads', // Access domain
            ],
            'cos' => [
                'class'      => 'zhangzhangzui\yii2storage\drivers\CosDriver',
                'secretId'   => 'YOUR_SECRET_ID',
                'secretKey'  => 'YOUR_SECRET_KEY',
                'region'     => 'ap-beijing',
                'bucketName' => 'my-bucket-1250000000',
                'domain'     => 'https://cdn.example.com',
                'pathPrefix' => 'uploads',
            ],
            'oss' => [
                'class'      => 'zhangzhangzui\yii2storage\drivers\OssDriver',
                'secretId'   => 'YOUR_ACCESS_KEY_ID',
                'secretKey'  => 'YOUR_ACCESS_KEY_SECRET',
                'region'     => 'oss-cn-hangzhou',
                'bucketName' => 'my-oss-bucket',
                'domain'     => 'https://cdn-oss.example.com',
                'pathPrefix' => 'uploads',
            ],
        ],
    ],
],
```

3. (Optional) If you need Yii2 path alias resolution for the local driver, ensure the `Bootstrap` class is auto-loaded via `composer.json`'s `extra.bootstrap` field (configured by default).

#### Usage

**1. Basic Upload (Web Form File)**

```php
use yii\web\UploadedFile;

$file = UploadedFile::getInstanceByName('avatar');
$result = Yii::$app->storage->upload($file);

echo $result->sha256;      // File hash
echo $result->mimeType;    // MIME type
echo $result->size;        // File size in bytes
```

**2. Upload to Specific Driver**

```php
// Upload to Tencent COS
$result = Yii::$app->storage->upload($file, 'cos');

// Upload to Aliyun OSS
$result = Yii::$app->storage->upload($file, 'oss');
```

**3. Upload from URL**

```php
$result = Yii::$app->storage->uploadFromUrl('https://example.com/photo.jpg', 'cos');
```

**4. Upload from Base64**

```php
// Supports data URI format
$base64 = 'data:image/png;base64,iVBORw0KGgo...';
$result = Yii::$app->storage->uploadFromBase64($base64, 'avatar.png', 'cos');

// Also supports raw base64 string
$result = Yii::$app->storage->uploadFromBase64($rawBase64, 'photo.jpg');
```

**5. Two-phase Upload (Advanced)**

Useful when additional checks are needed before committing:

```php
$prepared = Yii::$app->storage->prepare($file, [
    'driver' => 'cos',
    'skipMalwareScan' => false,  // Whether to skip malware scanning
]);

// At this point the file has passed validation and scanning
if ($prepared->fileInfo->size > 10485760) {
    $prepared->discard(); // Abort upload, auto-cleanup temp files
    throw new \Exception('File too large');
}

// Commit the upload
$result = $prepared->commit();
```

**6. Temporary File Size Limit (Chainable)**

```php
// Only applies to this upload call, does not affect global maxSize config
$result = Yii::$app->storage->maxSize(10485760)->upload($file); // 10MB
```

**7. File Operations**

```php
$storage = Yii::$app->storage;

// Check if file exists
$exists = $storage->exists($sha256Hash, 'cos');

// Copy file
$storage->copy('2026-12/abc12345/photo.jpg', '2026-12/abc12345/photo_copy.jpg', 'cos');

// Delete file
$storage->delete('2026-12/abc12345/photo.jpg', 'cos');

// Get public URL
$url = $storage->getUrl('2026-12/abc12345/photo.jpg', 'cos');

// Get time-limited signed URL (for private buckets)
$signedUrl = $storage->getSignedUrl('2026-12/abc12345/photo.jpg', 3600, 'cos');
```

**8. Cross-driver Migration**

```php
// Batch migrate files from COS to OSS
$result = Yii::$app->storage->transfer('cos', 'oss', [
    '2026-12/abc12345/photo1.jpg',
    '2026-12/abc12345/photo2.jpg',
    '2026-12/abc12345/photo3.jpg',
]);

// $result['success'] => List of successfully migrated paths
// $result['failed']  => Failed paths with error messages
```

**9. Custom File Inspector**

```php
use zhangzhangzui\yii2storage\interfaces\FileInspectorInterface;
use zhangzhangzui\yii2storage\FileInfo;

class MyInspector implements FileInspectorInterface
{
    public function inspect(string $path): FileInfo
    {
        // Custom inspection logic
    }
}

// Replace the default inspector
Yii::$app->storage->setInspector(new MyInspector());
```

#### Driver Configuration Parameters

All drivers extend `AbstractDriver` and share the following base configuration:

| Parameter | Type | Description |
|-----------|------|-------------|
| `secretId` | string | Cloud service access key ID |
| `secretKey` | string | Cloud service access secret |
| `region` | string | Region identifier |
| `bucketName` | string | Storage bucket name |
| `domain` | string | CDN or public access domain |
| `pathPrefix` | string | Storage path prefix |

`LocalDriver` additional parameters:

| Parameter | Type | Description |
|-----------|------|-------------|
| `path` | string | Local storage root directory (supports Yii2 aliases like `@webroot`) |

#### Security Mechanisms

`MalwareScanner` automatically performs the following checks before every upload:

| Check | Description |
|-------|-------------|
| Null Byte Injection | `\0` + PHP tag found in filename or file header |
| Double Extension | `shell.jpg.php`, `shell.gif.phtml`, etc. |
| Magic Byte Mismatch | `<?php` tag found inside a `.jpg` file |
| PHP Code Injection | `eval(base64_decode(...))`, `assert($_GET...)` and other dangerous patterns |
| GIFAR Attack | ZIP/JAR signature embedded within a GIF file |

When malicious content is detected, a `MalwareDetectedException` is thrown and the file is not uploaded.

#### Storage Path Format

Auto-generated storage path format: `{YYYY-MM}/{first 8 chars of SHA256}/{filename}.{extension}`

Example: `2026-12/a1b2c3d4/photo.jpg`

#### Failover

When calling `upload()`, if the primary driver fails (all retries exhausted), the component automatically switches to the next available driver in the configuration list, continuing until success or all drivers fail.

```
Primary driver(cos) fails → Fallback driver(oss) → Fallback driver(local) → All fail → throw exception
```
