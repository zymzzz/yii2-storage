<?php

namespace app\commands;

use yii\console\Controller;
use yii\helpers\Console;
use zhangzhangzui\yii2Storage\Storage;

/**
 * yii2-storage 组件测试控制器
 */
class StorageTestController extends Controller
{
    public function actionIndex()
    {
        $this->stdout("=== yii2-storage 测试套件 ===\n\n", Console::FG_CYAN);
        
        $this->test1_BasicUpload();
        $this->test2_UploadFromUrl();
        $this->test3_UploadFromBase64();
        $this->test4_TwoPhaseAPI();
        $this->test5_FileOperations();
        $this->test6_Metadata();
        
        $this->stdout("\n=== 测试完成 ===\n", Console::FG_GREEN);
    }

    /**
     * 测试1: 基础文件上传
     */
    private function test1_BasicUpload()
    {
        $this->stdout("[测试1] 基础文件上传\n", Console::FG_YELLOW);
        
        // 创建测试文件
        $testFile = \Yii::getAlias('@runtime/test_upload.txt');
        file_put_contents($testFile, 'Hello yii2-storage! ' . date('Y-m-d H:i:s'));
        
        try {
            $fileInfo = \Yii::$app->storage->upload($testFile);
            
            $this->stdout("  ✓ 上传成功\n", Console::FG_GREEN);
            $this->stdout("    - 存储路径: {$fileInfo->path}\n");
            $this->stdout("    - SHA256: {$fileInfo->sha256}\n");
            $this->stdout("    - 大小: {$fileInfo->size} bytes\n");
            $this->stdout("    - MIME: {$fileInfo->mimeType}\n");
            $this->stdout("    - URL: {$fileInfo->url}\n\n");
            
            // 清理
            @unlink($testFile);
        } catch (\Throwable $e) {
            $this->stdout("  ✗ 失败: {$e->getMessage()}\n\n", Console::FG_RED);
        }
    }

    /**
     * 测试2: 从URL上传
     */
    private function test2_UploadFromUrl()
    {
        $this->stdout("[测试2] 从URL上传\n", Console::FG_YELLOW);
        
        // 使用一个小型测试图片URL
        $url = 'https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf';
        
        try {
            $fileInfo = \Yii::$app->storage->uploadFromUrl($url);
            
            $this->stdout("  ✓ URL上传成功\n", Console::FG_GREEN);
            $this->stdout("    - 存储路径: {$fileInfo->path}\n");
            $this->stdout("    - SHA256: {$fileInfo->sha256}\n");
            $this->stdout("    - 大小: {$fileInfo->size} bytes\n\n");
        } catch (\Throwable $e) {
            $this->stdout("  ✗ 失败: {$e->getMessage()}\n\n", Console::FG_RED);
        }
    }

    /**
     * 测试3: 从Base64上传
     */
    private function test3_UploadFromBase64()
    {
        $this->stdout("[测试3] 从Base64上传\n", Console::FG_YELLOW);
        
        // 创建一个简单的1x1 PNG图片的base64
        $base64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
        
        try {
            $fileInfo = \Yii::$app->storage->uploadFromBase64($base64, 'test_image.png');
            
            $this->stdout("  ✓ Base64上传成功\n", Console::FG_GREEN);
            $this->stdout("    - 存储路径: {$fileInfo->path}\n");
            $this->stdout("    - SHA256: {$fileInfo->sha256}\n");
            $this->stdout("    - 扩展名: {$fileInfo->extension}\n\n");
        } catch (\Throwable $e) {
            $this->stdout("  ✗ 失败: {$e->getMessage()}\n\n", Console::FG_RED);
        }
    }

    /**
     * 测试4: 两阶段API（prepare + commit）
     */
    private function test4_TwoPhaseAPI()
    {
        $this->stdout("[测试4] 两阶段API（去重场景）\n", Console::FG_YELLOW);
        
        $testFile = \Yii::getAlias('@runtime/test_twophase.txt');
        file_put_contents($testFile, 'Two-phase upload test ' . rand(1000, 9999));
        
        try {
            // 阶段1: prepare（计算哈希，不落盘）
            $prepared = \Yii::$app->storage->prepare($testFile);
            
            $this->stdout("  ✓ Prepare完成\n", Console::FG_GREEN);
            $this->stdout("    - SHA256: {$prepared->fileInfo->sha256}\n");
            $this->stdout("    - 大小: {$prepared->fileInfo->size} bytes\n");
            
            // 模拟检查数据库是否已存在
            $exists = false; // 假设不存在
            
            if (!$exists) {
                // 阶段2: commit（实际写入存储）
                $fileInfo = $prepared->commit();
                $this->stdout("  ✓ Commit完成，文件已写入存储\n", Console::FG_GREEN);
                $this->stdout("    - 存储路径: {$fileInfo->path}\n\n");
            } else {
                // 已存在，丢弃
                $prepared->discard();
                $this->stdout("  ✓ 文件已存在，已discard\n\n", Console::FG_GREEN);
            }
            
            @unlink($testFile);
        } catch (\Throwable $e) {
            $this->stdout("  ✗ 失败: {$e->getMessage()}\n\n", Console::FG_RED);
        }
    }

    /**
     * 测试5: 文件操作（exists/copy/delete）
     */
    private function test5_FileOperations()
    {
        $this->stdout("[测试5] 文件操作\n", Console::FG_YELLOW);
        
        // 先上传一个文件
        $testFile = \Yii::getAlias('@runtime/test_ops.txt');
        file_put_contents($testFile, 'File operations test');
        
        try {
            $fileInfo = \Yii::$app->storage->upload($testFile);
            $path = $fileInfo->path;
            
            // exists
            $exists = \Yii::$app->storage->exists($path);
            $this->stdout("  ✓ exists: " . ($exists ? 'true' : 'false') . "\n", Console::FG_GREEN);
            
            // copy
            $newPath = 'copied_' . basename($path);
            \Yii::$app->storage->copy($path, $newPath);
            $this->stdout("  ✓ copy: {$path} -> {$newPath}\n", Console::FG_GREEN);
            
            // delete
            \Yii::$app->storage->delete($path);
            \Yii::$app->storage->delete($newPath);
            $this->stdout("  ✓ delete: 已删除两个文件\n\n", Console::FG_GREEN);
            
            @unlink($testFile);
        } catch (\Throwable $e) {
            $this->stdout("  ✗ 失败: {$e->getMessage()}\n\n", Console::FG_RED);
        }
    }

    /**
     * 测试6: 获取文件元数据
     */
    private function test6_Metadata()
    {
        $this->stdout("[测试6] 文件元数据\n", Console::FG_YELLOW);
        
        $testFile = \Yii::getAlias('@runtime/test_meta.txt');
        file_put_contents($testFile, str_repeat('Metadata test content ', 100));
        
        try {
            $fileInfo = \Yii::$app->storage->upload($testFile);
            
            $this->stdout("  ✓ 文件信息:\n", Console::FG_GREEN);
            $this->stdout("    - 路径: {$fileInfo->path}\n");
            $this->stdout("    - 原始文件名: {$fileInfo->originalName}\n");
            $this->stdout("    - 扩展名: {$fileInfo->extension}\n");
            $this->stdout("    - MIME类型: {$fileInfo->mimeType}\n");
            $this->stdout("    - 大小: {$fileInfo->size} bytes\n");
            $this->stdout("    - MD5: {$fileInfo->md5}\n");
            $this->stdout("    - SHA1: {$fileInfo->sha1}\n");
            $this->stdout("    - SHA256: {$fileInfo->sha256}\n");
            $this->stdout("    - 上传时间: " . date('Y-m-d H:i:s', $fileInfo->uploadedAt) . "\n\n");
            
            \Yii::$app->storage->delete($fileInfo->path);
            @unlink($testFile);
        } catch (\Throwable $e) {
            $this->stdout("  ✗ 失败: {$e->getMessage()}\n\n", Console::FG_RED);
        }
    }
}
