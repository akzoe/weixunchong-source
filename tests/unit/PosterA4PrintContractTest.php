<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A4 打印海报排版与降级契约（2026-07-03 A4 页面组整改强化）。
 *
 *   1. 打印关键量：@page A4 portrait + 10mm、纸面 210/297mm、print-color-adjust exact
 *      （黑底通栏打印不丢）、区块避割、屏幕工具条打印隐藏、print 态单页收纳段——
 *      这些量此前只有截图/人眼验收，任何 CSS 手滑回归都无守卫。
 *   2. 非法/不存在 order 降级：isPublicOrderNumber 穷举（格式门 + RF/RP 退款单前缀拒）。
 *   3. 视图输出面：a4.php 仅消费 prepareData 白名单变量，不得直接触摸 $row/PII 字段。
 */
final class PosterA4PrintContractTest extends TestCase
{
    private const APP_ROOT = __DIR__ . '/../..';

    public function testA4PrintCriticalMetricsArePinned(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/poster/a4.php');

        self::assertMatchesRegularExpression(
            '/@page\s*\{\s*size:\s*A4 portrait;\s*margin:\s*10mm;\s*\}/',
            $view,
            '@page 须钉 A4 portrait + 10mm 边距（打印安全边距）'
        );
        self::assertMatchesRegularExpression(
            '/\.a4-sheet\s*\{[^}]*width:\s*210mm;\s*min-height:\s*297mm/s',
            $view,
            '纸面须为 A4 物理尺寸 210×297mm'
        );
        self::assertStringContainsString('print-color-adjust: exact', $view, '黑底通栏/朱红块打印不得被浏览器丢弃背景');
        self::assertMatchesRegularExpression(
            '/@media print\s*\{[\s\S]*\.a4-toolbar\s*\{\s*display:\s*none/',
            $view,
            '屏幕工具条打印必须隐藏'
        );
        self::assertMatchesRegularExpression(
            '/break-inside:\s*avoid;\s*page-break-inside:\s*avoid/',
            $view,
            '关键区块须声明避割（标题/照片/电话不得被打印机切到第二页）'
        );
        // 标准版以 148mm 主栅格充分利用纸面；照片完整填充轨道，极端长内容另走 dense 收纳。
        self::assertMatchesRegularExpression(
            '/@media print[\s\S]*\.a4-grid\s*\{[^}]*height:\s*148mm/',
            $view,
            '标准打印态核心栅格须充分利用 A4 空间，极端长内容由 dense 版式负责收纳'
        );
        self::assertMatchesRegularExpression(
            '/@media print[\s\S]*\.a4-photo\s*\{\s*height:\s*auto/',
            $view,
            '主照片须填满主栅格的剩余高度，并为补充照片保留弹性空间'
        );
        self::assertMatchesRegularExpression(
            '/@media print[\s\S]*\.a4-qr__code\s*\{\s*width:\s*40mm;\s*height:\s*40mm/',
            $view,
            '标准打印态二维码须保持适合线下扫码的物理尺寸'
        );
        self::assertMatchesRegularExpression(
            '/@media print[\s\S]*\.a4-priority__contact \.a4-cta__phone\s*\{\s*font-size:\s*19pt/',
            $view,
            'print 态电话须钉住真实生效的 19pt 可读字号，不得被隐藏的低优先级规则误导'
        );
        self::assertMatchesRegularExpression(
            '/\.a4-sheet--dense \.a4-where__value\s*\{\s*font-size:\s*10\.5pt;\s*line-height:\s*1\.2;\s*\}/',
            $view,
            '极端长地点仍须保持可读字号，同时由 dense 版式完整收纳'
        );
    }

    public function testPublicOrderNumberGateIsExhaustive(): void
    {
        require_once self::APP_ROOT . '/core/modules/PublicPoster/PublicPoster.php';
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
        $gate = fn(string $n): bool => $poster->load($n) !== null;

        self::assertTrue($gate('20260604000000abcdef0123456789'), '14 位时间戳 + 16 hex 合法订单号须放行');
        self::assertTrue($gate('20260604000000abcdef01'), '历史 8 hex 订单号须兼容放行');

        foreach ([
            '' => '空串',
            'RF20260604000000abcdef01' => 'RF 退款单号（支付细节，不得当公开页 key）',
            'rf20260604000000abcdef01' => 'rf 小写前缀',
            'RP20260604000000abcdef01' => 'RP 前缀',
            "20260604000000abcdef01'--" => 'SQL 注入样本',
            '../../etc/passwd' => '路径穿越样本',
            'XCABCD2345' => '卡券码不是订单号',
        ] as $bad => $why) {
            self::assertFalse($gate((string) $bad), "{$why}（{$bad}）必须被公开页格式门拒绝");
        }
        self::assertSame(2, $loads, '非法公开 key 必须在调用行加载器前被拒绝');
    }

    public function testA4ViewOnlyConsumesPreparedWhitelistVariables(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/poster/a4.php');

        // 视图只许消费 prepareData 白名单变量；直接触摸 $row / pay_* 原始列即绕过脱敏层
        self::assertStringNotContainsString('$row[', $view, 'a4 视图不得直接触摸数据行');
        foreach (['pay_name', 'openid', 'pay_plan', 'pay_time', 'trade_state'] as $raw) {
            self::assertStringNotContainsString($raw, $view, "a4 视图不得引用原始列 {$raw}");
        }
        // 联系电话须经 prepareData 的 sanitizePhone 白名单变量输出
        self::assertStringContainsString('View::e($contactPhone)', $view, '电话须经清洗后的白名单变量输出');
    }

    public function testA4PageProvidesOperablePrintReturnCallAndPhotoRecovery(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/poster/a4.php');

        self::assertStringContainsString('id="printPoster"', $view);
        self::assertStringContainsString('poster-a4.js', $view);
        self::assertStringContainsString('href="/page/', $view, '公开 A4 页须有不依赖登录的返回路径');
        self::assertStringContainsString('href="tel:', $view, '核心电话号码必须可直接拨打');
        self::assertStringContainsString('<main class="a4-sheet', $view, 'A4 主体须有 main landmark');
        self::assertStringContainsString('data-photo-error', $view, '主图失败须有持久错误状态');
        self::assertMatchesRegularExpression(
            '/a4-photo-strip__item" data-photo-frame[\s\S]*data-photo-image[\s\S]*data-photo-error[\s\S]*data-photo-retry/',
            $view,
            '每张补充照片须复用可恢复的照片加载失败协议'
        );
        self::assertStringContainsString('.a4-photo-strip__item .a4-photo-error', $view, '补充照片失败状态须有紧凑呈现');
        self::assertStringContainsString('@media print', $view);
        self::assertStringContainsString('.a4-photo-error button { display: none; }', $view, '打印时隐藏重试命令，保留失败说明');
        self::assertStringContainsString('poster-photo-recovery.js', $view);
        self::assertStringContainsString('a4-sheet--dense', $view, '合法长内容须进入自适应密度版式');
        self::assertDoesNotMatchRegularExpression('/@media print\s*\{[\s\S]*\.a4-sheet\s*\{[^}]*max-height:/s', $view);
        self::assertDoesNotMatchRegularExpression('/@media print\s*\{[\s\S]*\.a4-sheet\s*\{[^}]*overflow:\s*hidden/s', $view);
        self::assertStringNotContainsString('-webkit-line-clamp', $view, '打印版不得通过行数截断静默丢失合法内容');
    }

    public function testSelectedPhotoLedLayoutKeepsOfflineEssentialsBeforeSupportingInformation(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/poster/a4.php');

        $photo = strpos($view, 'data-core="photo"');
        $location = strpos($view, 'data-core="location"');
        $phone = strpos($view, 'data-core="phone"');
        $qr = strpos($view, 'data-core="qr"');
        $support = strpos($view, 'data-support-info');

        self::assertNotFalse($photo);
        self::assertNotFalse($location);
        self::assertNotFalse($phone);
        self::assertNotFalse($qr);
        self::assertNotFalse($support);
        self::assertLessThan($location, $photo, '照片须先于走失地点');
        self::assertLessThan($phone, $location, '走失地点须先于联系电话');
        self::assertLessThan($qr, $phone, '联系电话须先于二维码');
        self::assertLessThan($support, $qr, '二维码须先于二级辨认资料');
    }

    public function testRefactoredPosterKeepsRecognitionCompleteAndRemovesNewspaperNoise(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/poster/a4.php');

        self::assertMatchesRegularExpression('/\.a4-photo img\s*\{[^}]*object-fit:\s*contain/s', $view);
        self::assertMatchesRegularExpression('/\.a4-photo-strip__item img\s*\{[^}]*object-fit:\s*contain/s', $view);
        self::assertStringContainsString('aria-live="polite" aria-atomic="true"', $view);
        self::assertStringContainsString('<h2 class="a4-where__label">走失地点</h2>', $view);
        self::assertStringContainsString('<h2 class="a4-keyinfo__title"', $view);
        self::assertStringContainsString('明显特征与说明', $view);
        self::assertStringContainsString('请扫码查看最新寻宠信息。', $view);

        foreach (['L O S T', '主人焦急等待', '请 勿 撕 毁', '转 发 周 知'] as $noise) {
            self::assertStringNotContainsString($noise, $view, "A4 海报不应保留报刊式装饰文案：{$noise}");
        }
    }

    public function testFormalQrUsesTheRealPublicPageAndLocalQrcanvasFallback(): void
    {
        $view = (string) file_get_contents(self::APP_ROOT . '/views/pages/poster/a4.php');
        $script = (string) file_get_contents(self::APP_ROOT . '/assets/js/pages/poster-a4.js');

        self::assertStringNotContainsString('Config::getSiteUrl', $view);
        self::assertStringContainsString('data-qr="<?= View::e($publicPageUrl) ?>"', $view);
        self::assertStringContainsString('href="<?= View::e($publicPageUrl) ?>"', $view);
        self::assertStringContainsString('/app/assets/weui/js/qrcode.js', $view);
        self::assertStringContainsString('qrcanvas.qrcanvas(', $script);
        self::assertStringContainsString('二维码暂未生成，请访问右侧链接。', $script);
        self::assertStringNotContainsString('_prototype-qr.php', $view);
        foreach (['openid', 'pay_name', 'pay_plan', 'pay_time', 'trade_state', 'refund_no'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, strtolower($view));
        }
    }

    public function testMaximumAllowedContentSelectsDenseLayoutAndKeepsTailText(): void
    {
        require_once self::APP_ROOT . '/core/View.php';

        $orderNumber = '20260723000000abcdef01';
        $species = '猫咪';
        $petName = str_repeat('宠', 50);
        $petType = str_repeat('种', 50);
        $petSex = '母';
        $petSize = '中型';
        $furColor = str_repeat('色', 50);
        $lostTime = '2026-07-23';
        $lostArea = str_repeat('区', 100);
        $lostLocation = str_repeat('址', 200);
        $district = str_repeat('区', 100);
        $contactPhone = '13800138000';
        $description = str_repeat('文', 499) . '尾';
        $photos = [];
        $primaryPhoto = '';

        ob_start();
        require self::APP_ROOT . '/views/pages/poster/a4.php';
        $html = (string) ob_get_clean();

        self::assertStringContainsString(
            'class="a4-sheet a4-sheet--dense" data-print-density="dense"',
            $html
        );
        self::assertStringContainsString($description, $html, '500 字符合法留言必须完整输出，不得截断尾部');
        self::assertStringContainsString(str_repeat('址', 200), $html, '合法地点上限必须完整输出');
        self::assertStringContainsString(str_repeat('种', 50), $html, '合法品种上限必须完整输出');
        self::assertStringContainsString(str_repeat('色', 50), $html, '合法毛色上限必须完整输出');
    }

    public function testMaximumAllowedNewlineHeavyDescriptionKeepsAllNonWhitespaceText(): void
    {
        require_once self::APP_ROOT . '/core/View.php';

        $orderNumber = '20260723000000abcdef01';
        $species = '猫咪';
        $petName = str_repeat('宠', 50);
        $petType = str_repeat('种', 50);
        $petSex = '母';
        $petSize = '中型';
        $furColor = str_repeat('色', 50);
        $lostTime = '2026-07-23';
        $lostArea = str_repeat('区', 100);
        $lostLocation = str_repeat('址', 200);
        $district = str_repeat('区', 100);
        $contactPhone = '13800138000';
        $description = str_repeat("文\n", 98) . '留言尾标';
        $photos = [];
        $primaryPhoto = '';

        ob_start();
        require self::APP_ROOT . '/views/pages/poster/a4.php';
        $html = (string) ob_get_clean();

        self::assertMatchesRegularExpression(
            '/<p class="a4-section__body">([^<]*)<\/p>/',
            $html,
            '打印呈现层须把合法留言规范化为不会人为扩张页数的连续文本'
        );
        preg_match('/<p class="a4-section__body">([^<]*)<\/p>/', $html, $matches);
        $rendered = html_entity_decode((string) ($matches[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $expectedNonWhitespace = preg_replace('/\s+/u', '', $description);
        $renderedNonWhitespace = preg_replace('/\s+/u', '', $rendered);

        self::assertSame($expectedNonWhitespace, $renderedNonWhitespace, '规范化不得删除或重排任何非空白字符');
        self::assertStringContainsString('留言尾标', $rendered, '换行密集留言尾标必须保留');
        self::assertStringNotContainsString('<br', $matches[0] ?? '', '打印留言不得把输入换行扩张成独立版面行');
    }

    public function testBrowserPdfProbeUsesMaximumPetNameAndDescriptionLengths(): void
    {
        $probe = (string) file_get_contents(self::APP_ROOT . '/tools/e2e-chrome/groups/poster.js');

        self::assertStringContainsString("'.a4-banner__urgent'", $probe);
        self::assertStringContainsString("repeat('宠', 50)", $probe);
        self::assertStringContainsString("repeat('留言', 250)", $probe, '250 组双字留言覆盖 500 字符合法上限');
        self::assertStringContainsString("format: 'A4'", $probe);
        self::assertStringContainsString('pageCount === 1', $probe);
    }
}
