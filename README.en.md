# yii2-storage

#### Description

A unified file upload and storage component for Yii2.0 framework, supporting multiple storage drivers with enterprise-grade capabilities including security scanning, file deduplication, and two-phase upload API.

**Key Features:**

- 7 Storage Drivers: Local, Aliyun OSS, Tencent COS, Huawei OBS, Volcano TOS, Qiniu, FTP
- Multi-source Upload: Web form upload, URL remote fetch, Base64 decode, local file path
- Two-phase Upload API: `prepare()` for validation + `commit()` for submission, with failover support
- SHA256 File Deduplication (instant upload): deterministic hash-based paths, reuse existing files to skip duplicate uploads
- SSRF Protection for URL uploads: private/reserved address blocking, per-hop redirect validation, DNS rebinding prevention
- Two-layer upload reliability: per-driver retry with exponential backoff + cross-driver failover
- Business Path Prefix: Specify prefix per upload call (e.g. `avatar`, `business/license`), store different features in separate directories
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
        'default'  => 'local',              // Default driver name
        'hashSalt' => 'your-secret-salt',   // Hash salt (dedup path derivation + URL guessing prevention, required in production)
        'maxSize'  => 52428800,             // Max file size 50MB, 0 for unlimited
        'retryCount' => 3,                  // Per-driver upload retries (exponential backoff), then cross-driver failover
        'retryBaseDelay' => 200,            // Retry backoff base delay (ms): 200 → 400 → 800 ...
        'deduplicate' => true,              // File dedup (instant upload): skip upload when same content exists
        'allowedExtensions' => [],          // Extension whitelist (e.g. ['jpg','png','pdf']), empty = unrestricted
        'allowPrivateNetwork' => false,     // Allow private addresses for URL uploads (SSRF guard, keep false in production)
        'drivers'  => [
            'local' => [
                'class'    => 'zhangzhangzui\yii2storage\drivers\LocalDriver',
                'basePath' => '@webroot/uploads',  // Local storage path
                'domain'   => 'https://example.com/uploads', // Access domain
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

3. (Optional) If you need Yii2 path alias resolution for the local driver, ensure the `Bootstrap` class is auto-loaded via `composer.json`'s `extra.bootstrap` field (configured by default).

#### Usage

**1. Basic Upload (Web Form File)**

```php
use yii\web\UploadedFile;

$file = UploadedFile::getInstanceByName('avatar');
$result = Yii::$app->storage->upload($file);

echo $result->sha256;        // File hash
echo $result->mimeType;      // MIME type
echo $result->size;          // File size in bytes
echo $result->storagePath;   // Storage path
echo $result->url;           // Full access URL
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

**7. Business-specific Path Prefix**

```php
// Chainable
$result = Yii::$app->storage->prefix('avatar')->upload($file);
// → avatar/2026-12/a1b2c3d4_xxxx.jpg

$result = Yii::$app->storage->prefix('business/license')->upload($file);
// → business/license/2026-12/a1b2c3d4_xxxx.jpg

// Also via options
$result = Yii::$app->storage->upload($file, null, ['prefix' => 'logo']);
// → logo/2026-12/a1b2c3d4_xxxx.jpg

// Chain multiple
$result = Yii::$app->storage->prefix('avatar')->maxSize(5242880)->upload($file);

// Without prefix, path starts from date directory
$result = Yii::$app->storage->upload($file);
// → 2026-12/a1b2c3d4_xxxx.jpg
```

> Note: If `storagePath` is manually specified, the prefix is ignored (you control the full path).

**8. File Operations**

```php
$storage = Yii::$app->storage;

// Check if file exists (pass storagePath from upload result)
$exists = $storage->exists($result->storagePath, 'cos');

// Copy file
$storage->copy('avatar/2026-12/abc12345/photo.jpg', 'avatar/2026-12/abc12345/photo_copy.jpg', 'cos');

// Delete file
$storage->delete('avatar/2026-12/abc12345/photo.jpg', 'cos');

// Get public URL (returns domain-based URL if domain is configured)
$url = $storage->getUrl('avatar/2026-12/abc12345/photo.jpg', 'cos');

// Get time-limited signed URL (for private buckets, auto-expires)
$signedUrl = $storage->getSignedUrl('avatar/2026-12/abc12345/photo.jpg', 3600, 'cos');
```

**9. Cross-driver Migration**

```php
// Batch migrate files from COS to OSS
$result = Yii::$app->storage->transfer('cos', 'oss', [
    'avatar/2026-12/abc12345/photo1.jpg',
    'avatar/2026-12/abc12345/photo2.jpg',
]);

// $result['success'] => List of successfully migrated paths
// $result['failed']  => Failed paths with error messages
```

**10. Custom File Inspector**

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
| `domain` | string | CDN or public access domain (getUrl returns URLs based on this domain) |

`LocalDriver` additional parameters:

| Parameter | Type | Description |
|-----------|------|-------------|
| `basePath` | string | Local storage root directory (supports Yii2 aliases like `@webroot`) |
| `dirMode` | int | Directory creation permission mode (default: 0755) |
| `fileMode` | int | File creation permission mode (default: 0644) |

#### Storage Path Format (deterministic paths + instant-upload dedup)

Auto-generated storage path format: `{prefix}/{first 2 chars of hashKey}/{hashKey}.{extension}`

`hashKey` is derived from the file SHA256 combined with `hashSalt` (plain SHA256, 64 hex chars, when no salt is configured). The first 2 characters act as a shard directory to avoid huge flat directories.

| Scenario | prefix | Example Path (hash truncated) |
|----------|--------|--------------|
| Avatar upload | `avatar` | `avatar/a1/a1b2c3d4…(64 chars).jpg` |
| Business License | `business/license` | `business/license/a1/a1b2c3d4…(64 chars).jpg` |
| No prefix | _(empty)_ | `a1/a1b2c3d4…(64 chars).jpg` |

**How dedup works**: paths are deterministic — the same content (same hashSalt, prefix, extension) always maps to the same path. `prepare()` checks whether that path already exists on the target driver; on a hit, `commit()` returns the existing file's URL and **skips the actual upload** (`FileInfo::deduplicated === true`).

> ⚠️ **Security note**: without `hashSalt`, storage paths can be computed from publicly known SHA256 digests, letting attackers guess URLs and probe file existence. **Always configure hashSalt in production** (the component logs a warning otherwise).
>
> Passing an explicit `storagePath` means "overwrite upload" semantics and skips the dedup check. A failed dedup probe (e.g. network hiccup) never blocks the upload — it is treated as a miss.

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

#### Failover

When calling `upload()`, if the primary driver fails (all retries exhausted), the component automatically switches to the next available driver in the configuration list, continuing until success or all drivers fail.

```
Primary driver(cos) fails → Fallback driver(oss) → Fallback driver(local) → All fail → throw exception
```

#### Contribution

1. Fork this repository
2. Create a Feat_xxx branch
3. Commit your code
4. Create a Pull Request

## License

BSD 3-Clause License. See [LICENSE](LICENSE).
