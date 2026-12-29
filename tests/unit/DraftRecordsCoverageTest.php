<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/DraftRecords/DraftRecords.php';

/**
 * DraftRecords 刻画性覆盖测试（补齐 DraftController*Test 未达的 normalize/preview 分支）。
 *
 * - `new DraftRecords($fake)` 构造注入，fake 仅 RecordingFakeDatabase 子类。
 * - AccountSubjectWriteGuard 需要 wx_users 活跃行 → authedFake 默认返回。
 * - save 成功后 DraftGarbageCollector::maybeTrigger(1) 必跑 → 经 Database 单例
 *   fake 记录 deleteExpiredActiveDrafts → delete:wx_drafts。
 * - preview 成功路径依赖 GD；无 GD 环境 PreviewService 抛 Error 走 catch。
 */
final class DraftRecordsCoverageTest extends TestCase
{
    private const OPENID = 'oDraftCovUser00000000000001';

    /** @var mixed */
    private $previousDb;
    /** @var mixed */
    private $previousEnv;
    private string $tmpDir = '';
    /** @var array<int,string> */
    private array $previewFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = wxc_test_accessible(
            (new ReflectionClass(Database::class))->getProperty('instance')
        )->getValue();
        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting([
            'ENV' => 'testing',
            'SITE_URL' => 'https://www.weixunchong.com',
        ]);
        $this->tmpDir = sys_get_temp_dir() . '/wxc_draft_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        Logger::setLogDir($this->tmpDir);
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
        Logger::reset();
        foreach ($this->previewFiles as $file) {
            @unlink($file);
        }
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

    /** wx_users 活跃行（lockActiveAccount 依赖），wx_drafts 默认无既有行。 */
    private function authedFake(?callable $extra = null): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($extra) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return $extra !== null ? $extra($sql) : null;
        });
    }

    private function injectSingleton(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $fake);
    }

    private function save(array $postOverrides = []): array
    {
        $petType = (string) ($postOverrides['pet_type'] ?? 'cat');
        $templateId = (string) ($postOverrides['template_id'] ?? 'default');
        $data = (string) ($postOverrides['data'] ?? '{"pet_name":"Mochi"}');
        return (new DraftRecords($this->fakeForService))->save(self::OPENID, $petType, $templateId, $data);
    }

    /** @var RecordingFakeDatabase */
    private $fakeForService;

    // ------------------------------------------------------------------
    // save() —— 顶层校验
    // ------------------------------------------------------------------

    public function testSaveRejectsInvalidPetType(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['pet_type' => 'bird']);
        self::assertFalse($result['success']);
        self::assertSame('无效的宠物类型', $result['message']);
        self::assertSame([], $this->fakeForService->calls, '校验失败不得开事务');
    }

    public function testSaveRejectsInvalidTemplate(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['template_id' => 'fancy-v2']);
        self::assertFalse($result['success']);
        self::assertSame('当前草稿模板暂不可用，请刷新页面后重试', $result['message']);
    }

    public function testSaveRejectsEmptyData(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '']);
        self::assertSame('请先填写内容再保存草稿', $result['message']);
    }

    public function testSaveRejectsOversizedData(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => str_repeat('x', 65537)]);
        self::assertSame('数据过大，请减少内容后重试', $result['message']);
    }

    public function testSaveRejectsMalformedJson(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '{broken']);
        self::assertSame('草稿内容格式有误，请刷新页面后重试', $result['message']);
    }

    public function testSaveRejectsListJsonPayload(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '["a","b"]']);
        self::assertSame('草稿内容格式有误，请刷新页面后重试', $result['message']);
    }

    public function testSaveRejectsEmptyObjectAsListArray(): void
    {
        // json_decode('{}') → [] → isListArray([]) === true → 按格式错误拒
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '{}']);
        self::assertSame('草稿内容格式有误，请刷新页面后重试', $result['message']);
    }

    public function testSaveRejectsUnknownField(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '{"pet_name":"Mochi","admin_note":"x"}']);
        self::assertSame('草稿内容包含不支持的字段，请刷新页面后重试', $result['message']);
    }

    // ------------------------------------------------------------------
    // save() —— 文本字段 normalize/validate 矩阵
    // ------------------------------------------------------------------

    public function testSaveRejectsNonScalarTextField(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '{"pet_name":["x"]}']);
        self::assertSame('草稿字段类型有误，请刷新页面后重试', $result['message']);
    }

    public function testSaveRejectsOverlongTextField(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => json_encode(['pet_name' => str_repeat('猫', 51)])]);
        self::assertSame('草稿字段内容过长，请精简后重试', $result['message']);
    }

    /** @dataProvider invalidFieldProvider */
    public function testSaveFieldValidationMatrix(string $field, $value, string $expectedMessage): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => json_encode([$field => $value])]);
        self::assertFalse($result['success']);
        self::assertSame($expectedMessage, $result['message']);
    }

    /** @return array<string,array{0:string,1:mixed,2:string}> */
    public static function invalidFieldProvider(): array
    {
        return [
            'species fish'        => ['species', 'fish', '宠物类型有误，请重新选择'],
            'gender 男'           => ['gender', '男', '宠物性别有误，请重新选择'],
            'lost_date bad fmt'   => ['lost_date', '2026/01/01', '丢失时间格式有误'],
            'contact_phone short' => ['contact_phone', '12345', '手机号格式不正确'],
            'contact_phone bad'   => ['contact_phone', '23800138000', '手机号格式不正确'],
            'plan_type bogus'     => ['plan_type', 'vip99', '工具包类型有误，请重新选择'],
        ];
    }

    /** @dataProvider validFieldProvider */
    public function testSaveFieldAcceptanceMatrix(string $field, $value): void
    {
        $fake = $this->authedFake();
        $this->fakeForService = $fake;
        $this->injectSingleton($fake);
        $result = $this->save(['data' => json_encode([$field => $value])]);
        self::assertTrue($result['success'], "field={$field} 应被接受: " . json_encode($result));
        $stored = json_decode((string) $fake->inserts[0]['data']['data'], true);
        self::assertArrayHasKey($field, $stored);
    }

    /** @return array<string,array{0:string,1:mixed}> */
    public static function validFieldProvider(): array
    {
        return [
            'species CAT 大写容忍' => ['species', 'CAT'],
            'species dog'          => ['species', 'dog'],
            'gender 公'            => ['gender', '公'],
            'gender 未知'          => ['gender', '未知'],
            'lost_date ok'         => ['lost_date', '2026-01-31'],
            'contact_phone ok'     => ['contact_phone', '13800138000'],
            'plan_type standard'   => ['plan_type', 'standard'],
        ];
    }

    public function testSaveNullFieldIsSkippedNotRejected(): void
    {
        $fake = $this->authedFake();
        $this->fakeForService = $fake;
        $this->injectSingleton($fake);
        $result = $this->save(['data' => '{"pet_name":"Mochi","breed":null}']);
        self::assertTrue($result['success']);
        $stored = json_decode((string) $fake->inserts[0]['data']['data'], true);
        self::assertArrayNotHasKey('breed', $stored, 'null 字段不得入库');
    }

    public function testSaveAllEmptyFieldsRejectedAsEmpty(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '{"pet_name":"   ","breed":""}']);
        self::assertSame('请先填写内容再保存草稿', $result['message']);
    }

    public function testSaveRejectsInvalidUtf8AtDecode(): void
    {
        // \ud800 孤代理 → PHP json_decode 直接拒（MALFORMED_UTF8）→ 格式有误。
        // 由此可证 normalize 后的 json_encode 失败分支为防御性死代码：
        // 能通过 decode 的字符串必能重编码。
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '{"pet_name":"\ud800"}']);
        self::assertFalse($result['success']);
        self::assertSame('草稿内容格式有误，请刷新页面后重试', $result['message']);
    }

    // ------------------------------------------------------------------
    // save() —— pay_photos 矩阵
    // ------------------------------------------------------------------

    public function testSaveRejectsNonArrayPhotos(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '{"pet_name":"M","pay_photos":"http://x/y.jpg"}']);
        self::assertSame('草稿照片数据有误，请重新上传', $result['message']);
    }

    public function testSaveRejectsMoreThanNinePhotos(): void
    {
        $this->fakeForService = $this->authedFake();
        $photos = array_fill(0, 10, 'https://img.weixunchong.com/a.jpg');
        $result = $this->save(['data' => json_encode(['pay_photos' => $photos])]);
        self::assertSame('草稿照片数据有误，请重新上传', $result['message']);
    }

    public function testSaveRejectsNonScalarPhotoItem(): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => '{"pet_name":"M","pay_photos":[["x"]]}']);
        self::assertSame('草稿照片数据有误，请重新上传', $result['message']);
    }

    public function testSaveSkipsBlankPhotoItems(): void
    {
        $fake = $this->authedFake();
        $this->fakeForService = $fake;
        $this->injectSingleton($fake);
        $result = $this->save(['data' => '{"pet_name":"M","pay_photos":["","  ","https://img.weixunchong.com/a.jpg"]}']);
        self::assertTrue($result['success']);
        $stored = json_decode((string) $fake->inserts[0]['data']['data'], true);
        self::assertSame(['https://img.weixunchong.com/a.jpg'], $stored['pay_photos']);
    }

    /** @dataProvider badPhotoUrlProvider */
    public function testSaveRejectsDisallowedPhotoUrl(string $url): void
    {
        $this->fakeForService = $this->authedFake();
        $result = $this->save(['data' => json_encode(['pay_photos' => [$url]])]);
        self::assertFalse($result['success']);
        self::assertSame('草稿照片链接不被允许，请重新上传', $result['message']);
    }

    /** @return array<string,array{0:string}> */
    public static function badPhotoUrlProvider(): array
    {
        return [
            'evil host'        => ['https://evil.example.com/x.jpg'],
            'ftp scheme'       => ['ftp://img.weixunchong.com/x.jpg'],
            'over 500 chars'   => ['https://img.weixunchong.com/' . str_repeat('a', 500) . '.jpg'],
            'bare relative'    => ['not-a-url'],
            'no slash relative'=> ['upload/x.jpg'],
        ];
    }

    public function testSaveAcceptsRelativeUploadPhotoUrl(): void
    {
        // '/upload/...' → Config::toAbsoluteUrl → SITE_URL 域在白名单 → 接受
        $fake = $this->authedFake();
        $this->fakeForService = $fake;
        $this->injectSingleton($fake);
        $result = $this->save(['data' => '{"pet_name":"M","pay_photos":["/upload/pic/x.jpg"]}']);
        self::assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $stored = json_decode((string) $fake->inserts[0]['data']['data'], true);
        self::assertSame(['/upload/pic/x.jpg'], $stored['pay_photos']);
    }

    // ------------------------------------------------------------------
    // save() —— agreement_confirmed 矩阵
    // ------------------------------------------------------------------

    /** @dataProvider agreementProvider */
    public function testAgreementNormalization($raw, ?bool $expected): void
    {
        $fake = $this->authedFake();
        $this->fakeForService = $fake;
        $this->injectSingleton($fake);
        $result = $this->save(['data' => json_encode(['pet_name' => 'M', 'agreement_confirmed' => $raw])]);
        if ($expected === null) {
            self::assertFalse($result['success']);
            self::assertSame('草稿字段类型有误，请刷新页面后重试', $result['message']);
            return;
        }
        self::assertTrue($result['success']);
        $stored = json_decode((string) $fake->inserts[0]['data']['data'], true);
        self::assertSame($expected, $stored['agreement_confirmed']);
    }

    /** @return array<string,array{0:mixed,1:?bool}> */
    public static function agreementProvider(): array
    {
        return [
            'bool true'   => [true, true],
            'bool false'  => [false, false],
            "string '1'"  => ['1', true],
            "string 'yes'"=> ['yes', true],
            "string 'on'" => ['on', true],
            "string 'true'" => ['TRUE', true],
            "string '0'"  => ['0', false],
            'int 1'       => [1, true],
            'array → 类型有误' => [[], null],
        ];
    }

    // ------------------------------------------------------------------
    // save() —— 事务 / GC / 失败
    // ------------------------------------------------------------------

    public function testSaveInsertsNewDraftAndTriggersGarbageCollect(): void
    {
        $fake = $this->authedFake();
        $this->fakeForService = $fake;
        $this->injectSingleton($fake);
        $fake->nextInsertId = 77;

        $result = $this->save(['data' => '{"pet_name":"Mochi","contact_phone":"13800138000"}']);

        self::assertTrue($result['success']);
        self::assertSame(77, $result['draft_id']);
        self::assertSame('wx_drafts', $fake->inserts[0]['table']);
        self::assertSame(self::OPENID, $fake->inserts[0]['data']['user_openid']);
        self::assertSame('active', $fake->inserts[0]['data']['status']);
        // maybeTrigger(1) = 1% 概率 GC：断言主序固定，GC delete 若发生必在 commit 后
        self::assertSame(['begin', 'insert:wx_drafts', 'commit'], array_slice($fake->calls, 0, 3));
        self::assertLessThanOrEqual(4, count($fake->calls));
        if (count($fake->calls) === 4) {
            self::assertSame('delete:wx_drafts', $fake->calls[3]);
        }
    }

    public function testSaveUpdatesExistingDraft(): void
    {
        $fake = $this->authedFake(static function (string $sql) {
            return strpos($sql, 'wx_drafts') !== false ? ['id' => 9] : null;
        });
        $this->fakeForService = $fake;
        $this->injectSingleton($fake);

        $result = $this->save(['data' => '{"pet_name":"M"}']);

        self::assertTrue($result['success']);
        self::assertSame(9, $result['draft_id']);
        self::assertCount(1, $fake->updates);
        self::assertSame('id = ?', $fake->updates[0]['where']);
        self::assertSame([9], $fake->updates[0]['params']);
        self::assertSame([], $fake->inserts);
    }

    public function testSaveRollsBackAndReportsFailureWhenAccountLockFails(): void
    {
        // wx_users 查无此行 → lockActiveAccount 抛 → rollback → 保存失败
        $fake = new RecordingFakeDatabase(null);
        $this->fakeForService = $fake;

        $result = $this->save(['data' => '{"pet_name":"M"}']);

        self::assertFalse($result['success']);
        self::assertSame('保存失败，请重试', $result['message']);
        self::assertSame(['begin', 'rollback'], $fake->calls);
        self::assertStringContainsString('[DraftRecords::save]', (string) file_get_contents($this->tmpDir . '/default.log'));
    }

    // ------------------------------------------------------------------
    // get()
    // ------------------------------------------------------------------

    public function testGetByIdDecodesStoredJson(): void
    {
        $fake = $this->authedFake(static function (string $sql) {
            return strpos($sql, 'wx_drafts') !== false ? [
                'id' => 5,
                'user_openid' => self::OPENID,
                'pet_type' => 'cat',
                'template_id' => 'default',
                'data' => '{"pet_name":"Mochi"}',
                'preview_image' => null,
                'status' => 'active',
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-02 00:00:00',
            ] : null;
        });

        $result = (new DraftRecords($fake))->get(self::OPENID, 5);

        self::assertTrue($result['success']);
        self::assertSame('Mochi', $result['draft']['data']['pet_name']);
        self::assertStringContainsString('WHERE id = ? AND user_openid = ?', $fake->queries[0]['sql']);
        self::assertSame([5, self::OPENID], $fake->queries[0]['params']);
    }

    public function testGetLatestActiveWhenIdNull(): void
    {
        $fake = $this->authedFake(static function (string $sql) {
            return strpos($sql, 'wx_drafts') !== false
                ? ['id' => 8, 'data' => '{}', 'status' => 'active']
                : null;
        });

        $result = (new DraftRecords($fake))->get(self::OPENID);

        self::assertTrue($result['success']);
        self::assertSame(8, $result['draft']['id']);
        self::assertSame([], $result['draft']['data'], '空 JSON 解码为 []');
        self::assertStringContainsString("status = 'active'", $fake->queries[0]['sql']);
    }

    public function testGetReturnsNotFoundWhenNoDraft(): void
    {
        $fake = $this->authedFake();

        $result = (new DraftRecords($fake))->get(self::OPENID);

        self::assertFalse($result['success']);
        self::assertSame('还没有保存的草稿', $result['message']);
    }

    // ------------------------------------------------------------------
    // preview()
    // ------------------------------------------------------------------

    public function testPreviewRejectsDraftWithoutPhotoBeforeRendering(): void
    {
        foreach ([
            '{"pet_name":"M"}',
            '{"pet_name":"M","pay_photos":[]}',
            '{"pet_name":"M","pay_photos":[""]}',
            '{"pet_name":"M","pay_photos":null,"photos":"/upload/sample.jpg"}',
            '{"pet_name":"M","photos":""}',
        ] as $json) {
            $fake = $this->authedFake(static function (string $sql) use ($json) {
                return strpos($sql, 'wx_drafts') !== false
                    ? ['id' => 3, 'data' => $json, 'status' => 'active']
                    : null;
            });

            $result = (new DraftRecords($fake))->preview(self::OPENID, 3);
            foreach ($fake->updates as $update) {
                if (isset($update['data']['preview_image'])) {
                    $this->previewFiles[] = APP_ROOT . $update['data']['preview_image'];
                }
            }

            self::assertFalse($result['success'], $json);
            self::assertSame(400, $result['status']);
            self::assertSame('请先上传宠物照片再预览', $result['message']);
            self::assertSame(['begin', 'rollback'], $fake->calls);
            self::assertSame([], $fake->updates, '无照片不得生成预览或写回 preview_image');
        }
    }

    public function testPreviewReturns404WhenDraftMissing(): void
    {
        $fake = $this->authedFake();

        $result = (new DraftRecords($fake))->preview(self::OPENID, 3);

        self::assertFalse($result['success']);
        self::assertSame(404, $result['status']);
        self::assertSame('草稿不存在', $result['message']);
        self::assertSame(['begin', 'rollback'], $fake->calls);
    }

    public function testPreviewReturns400WhenGenerateYieldsNull(): void
    {
        // draftId=0 → PreviewService::generate 早期返回 null（不触 GD）→ !$previewUrl 分支
        $fake = $this->authedFake(static function (string $sql) {
            return strpos($sql, 'wx_drafts') !== false
                ? ['id' => 0, 'data' => '{"pet_name":"M","pay_photos":["/upload/sample.jpg"]}', 'status' => 'active']
                : null;
        });

        $result = (new DraftRecords($fake))->preview(self::OPENID, 0);

        self::assertFalse($result['success']);
        self::assertSame(400, $result['status']);
        self::assertSame('预览图生成失败', $result['message']);
        self::assertSame(['begin', 'rollback'], $fake->calls);
        self::assertSame([], $fake->updates, '预览失败不得写 preview_image');
    }

    public function testPreviewSuccessWritesPreviewImageAndCommits(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('无 GD 扩展：PreviewService 抛 Error 走 catch 分支（已由 400 用例覆盖）');
        }
        $fake = $this->authedFake(static function (string $sql) {
            return strpos($sql, 'wx_drafts') !== false
                ? ['id' => 3, 'data' => '{"pet_name":"M","pay_photos":["/upload/sample.jpg"]}', 'status' => 'active']
                : null;
        });

        $result = (new DraftRecords($fake))->preview(self::OPENID, 3);

        self::assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));
        self::assertSame(200, $result['status']);
        self::assertMatchesRegularExpression('#^/upload/previews/3_\d+_[0-9a-f]+\.jpg$#', (string) $result['preview_url']);
        self::assertSame('/upload/previews/', substr($fake->updates[0]['data']['preview_image'], 0, 17));
        self::assertSame(['begin', 'update:wx_drafts', 'commit'], $fake->calls);
        $this->previewFiles[] = APP_ROOT . $result['preview_url'];
    }

    public function testPreviewUpdateMismatchFallsIntoCatch(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('无 GD 扩展：PreviewService 必抛，无法到达 update 校验');
        }
        $fake = new DraftRecordsQueueFakeDb(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return strpos($sql, 'wx_drafts') !== false
                ? ['id' => 3, 'data' => '{"pet_name":"M","pay_photos":["/upload/sample.jpg"]}', 'status' => 'active']
                : null;
        });
        $fake->updateResults = [0]; // update 影响 0 行 → RuntimeException

        $result = (new DraftRecords($fake))->preview(self::OPENID, 3);

        self::assertFalse($result['success']);
        self::assertSame(400, $result['status']);
        self::assertSame('预览图生成失败', $result['message']);
        self::assertContains('rollback', $fake->calls);
        // 生成的预览文件属孤儿，尽量清理
        foreach (glob(APP_ROOT . '/upload/previews/3_*.jpg') ?: [] as $file) {
            $this->previewFiles[] = $file;
        }
    }

    public function testPreviewAccountLockFailureRollsBack(): void
    {
        $fake = new RecordingFakeDatabase(null); // wx_users 查无 → guard 抛

        $result = (new DraftRecords($fake))->preview(self::OPENID, 3);

        self::assertFalse($result['success']);
        self::assertSame(400, $result['status']);
        self::assertSame(['begin', 'rollback'], $fake->calls);
    }
}

/** update 结果可排队（'throw' 抛错）的 fake。 */
final class DraftRecordsQueueFakeDb extends RecordingFakeDatabase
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
