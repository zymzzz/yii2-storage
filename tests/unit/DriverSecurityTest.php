<?php

/**
 * 驱动调试输出安全测试（S8）。
 *
 * 验证 __debugInfo() 屏蔽敏感凭据：var_dump/print_r/日志序列化
 * 不会泄漏 secretId/secretKey/FTP 密码。
 */

namespace zhangzhangzui\yii2storage\tests\unit;

use PHPUnit\Framework\TestCase;
use zhangzhangzui\yii2storage\drivers\FtpDriver;
use zhangzhangzui\yii2storage\tests\mock\SuccessDriver;

class DriverSecurityTest extends TestCase
{
    public function testDebugInfoMasksCloudCredentials(): void
    {
        $driver = new SuccessDriver([
            'secretId' => 'AKIDsuperSecret123',
            'secretKey' => 'SKsuperSecret456',
            'domain' => 'http://ok.local',
            'name' => 'ok',
        ]);

        ob_start();
        var_dump($driver);
        $dump = ob_get_clean();

        $this->assertStringNotContainsString('AKIDsuperSecret123', $dump, 'secretId 不得出现在调试输出');
        $this->assertStringNotContainsString('SKsuperSecret456', $dump, 'secretKey 不得出现在调试输出');
        $this->assertStringContainsString('******', $dump);
    }

    public function testDebugInfoMasksFtpPassword(): void
    {
        $driver = new FtpDriver([
            'host' => 'ftp.example.com',
            'username' => 'deploy',
            'password' => 'FtpPass789!',
            'name' => 'ftp',
        ]);

        ob_start();
        var_dump($driver);
        $dump = ob_get_clean();

        $this->assertStringNotContainsString('FtpPass789!', $dump, 'FTP 密码不得出现在调试输出');
        $this->assertStringContainsString('******', $dump);
        $this->assertStringContainsString('deploy', $dump, '用户名非敏感，保留便于排查');
    }

    public function testDebugInfoEmptySecretsNotMasked(): void
    {
        $driver = new SuccessDriver(['domain' => 'http://ok.local', 'name' => 'ok']);

        $info = $driver->__debugInfo();

        $this->assertSame('', $info['secretId'], '空凭据无需掩码');
        $this->assertArrayNotHasKey('_httpClient', $info, '内部 HTTP 客户端不应暴露');
    }
}
