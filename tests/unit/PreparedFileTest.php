<?php

/**
 * PreparedFile 两阶段上传对象测试。
 *
 * 覆盖：ownsTempFile 语义（S3）、重复 commit 幂等、commit 后回填字段。
 */

namespace zhangzhangzui\yii2storage\tests\unit;

use PHPUnit\Framework\TestCase;
use zhangzhangzui\yii2storage\FileInfo;
use zhangzhangzui\yii2storage\PreparedFile;
use zhangzhangzui\yii2storage\tests\mock\SuccessDriver;

class PreparedFileTest extends TestCase
{
    private SuccessDriver $driver;

    protected function setUp(): void
    {
        $this->driver = new SuccessDriver([
            'domain' => 'http://ok.local',
            'name' => 'ok',
        ]);
    }

    private function makeFileInfo(): FileInfo
    {
        $info = new FileInfo();
        $info->originalName = 'photo.png';
        $info->extension = 'png';
        $info->mimeType = 'image/png';
        $info->sha256 = str_repeat('ab', 32);
        return $info;
    }

    private function makeTempFile(): string
    {
        $path = tempnam(TEST_TMP_ROOT, 'pf_');
        file_put_contents($path, 'temp-content');
        return $path;
    }

    public function testOwnedTempFileCleanedOnDiscard(): void
    {
        $temp = $this->makeTempFile();
        $prepared = new PreparedFile($temp, $this->makeFileInfo(), 'url', $this->driver, 'ok', 'a.png', true);

        $prepared->discard();

        $this->assertFileDoesNotExist($temp, 'owned 临时文件 discard 后必须删除');
    }

    public function testOwnedTempFileCleanedOnCommit(): void
    {
        $temp = $this->makeTempFile();
        $prepared = new PreparedFile($temp, $this->makeFileInfo(), 'base64', $this->driver, 'ok', 'b.png', true);

        $info = $prepared->commit();

        $this->assertFileDoesNotExist($temp, 'owned 临时文件 commit 后必须删除');
        $this->assertTrue($prepared->isCommitted);
        $this->assertSame('http://ok.local/b.png', $info->url);
        $this->assertSame('b.png', $info->storagePath);
        $this->assertSame('b.png', $info->fileName);
    }

    public function testUnownedTempFileSurvivesDiscard(): void
    {
        // S3 回归：local/web 来源（ownsTempFile=false）不得删除文件
        $temp = $this->makeTempFile();
        $prepared = new PreparedFile($temp, $this->makeFileInfo(), 'local', $this->driver, 'ok', 'c.png', false);

        $prepared->discard();

        $this->assertFileExists($temp, '非 owned 文件 discard 后必须保留');
        @unlink($temp);
    }

    public function testUnownedTempFileSurvivesCommit(): void
    {
        $temp = $this->makeTempFile();
        $prepared = new PreparedFile($temp, $this->makeFileInfo(), 'local', $this->driver, 'ok', 'd.png', false);

        $prepared->commit();

        $this->assertFileExists($temp, '非 owned 文件 commit 后必须保留（用户原文件！）');
        @unlink($temp);
    }

    public function testCommitIsIdempotent(): void
    {
        $temp = $this->makeTempFile();
        $prepared = new PreparedFile($temp, $this->makeFileInfo(), 'url', $this->driver, 'ok', 'e.png', true);

        $info1 = $prepared->commit();
        $info2 = $prepared->commit(); // 第二次直接返回，不再调 put

        $this->assertSame($info1, $info2);
        $this->assertSame(1, $this->driver->putCalls, '重复 commit 不得重复上传');
    }
}
