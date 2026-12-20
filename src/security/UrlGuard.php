<?php

namespace zhangzhangzui\yii2storage\security;

use zhangzhangzui\yii2storage\exceptions\UploadException;

/**
 * URL 安全校验器（SSRF 防护）。
 *
 * 校验规则：
 * - 仅允许 http/https 协议（拒绝 file://、gopher://、dict:// 等）
 * - 主机解析后的所有 IP 不得命中内网/保留地址段（可配置放行）
 * - 返回已验证的 IP，供调用方通过 CURLOPT_RESOLVE 钉住，
 *   防止「校验通过后 DNS 记录被切换」的 DNS rebinding 攻击
 *
 * 使用示例：
 * ```php
 * $guard = new UrlGuard();
 * $pinnedIp = $guard->validate('https://example.com/file.jpg');
 * ```
 */
class UrlGuard
{
    /** @var bool 是否允许访问内网地址（默认禁止；仅在完全可信的内网环境开启） */
    public bool $allowPrivateNetwork = false;

    /** @var array 额外禁止的主机名（精确匹配，小写） */
    public array $blockedHosts = [];

    /**
     * 校验 URL 是否安全可下载。
     *
     * @param string $url 待校验的 URL
     * @return string 解析后的安全 IP（调用方应通过 CURLOPT_RESOLVE 钉住，防 DNS rebinding）
     * @throws UploadException URL 不安全或无法解析时抛出
     */
    public function validate(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'])) {
            throw new UploadException('Invalid URL format');
        }

        // 协议白名单先行：file:///etc/passwd 这类无 host 的 URL 也能拿到精确错误
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new UploadException("URL scheme not allowed: {$scheme} (only http/https)");
        }

        if (!isset($parts['host'])) {
            throw new UploadException('URL host is empty');
        }

        // parse_url 对 IPv6 字面量保留方括号，去掉后再校验
        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === '') {
            throw new UploadException('URL host is empty');
        }

        if (in_array($host, $this->blockedHosts, true)) {
            throw new UploadException("URL host is blocked: {$host}");
        }

        $ips = $this->resolveHost($host);
        if (empty($ips)) {
            throw new UploadException("Cannot resolve host: {$host}");
        }

        if (!$this->allowPrivateNetwork) {
            foreach ($ips as $ip) {
                if ($this->isPrivateIp($ip)) {
                    throw new UploadException(
                        "URL resolves to a private/reserved address (SSRF blocked): {$host} -> {$ip}"
                    );
                }
            }
        }

        // resolveHost() 中 A 记录在前，优先返回 IPv4（CURLOPT_RESOLVE 兼容性最好）
        return $ips[0];
    }

    /**
     * 解析主机名为 IP 列表（支持 IP 字面量、A 记录、AAAA 记录）。
     *
     * @param string $host 主机名或 IP 字面量
     * @return string[] IP 列表（IPv4 在前），解析失败返回空数组
     */
    public function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = [];

        $aRecords = gethostbynamel($host);
        if (is_array($aRecords)) {
            $ips = array_merge($ips, $aRecords);
        }

        $aaaaRecords = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaaRecords)) {
            foreach ($aaaaRecords as $record) {
                if (isset($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return $ips;
    }

    /**
     * 判断 IP 是否为内网/保留地址（IPv4 + IPv6）。
     *
     * 无法解析的 IP 一律视为不安全（fail closed）。
     *
     * @param string $ip IP 地址
     * @return bool
     */
    public function isPrivateIp(string $ip): bool
    {
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return true; // 非法 IP 一律拒绝
        }

        if (strlen($binary) === 4) {
            return $this->isPrivateIpv4($ip);
        }

        return $this->isPrivateIpv6($ip);
    }

    /**
     * IPv4 内网/保留地址段判断。
     *
     * 覆盖：0.0.0.0/8、10/8、100.64/10(CGNAT)、127/8、169.254/16(link-local，
     * 含云元数据 169.254.169.254)、172.16/12、192.0.0/24、192.0.2/24、
     * 192.168/16、198.18/15、198.51.100/24、203.0.113/24、224.0.0.0/4 及以上。
     */
    private function isPrivateIpv4(string $ip): bool
    {
        $long = ip2long($ip);
        if ($long === false) {
            return true;
        }

        $ranges = [
            ['0.0.0.0', '0.255.255.255'],
            ['10.0.0.0', '10.255.255.255'],
            ['100.64.0.0', '100.127.255.255'],
            ['127.0.0.0', '127.255.255.255'],
            ['169.254.0.0', '169.254.255.255'],
            ['172.16.0.0', '172.31.255.255'],
            ['192.0.0.0', '192.0.0.255'],
            ['192.0.2.0', '192.0.2.255'],
            ['192.168.0.0', '192.168.255.255'],
            ['198.18.0.0', '198.19.255.255'],
            ['198.51.100.0', '198.51.100.255'],
            ['203.0.113.0', '203.0.113.255'],
            ['224.0.0.0', '255.255.255.255'],
        ];

        foreach ($ranges as $range) {
            if ($long >= ip2long($range[0]) && $long <= ip2long($range[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * IPv6 内网/保留地址段判断。
     *
     * 覆盖：::(未指定)、::1(回环)、::ffff:0:0/96(IPv4 映射，递归按 v4 判断)、
     * fc00::/7(唯一本地地址)、fe80::/10(链路本地)、ff00::/8(组播)。
     */
    private function isPrivateIpv6(string $ip): bool
    {
        $lower = strtolower($ip);

        // IPv4-mapped IPv6（::ffff:127.0.0.1）→ 提取 v4 部分判断
        if (strpos($lower, '::ffff:') === 0) {
            $mapped = substr($lower, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $this->isPrivateIpv4($mapped);
            }
            return true;
        }

        // 展开为完整 8 组形式
        $binary = @inet_pton($lower);
        if ($binary === false || strlen($binary) !== 16) {
            return true;
        }
        $hex = bin2hex($binary);

        // :: 未指定地址 / ::1 回环
        if ($hex === str_repeat('0', 31) . '1' || $hex === str_repeat('0', 32)) {
            return true;
        }

        $firstWord = hexdec(substr($hex, 0, 4));

        if (($firstWord & 0xfe00) === 0xfc00) {
            return true; // fc00::/7 唯一本地地址
        }
        if (($firstWord & 0xffc0) === 0xfe80) {
            return true; // fe80::/10 链路本地
        }
        if (($firstWord & 0xff00) === 0xff00) {
            return true; // ff00::/8 组播
        }

        return false;
    }
}
