<?php

/**
 * LocalDriver 本地存储驱动测试。
 *
 * 覆盖：put/get/exists/delete/copy 基本操作、目录穿越拦截、
 * 符号链接逃逸拦截（S4）、listDir maxKeys（B3）、Yii 别名支持。
 * 全部在临时目录操作，零网络。
 */

namespace zhangzhangzui\yii2storage\tests\unit;

use PHPUnit\Framework\TestCase;
use zhangzhangzui\yii2storage\drivers\LocalDriver;
use zhangzhangzui\yii2storage\exceptions\DownloadException;
use zhangzhangzui\yii2storage\exceptions\FileNotFoundException;
use zhangzhangzui\yii2storage\exceptions\PathSecurityException;
use zhangzhangzui\yii2storage\tests\mock\SuccessDriver;

class LocalDriverTest extends TestCase
{
    private string $basePath;
    private LocalDriver $driver;

    protected function setUp(): void
    {
        $this->basePath = TEST_TMP_ROOT . '/ld-' . uniqid();
        mkdir($this->basePath, 0777, true);

        $this->driver = new LocalDriver([
            'basePath' => $this->basePath,
            'domain' => 'https://files.example.com/uploads',
            'name' => 'local',
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->basePath);
        // 清理别名测试可能产生的目录
        $aliasDir = TEST_TMP_ROOT . '/ld-alias-' . getmypid();
        if (is_dir($aliasDir)) {
            $this->removeTree($aliasDir);
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function makeSource(string $content = 'hello storage'): string
    {
        $src = tempnam(TEST_TMP_ROOT, 'src_');
        file_put_contents($src, $content);
        return $src;
    }

    // ---------- 基本操作 ----------

    public function testPutCreatesNestedDirsAndReturnsUrl(): void
    {
        $src = $this->makeSource();
        $url = $this->driver->put($src, 'a/b/c.txt');

        $this->assertFileExists($this->basePath . '/a/b/c.txt');
        $this->assertSame('https://files.example.com/uploads/a/b/c.txt', $url);
        @unlink($src);
    }

    public function testGetDownloadsFile(): void
    {
        $this->driver->put($this->makeSource('payload-123'), 'x.txt');

        $dest = tempnam(TEST_TMP_ROOT, 'dl_');
        $this->assertTrue($this->driver->get('x.txt', $dest));
        $this->assertSame('payload-123', file_get_contents($dest));
        @unlink($dest);
    }

    public function testExistsAndDelete(): void
    {
        $this->driver->put($this->makeSource(), 'del.txt');
        $this->assertTrue($this->driver->exists('del.txt'));

        $this->assertTrue($this->driver->delete('del.txt'));
        $this->assertFalse($this->driver->exists('del.txt'));

        // 删除不存在的文件视为成功（幂等）
        $this->assertTrue($this->driver->delete('no-such.txt'));
    }

    public function testCopyWithinStorage(): void
    {
        $this->driver->put($this->makeSource('copy-me'), 'from.txt');
        $result = $this->driver->copy('from.txt', 'nested/to.txt');

        $this->assertSame('nested/to.txt', $result);
        $this->assertFileExists($this->basePath . '/nested/to.txt');
        $this->assertSame('copy-me', file_get_contents($this->basePath . '/nested/to.txt'));
    }

    public function testGetMetadata(): void
    {
        $this->driver->put($this->makeSource('12345'), 'meta.txt');
        $meta = $this->driver->getMetadata('meta.txt');

        $this->assertSame(5, $meta['size']);
        $this->assertArrayHasKey('lastModified', $meta);
        $this->assertArrayHasKey('mimeType', $meta);
    }

    public function testGetUrlUsesDefaultDomainWhenNoDomainConfigured(): void
    {
        $driver = new LocalDriver(['basePath' => $this->basePath, 'name' => 'l2']);
        $this->assertStringStartsWith('file://', $driver->getUrl('a.txt'));
    }

    // ---------- 路径安全 ----------

    public function testRejectsDirectoryTraversal(): void
    {
        $this->expectException(PathSecurityException::class);
        $this->driver->put($this->makeSource(), '../escape.txt');
    }

    public function testRejectsNullByte(): void
    {
        $this->expectException(PathSecurityException::class);
        $this->driver->put($this->makeSource(), "a\x00b.txt");
    }

    public function testRejectsSymlinkEscape(): void
    {
        // 构造：basePath/link → basePath_evil（外部目录），内有 secret.txt
        $evilDir = $this->basePath . '_evil';
        mkdir($evilDir, 0777, true);
        file_put_contents($evilDir . '/secret.txt', 'top secret');
        symlink($evilDir, $this->basePath . '/link');

        try {
            $this->driver->exists('link/secret.txt');
            $this->fail('符号链接逃逸应抛 PathSecurityException');
        } catch (PathSecurityException $e) {
            $this->assertStringContainsString('escapes storage root', $e->getMessage());
        } finally {
            @unlink($this->basePath . '/link');
            $this->removeTree($evilDir);
        }
    }

    public function testSiblingDirPrefixNotConfusedWithBase(): void
    {
        // S4 回归：basePath 为 /x/uploads 时，/x/uploads_evil 不得被误判为子路径
        $sibling = $this->basePath . '_evil2';
        mkdir($sibling, 0777, true);
        file_put_contents($sibling . '/f.txt', 'x');

        // 通过符号链接把 sibling 挂进来再访问，realpath 解析后应被拦截
        symlink($sibling, $this->basePath . '/sib');
        try {
            $this->driver->get('sib/f.txt', tempnam(TEST_TMP_ROOT, 'o_'));
            $this->fail('前缀相近的兄弟目录应被拦截');
        } catch (PathSecurityException $e) {
            $this->addToAssertionCount(1);
        } finally {
            @unlink($this->basePath . '/sib');
            $this->removeTree($sibling);
        }
    }

    // ---------- listDir ----------

    public function testListDirReturnsRelativePaths(): void
    {
        $this->driver->put($this->makeSource(), 'sub/one.txt');
        $this->driver->put($this->makeSource(), 'sub/two.txt');

        $files = $this->driver->listDir('sub');
        sort($files);
        $this->assertSame(['sub/one.txt', 'sub/two.txt'], $files);
    }

    public function testListDirRespectsMaxKeys(): void
    {
        // B3 回归：原代码 $maxKeys 未定义，一进循环就炸
        for ($i = 0; $i < 5; $i++) {
            $this->driver->put($this->makeSource((string)$i), "many/f{$i}.txt");
        }

        $this->driver->maxKeys = 2;
        $files = $this->driver->listDir('many');
        $this->assertCount(2, $files);
    }

    public function testListDirOnMissingDirReturnsEmpty(): void
    {
        $this->assertSame([], $this->driver->listDir('no-such-dir'));
    }

    // ---------- Yii 别名 ----------

    public function testBasePathSupportsYiiAlias(): void
    {
        $aliasRoot = TEST_TMP_ROOT . '/ld-alias-' . getmypid();
        \Yii::setAlias('@ldtest', $aliasRoot);

        $driver = new LocalDriver(['basePath' => '@ldtest/store', 'name' => 'l3']);
        $driver->put($this->makeSource('alias-ok'), 'f.txt');

        $this->assertFileExists($aliasRoot . '/store/f.txt');
        \Yii::setAlias('@ldtest', false);
    }

    // ---------- 配置校验 ----------

    public function testMissingBasePathThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new LocalDriver(['name' => 'bad']);
    }

    // ---------- FileNotFoundException（4a） ----------

    public function testGetMissingFileThrowsFileNotFound(): void
    {
        try {
            $this->driver->get('missing.txt', tempnam(TEST_TMP_ROOT, 'o_'));
            $this->fail('应抛 FileNotFoundException');
        } catch (FileNotFoundException $e) {
            $this->assertInstanceOf(DownloadException::class, $e, '应保持 DownloadException 向后兼容');
        }
    }

    public function testCopyMissingSourceThrowsFileNotFound(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->driver->copy('missing.txt', 'to.txt');
    }

    public function testGetMetadataMissingThrowsFileNotFound(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->driver->getMetadata('missing.txt');
    }

    public function testLegacyCatchDownloadExceptionStillWorks(): void
    {
        // 向后兼容：用户旧代码 catch (DownloadException) 仍能捕获
        try {
            $this->driver->get('missing.txt', tempnam(TEST_TMP_ROOT, 'o_'));
            $this->fail();
        } catch (DownloadException $e) {
            $this->addToAssertionCount(1);
        }
    }
}
