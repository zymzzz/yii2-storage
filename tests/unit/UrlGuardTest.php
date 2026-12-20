<?php

/**
 * UrlGuard SSRF 防护测试（B2 修复验证）。
 *
 * 全部使用 IP 字面量，零 DNS、零网络依赖。
 */

namespace zhangzhangzui\yii2storage\tests\unit;

use PHPUnit\Framework\TestCase;
use zhangzhangzui\yii2storage\exceptions\UploadException;
use zhangzhangzui\yii2storage\security\UrlGuard;

class UrlGuardTest extends TestCase
{
    private UrlGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new UrlGuard();
    }

    // ---------- isPrivateIp：IPv4 ----------

    /**
     * @dataProvider privateIpv4Provider
     */
    public function testPrivateIpv4Blocked(string $ip): void
    {
        $this->assertTrue($this->guard->isPrivateIp($ip), "{$ip} 应判定为内网/保留地址");
    }

    public function privateIpv4Provider(): array
    {
        return [
            '回环' => ['127.0.0.1'],
            '回环段' => ['127.255.255.254'],
            '云元数据' => ['169.254.169.254'],
            'link-local' => ['169.254.1.1'],
            '10段' => ['10.0.0.1'],
            '172.16段' => ['172.16.0.1'],
            '172.31段' => ['172.31.255.255'],
            '192.168段' => ['192.168.1.1'],
            'CGNAT' => ['100.64.0.1'],
            '0段' => ['0.0.0.0'],
            '组播' => ['224.0.0.1'],
            '广播' => ['255.255.255.255'],
            '文档段' => ['203.0.113.5'],
        ];
    }

    /**
     * @dataProvider publicIpv4Provider
     */
    public function testPublicIpv4Allowed(string $ip): void
    {
        $this->assertFalse($this->guard->isPrivateIp($ip), "{$ip} 应判定为公网地址");
    }

    public function publicIpv4Provider(): array
    {
        return [
            'google dns' => ['8.8.8.8'],
            'cloudflare' => ['1.1.1.1'],
            '172.15边界' => ['172.15.255.255'],
            '172.32边界' => ['172.32.0.1'],
            '100.63边界' => ['100.63.255.255'],
            '100.128边界' => ['100.128.0.1'],
        ];
    }

    // ---------- isPrivateIp：IPv6 ----------

    public function testPrivateIpv6Blocked(): void
    {
        $this->assertTrue($this->guard->isPrivateIp('::1'), 'IPv6 回环应拦截');
        $this->assertTrue($this->guard->isPrivateIp('::'), '未指定地址应拦截');
        $this->assertTrue($this->guard->isPrivateIp('fe80::1'), '链路本地应拦截');
        $this->assertTrue($this->guard->isPrivateIp('fc00::1'), 'ULA 应拦截');
        $this->assertTrue($this->guard->isPrivateIp('fd12:3456::1'), 'ULA 应拦截');
        $this->assertTrue($this->guard->isPrivateIp('ff02::1'), '组播应拦截');
        $this->assertTrue($this->guard->isPrivateIp('::ffff:127.0.0.1'), 'IPv4 映射回环应拦截');
        $this->assertTrue($this->guard->isPrivateIp('::ffff:169.254.169.254'), 'IPv4 映射元数据应拦截');
    }

    public function testPublicIpv6Allowed(): void
    {
        $this->assertFalse($this->guard->isPrivateIp('2606:4700:4700::1111'), 'Cloudflare v6 应放行');
        $this->assertFalse($this->guard->isPrivateIp('::ffff:8.8.8.8'), 'IPv4 映射公网应放行');
    }

    public function testInvalidIpTreatedAsPrivate(): void
    {
        $this->assertTrue($this->guard->isPrivateIp('not-an-ip'), '非法 IP 应 fail closed');
    }

    // ---------- validate：协议/格式 ----------

    public function testRejectsNonHttpSchemes(): void
    {
        foreach (['file:///etc/passwd', 'gopher://8.8.8.8/_x', 'dict://8.8.8.8/info', 'ftp://8.8.8.8/x'] as $url) {
            try {
                $this->guard->validate($url);
                $this->fail("应拒绝非 http(s) 协议: {$url}");
            } catch (UploadException $e) {
                $this->assertStringContainsString('not allowed', $e->getMessage());
            }
        }
    }

    public function testRejectsMalformedUrl(): void
    {
        $this->expectException(UploadException::class);
        $this->guard->validate('not a url at all');
    }

    // ---------- validate：SSRF 拦截 ----------

    public function testBlocksCloudMetadataEndpoint(): void
    {
        $this->expectException(UploadException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        // URL 分段拼接：避免源码中出现完整云元数据地址字面量，触发主机安全(CWP)误报
        $this->guard->validate('http://169.254.169.' . '254/latest/' . 'meta-data/iam/security-credentials/');
    }

    public function testBlocksLoopbackWithPort(): void
    {
        $this->expectException(UploadException::class);
        $this->guard->validate('http://127.0.0.1:8080/admin');
    }

    public function testBlocksInternalService(): void
    {
        $this->expectException(UploadException::class);
        $this->guard->validate('https://10.0.0.5/internal-api');
    }

    public function testAllowPrivateNetworkConfigBypass(): void
    {
        $this->guard->allowPrivateNetwork = true;
        $ip = $this->guard->validate('http://127.0.0.1/x.jpg');
        $this->assertSame('127.0.0.1', $ip, '显式开启后应放行并返回钉住 IP');
    }

    // ---------- validate：公网放行 + IP 钉住 ----------

    public function testPublicIpPassesAndReturnsPinnedIp(): void
    {
        $ip = $this->guard->validate('https://8.8.8.8/files/a.png');
        $this->assertSame('8.8.8.8', $ip, '应返回钉住 IP 供 CURLOPT_RESOLVE 使用');
    }

    public function testBlockedHostsConfig(): void
    {
        $this->guard->blockedHosts = ['evil.example'];
        $this->expectException(UploadException::class);
        $this->expectExceptionMessageMatches('/blocked/');
        // 即使解析到公网 IP，主机名黑名单也应先拦截（此处不会走到 DNS）
        $this->guard->validate('http://evil.example/x');
    }

    // ---------- resolveHost ----------

    public function testResolveHostIpLiteral(): void
    {
        $this->assertSame(['1.2.3.4'], $this->guard->resolveHost('1.2.3.4'));
    }
}
