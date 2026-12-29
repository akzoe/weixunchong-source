<?php

use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/wxc_logger_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        Logger::reset();
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') as $f) {
                @unlink($f);
            }
            @rmdir($this->tmpDir);
        }
    }

    public function testChannelCreatesSeparateFiles(): void
    {
        Logger::channel('payment')->error('payment error');
        Logger::channel('voucher')->info('voucher info');

        $this->assertFileExists($this->tmpDir . '/payment.log');
        $this->assertFileExists($this->tmpDir . '/voucher.log');
    }

    public function testChannelInstanceIsCached(): void
    {
        $a = Logger::channel('payment');
        $b = Logger::channel('payment');
        $this->assertSame($a, $b, 'channel() should cache instances per name');
    }

    public function testLogLineContainsChannelLevelMessageAndRequestId(): void
    {
        Logger::channel('payment')->error('XML 解析失败');

        $content = file_get_contents($this->tmpDir . '/payment.log');
        $this->assertStringContainsString('[ERROR]', $content);
        $this->assertStringContainsString('[payment]', $content);
        $this->assertStringContainsString('XML 解析失败', $content);
        $this->assertMatchesRegularExpression('/req_id=[a-f0-9]{8}/', $content);
    }

    public function testRequestIdIsStableWithinProcess(): void
    {
        Logger::channel('payment')->error('line 1');
        Logger::channel('voucher')->error('line 2');

        $paymentContent = file_get_contents($this->tmpDir . '/payment.log');
        $voucherContent = file_get_contents($this->tmpDir . '/voucher.log');

        preg_match('/req_id=([a-f0-9]{8})/', $paymentContent, $m1);
        preg_match('/req_id=([a-f0-9]{8})/', $voucherContent, $m2);

        $this->assertNotEmpty($m1[1] ?? '');
        $this->assertSame($m1[1], $m2[1], 'request_id must be identical across channels in same process');
    }

    public function testRequestIdRegeneratesAfterReset(): void
    {
        $id1 = Logger::requestId();
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
        $id2 = Logger::requestId();
        $this->assertNotSame($id1, $id2);
    }

    public function testRequestIdIsExactly8HexChars(): void
    {
        // 注释约定 request id 为 8 位 hex（random_bytes(4)）；
        // 变长会影响日志检索与关联。
        $id = Logger::requestId();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{8}$/', $id);
    }

    public function testLogLineRequestIdIsExactly8HexChars(): void
    {
        Logger::channel('payment')->error('rid check');
        $content = file_get_contents($this->tmpDir . '/payment.log');
        $this->assertMatchesRegularExpression('/req_id=[a-f0-9]{8}(\s|$)/', $content);
    }

    public function testInterpolationCastsBoolAndNullContext(): void
    {
        // context 中的 bool/null 必须经 (string) 转换：true→'1'、false/null→''。
        Logger::channel('voucher')->info('flag={flag} empty={empty}', [
            'flag' => true,
            'empty' => null,
        ]);
        $content = file_get_contents($this->tmpDir . '/voucher.log');
        $this->assertStringContainsString('flag=1 empty=', $content);
    }

    public function testLogDirectoryIsCreatedWith0755PermsUnderZeroUmask(): void
    {
        // mkdir 权限位约定 0775；umask(0) 下可精确观察。
        $dir = $this->tmpDir . '/nested/logs';
        $old = umask(0);
        try {
            Logger::reset();
            Logger::setLogDir($dir);
            Logger::channel('perm')->info('x');
        } finally {
            umask($old);
        }
        $this->assertSame(0775, fileperms($dir) & 0777);
        // 清理嵌套目录
        @unlink($dir . '/perm.log');
        @rmdir($dir);
        @rmdir($this->tmpDir . '/nested');
    }

    public function testInterpolationReplacesScalarPlaceholders(): void
    {
        Logger::channel('voucher')->info('createVoucher 成功: code={code}, plan={plan}', [
            'code' => 'XC1234567',
            'plan' => 'standard',
        ]);
        $content = file_get_contents($this->tmpDir . '/voucher.log');
        $this->assertStringContainsString('createVoucher 成功: code=XC1234567, plan=standard', $content);
    }

    public function testInterpolationSkipsNonScalarContext(): void
    {
        Logger::channel('payment')->warning('fallback {payload}', ['payload' => ['x' => 1]]);
        $content = file_get_contents($this->tmpDir . '/payment.log');
        // 数组 context 不应被插值，占位符保持原样
        $this->assertStringContainsString('fallback {payload}', $content);
    }

    public function testAllPsr3LevelsAreAccepted(): void
    {
        $ch = Logger::channel('payment');
        $ch->emergency('emerg');
        $ch->alert('alert');
        $ch->critical('crit');
        $ch->error('err');
        $ch->warning('warn');
        $ch->notice('not');
        $ch->info('info');
        $ch->debug('dbg');

        $content = file_get_contents($this->tmpDir . '/payment.log');
        foreach (['EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR', 'WARNING', 'NOTICE', 'INFO', 'DEBUG'] as $lvl) {
            $this->assertStringContainsString('[' . $lvl . ']', $content, "missing level {$lvl}");
        }
    }
}
