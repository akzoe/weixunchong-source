<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 输入校验 / 状态机 属性测试（随机生成 + 不变量断言）。
 *
 * PHP 7.4 无 QuickCheck 类库、项目禁引新依赖；用 PHPUnit data provider 批量「随机生成」
 * 用例，固定种子（self::SEED）保证失败可复现。每条断言用独立 oracle（按规格构造期望），
 * 避免"拿被测函数当预言机"的自证。覆盖不变量：
 *   1. 转义：View::e 输出不含裸 < > "，且可解码回原串（防 XSS 注入）
 *   2. 拒非法：validatePhone / validateOrderNumber / VoucherService::validateCodeFormat
 *   3. 状态机：VoucherStatus::canTransitionTo 严格等价于 TRANSITIONS 矩阵；自转移非法
 *   4. 非 wx_* 读表被 Database::validateReadSql 拦截（反射调用，纯解析、不触库）
 */
final class InputValidationPropertyTest extends TestCase
{
    private const SEED = 0x5EED;
    private const CASES = 60;

    // ============================ 1. 转义 ============================

    public static function htmlPayloadProvider(): array
    {
        mt_srand(self::SEED);
        $meta = ['<', '>', '"', "'", '&', '<script>alert(1)</script>', '"><img src=x onerror=y>', '&amp;', '<b>x</b>'];
        $words = ['你好', 'pet', '寻宠', 'abc123', ' spaced ', 'π≈3.14', 'emoji🐶', ''];
        $cases = [];
        for ($i = 0; $i < self::CASES; $i++) {
            $s = '';
            $parts = mt_rand(1, 4);
            for ($p = 0; $p < $parts; $p++) {
                $pool = mt_rand(0, 1) === 0 ? $meta : $words;
                $s .= $pool[mt_rand(0, count($pool) - 1)];
            }
            // mb_strcut 按字符边界截断：substr 会在多字节字符中间切开产生非法
            // UTF-8 数据集名，导致 JUnit XML 不可解析（Infection 初始跑批崩溃）。
            $cases['case#' . $i . '=' . mb_strcut(str_replace(["\n"], ' ', $s), 0, 24, 'UTF-8')] = [$s];
        }
        // 关键定向用例（必测）
        $cases['bare_script'] = ['<script>alert(document.cookie)</script>'];
        $cases['attr_break'] = ['" onmouseover="alert(1)'];
        return $cases;
    }

    /**
     * @dataProvider htmlPayloadProvider
     */
    public function testEscapingNeverEmitsRawHtmlAndRoundTrips(string $raw): void
    {
        $out = View::e($raw);
        self::assertStringNotContainsString('<', $out, '转义输出不得含裸 <');
        self::assertStringNotContainsString('>', $out, '转义输出不得含裸 >');
        self::assertStringNotContainsString('"', $out, '转义输出不得含裸双引号');
        self::assertStringNotContainsString('<script', $out, '转义输出不得残留 <script');
        // 不变量 B：可逆（同 flags 解码回原串），保证转义是无损编码而非丢字符
        self::assertSame(
            $raw,
            html_entity_decode(View::e($raw), ENT_QUOTES, 'UTF-8'),
            'View::e 须为可逆转义'
        );
    }

    // ============================ 2a. 手机号 ============================

    public static function phoneProvider(): array
    {
        mt_srand(self::SEED + 1);
        $cases = [];
        for ($i = 0; $i < self::CASES; $i++) {
            if (mt_rand(0, 1) === 0) {
                // 合法：1 + [3-9] + 9 位数字
                $p = '1' . mt_rand(3, 9);
                for ($d = 0; $d < 9; $d++) {
                    $p .= mt_rand(0, 9);
                }
                $cases['valid#' . $i . '=' . $p] = [$p, true];
            } else {
                // 非法：随机挑一种明确违规形态
                $bad = [
                    (string) mt_rand(10000000000, 19999999999) . '9',        // 12 位
                    '1' . mt_rand(0, 2) . '123456789',                        // 第二位 0-2
                    '0' . mt_rand(1000000000, 9999999999),                    // 以 0 开头
                    '13' . str_repeat('x', 9),                                // 含字母
                    substr((string) mt_rand(1300000000, 1999999999), 0, 10),  // 10 位
                    '',                                                       // 空
                ];
                $p = $bad[mt_rand(0, count($bad) - 1)];
                $cases['invalid#' . $i . '=' . $p] = [$p, false];
            }
        }
        return $cases;
    }

    /**
     * @dataProvider phoneProvider
     */
    public function testValidatePhoneMatchesSpec(string $phone, bool $expected): void
    {
        self::assertSame($expected, InputFilter::validatePhone($phone), '手机号校验须匹配规格 ^1[3-9]\\d{9}$');
    }

    // ============================ 2b. 订单号 ============================

    public static function orderNumberProvider(): array
    {
        mt_srand(self::SEED + 2);
        $hex = static function (int $bytes): string {
            $s = '';
            $chars = '0123456789abcdef';
            for ($i = 0; $i < $bytes * 2; $i++) {
                $s .= $chars[mt_rand(0, 15)];
            }
            return $s;
        };
        $digits = static function (int $n): string {
            $s = '';
            for ($i = 0; $i < $n; $i++) {
                $s .= mt_rand(0, 9);
            }
            return $s;
        };
        $cases = [];
        for ($i = 0; $i < self::CASES; $i++) {
            $r = mt_rand(0, 5);
            if ($r === 0) {
                $v = $digits(18);
                $cases['v18#' . $i] = [$v, true];
            } elseif ($r === 1) {
                $v = $digits(14) . $hex(4);
                $cases['v14h8#' . $i] = [$v, true];
            } elseif ($r === 2) {
                $v = $digits(14) . $hex(8);
                $cases['v14h16#' . $i] = [$v, true];
            } elseif ($r === 3) {
                $v = (mt_rand(0, 1) ? 'RF' : 'RP') . $digits(14) . $hex(4);
                $cases['vrefund#' . $i] = [$v, true];
            } elseif ($r === 4) {
                $bad = [$digits(17), $digits(19), $digits(14) . $hex(3), 'XX' . $digits(14) . $hex(4), $digits(14) . 'zzzzzzzz'];
                $v = $bad[mt_rand(0, count($bad) - 1)];
                $cases['invalid#' . $i . '=' . $v] = [$v, false];
            } else {
                $bad = ['', '../../etc', "12345678901234567890'--", '<script>', 'DROP TABLE'];
                $v = $bad[mt_rand(0, count($bad) - 1)];
                $cases['garbage#' . $i . '=' . substr($v, 0, 12)] = [$v, false];
            }
        }
        return $cases;
    }

    /**
     * @dataProvider orderNumberProvider
     */
    public function testValidateOrderNumberMatchesSpec(string $order, bool $expected): void
    {
        self::assertSame($expected, InputFilter::validateOrderNumber($order), '订单号校验须匹配规格');
    }

    // ============================ 2c. 卡券码 ============================

    public static function voucherCodeProvider(): array
    {
        mt_srand(self::SEED + 3);
        $cases = [];
        for ($i = 0; $i < 30; $i++) {
            // 合法规格构造（生产生成器由 VoucherService 集成测试通过 createVoucher 覆盖）
            $legalChars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
            $c = 'XC';
            for ($d = 0; $d < 8; $d++) {
                $c .= $legalChars[mt_rand(0, strlen($legalChars) - 1)];
            }
            $cases['spec#' . $i . '=' . $c] = [$c, true];
        }
        $bad = ['xc12345678', 'XC1234567', 'XC123456789', 'AB12345678', 'XCabcdefgh', 'XC1234-678', '', 'XC 1234567'];
        foreach ($bad as $j => $b) {
            $cases['bad#' . $j . '=' . $b] = [$b, false];
        }
        return $cases;
    }

    /**
     * @dataProvider voucherCodeProvider
     */
    public function testVoucherCodeFormatMatchesSpec(string $code, bool $expected): void
    {
        self::assertSame($expected, VoucherService::validateCodeFormat($code), '券码格式须匹配 ^XC[A-Z0-9]{8}$');
    }

    // ============================ 4. 状态机 ============================

    public static function transitionProvider(): array
    {
        $allowed = [
            'pending' => ['used', 'refunding', 'refunded', 'expired'],
            'used' => [],
            'refunding' => ['pending', 'expired', 'refunded'],
            'refunded' => [],
            'expired' => ['refunding', 'refunded'],
        ];
        $states = array_merge(array_keys($allowed), ['bogus', 'PENDING', '', 'deleted']);
        $cases = [];
        foreach ($states as $from) {
            foreach ($states as $to) {
                $cases["{$from}->{$to}"] = [$from, $to, in_array($to, $allowed[$from] ?? [], true)];
            }
        }
        return $cases;
    }

    /**
     * @dataProvider transitionProvider
     */
    public function testVoucherTransitionEqualsMatrix(string $from, string $to, bool $expected): void
    {
        self::assertSame($expected, VoucherStatus::canTransitionTo($from, $to));
        if (!$expected) {
            $this->expectException(IllegalVoucherTransition::class);
            $this->expectExceptionMessage("{$from} -> {$to}");
        }
        VoucherStatus::assertCanTransitionTo($from, $to);
    }

    // ============================ 4. 非 wx_* 读表拦截 ============================

    public static function readSqlProvider(): array
    {
        mt_srand(self::SEED + 6);
        $cases = [
            'wx_single'      => ['SELECT * FROM wx_users WHERE id = ?', false],
            'wx_where'       => ['SELECT * FROM wx_voucher WHERE voucher_code = ?', false],
            'wx_count'       => ["SELECT COUNT(*) FROM wx_pending_vouchers WHERE status = 'pending'", false],
            'wx_join'        => ['SELECT a.* FROM wx_users a JOIN wx_voucher b ON a.id = b.user_id', false],
            'no_from'        => ['SELECT 1 AS ping', false],
            'info_schema'    => ['SELECT COUNT(*) FROM information_schema.tables', false],
            'foreign_single' => ['SELECT * FROM weixunchong_users', true],
            'foreign_users'  => ['SELECT * FROM users', true],
            'chatgpt'        => ['SELECT * FROM chatgpt_secrets', true],
            'wxc_table'      => ['SELECT * FROM wxc_orders', true],
            'join_foreign'   => ['SELECT a.* FROM wx_users a JOIN secret_table b ON a.id = b.id', true],
            'comma_foreign'  => ['SELECT * FROM wx_users u, other_db_table t WHERE u.id = t.id', true],
            'comment_bypass' => ["SELECT * FROM/**/evil_table", true],
        ];
        // 随机外部表名（不以 wx_ 开头、非 information_schema）→ 必拒
        for ($i = 0; $i < 20; $i++) {
            $name = 'tbl_' . substr(md5((string) mt_rand()), 0, 6);
            $cases['randForeign#' . $i . '=' . $name] = ['SELECT * FROM ' . $name, true];
        }
        return $cases;
    }

    /**
     * @dataProvider readSqlProvider
     */
    public function testNonWxReadTableRejected(string $sql, bool $shouldReject): void
    {
        // 反射调用私有 validateReadSql：仅字符串解析 + 白名单，不触库（newInstanceWithoutConstructor 跳过 connect）
        $ref = new \ReflectionClass(Database::class);
        $db = $ref->newInstanceWithoutConstructor();
        $method = $ref->getMethod('validateReadSql');
        $method->setAccessible(true);

        $threw = false;
        try {
            $method->invoke($db, $sql);
        } catch (\InvalidArgumentException $e) {
            $threw = true;
        }
        self::assertSame($shouldReject, $threw, ($shouldReject ? '应拦截' : '应放行') . ' 读 SQL：' . $sql);
    }

    // ============================ openid 清洗 ============================

    public static function openidProvider(): array
    {
        mt_srand(self::SEED + 7);
        $cases = [];
        for ($i = 0; $i < 30; $i++) {
            $base = 'o' . substr(md5((string) mt_rand()), 0, mt_rand(20, 28));
            $inject = ['<b>' . $base . '</b>', $base . "\0evil", '<script>x</script>' . $base, str_repeat('A', 200), $base];
            $v = $inject[mt_rand(0, count($inject) - 1)];
            $cases['openid#' . $i] = [$v];
        }
        return $cases;
    }

    /**
     * @dataProvider openidProvider
     */
    public function testOpenidSanitizationStripsUnsafe(string $openid): void
    {
        $clean = InputFilter::sanitizeString($openid, 128);
        self::assertStringNotContainsString('<', $clean, 'sanitize 须去标签定界符');
        self::assertStringNotContainsString('>', $clean, 'sanitize 须去标签定界符');
        self::assertStringNotContainsString("\0", $clean, 'sanitize 须去 NULL 字节');
        self::assertLessThanOrEqual(128, mb_strlen($clean, 'UTF-8'), 'sanitize 须裁到长度上限内');
    }
}
