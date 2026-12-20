<?php

/**
 * FileInfoInspector + AbstractDriver::validatePath 测试。
 *
 * 覆盖：元数据提取（SHA256/MIME/魔数/图片尺寸）、扩展名补全、
 * 路径校验规则（B1 修复后 strpos 语义等价性）。
 */

namespace zhangzhangzui\yii2storage\tests\unit;

use PHPUnit\Framework\TestCase;
use zhangzhangzui\yii2storage\exceptions\PathSecurityException;
use zhangzhangzui\yii2storage\inspectors\FileInfoInspector;
use zhangzhangzui\yii2storage\tests\mock\SuccessDriver;

class InspectorAndPathTest extends TestCase
{
    private FileInfoInspector $inspector;

    /** 1x1 合法 PNG（base64） */
    private const CLEAN_PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        $this->inspector = new FileInfoInspector();
    }

    private function makeFile(string $name, string $content): string
    {
        $path = TEST_TMP_ROOT . '/insp_' . getmypid() . '_' . $name;
        file_put_contents($path, $content);
        return $path;
    }

    // ---------- FileInfoInspector ----------

    public function testInspectPngMetadata(): void
    {
        $path = $this->makeFile('a.png', base64_decode(self::CLEAN_PNG_B64));

        $info = $this->inspector->inspect($path);

        $this->assertSame('png', $info->extension);
        $this->assertSame('image/png', $info->mimeType);
        $this->assertSame(hash_file('sha256', $path), $info->sha256);
        $this->assertSame('89504e470d0a1a0a', substr($info->magicBytes, 0, 16), '魔数应为 PNG 签名');
        $this->assertTrue($info->isImage());
        $this->assertFalse($info->isVideo());
        $this->assertSame(1, $info->imageWidth);
        $this->assertSame(1, $info->imageHeight);
        $this->assertSame(filesize($path), $info->size);

        @unlink($path);
    }

    public function testInspectPlainText(): void
    {
        $path = $this->makeFile('b.txt', 'plain text content');

        $info = $this->inspector->inspect($path);

        $this->assertSame('txt', $info->extension);
        $this->assertFalse($info->isImage());
        $this->assertNull($info->imageWidth);

        @unlink($path);
    }

    public function testInspectUnreadableFileThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->inspector->inspect(TEST_TMP_ROOT . '/definitely-not-here.bin');
    }

    public function testToArrayContainsCoreFields(): void
    {
        $path = $this->makeFile('c.png', base64_decode(self::CLEAN_PNG_B64));

        $arr = $this->inspector->inspect($path)->toArray();

        foreach (['path', 'originalName', 'extension', 'mimeType', 'size', 'sha256', 'magicBytes', 'url', 'storagePath'] as $key) {
            $this->assertArrayHasKey($key, $arr);
        }
        $this->assertArrayHasKey('imageWidth', $arr, '图片应包含尺寸字段');

        @unlink($path);
    }

    // ---------- AbstractDriver::validatePath（通过 SuccessDriver 间接测试） ----------

    private function driver(): SuccessDriver
    {
        return new SuccessDriver(['domain' => 'http://ok.local', 'name' => 'ok']);
    }

    public function testValidPathNormalized(): void
    {
        // 反斜杠转正斜杠、多斜杠合并、前导斜杠去除
        $url = $this->driver()->getUrl('a\\b///c.png');
        $this->assertSame('http://ok.local/a/b/c.png', $url);
    }

    public function testTraversalRejected(): void
    {
        $this->expectException(PathSecurityException::class);
        $this->driver()->getUrl('../etc/passwd');
    }

    public function testEmbeddedTraversalRejected(): void
    {
        $this->expectException(PathSecurityException::class);
        $this->driver()->getUrl('a/../../b.png');
    }

    public function testNullByteRejected(): void
    {
        $this->expectException(PathSecurityException::class);
        $this->driver()->getUrl("a\x00b.png");
    }

    public function testEmptyPathRejected(): void
    {
        $this->expectException(PathSecurityException::class);
        $this->driver()->getUrl('');
    }

    public function testDotOnlyPathRejected(): void
    {
        $this->expectException(PathSecurityException::class);
        $this->driver()->getUrl('.');
    }
}
