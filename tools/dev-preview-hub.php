<?php
/**
 * Local-only page index for browsing runtime pages without completing prior steps.
 *
 * Requires WXC_DEV_PREVIEW / testing env; never deployed (.deployignore excludes tools/).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$manifestPath = (string) getenv('WXC_DEV_PREVIEW_MANIFEST');
$fixtures = [];
if ($manifestPath !== '' && is_file($manifestPath)) {
    $raw = file_get_contents($manifestPath);
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode(trim($raw), true);
        if (is_array($decoded)) {
            $fixtures = $decoded;
        }
    }
}

$paidOrder = (string) ($fixtures['paidOrder'] ?? '20260604000000abcdef01');
$paidVoucher = (string) ($fixtures['paidVoucher'] ?? 'XCE2EORD01');
$pendVoucher = (string) ($fixtures['pendVoucher'] ?? 'XCE2EVCH01');
$pendingPayOrder = (string) ($fixtures['pendingPayOrder'] ?? '20260604000000abcdef03');
$publicId = (string) ($fixtures['publicId'] ?? 'cafef00d0000000000000000abcdef0a');
$anonOrder = (string) ($fixtures['anonOrder'] ?? '20260604000000abcdef04');
$checkoutPath = static function (string $order): string {
    return '/app/payment/checkout?' . http_build_query(['order_number' => $order, 'method' => 'select']);
};
$anonVoucher = (string) ($fixtures['anonVoucher'] ?? 'XCE2EANON1');
$claimVoucher = (string) ($fixtures['claimVoucher'] ?? 'XCE2ECLM01');
$claimToken = (string) ($fixtures['claimToken'] ?? '');
$refundVoucher = (string) ($fixtures['refundVoucher'] ?? 'XCE2ERFD01');

$sections = [
    '入口与购买' => [
        ['首页', '/app/'],
        ['登录门（需 DEBUG_AUTO_LOGIN=0 专用 server）', '/app/login', '单独起 port 8772 时可用'],
        ['收银台', $checkoutPath($pendingPayOrder)],
    ],
    '卡券' => [
        ['待使用凭证', '/app/voucher/' . rawurlencode($pendVoucher)],
        ['卡券退款申请', '/app/voucher/refund?voucher_code=' . rawurlencode($pendVoucher)],
        ['匿名领券确认', $claimToken !== ''
            ? '/app/voucher/claim?code=' . rawurlencode($claimVoucher) . '&token=' . rawurlencode($claimToken)
            : '/app/voucher/claim?code=' . rawurlencode($claimVoucher) . '&token=<run seed-interaction-fixtures>'],
    ],
    '订单与传播' => [
        ['订单列表', '/app/orders'],
        ['订单详情 · 已付款', '/app/order?n=' . rawurlencode($paidOrder)],
        ['售后申请', '/app/aftersales?order_number=' . rawurlencode($paidOrder)],
        ['账户中心', '/app/user'],
        ['公开寻宠页', '/page/' . rawurlencode($paidOrder) . '.html'],
        ['A4 海报', '/haibao/a4/' . rawurlencode($paidOrder)],
        ['手机海报', '/haibao/phone/' . rawurlencode($paidOrder)],
        ['朋友圈预览', '/wxpreview/' . rawurlencode($paidOrder)],
        ['托管公开页', '/p/' . rawurlencode($publicId)],
    ],
    '合规静态页' => [
        ['用户服务协议', '/app/public/legal/agreement.html'],
        ['隐私政策', '/app/public/legal/privacy.html'],
        ['寻+服务协议', '/app/public/legal/value-added-service-agreement.html'],
        ['站点索引', '/app/sitemap.html'],
    ],
    '后台（explicit_test_admin / explicit_test_password）' => [
        ['登录门', '/app/admin/'],
        ['首页', '/app/admin/?page=home'],
        ['订单工作台', '/app/admin/?page=orders'],
        ['退款工作台', '/app/admin/?page=refund'],
        ['系统页', '/app/admin/?page=system'],
    ],
];

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>本地预览导航 · 微寻宠</title>
    <style>
        :root { --ink:#1f2937; --muted:#667085; --line:#e5e7eb; --brand:#07c160; --surface:#f7f7f7; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.55 system-ui, -apple-system, sans-serif; color: var(--ink); background: var(--surface); }
        .wrap { max-width: 720px; margin: 0 auto; padding: 20px 16px 40px; }
        h1 { margin: 0 0 8px; font-size: 24px; }
        .lede { margin: 0 0 20px; color: var(--muted); }
        .badge { display: inline-block; margin-bottom: 16px; padding: 4px 10px; border-radius: 999px; background: rgba(7,193,96,.12); color: #087a42; font-size: 12px; font-weight: 600; }
        section { margin: 0 0 20px; background: #fff; border: 1px solid var(--line); border-radius: 10px; overflow: hidden; }
        h2 { margin: 0; padding: 12px 16px; font-size: 15px; background: #fafafa; border-bottom: 1px solid var(--line); }
        ul { list-style: none; margin: 0; padding: 0; }
        li { border-top: 1px solid var(--line); }
        li:first-child { border-top: 0; }
        a.row { display: flex; gap: 12px; align-items: center; min-height: 48px; padding: 10px 16px; color: var(--ink); text-decoration: none; }
        a.row:hover { background: rgba(7,193,96,.06); }
        .label { flex: 1; font-weight: 500; }
        .path { color: var(--muted); font-size: 12px; word-break: break-all; }
        .note { padding: 0 16px 12px; color: var(--muted); font-size: 12px; }
        .fixture { margin-top: 16px; padding: 12px 14px; border-radius: 8px; background: #fff; border: 1px dashed var(--line); font-size: 12px; color: var(--muted); word-break: break-all; }
        code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; }
    </style>
</head>
<body>
<div class="wrap">
    <span class="badge">本地预览 · 非生产</span>
    <h1>页面直达导航</h1>
    <p class="lede">已启用 <code>DEBUG_AUTO_LOGIN</code> 与 interaction fixture。下列链接可跳过购买/支付/OAuth 等前置步骤直接打开对应页面。</p>
<?php foreach ($sections as $title => $links): ?>
    <section>
        <h2><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h2>
        <ul>
<?php foreach ($links as $link): ?>
            <li>
                <a class="row" href="<?= htmlspecialchars((string) $link[1], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="label"><?= htmlspecialchars((string) $link[0], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="path"><?= htmlspecialchars((string) $link[1], ENT_QUOTES, 'UTF-8') ?></span>
                </a>
<?php if (!empty($link[2])): ?>
                <div class="note"><?= htmlspecialchars((string) $link[2], ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
            </li>
<?php endforeach; ?>
        </ul>
<?php if ($title === '入口与购买'): ?>
        <fieldset id="previewPaymentResults">
            <legend>购买结果</legend>
            <button type="button" data-checkout="<?= htmlspecialchars($checkoutPath($pendingPayOrder), ENT_QUOTES, 'UTF-8') ?>">待付款处理中</button>
            <button type="button" data-checkout="<?= htmlspecialchars($checkoutPath($anonOrder), ENT_QUOTES, 'UTF-8') ?>">匿名待领取</button>
            <span role="status" id="previewPaymentStatus"></span>
        </fieldset>
<?php endif; ?>
    </section>
<?php endforeach; ?>
    <div class="fixture">
        Fixture：paidOrder=<code><?= htmlspecialchars($paidOrder, ENT_QUOTES, 'UTF-8') ?></code>,
        pendVoucher=<code><?= htmlspecialchars($pendVoucher, ENT_QUOTES, 'UTF-8') ?></code>,
        pendingPayOrder=<code><?= htmlspecialchars($pendingPayOrder, ENT_QUOTES, 'UTF-8') ?></code>.
        重新生成：<code>./tools/start-dev-preview.sh</code>
    </div>
</div>
<script>
const results = document.getElementById('previewPaymentResults');
const resultStatus = document.getElementById('previewPaymentStatus');
results.addEventListener('click', async (event) => {
    const button = event.target.closest('button[data-checkout]');
    if (!button || results.disabled) return;
    results.disabled = true;
    resultStatus.textContent = '正在打开测试订单…';
    try {
        const response = await fetch(button.dataset.checkout, {mode: 'same-origin', cache: 'no-store'});
        const checkout = new URL(response.url);
        const id = checkout.searchParams.get('checkout_id') || '';
        if (!response.ok || checkout.origin !== location.origin || checkout.pathname !== '/app/payment/checkout' || !/^[a-f0-9]{32}$/.test(id)) {
            throw new Error();
        }
        resultStatus.textContent = '';
        location.assign('/app/buy/success?' + new URLSearchParams({checkout_id: id}));
    } catch {
        resultStatus.textContent = '无法打开测试订单。请确认已登录测试用户并已生成待付款样例，再重试。';
    } finally {
        results.disabled = false;
    }
});
</script>
</body>
</html>
