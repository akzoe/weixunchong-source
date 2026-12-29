<?php
/**
 * admin_ip_in_same_carrier_block() 单元测试
 *
 * 背景：admin/index.php 2026-05-16 起用运营商段匹配（IPv4 /16，IPv6 /32）
 * 替代精确 IP 比较，以容忍中国移动/电信运营商 NAT 出口 IP 漂移；
 * 该判定决定是否记录后台 IP 漂移；不改变会话。
 */
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class AdminIpSubnetTest extends TestCase
{
    /**
     * admin/index.php 全文件执行会 session_start + 进入认证流；
     * 此处通过 regex 抽取 admin_ip_in_same_carrier_block 函数体 eval 加载，
     * 避免 include 副作用。
     */
    private function loadFn(): void
    {
        if (function_exists('admin_ip_in_same_carrier_block')) {
            return;
        }
        $src = file_get_contents(__DIR__ . '/../../admin/index.php');
        if (!preg_match('/function admin_ip_in_same_carrier_block\s*\([^)]*\)[^{]*\{(?:[^{}]++|\{(?:[^{}]++|\{[^{}]*\})*\})*\}/s', $src, $m)) {
            $this->fail('未在 admin/index.php 找到 admin_ip_in_same_carrier_block');
        }
        eval($m[0]);
    }

    /**
     * @dataProvider carrierBlockCases
     */
    public function testCarrierBlockComparison(string $sessionIp, string $currentIp, bool $expected): void
    {
        $this->loadFn();
        $this->assertSame($expected, admin_ip_in_same_carrier_block($sessionIp, $currentIp));
    }

    /** @return array<string,array{string,string,bool}> */
    public function carrierBlockCases(): array
    {
        return [
            'ipv4 same /16' => ['10.42.1.2', '10.42.2.3', true],
            'ipv4 different /16' => ['10.42.1.2', '10.43.1.2', false],
            'ipv6 same /32' => ['2001:db8:1::1', '2001:db8:2::1', true],
            'ipv6 different /32' => ['2001:db8::1', '2001:db9::1', false],
            'both empty' => ['', '', false],
            'invalid ip' => ['bad', '10.42.1.2', false],
            'cross family' => ['10.42.1.2', '2001:db8::1', false],
        ];
    }
}
