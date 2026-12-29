<?php

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminCollection/AdminCollectionWorkbench.php';
require_once APP_ROOT . '/tests/unit/support/AdminCollectionWorkbenchFakeDatabase.php';

/**
 * HIGH-02 契约测试：Admin 视图 PII 遮蔽
 *
 * 防止 admin 列表视图未来回归泄露完整 user_phone / user_openid。
 *
 * 规则：
 * 1. admin 列表视图显示 PII 必须通过 ViewHelper::maskPhone() / maskOpenid()
 * 2. 禁止内联 substr() 遮蔽逻辑（难维护）
 * 3. Modal详情可使用遮蔽值，完整PII仅存于DB/日志
 */
class AdminPiiMaskingContractTest extends TestCase
{
    private const ADMIN_VIEW_DIR = __DIR__ . '/../../admin/views';

    /**
     * @test
     */
    public function admin_views_must_not_display_raw_phone_or_openid(): void
    {
        $files = $this->getPhpFiles(self::ADMIN_VIEW_DIR);
        $violations = [];

        foreach ($files as $file) {
            $content = file_get_contents($file);
            $lines = explode("\n", $content);

            foreach ($lines as $num => $line) {
                // 跳过注释行
                if (preg_match('/^\s*\/\/|^\s*\*|^\s*\/\*/', $line)) {
                    continue;
                }

                // 检测直接输出 user_phone/user_openid 而未遮蔽
                if (preg_match('/htmlspecialchars\s*\(\s*\$\w+\[[\'"](user_phone|user_openid)[\'"]\]/', $line)) {
                    $violations[] = sprintf(
                        "%s:%d - Raw PII output detected: %s",
                        basename($file),
                        $num + 1,
                        trim($line)
                    );
                }

                // 检测内联 substr() 遮蔽（应使用 ViewHelper）
                if (preg_match('/(user_phone|user_openid).*substr\s*\(/', $line) &&
                    strpos($line, 'ViewHelper::') === false) {
                    $violations[] = sprintf(
                        "%s:%d - Inline masking detected, use ViewHelper instead: %s",
                        basename($file),
                        $num + 1,
                        trim($line)
                    );
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Admin PII masking violations:\n" . implode("\n", $violations)
        );
    }

    /**
     * @test
     */
    public function order_collection_projection_masks_pii_and_keeps_action_payload_safe(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([[
            'id' => 7,
            'voucher_code' => 'VX-7',
            'price' => '12.50',
            'status' => 'pending',
            'user_phone' => '13812345678',
            'user_openid' => 'oMbcT5wxAbCdEfGhIjKlMnOpQr3d',
            'plan_type' => 'standard',
            'payment_channel' => 'wechat',
            'purchase_time' => '2026-07-21 10:00:00',
        ]], 1);
        $row = (new AdminCollectionWorkbench($db))->orders([], 20)['rows'][0];

        self::assertSame('138****5678 · 已绑定', $row['fields']['user']);
        self::assertSame('138****5678', $row['action_payload']['user']);
        self::assertArrayNotHasKey('user_phone', $row['action_payload']);
        self::assertArrayNotHasKey('user_openid', $row['action_payload']);
        self::assertSame($row['action_payload'], $row['decision']['safe_payload']);
    }

    /**
     * @test
     */
    public function refund_view_must_not_query_or_display_pii(): void
    {
        $file = self::ADMIN_VIEW_DIR . '/refund/index.php';
        $this->assertFileExists($file);

        $content = file_get_contents($file);

        // refund 视图不应查询或显示 user_phone/user_openid（按卡券码检索）
        $this->assertStringNotContainsString('user_phone', $content);
        $this->assertStringNotContainsString('user_openid', $content);
    }

    /**
     * @test
     */
    public function viewhelper_class_must_exist_and_be_usable(): void
    {
        $helperFile = __DIR__ . '/../../core/helper/ViewHelper.php';
        $this->assertFileExists($helperFile, 'ViewHelper.php must exist');

        require_once $helperFile;
        $this->assertTrue(class_exists('ViewHelper'), 'ViewHelper class must be defined');

        // 验证方法存在
        $this->assertTrue(
            method_exists('ViewHelper', 'maskPhone'),
            'ViewHelper::maskPhone() method must exist'
        );
        $this->assertTrue(
            method_exists('ViewHelper', 'maskOpenid'),
            'ViewHelper::maskOpenid() method must exist'
        );

        // 验证方法签名（static）
        $reflectionPhone = wxc_test_accessible(new ReflectionMethod('ViewHelper', 'maskPhone'));
        $this->assertTrue(
            $reflectionPhone->isStatic(),
            'ViewHelper::maskPhone() must be static'
        );

        $reflectionOpenid = wxc_test_accessible(new ReflectionMethod('ViewHelper', 'maskOpenid'));
        $this->assertTrue(
            $reflectionOpenid->isStatic(),
            'ViewHelper::maskOpenid() must be static'
        );
    }

    /**
     * @test
     */
    public function viewhelper_masking_output_format_meets_requirements(): void
    {
        require_once __DIR__ . '/../../core/helper/ViewHelper.php';

        // 手机号：138****5678 格式
        $maskedPhone = ViewHelper::maskPhone('13812345678');
        $this->assertMatchesRegularExpression(
            '/^\d{3}\*{4}\d{4}$/',
            $maskedPhone,
            'Masked phone must match format: 138****5678'
        );

        // OpenID：oMbcT5wx...Ab3d 格式（至少16位）
        $maskedOpenid = ViewHelper::maskOpenid('oMbcT5wxAbCdEfGhIjKlMnOpQr3d');
        $this->assertMatchesRegularExpression(
            '/^.{8}\.\.\..{4}$/',
            $maskedOpenid,
            'Masked openid must match format: first8...last4'
        );
        $this->assertStringStartsWith('oMbcT5wx', $maskedOpenid);
        $this->assertStringEndsWith('Qr3d', $maskedOpenid);
    }

    /** @return list<string> */
    private function getPhpFiles(string $dir): array
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $files = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

}
