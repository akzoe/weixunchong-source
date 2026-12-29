<?php

declare(strict_types=1);

require_once __DIR__ . '/../AccountActions/AccountActionProjection.php';
require_once __DIR__ . '/../Csrf/CsrfProtection.php';
require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../../EnvConfig.php';

/** Builds the complete account settings page model. */
final class AccountPageProjection
{
    /**
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $accountProjection
     * @param array{state:string,facts:array<int,string>,message:string,fix_url:string,fix_label:string} $deletion
     * @return array<string,mixed>
     */
    public static function build(
        array $profile,
        array $accountProjection,
        bool $projectionUnavailable,
        string $adminDashboardUrl,
        array $deletion,
        ?int $now = null
    ): array {
        $username = self::trimStringSafely($profile['username'] ?? '');
        if ($username === '' || $username === '已注销') {
            $username = '微寻宠用户';
        }

        $defaultAction = AccountActionProjection::buildForRows([], [])['primary_action'];
        $projectedAction = is_array($accountProjection['primary_action'] ?? null)
            ? $accountProjection['primary_action']
            : [];
        $primaryAction = [
            'label' => self::trimStringSafely($projectedAction['label'] ?? ''),
            'url' => self::trimStringSafely($projectedAction['url'] ?? ''),
            'description' => self::trimStringSafely($projectedAction['description'] ?? ''),
        ];
        if ($primaryAction['label'] === '') {
            $primaryAction['label'] = $defaultAction['label'];
        }
        if (!self::isSafeAppUrl($primaryAction['url'])) {
            $primaryAction['url'] = $defaultAction['url'];
        }
        if ($primaryAction['description'] === '') {
            $primaryAction['description'] = $defaultAction['description'];
        }
        $hasPendingTask = $projectionUnavailable || (string) ($projectedAction['key'] ?? 'no_todo') !== 'no_todo';

        return [
            'identity' => [
                'username' => $username,
                'avatar_url' => self::trimStringSafely($profile['avatar_url'] ?? ''),
                'description' => '',
            ],
            'csrf_token' => CsrfProtection::getToken(),
            'projection_unavailable' => $projectionUnavailable,
            'has_pending_task' => $hasPendingTask,
            'primary_action_class' => $hasPendingTask
                ? 'flow-primary-action weui-btn weui-btn_primary'
                : 'flow-primary-action weui-btn weui-btn_default',
            'primary_action' => $primaryAction,
            'order_grids_title' => '我的订单',
            'order_grids' => self::buildOrderGrids(),
            'menus' => self::buildAccountMenus(),
            'deletion' => $deletion,
            'admin_dashboard_url' => $adminDashboardUrl,
            'tracking_pixel_url' => '/app/track.php?page=account-settings&t=' . ($now ?? time()),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function profileForOpenid(Database $db, string $openid): array
    {
        $openid = trim($openid);
        if ($openid === '') {
            return [];
        }
        $row = $db->getRow(
            'SELECT username, avatar_url FROM wx_users WHERE openid = ? LIMIT 1',
            [$openid]
        );

        return is_array($row) ? $row : [];
    }

    private static function isSafeAppUrl(string $url): bool
    {
        // 确保参数是字符串（防御性编程）
        if (!is_string($url)) {
            return false;
        }
        return $url === '/app' || strpos($url, '/app/') === 0;
    }

    /**
     * 安全地将值转换为字符串并去除前后空格
     * 防止数组/对象等非标量类型导致的类型转换警告
     *
     * @param mixed $value
     * @return string
     */
    private static function trimStringSafely($value): string
    {
        if (!is_scalar($value) && $value !== null) {
            return '';
        }
        return trim((string) $value);
    }

    /** @return array<int,array<string,mixed>> */
    public static function customerSupportItems(): array
    {
        $supportItems = [];
        $customerWechat = self::trimStringSafely(EnvConfig::get('CUSTOMER_WECHAT_ID', ''));
        if ($customerWechat !== '') {
            $supportItems[] = [
                'kind' => 'copy',
                'id' => '',
                'value' => $customerWechat,
                'title' => '客服微信',
                'description' => '',
                'meta' => '',
            ];
        }

        $customerEmail = self::trimStringSafely(EnvConfig::get('CUSTOMER_SUPPORT_EMAIL', ''));
        if ($customerEmail !== '' && filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            $supportItems[] = [
                'kind' => 'external_command',
                'command' => 'email',
                'id' => '',
                'href' => 'mailto:' . $customerEmail,
                'title' => '客服邮箱',
                'description' => '',
                'meta' => '',
            ];
        }
        if ($supportItems === []) {
            $supportItems[] = [
                'kind' => 'status',
                'id' => '',
                'title' => '客服联系方式暂不可用',
                'description' => '暂未配置客服联系方式，请稍后再试。',
                'meta' => '',
            ];
        }
        return $supportItems;
    }

    private static function buildOrderGrids(): array
    {
        return [
            [
                'id' => 'account-orders-all',
                'href' => '/app/orders?status=all',
                'title' => '全部',
                'icon' => 'icon icon-81 f-black',
            ],
            [
                'id' => 'account-orders-todo',
                'href' => '/app/orders?status=todo',
                'title' => '待处理',
                'icon' => 'icon icon-51 f-black',
            ],
            [
                'id' => 'account-orders-in-use',
                'href' => '/app/orders?status=in_use',
                'title' => '进行中',
                'icon' => 'icon icon-21 f-black',
            ],
            [
                'id' => 'account-orders-finished',
                'href' => '/app/orders?status=finished',
                'title' => '已完成',
                'icon' => 'icon icon-71 f-black',
            ],
        ];
    }

    private static function buildAccountMenus(): array
    {
        $serviceItems = [
            [
                'kind' => 'link',
                'id' => 'account-materials-entry',
                'href' => '/app/user/materials',
                'title' => '素材',
                'description' => '',
                'meta' => '',
            ],
        ];
        $contactItems = [];
        foreach (self::customerSupportItems() as $item) {
            if (($item['kind'] ?? '') === 'status') {
                continue;
            }
            $contactItems[] = $item;
        }
        $contactItems[] = [
            'kind' => 'link',
            'id' => 'account-official-account-entry',
            'href' => '/app/public/redirect/gongzhonghao.html',
            'title' => '关注公众号',
            'description' => '',
            'meta' => '',
        ];
        $supportItems = [
            [
                'kind' => 'disclosure',
                'id' => 'account-contact-us',
                'title' => '联系我们',
                'description' => '',
                'meta' => '',
                'items' => $contactItems,
            ],
            [
                'kind' => 'link',
                'id' => 'account-charity-entry',
                'href' => '/app/public/redirect/gongyi.html',
                'title' => '支持公益寻宠',
                'description' => '',
                'meta' => '',
            ],
        ];

        return [
            [
                'id' => 'account-menu-records',
                'title' => '服务',
                'collapsed' => false,
                'summary' => '',
                'description' => '',
                'meta' => '',
                'items' => $serviceItems,
            ],
            [
                'id' => 'account-menu-support',
                'title' => '帮助与支持',
                'collapsed' => false,
                'summary' => '',
                'description' => '',
                'meta' => '',
                'items' => $supportItems,
            ],
            [
                'id' => 'account-menu-information',
                'title' => '协议与合规',
                'collapsed' => true,
                'summary' => '',
                'description' => '服务条款与个人信息说明',
                'meta' => '8 项',
                'items' => [
                    ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/agreement.html', 'title' => '用户服务协议', 'description' => '', 'meta' => ''],
                    ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/privacy.html', 'title' => '隐私政策', 'description' => '', 'meta' => ''],
                    ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/value-added-service-agreement.html', 'title' => '寻+服务协议', 'description' => '', 'meta' => ''],
                    ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/collection-list.html', 'title' => '个人信息收集与保护', 'description' => '', 'meta' => ''],
                    ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/personal-information-protection-guidelines.html', 'title' => '个人信息保护指引', 'description' => '', 'meta' => ''],
                    ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/privacy/info-table.html', 'title' => '信息收集明细表', 'description' => '', 'meta' => ''],
                    ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/privacy/ad-partner.html', 'title' => '广告合作方清单', 'description' => '', 'meta' => ''],
                    ['kind' => 'link', 'id' => '', 'href' => '/app/public/legal/privacy/android-sdk.html', 'title' => 'Android SDK 清单', 'description' => '', 'meta' => ''],
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $workspace
     * @param callable(int,int,string):array<string,mixed> $refundProjection
     * @param callable(int,int,string):array<string,mixed> $clueProjection
     * @return array<string,mixed>
     */
    public static function enrichMaterialWorkspace(
        array $workspace,
        string $openid,
        callable $refundProjection,
        callable $clueProjection
    ): array {
        foreach ($workspace['deliveries'] as &$delivery) {
            if (!is_array($delivery)) {
                continue;
            }
            $id = (int) ($delivery['delivery_id'] ?? 0);
            $version = (int) ($delivery['version_number'] ?? 0);
            $refund = $refundProjection($id, $version, $openid);
            if (($refund['kind'] ?? '') === 'refund') {
                $delivery['refund'] = $refund;
                unset(
                    $delivery['action_token'],
                    $delivery['aftersales_token'],
                    $delivery['downloads'],
                    $delivery['public_url'],
                    $delivery['public_href'],
                    $delivery['public_contact_enabled'],
                    $delivery['expires_at']
                );
            }
            $clues = $clueProjection($id, $version, $openid);
            if (($clues['items'] ?? []) !== [] || ($clues['notice'] ?? null) !== null) {
                $delivery['clues'] = $clues;
            }
        }
        unset($delivery);
        return $workspace;
    }

    /**
     * @param array<string,mixed> $workspace
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    public static function materialWorkspaceViewData(array $workspace, string $materialsUrl, array $overrides = []): array
    {
        return array_merge([
            'pageTitle' => '我的素材 - 微寻宠',
            'noindex' => true,
            'workspace' => $workspace,
            'claimCheckout' => '',
            'claimRecovery' => '',
            'claimStatus' => '',
            'claimError' => '',
            'downloadFeedback' => '',
            'materialsUrl' => $materialsUrl,
            'extraJs' => ['js/pages/account-materials.js'],
        ], $overrides);
    }

    private function __construct()
    {
    }
}
