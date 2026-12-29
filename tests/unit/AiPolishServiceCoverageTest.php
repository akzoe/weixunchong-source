<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/tests/unit/support/subprocess.php';
require_once APP_ROOT . '/core/modules/Submission/Internal/AiPolishService.php';
require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * AiPolishService 刻画性覆盖测试。
 *
 * - DB 一律 RecordingFakeDatabase 子类（可排队 update 返回值/抛错模拟 claim 丢失）。
 * - HTTP 一律本地 loopback：`php -S` 跑 tests/fixtures/ai-polish-router.php，
 *   AI_API_BASE 指向 127.0.0.1 —— 命中 isAllowedApiUrl 的「testing + localhost +
 *   非生产」白名单分支，绝不触外网。
 * - transport_failed 经 http://127.0.0.1:1（端口恒拒绝）。
 */
final class AiPolishServiceCoverageTest extends TestCase
{
    private const ORDER_ID = 42;

    /** @var mixed */
    private $previousDb;
    /** @var mixed */
    private $previousEnv;
    private string $tmpDir = '';
    private string $capturePath = '';
    /** @var resource|null */
    private $serverProc = null;
    /** @var array<int,resource> */
    private array $serverPipes = [];
    private int $serverPort = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = wxc_test_accessible(
            (new ReflectionClass(Database::class))->getProperty('instance')
        )->getValue();
        $this->previousEnv = EnvConfig::all();

        $this->tmpDir = sys_get_temp_dir() . '/wxc_ai_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        Logger::setLogDir($this->tmpDir);
        $this->capturePath = $this->tmpDir . '/capture.jsonl';
    }

    protected function tearDown(): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDb);
        if (is_array($this->previousEnv) && $this->previousEnv !== []) {
            EnvConfig::setForTesting($this->previousEnv);
        } else {
            EnvConfig::resetForTesting();
        }
        $this->stopAiServer();
        Logger::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function aiEnv(array $overrides = []): array
    {
        return array_merge([
            'ENV' => 'testing',
            'AI_ENABLED' => true,
            'AI_API_BASE' => $this->aiUrl('success'),
            'AI_API_KEY' => 'test-ai-key',
            'AI_MODEL' => 'test-model',
            'AI_TIMEOUT' => 5,
        ], $overrides);
    }

    private function setAiEnv(array $overrides = []): void
    {
        EnvConfig::setForTesting($this->aiEnv($overrides));
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $fake);
    }

    /** @return array<string,mixed> */
    private function orderRow(array $overrides = []): array
    {
        return array_merge([
            'id' => self::ORDER_ID,
            'order_number' => 'ORD-AI-0001',
            'pay_species' => 'CAT',
            'pay_petname' => '小花',
            'pay_pettype' => '橘猫',
            'pay_petsex' => '母',
            'pay_petsize' => '小型',
            'pay_furcolor' => '橘色',
            'pay_losttime' => '2026-01-01 上午',
            'pay_lostarea' => '朝阳区',
            'pay_lostlocation' => '世纪公园南门',
            'pay_number' => '13800138000',
            'pay_content' => '胆小亲人，戴红项圈',
            'ai_polish_status' => null,
            'updated_at' => null,
        ], $overrides);
    }

    private function aiUrl(string $mode): string
    {
        if ($this->serverPort === 0) {
            $this->startAiServer();
        }
        return 'http://127.0.0.1:' . $this->serverPort
            . '/?mode=' . rawurlencode($mode)
            . '&capture=' . rawurlencode($this->capturePath);
    }

    private function aiUrlFor(string $mode): string
    {
        return $this->aiUrl($mode);
    }

    /** @return array<int,array<string,mixed>> */
    private function captures(): array
    {
        if (!is_file($this->capturePath)) {
            return [];
        }
        $lines = file($this->capturePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_values(array_map(static function (string $line): array {
            $entry = json_decode($line, true);
            return is_array($entry) ? $entry : [];
        }, $lines));
    }

    private function startAiServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->serverPort = (int) substr(strrchr($address, ':'), 1);

        $this->serverProc = proc_open(
            [wxc_test_php_cli(), '-S', '127.0.0.1:' . $this->serverPort, APP_ROOT . '/tests/fixtures/ai-polish-router.php'],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $this->tmpDir . '/srv-out.log', 'a'],
                2 => ['file', $this->tmpDir . '/srv-err.log', 'a'],
            ],
            $pipes,
            APP_ROOT
        );
        self::assertIsResource($this->serverProc, 'php -S AI fixture 启动失败');
        $this->serverPipes = $pipes;

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . $this->serverPort . '/?__ping',
            'ai-polish-php-s',
            $this->tmpDir . '/srv-err.log'
        );
        if ($error !== '') {
            self::fail($error);
        }
    }

    private function stopAiServer(): void
    {
        foreach ($this->serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->serverPipes = [];
        if (is_resource($this->serverProc)) {
            proc_terminate($this->serverProc);
            proc_close($this->serverProc);
            $this->serverProc = null;
        }
        $this->serverPort = 0;
    }

    private function logText(): string
    {
        $file = $this->tmpDir . '/default.log';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    // ------------------------------------------------------------------
    // isEnabled 矩阵
    // ------------------------------------------------------------------

    /** @dataProvider enabledFlagProvider */
    public function testIsEnabledFlagMatrix($value, bool $expected): void
    {
        EnvConfig::setForTesting(['ENV' => 'testing', 'AI_ENABLED' => $value]);
        self::assertSame($expected, AiPolishService::isEnabled());
    }

    /** @return array<string,array{0:mixed,1:bool}> */
    public static function enabledFlagProvider(): array
    {
        return [
            'bool true'   => [true, true],
            'int 1'       => [1, true],
            "string '1'"  => ['1', true],
            "string 'true'" => ['true', true],
            'bool false'  => [false, false],
            'int 0'       => [0, false],
            "string '0'"  => ['0', false],
            "string 'yes'" => ['yes', false],
            'missing'     => [null, false],
        ];
    }

    public function testPolishSkipsWhenDisabledWithoutTouchingDb(): void
    {
        EnvConfig::setForTesting(['ENV' => 'testing', 'AI_ENABLED' => false]);
        $fake = new AiPolishQueueFakeDb(null);
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame(['success' => false, 'status' => 'skipped', 'message' => 'AI disabled'], $result);
        self::assertSame([], $fake->queries);
    }

    // ------------------------------------------------------------------
    // 行状态机前置分支
    // ------------------------------------------------------------------

    public function testPolishFailsWhenOrderNotFound(): void
    {
        $this->setAiEnv();
        $this->injectDb(new AiPolishQueueFakeDb(null));

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame(['success' => false, 'status' => 'failed', 'message' => 'order not found'], $result);
    }

    public function testPolishShortCircuitsWhenAlreadyDone(): void
    {
        $this->setAiEnv();
        $fake = new AiPolishQueueFakeDb($this->orderRow(['ai_polish_status' => 'done']));
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame(['success' => true, 'status' => 'done', 'message' => 'already polished'], $result);
        self::assertSame(1, count($fake->queries));
        self::assertSame([], $fake->updates, '已 done 不得再写库');
    }

    /**
     * claim 被占（update 0 行）→ 重新读最新行 → busyResult。
     * 行提供者第一次返回原行，第二次返回指定最新行。
     */
    /** @dataProvider busyResultProvider */
    public function testPolishBusyResultMatrix(?array $latestRow, array $expected): void
    {
        $this->setAiEnv();
        $calls = 0;
        $original = $this->orderRow(['ai_polish_status' => 'pending']);
        $fake = new AiPolishQueueFakeDb(static function () use (&$calls, $original, $latestRow) {
            $calls++;
            if ($calls === 1) {
                return $original;
            }
            // Providers run during collection, potentially minutes before this read.
            // Resolve relative fixture times here so "not due" still means fresh.
            if ($latestRow !== null && is_int($latestRow['updated_at'] ?? null)) {
                $latestRow['updated_at'] = date('Y-m-d H:i:s', time() + $latestRow['updated_at']);
            }
            return $latestRow;
        });
        $fake->updateResults = [0]; // claim 失败
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame($expected, $result);
    }

    /** @return array<string,array{0:?array,1:array}> */
    public static function busyResultProvider(): array
    {
        $base = ['id' => self::ORDER_ID, 'order_number' => 'ORD-AI-0001'];
        return [
            'latest done' => [
                $base + ['ai_polish_status' => 'done', 'updated_at' => 0],
                ['success' => true, 'status' => 'done', 'message' => 'already polished'],
            ],
            'latest pending' => [
                $base + ['ai_polish_status' => 'pending', 'updated_at' => 0],
                ['success' => false, 'status' => 'in_progress', 'message' => 'AI polish already pending'],
            ],
            'failed not due' => [
                $base + ['ai_polish_status' => 'failed', 'updated_at' => 0],
                ['success' => false, 'status' => 'retry_later', 'message' => 'AI polish retry not due'],
            ],
            'failed stale → 落到 in_progress 兜底' => [
                $base + ['ai_polish_status' => 'failed', 'updated_at' => -86400],
                ['success' => false, 'status' => 'in_progress', 'message' => 'AI polish already pending'],
            ],
            'failed empty updated_at → due → in_progress' => [
                $base + ['ai_polish_status' => 'failed', 'updated_at' => ''],
                ['success' => false, 'status' => 'in_progress', 'message' => 'AI polish already pending'],
            ],
            'failed unparseable updated_at → 不到期 → retry_later' => [
                $base + ['ai_polish_status' => 'failed', 'updated_at' => 'not-a-date'],
                ['success' => false, 'status' => 'retry_later', 'message' => 'AI polish retry not due'],
            ],
            'latest missing → 原行 pending → in_progress' => [
                null,
                ['success' => false, 'status' => 'in_progress', 'message' => 'AI polish already pending'],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // claim 成功后：API 调用失败 → failed + 状态回写
    // ------------------------------------------------------------------

    public function testMissingApiConfigFailsAndMarksRowFailed(): void
    {
        $this->setAiEnv(['AI_API_BASE' => '', 'AI_API_KEY' => '', 'AI_MODEL' => '']);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame(['success' => false, 'status' => 'failed', 'message' => 'AI polish failed'], $result);
        self::assertCount(2, $fake->updates);
        // claim 写 pending、失败回写 failed，均带乐观锁租约
        self::assertSame('pending', $fake->updates[0]['data']['ai_polish_status']);
        self::assertSame('failed', $fake->updates[1]['data']['ai_polish_status']);
        self::assertSame([self::ORDER_ID, 'pending', $fake->updates[0]['data']['updated_at']], $fake->updates[1]['params']);
        self::assertStringContainsString('error=config_missing', $this->logText());
    }

    /** @dataProvider invalidApiUrlProvider */
    public function testInvalidApiUrlRejectedBeforeCurl(string $base): void
    {
        $this->setAiEnv(['AI_API_BASE' => $base]);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('error=url_invalid', $this->logText());
        self::assertSame([], $this->captures(), '非法 URL 不得发起 HTTP');
    }

    /** @return array<string,array{0:string}> */
    public static function invalidApiUrlProvider(): array
    {
        return [
            'ftp scheme'      => ['ftp://example.com/v1/chat'],
            'http remote'     => ['http://169.254.169.254/latest'],
            'http with user'  => ['http://user@127.0.0.1:1/'],
            'http with pass'  => ['http://user:pass@127.0.0.1:1/'],
            'not a url'       => ['::::'],
        ];
    }

    public function testTransportFailureMarksFailed(): void
    {
        // 127.0.0.1:1 端口恒拒绝 → curl_errno != 0 → transport_failed
        $this->setAiEnv(['AI_API_BASE' => 'http://127.0.0.1:1/unreachable']);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('error=transport_failed', $this->logText());
    }

    /** @dataProvider httpFailureProvider */
    public function testHttpErrorMapping(string $mode, string $expectedReason): void
    {
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor($mode)]);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('error=' . $expectedReason, $this->logText());
        self::assertCount(1, $this->captures());
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function httpFailureProvider(): array
    {
        return [
            '401 → auth'        => ['http_401', 'http_auth_failed'],
            '403 → auth'        => ['http_403', 'http_auth_failed'],
            '429 → rate limit'  => ['http_429', 'http_rate_limited'],
            '500 → upstream'    => ['http_500', 'http_upstream_failed'],
            '400 → rejected'    => ['http_400', 'http_rejected'],
            '302 → unexpected'  => ['http_302', 'http_unexpected'],
        ];
    }

    /** @dataProvider badResponseProvider */
    public function testMalformedResponseMapping(string $mode, string $expectedReason): void
    {
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor($mode)]);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('error=' . $expectedReason, $this->logText());
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function badResponseProvider(): array
    {
        return [
            'invalid json'      => ['invalid_json', 'response_invalid'],
            'missing choices'   => ['missing_choices', 'response_invalid'],
            'empty choices'     => ['empty_choices', 'response_invalid'],
            'null choice'       => ['null_choice', 'response_invalid'],
            'no message'        => ['no_message', 'response_invalid'],
            'numeric content'   => ['numeric_content', 'content_empty'],
            'empty content'     => ['empty_content', 'content_empty'],
        ];
    }

    // ------------------------------------------------------------------
    // 成功路径：prompt 构造 + 清洗 + done 回写
    // ------------------------------------------------------------------

    public function testSuccessfulPolishWritesSanitizedDone(): void
    {
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor('success')]);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame(['success' => true, 'status' => 'done'], $result);
        self::assertCount(2, $fake->updates);
        $done = $fake->updates[1];
        self::assertSame('润色后的寻宠文案', $done['data']['ai_polished_text']);
        self::assertSame('done', $done['data']['ai_polish_status']);
        self::assertSame([self::ORDER_ID, 'pending', $fake->updates[0]['data']['updated_at']], $done['params']);

        // prompt 构造：事实字段齐、无 openid
        $captures = $this->captures();
        self::assertCount(1, $captures);
        $payload = json_decode((string) $captures[0]['body'], true);
        self::assertSame('test-model', $payload['model']);
        self::assertSame(0.7, $payload['temperature']);
        self::assertSame(800, $payload['max_tokens']);
        self::assertSame('system', $payload['messages'][0]['role']);
        $user = $payload['messages'][1]['content'];
        foreach (['猫咪', '小花', '橘猫', '母', '小型', '橘色', '2026-01-01 上午', '朝阳区', '世纪公园南门', '13800138000', '胆小亲人'] as $fact) {
            self::assertStringContainsString($fact, $user);
        }
        self::assertStringContainsString('Bearer test-ai-key', json_encode($captures[0]['headers']));
    }

    public function testDogAndFallbackSpeciesInPrompt(): void
    {
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor('success')]);
        $row = $this->orderRow([
            'pay_species' => 'DOG',
            'pay_petname' => '',
            'pay_pettype' => null,
            'pay_content' => null,
        ]);
        $fake = new AiPolishQueueFakeDb($row);
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        AiPolishService::polishSubmission(self::ORDER_ID);

        $payload = json_decode((string) $this->captures()[0]['body'], true);
        $user = $payload['messages'][1]['content'];
        self::assertStringContainsString('狗狗', $user);
        self::assertStringContainsString('未取名', $user);
        self::assertStringContainsString('未知', $user);
        self::assertStringContainsString('（无）', $user);
    }

    public function testOtherSpeciesFallsBackToGenericPet(): void
    {
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor('success')]);
        $fake = new AiPolishQueueFakeDb($this->orderRow(['pay_species' => 'OTHER']));
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        AiPolishService::polishSubmission(self::ORDER_ID);

        $payload = json_decode((string) $this->captures()[0]['body'], true);
        self::assertStringContainsString('物种：宠物', $payload['messages'][1]['content']);
    }

    public function testSanitizeOutputStripsMarkdownAndTruncates(): void
    {
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor('sanitize')]);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame('done', $result['status']);
        $text = (string) $fake->updates[1]['data']['ai_polished_text'];
        self::assertSame(500, mb_strlen($text, 'UTF-8'), '输出必须截断到 500 字');
        self::assertStringNotContainsString('```', $text);
        self::assertStringNotContainsString('# 标题', $text);
        self::assertStringNotContainsString("\n\n\n", $text, '多余空行必须合并');
    }

    public function testSanitizedEmptyContentFailsAsContentEmpty(): void
    {
        // fixture 返回内容清洗后为空 → content_empty → failed
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor('empty_content')]);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 1];
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('error=content_empty', $this->logText());
    }

    // ------------------------------------------------------------------
    // 乐观锁丢失分支
    // ------------------------------------------------------------------

    public function testDoneWriteLosingClaimReturnsSkippedClaimLost(): void
    {
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor('success')]);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 0]; // claim 成功，done 写丢
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame(['success' => false, 'status' => 'skipped', 'message' => 'claim_lost'], $result);
        self::assertStringContainsString('claim lost before done', $this->logText());
    }

    public function testFailureWriteLosingClaimReturnsSkippedClaimLost(): void
    {
        $this->setAiEnv(['AI_API_BASE' => 'http://127.0.0.1:1/unreachable']);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 0]; // claim 成功，失败回写也丢
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame(['success' => false, 'status' => 'skipped', 'message' => 'claim_lost'], $result);
        self::assertStringContainsString('claim lost before failure', $this->logText());
    }

    public function testNonPolishThrowableInsideTryMarksUnexpectedError(): void
    {
        $this->setAiEnv(['AI_API_BASE' => $this->aiUrlFor('success')]);
        $fake = new AiPolishQueueFakeDb($this->orderRow());
        $fake->updateResults = [1, 'throw', 1]; // done 写抛错 → catch → 失败回写
        $this->injectDb($fake);

        $result = AiPolishService::polishSubmission(self::ORDER_ID);

        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('error=unexpected_error', $this->logText());
        self::assertSame('failed', $fake->updates[2]['data']['ai_polish_status']);
    }

    // ------------------------------------------------------------------
    // 租约窗口参数（反射私有方法：clamp 语义）
    // ------------------------------------------------------------------

    public function testPendingStaleSecondsClampsToRange(): void
    {
        $m = wxc_test_accessible(new ReflectionMethod(AiPolishService::class, 'pendingStaleSeconds'));

        EnvConfig::setForTesting(['AI_POLISH_PENDING_STALE_SECONDS' => 1]);
        self::assertSame(30, $m->invoke(null));

        EnvConfig::setForTesting(['AI_POLISH_PENDING_STALE_SECONDS' => 999999]);
        self::assertSame(86400, $m->invoke(null));

        EnvConfig::setForTesting([]);
        self::assertSame(900, $m->invoke(null), '默认 900s');
    }

    public function testFailedRetrySecondsClampsToRange(): void
    {
        $m = wxc_test_accessible(new ReflectionMethod(AiPolishService::class, 'failedRetrySeconds'));

        EnvConfig::setForTesting(['AI_POLISH_FAILED_RETRY_SECONDS' => -5]);
        self::assertSame(0, $m->invoke(null));

        EnvConfig::setForTesting(['AI_POLISH_FAILED_RETRY_SECONDS' => 999999]);
        self::assertSame(86400, $m->invoke(null));

        EnvConfig::setForTesting([]);
        self::assertSame(60, $m->invoke(null), '默认 60s');
    }
}

/**
 * 排队式 update 结果 fake：updateResults 按序消费，'throw' 表示抛错。
 */
final class AiPolishQueueFakeDb extends RecordingFakeDatabase
{
    /** @var array<int,int|string> */
    public array $updateResults = [];

    public function update($table, $data, $where, $whereParams = [])
    {
        parent::update($table, $data, $where, $whereParams);
        $next = $this->updateResults !== [] ? array_shift($this->updateResults) : 1;
        if ($next === 'throw') {
            throw new RuntimeException('fixture: forced update failure');
        }
        return (int) $next;
    }
}
