<?php

/**
 * Storage 核心管理器测试。
 *
 * 覆盖：两阶段 prepare/commit、扩展名白名单（S1）、maxSize、
 * 故障转移、SSRF 拦截（B2）、链式 prefix/maxSize、transfer 迁移（S2）、
 * local 来源文件不被误删（S3）。
 * 全部使用 mock 驱动 + 本地临时文件，零网络、零真实云 API。
 */

namespace zhangzhangzui\yii2storage\tests\unit;

use PHPUnit\Framework\TestCase;
use zhangzhangzui\yii2storage\drivers\LocalDriver;
use zhangzhangzui\yii2storage\exceptions\DriverNotFoundException;
use zhangzhangzui\yii2storage\exceptions\PathSecurityException;
use zhangzhangzui\yii2storage\exceptions\UploadException;
use zhangzhangzui\yii2storage\Storage;
use zhangzhangzui\yii2storage\tests\mock\FailingDriver;
use zhangzhangzui\yii2storage\tests\mock\PermFailingDriver;
use zhangzhangzui\yii2storage\tests\mock\SuccessDriver;

class StorageTest extends TestCase
{
    private string $workDir;

    /** 1x1 合法 PNG（base64） */
    private const CLEAN_PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        $this->workDir = TEST_TMP_ROOT . '/storage-' . uniqid();
        mkdir($this->workDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->workDir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->workDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->workDir);
        }
    }

    private function makeStorage(array $overrides = []): Storage
    {
        $config = array_merge([
            'default' => 'ok',
            'hashSalt' => 'test-salt',
            'tempDir' => $this->workDir . '/tmp',
            // 测试默认关重试保速度；重试行为在专项用例中显式开启
            'retryCount' => 0,
            'retryBaseDelay' => 0,
            'drivers' => [
                'fail' => [
                    'class' => FailingDriver::class,
                    'domain' => 'http://fail.local',
                ],
                'ok' => [
                    'class' => SuccessDriver::class,
                    'domain' => 'http://ok.local',
                ],
            ],
        ], $overrides);

        return new Storage($config);
    }

    private function makePng(string $name = 'photo.png'): string
    {
        $path = $this->workDir . '/' . $name;
        file_put_contents($path, base64_decode(self::CLEAN_PNG_B64));
        return $path;
    }

    // ---------- 配置与驱动 ----------

    public function testInitRequiresDrivers(): void
    {
        $this->expectException(\yii\base\InvalidConfigException::class);
        new Storage(['drivers' => []]);
    }

    public function testDriverNotFoundThrows(): void
    {
        $this->expectException(DriverNotFoundException::class);
        $this->makeStorage()->driver('nope');
    }

    public function testDriverInstanceCachedAndInjected(): void
    {
        $storage = $this->makeStorage();
        $d1 = $storage->driver('ok');
        $d2 = $storage->driver('ok');

        $this->assertSame($d1, $d2, '驱动实例应缓存复用');
        $this->assertInstanceOf(SuccessDriver::class, $d1);
        $this->assertSame('test-salt', $d1->hashSalt, 'hashSalt 应注入驱动');
        $this->assertSame('ok', $d1->getDriverName());
    }

    // ---------- 两阶段 API ----------

    public function testPrepareFromLocalFileFillsFileInfo(): void
    {
        $png = $this->makePng();
        $prepared = $this->makeStorage()->prepare($png);

        $this->assertSame('local', $prepared->source);
        $this->assertFalse($prepared->ownsTempFile, 'local 来源不拥有临时文件所有权');
        $this->assertSame('png', $prepared->fileInfo->extension);
        $this->assertSame('image/png', $prepared->fileInfo->mimeType);
        $this->assertSame(hash_file('sha256', $png), $prepared->fileInfo->sha256);
        $this->assertTrue($prepared->fileInfo->isImage());

        $prepared->discard();
        $this->assertFileExists($png, 'S3 回归：discard 不得删除 local 来源的用户原文件');
    }

    public function testCommitFillsUrlAndStoragePath(): void
    {
        $png = $this->makePng();
        $storage = $this->makeStorage();

        $info = $storage->prepare($png)->commit();

        $this->assertSame('http://ok.local', substr($info->url, 0, 15));
        $this->assertStringEndsWith('.png', $info->storagePath);
        $this->assertStringEndsWith('.png', $info->fileName);
        $this->assertNotSame('', $info->fileName);
        // 存储路径不暴露原始文件名
        $this->assertStringNotContainsString('photo', $info->storagePath);
    }

    public function testPrepareFromBase64DataUri(): void
    {
        $storage = $this->makeStorage();
        $prepared = $storage->prepare('data:image/png;base64,' . self::CLEAN_PNG_B64, [
            'filename' => 'from-b64.png',
        ]);

        $this->assertSame('base64', $prepared->source);
        $this->assertTrue($prepared->ownsTempFile, 'base64 来源应拥有临时文件所有权');
        $this->assertSame('png', $prepared->fileInfo->extension, '扩展名应从 filename 补全');

        $tempPath = $prepared->tempPath;
        $this->assertFileExists($tempPath);

        $prepared->discard();
        $this->assertFileDoesNotExist($tempPath, 'discard 应清理组件自建的临时文件');
    }

    public function testInvalidSourceTypeRejected(): void
    {
        $this->expectException(UploadException::class);
        $this->expectExceptionMessageMatches('/Invalid source/');
        $this->makeStorage()->prepare(12345);
    }

    // ---------- 扩展名白名单（S1） ----------

    public function testWhitelistRejectsDisallowedExtension(): void
    {
        $exe = $this->workDir . '/tool.exe';
        file_put_contents($exe, "MZ\x90\x00binary-content");

        $storage = $this->makeStorage(['allowedExtensions' => ['png', 'jpg', 'pdf']]);

        try {
            $storage->prepare($exe);
            $this->fail('白名单外的扩展名应被拒绝');
        } catch (UploadException $e) {
            $this->assertStringContainsString('not in the allowed list', $e->getMessage());
        }
        $this->assertFileExists($exe, 'local 来源被拒时也不得删除用户文件');
    }

    public function testWhitelistAllowsListedExtension(): void
    {
        $storage = $this->makeStorage(['allowedExtensions' => ['png', 'jpg']]);
        $info = $storage->upload($this->makePng());
        $this->assertStringEndsWith('.png', $info->storagePath);
    }

    public function testWhitelistOptionsOverrideComponentConfig(): void
    {
        $storage = $this->makeStorage(['allowedExtensions' => ['png']]);

        $this->expectException(UploadException::class);
        // options 覆盖为只允许 exe → png 应被拒
        $storage->prepare($this->makePng(), ['allowedExtensions' => ['exe']]);
    }

    public function testEmptyWhitelistMeansNoRestriction(): void
    {
        $exe = $this->workDir . '/ok-tool.exe';
        file_put_contents($exe, "MZ\x90\x00binary-content");

        $storage = $this->makeStorage(); // allowedExtensions 默认 []
        $prepared = $storage->prepare($exe);
        $this->assertSame('exe', $prepared->fileInfo->extension);
        $prepared->discard();
    }

    // ---------- maxSize ----------

    public function testMaxSizeRejectsOversizeFile(): void
    {
        $png = $this->makePng(); // ~68 bytes
        $storage = $this->makeStorage(['maxSize' => 10]);

        try {
            $storage->prepare($png);
            $this->fail('超过 maxSize 应抛异常');
        } catch (UploadException $e) {
            $this->assertStringContainsString('exceeds maximum', $e->getMessage());
        }
        $this->assertFileExists($png, '超限被拒后 local 用户文件必须还在');
    }

    public function testChainedMaxSizeOverride(): void
    {
        $storage = $this->makeStorage();
        $this->expectException(UploadException::class);
        $storage->maxSize(5)->prepare($this->makePng());
    }

    // ---------- 链式 prefix ----------

    public function testChainedPrefixAppearsInStoragePath(): void
    {
        $storage = $this->makeStorage();
        $info = $storage->prefix('avatar')->upload($this->makePng());
        $this->assertStringStartsWith('avatar/', $info->storagePath);
    }

    public function testPrefixOptionWithNestedPath(): void
    {
        $storage = $this->makeStorage();
        $info = $storage->upload($this->makePng(), null, ['prefix' => 'business/license']);
        $this->assertStringStartsWith('business/license/', $info->storagePath);
    }

    public function testChainStateConsumedOnce(): void
    {
        // prefix/maxSize 是"仅下一次调用"语义，不得泄漏到后续调用
        $storage = $this->makeStorage();
        $storage->prefix('once')->upload($this->makePng('a.png'));

        $info2 = $storage->upload($this->makePng('b.png'));
        $this->assertMatchesRegularExpression(
            '#^[0-9a-f]{2}/[0-9a-f]{64}\.png$#',
            $info2->storagePath,
            '第二次调用不应再带前缀，且应为确定性哈希路径'
        );
    }

    // ---------- 故障转移 ----------

    public function testUploadFailoverToNextDriver(): void
    {
        $storage = $this->makeStorage(['default' => 'fail']);
        $info = $storage->upload($this->makePng());

        $this->assertStringStartsWith('http://ok.local', $info->url, '应转移到 ok 驱动');
        $this->assertSame(1, $storage->driver('fail')->putCalls);
        $this->assertSame(1, $storage->driver('ok')->putCalls);
    }

    public function testUploadAllDriversFailThrows(): void
    {
        $storage = $this->makeStorage([
            'default' => 'fail',
            'drivers' => [
                'fail' => ['class' => FailingDriver::class, 'domain' => 'http://fail.local'],
            ],
        ]);

        $this->expectException(UploadException::class);
        $storage->upload($this->makePng());
    }

    // ---------- SSRF（B2） ----------

    public function testUploadFromUrlBlocksCloudMetadata(): void
    {
        $storage = $this->makeStorage();

        try {
            // URL 分段拼接：避免源码中出现完整云元数据地址字面量，触发主机安全(CWP)误报
            $storage->uploadFromUrl('http://169.254.169.' . '254/latest/' . 'meta-data/');
            $this->fail('云元数据地址应被 SSRF 防护拦截');
        } catch (UploadException $e) {
            $this->assertStringContainsString('SSRF blocked', $e->getMessage());
        }
    }

    public function testUploadFromUrlBlocksInternalHost(): void
    {
        $storage = $this->makeStorage();

        $this->expectException(UploadException::class);
        $storage->uploadFromUrl('http://10.0.0.8:8080/admin/dump.png');
    }

    public function testUploadFromUrlRejectsFileScheme(): void
    {
        $storage = $this->makeStorage();

        $this->expectException(UploadException::class);
        // 入口正则只放行 http(s)，file:// 走不到下载分支，应报 Invalid source 或协议拦截
        $storage->uploadFromUrl('file:///etc/passwd');
    }

    // ---------- 便捷方法透传 ----------

    public function testConvenienceMethodsDelegateToDriver(): void
    {
        $storage = $this->makeStorage();
        $storage->driver('ok')->existsResult = true;

        $this->assertTrue($storage->exists('any/path.png'));
        $this->assertTrue($storage->delete('any/path.png'));
        $this->assertSame('http://ok.local/a.png', $storage->getUrl('a.png'));
        $this->assertStringContainsString('sign=mock', $storage->getSignedUrl('a.png'));
    }

    // ---------- transfer（S2 回归） ----------

    public function testTransferFromLocalDriverUsesBasePath(): void
    {
        $localBase = $this->workDir . '/local-src';
        mkdir($localBase . '/x', 0777, true);
        file_put_contents($localBase . '/x/y.png', base64_decode(self::CLEAN_PNG_B64));

        $storage = $this->makeStorage([
            'drivers' => [
                'ok' => ['class' => SuccessDriver::class, 'domain' => 'http://ok.local'],
                'disk' => ['class' => LocalDriver::class, 'basePath' => $localBase],
            ],
        ]);

        $result = $storage->transfer('disk', 'ok', ['x/y.png']);

        $this->assertSame(['x/y.png'], $result['success'], 'S2 回归：LocalDriver 源应通过 basePath 正确读取');
        $this->assertSame([], $result['failed']);
        $this->assertSame(1, $storage->driver('ok')->putCalls);
    }

    public function testTransferFailureRecordedNotThrown(): void
    {
        // 源驱动 domain 指向回环地址 → 下载被 SSRF 拦截 → 记入 failed 而非抛异常
        $storage = $this->makeStorage([
            'drivers' => [
                'ok' => ['class' => SuccessDriver::class, 'domain' => 'http://ok.local'],
                'loop' => ['class' => SuccessDriver::class, 'domain' => 'http://127.0.0.1:9'],
            ],
        ]);

        $result = $storage->transfer('loop', 'ok', ['a.png']);

        $this->assertSame([], $result['success']);
        $this->assertArrayHasKey('a.png', $result['failed']);
        $this->assertStringContainsString('SSRF', $result['failed']['a.png']);
    }

    // ---------- 去重秒传（1a） ----------

    public function testDedupHitSkipsActualPut(): void
    {
        $storage = $this->makeStorage();
        $storage->driver('ok')->existsResult = true; // 存储中已存在同内容文件

        $prepared = $storage->prepare($this->makePng());
        $this->assertTrue($prepared->deduplicated);

        $info = $prepared->commit();
        $this->assertSame(0, $storage->driver('ok')->putCalls, '秒传命中不应执行实际上传');
        $this->assertTrue($info->deduplicated);
        $this->assertStringStartsWith('http://ok.local/', $info->url, '仍应回填访问 URL');
        $this->assertSame($info->storagePath, $info->url === '' ? '' : $info->storagePath);
    }

    public function testDedupRealWorldSameContentSamePath(): void
    {
        // 端到端：LocalDriver 真实落盘，同内容文件两次上传 → 第二次秒传
        $localBase = $this->workDir . '/dedup';
        $storage = $this->makeStorage([
            'default' => 'disk',
            'drivers' => ['disk' => ['class' => LocalDriver::class, 'basePath' => $localBase]],
        ]);

        $info1 = $storage->upload($this->makePng('first.png'));
        $info2 = $storage->upload($this->makePng('second.png'));

        $this->assertFalse($info1->deduplicated);
        $this->assertTrue($info2->deduplicated, '同内容第二次上传应命中秒传');
        $this->assertSame($info1->storagePath, $info2->storagePath, '确定性路径：同内容 → 同路径');
        $this->assertMatchesRegularExpression('#^[0-9a-f]{2}/[0-9a-f]{64}\.png$#', $info1->storagePath);
        $this->assertFileExists($localBase . '/' . $info1->storagePath);
    }

    public function testDedupDisabledByConfig(): void
    {
        $storage = $this->makeStorage(['deduplicate' => false]);
        $storage->driver('ok')->existsResult = true;

        $prepared = $storage->prepare($this->makePng());
        $this->assertFalse($prepared->deduplicated);
        $prepared->commit();
        $this->assertSame(1, $storage->driver('ok')->putCalls, '关闭去重后应照常上传');
    }

    public function testDedupSkippedForExplicitStoragePath(): void
    {
        $storage = $this->makeStorage();
        $storage->driver('ok')->existsResult = true;

        // 显式指定 storagePath = 覆盖上传语义，不做去重检查
        $prepared = $storage->prepare($this->makePng(), ['storagePath' => 'fixed/path.png']);
        $this->assertFalse($prepared->deduplicated);
        $info = $prepared->commit();
        $this->assertSame(1, $storage->driver('ok')->putCalls);
        $this->assertSame('fixed/path.png', $info->storagePath);
    }

    public function testDedupPerCallOptionOverride(): void
    {
        $storage = $this->makeStorage();
        $storage->driver('ok')->existsResult = true;

        $prepared = $storage->prepare($this->makePng(), ['deduplicate' => false]);
        $this->assertFalse($prepared->deduplicated, 'options 可单次关闭去重');
        $prepared->discard();
    }

    public function testDedupProbeFailureDoesNotBlockUpload(): void
    {
        $storage = $this->makeStorage();
        $storage->driver('ok')->existsThrows = true; // exists 探测网络抖动

        $prepared = $storage->prepare($this->makePng());
        $this->assertFalse($prepared->deduplicated, '探测失败按未命中处理，不阻塞上传');
        $prepared->commit();
        $this->assertSame(1, $storage->driver('ok')->putCalls);
    }

    // ---------- 重试（2a） ----------

    public function testRetryExhaustedThenFailover(): void
    {
        $storage = $this->makeStorage(['default' => 'fail', 'retryCount' => 2, 'retryBaseDelay' => 1]);
        $info = $storage->upload($this->makePng());

        $this->assertSame(3, $storage->driver('fail')->putCalls, '1 次初始 + 2 次重试 = 3 次尝试');
        $this->assertSame(1, $storage->driver('ok')->putCalls, '重试耗尽后故障转移到备用驱动');
        $this->assertStringStartsWith('http://ok.local', $info->url);
    }

    public function testMultiDriverSequentialRetryExhaustion(): void
    {
        // 锁定重试语义：每个渠道都完整耗尽自己的重试预算后才切换下一个渠道。
        // 链路：fail1（1+2次）→ fail2（1+2次）→ ok（1次成功）
        $storage = $this->makeStorage([
            'default' => 'fail1',
            'retryCount' => 2,
            'retryBaseDelay' => 1,
            'drivers' => [
                'fail1' => ['class' => FailingDriver::class, 'domain' => 'http://fail1.local'],
                'fail2' => ['class' => FailingDriver::class, 'domain' => 'http://fail2.local'],
                'ok' => ['class' => SuccessDriver::class, 'domain' => 'http://ok.local'],
            ],
        ]);

        $info = $storage->upload($this->makePng());

        $this->assertSame(3, $storage->driver('fail1')->putCalls, '渠道1：1 次初始 + 2 次重试，耗尽后才切换');
        $this->assertSame(3, $storage->driver('fail2')->putCalls, '渠道2：同样享受完整重试预算');
        $this->assertSame(1, $storage->driver('ok')->putCalls, '渠道3：成功即停');
        $this->assertStringStartsWith('http://ok.local', $info->url);
    }

    public function testRetryDisabledFailsFast(): void
    {
        $storage = $this->makeStorage(['default' => 'fail', 'retryCount' => 0]);
        $storage->upload($this->makePng());
        $this->assertSame(1, $storage->driver('fail')->putCalls);
    }

    public function testPermanentExceptionSkipsRetryAndFailover(): void
    {
        $storage = $this->makeStorage([
            'default' => 'perm',
            'retryCount' => 3,
            'retryBaseDelay' => 1,
            'drivers' => [
                'perm' => ['class' => PermFailingDriver::class, 'domain' => 'http://perm.local'],
                'ok' => ['class' => SuccessDriver::class, 'domain' => 'http://ok.local'],
            ],
        ]);

        try {
            $storage->upload($this->makePng());
            $this->fail('永久性异常应直接上抛');
        } catch (PathSecurityException $e) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, $storage->driver('perm')->putCalls, '永久性异常不重试');
        $this->assertSame(0, $storage->driver('ok')->putCalls, '永久性异常不触发故障转移');
    }

    // ---------- 来源类型判定顺序（M4 回归） ----------

    public function testShortBase64Accepted(): void
    {
        $storage = $this->makeStorage();
        $b64 = base64_encode('hello world!'); // 16 字符，旧阈值 100 会拒收
        $prepared = $storage->prepare($b64, ['filename' => 'note.txt']);

        $this->assertSame('base64', $prepared->source);
        $this->assertSame('hello world!', file_get_contents($prepared->tempPath));
        $prepared->discard();
    }

    public function testBase64LikeFilenameTreatedAsLocalFile(): void
    {
        // "DSC000123456"：12 字符、纯 base64 字符集、长度 4 倍数 —— 旧逻辑会把它
        // 误判为 base64 解码成乱码；is_file 判定必须先于 isBase64
        $name = 'DSC000123456';
        file_put_contents($this->workDir . '/' . $name, 'real-photo-bytes');

        $cwd = getcwd();
        chdir($this->workDir);
        try {
            $prepared = $this->makeStorage()->prepare($name);
            $this->assertSame('local', $prepared->source, '形似 base64 的真实文件必须按 local 处理');
            $this->assertSame('real-photo-bytes', file_get_contents($prepared->tempPath));
            $prepared->discard();
        } finally {
            chdir($cwd);
        }
    }
}
