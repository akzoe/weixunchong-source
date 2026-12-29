<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * 公开寻宠页 PII 泄露守护契约（2026-06-30 controller 审查盲区补缺）。
 *
 * PublicPoster 为 /page/{order}.html、/haibao/a4|phone 提供 public-by-design 数据：
 * 无 OAuth、任何人可访问。其 load() 查询 wx_submitted_info，列白名单必须
 * 严格——绝不可 SELECT 机主真名 pay_name、身份 openid、支付凭证（wx_transaction_id /
 * wx_refund_id / out_trade_no 等）。pay_number（联系电话）是寻宠必需，不在禁列。
 *
 * 既有 PosterControllerTest（integration）只断言响应「包含」宠物信息，从不断言「不含」
 * pay_name/openid——seedOrder 明明插了 pay_name='测试用户' 与 openid 却无人守护。本
 * 契约从 SQL 源头钉死：公开页查询不取 PII 列，杜绝未来有人为「显示机主名字」而加列泄露。
 */
final class PosterPublicPagePiiContractTest extends TestCase
{
    /** 公开页 SQL 绝不可 SELECT 的敏感列（真名 / 身份 / 支付凭证 / 支付明细）。 */
    private const FORBIDDEN_PUBLIC_COLUMNS = [
        'pay_name',
        'openid',
        'wx_transaction_id',
        'wx_refund_id',
        'out_trade_no',
        'claim_token_hash',
        'phone_bound_openid',
        // H-04（2026-07-03）：支付明细列从源头钉死——公开页白名单最小必需，
        // 任何人往 prepareData/视图加一行都不得把支付金额/时间带上公开页。
        'pay_plan',
        'pay_time',
        // G14（2026-07-03 手机海报整改）：H-04 已从 SELECT 移除但清单未钉的防回潮项。
        // trade_state 仅允许出现在 WHERE 条件（检测器只扫 SELECT 子句）。
        'submit_time',
        'trade_state',
    ];

    /** 提取 wx_submitted_info 查询的 SELECT 选择子句（SELECT 与 FROM 之间）。 */
    private static function extractSelectClause(string $sql): string
    {
        if (preg_match('/SELECT\s+(.*?)\s+FROM\s+wx_submitted_info/is', $sql, $m)) {
            return $m[1];
        }
        return '';
    }

    /** @return string[] 选择子句中命中的禁列 */
    private static function findForbiddenColumns(string $selectClause): array
    {
        $hits = [];
        foreach (self::FORBIDDEN_PUBLIC_COLUMNS as $col) {
            if (preg_match('/\b' . preg_quote($col, '/') . '\b/i', $selectClause) === 1) {
                $hits[] = $col;
            }
        }
        return $hits;
    }

    private static function assertPublicQuery(array $query, string $columns): void
    {
        self::assertSame(['1234567890'], $query['params']);
        self::assertSame(
            "SELECT {$columns} FROM wx_submitted_info WHERE order_number = ?"
            . " AND trade_state = 'SUCCESS' AND order_state = 'USING'"
            . ' AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d'
            . ' WHERE d.out_trade_no = wx_submitted_info.order_number COLLATE utf8mb4_unicode_ci) LIMIT 1',
            preg_replace('/\s+/', ' ', trim($query['sql']))
        );
    }

    public function testPublicPosterSqlSelectsNoPiiColumns(): void
    {
        $db = new RecordingFakeDatabase();
        wxc_test_database_instance_property()->setValue(null, $db);
        (new PublicPoster())->load('1234567890');
        self::assertCount(1, $db->queries);
        $select = self::extractSelectClause($db->queries[0]['sql']);

        self::assertNotSame('', $select, '应能定位 PublicPoster 公开页 SELECT 子句');
        self::assertStringContainsString('pay_number', $select, '公开页应保留 pay_number（寻宠联系电话）作为对照');
        self::assertSame(
            [],
            self::findForbiddenColumns($select),
            '公开寻宠页 SQL 不得 SELECT 敏感列（机主真名 / openid / 支付凭证泄露）'
        );
        self::assertPublicQuery($db->queries[0],
            'order_number, pay_species, pay_petname, pay_pettype, pay_petsex, pay_petsize, pay_furcolor,'
            . ' pay_losttime, pay_lostarea, pay_lostlocation, pay_number, pay_content, pay_photos, ai_polished_text');
    }

    public function testPhotoSelectsOnlyPayPhotosBeforeAndAfterRead(): void
    {
        $photos = '["/app/assets/img/logo.png"]';
        $db = new RecordingFakeDatabase(['pay_photos' => $photos]);
        wxc_test_database_instance_property()->setValue(null, $db);
        $queriesAtRead = null;
        $poster = new PublicPoster(null, static function () use ($db, &$queriesAtRead): array {
            $queriesAtRead = count($db->queries);
            return ['content' => 'synthetic-raster', 'content_type' => 'image/png'];
        });

        $photo = $poster->loadPhoto('1234567890', 0, hash('sha256', $photos));
        self::assertSame('photo', $photo['kind']);
        self::assertSame(1, $queriesAtRead);
        self::assertCount(2, $db->queries);
        foreach ($db->queries as $query) {
            self::assertPublicQuery($query, 'pay_photos');
        }
    }

    public function testContractDetectorCatchesPiiLeak(): void
    {
        // meta：证明检测器非空洞——含 pay_name/openid 的泄露样本必须被报出违规列。
        $leaky = self::extractSelectClause(
            "SELECT order_number, pay_name, openid, pay_species FROM wx_submitted_info WHERE order_number = ?"
        );
        self::assertSame(['pay_name', 'openid'], self::findForbiddenColumns($leaky));

        // G14 扩展项同样必须被报出（submit_time/trade_state 回潮检测非空洞）。
        $leakyExtended = self::extractSelectClause(
            "SELECT order_number, submit_time, trade_state FROM wx_submitted_info WHERE order_number = ?"
        );
        self::assertSame(['submit_time', 'trade_state'], self::findForbiddenColumns($leakyExtended));
    }

    /**
     * 视图层第二道防线：四个公开视图源码禁止引用敏感/支付明细字段名。
     * SQL 白名单守 SELECT，本守卫守「即使未来 SELECT 放宽，视图也无消费路径」。
     */
    public function testPublicViewsNeverReferencePiiOrPaymentFields(): void
    {
        $views = [
            'views/pages/poster/page.php',
            'views/pages/poster/a4.php',
            'views/pages/poster/phone.php',
            'views/pages/wxpreview/show.php',
        ];
        // G14 扩展：支付凭证/机主手机号内部字段 token 一并禁入视图输出面
        $forbidden = ['pay_name', 'openid', 'pay_plan', 'submit_time', 'pay_time', 'trade_state', 'transaction_id', 'refund_id', 'user_phone'];

        foreach ($views as $rel) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
            self::assertNotSame('', $source, $rel . ' 应存在');
            foreach ($forbidden as $needle) {
                self::assertStringNotContainsString($needle, $source, "{$rel} 不得引用 {$needle}（公开页 PII/支付明细零消费）");
            }
            self::assertStringNotContainsString('$row', $source, "{$rel} 不得绕过 prepareData 直取行数据");
        }
    }

    /**
     * G14：非法/不存在 order 的公开页降级契约。
     * 非法格式与退款单号（RF/RP 前缀）在查库之前即拒；查无订单渲染 404 错误视图（无白页/无异常）。
     */
    public function testPublicPosterDegradesInvalidOrRefundOrderNumbersBeforeQuery(): void
    {
        require_once dirname(__DIR__, 2) . '/core/modules/PublicPoster/PublicPoster.php';
        $loads = 0;
        $poster = new PublicPoster(static function (string $orderNumber) use (&$loads): ?array {
            $loads++;
            return [
                'order_number' => $orderNumber,
                'pay_species' => 'CAT',
                'pay_losttime' => '2026-08-01',
                'pay_lostarea' => '北京市',
                'pay_lostlocation' => '',
            ];
        });

        foreach (['', 'not-an-order', '../../etc/passwd', 'RF20260703000000abcdef', 'rp20260703000000abcdef'] as $bad) {
            self::assertNull($poster->load($bad), "非法/退款单号「{$bad}」必须在查库前拒绝");
        }
        self::assertIsArray($poster->load('20260604000000abcdef05'), '合法公开单号应放行');
        self::assertSame(1, $loads, '非法/退款单号不得进入行加载器');

        $controller = (string) file_get_contents(dirname(__DIR__, 2) . '/controllers/PosterController.php');
        self::assertStringNotContainsString('SELECT order_number', $controller);
        self::assertStringNotContainsString('function isPublicOrderNumber', $controller);
        self::assertMatchesRegularExpression(
            '/function notFound\(\).*?views\/error\/404\.php.*?->html\(\$html, 404\)/s',
            $controller,
            '查无订单须渲染 404 错误视图降级（不得白页）'
        );
    }

    /**
     * G14：手机海报竖版长图保存契约。
     * 4:5 主图框 + 480px 卡纸舞台 + sticky 长截屏保存引导 + viewport meta，
     * 是「保存本页并转发朋友圈」这一核心动线的结构前提，不得回潮。
     */
    public function testPhonePosterKeepsPortraitShareStructure(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/poster/phone.php');

        self::assertStringContainsString('aspect-ratio:4/5', $view, '主图框须锁 4:5 竖版比例');
        self::assertStringContainsString('max-width:480px', $view, '卡纸舞台须锁 480px 分享宽度');
        self::assertDoesNotMatchRegularExpression('/\.ph-tip\{[^}]*position:sticky/s', $view, '保存引导不得覆盖长截图正文');
        self::assertStringContainsString('长截屏', $view, '须有长截屏引导文案');
        self::assertStringContainsString('data-photo-error', $view, '图片请求失败须有持久错误状态');
        self::assertStringContainsString('poster-photo-recovery.js', $view, '手机海报须接线图片恢复脚本');
        self::assertStringNotContainsString('长按图片保存', $view, 'HTML 页面未生成单张图片，不得承诺不存在的长按图片保存能力');
        self::assertStringContainsString('name="viewport" content="width=device-width,initial-scale=1"', $view);
        self::assertStringContainsString('name="robots" content="noindex,nofollow"', $view, '公开海报不进搜索索引');
    }

    /**
     * 五秒可读结构契约（2026-07-03 整改结果钉死）：
     * 首屏顺序 = 绿头(急寻+地点加粗) → 照片 → 电话主 CTA → 信息列表；
     * sticky topbar「拨打」tel 链接全程兜底。
     */
    public function testPublicPageKeepsFiveSecondReadableStructure(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/poster/page.php');

        self::assertStringNotContainsString('订单号：', $view, '公开页不得额外展示内部订单标识');
        self::assertStringNotContainsString('该订单暂未提供照片', $view, '公开状态文案不得暴露内部订单语境');
        self::assertStringContainsString('本页暂无可用照片', $view);
        self::assertStringContainsString('走失于 <b>', $view, '绿头须加粗走失地点');
        self::assertStringNotContainsString('View::e($district) ?> · 走失于', $view, '首句不得重复区县');
        self::assertStringContainsString('class="f-black" href="tel:', $view, 'topbar 拨打兜底须常驻');

        $ctaPos = strpos($view, 'class="poster-cta"');
        $infoPos = strpos($view, 'class="poster-info');
        $msgPos = strpos($view, '主人留言');
        self::assertNotFalse($ctaPos, '电话主 CTA 块须存在');
        self::assertNotFalse($infoPos, '信息列表须存在');
        self::assertNotFalse($msgPos);
        self::assertLessThan($infoPos, $ctaPos, '电话主 CTA 必须先于信息列表（五秒可读不得回潮到页底）');
        self::assertLessThan($msgPos, $ctaPos, '电话主 CTA 必须先于主人留言');
    }
}
