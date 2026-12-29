<?php
require_once __DIR__ . '/../OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../OrderRecords/OrderState.php';
require_once __DIR__ . '/../OrderRecords/OrderTimeline.php';
require_once __DIR__ . '/../../ConfigLoader.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';
/**
 * 订单权益状态服务 — 根据付款时间计算各项权益的进度状态
 */
class OrderBenefitService
{
    public static function syncOrderStatus(string $orderNumber, string $openid): array
    {
        $db = Database::getInstance();
        $orderRepo = new OrderRepository($db);
        $row = $orderRepo->findSyncSnapshotByOrderNumberAndOpenid($orderNumber, $openid);
        if (!$row) {
            return ['success' => false, 'msg' => '订单不存在'];
        }
        if (((new PetMaterialDelivery($db))->loadPaymentReturnProjection($orderNumber)['kind'] ?? '') === 'managed') {
            return ['success' => true];
        }

        $normalized = self::normalizeSyncSnapshot($row);
        $updates = [];
        if ((string) ($row['order_state'] ?? '') !== $normalized['order_state']) {
            $updates['order_state'] = $normalized['order_state'];
        }
        if ((string) ($row['order_msg'] ?? '') !== $normalized['order_msg']) {
            $updates['order_msg'] = $normalized['order_msg'];
        }
        $rawPayTimeStamp = isset($row['pay_time_stamp']) ? (int) $row['pay_time_stamp'] : 0;
        if ($rawPayTimeStamp <= 0 && $normalized['pay_time_stamp'] > 0) {
            $updates['pay_time_stamp'] = $normalized['pay_time_stamp'];
            $updates['pay_time'] = date('Y-m-d H:i:s', $normalized['pay_time_stamp']);
        }
        if ($updates !== [] && $orderRepo->updateNormalizedSnapshot($orderNumber, $openid, $updates) !== 1) {
            return ['success' => false, 'msg' => '订单状态同步失败'];
        }

        $payTimeStamp = (int) $normalized['pay_time_stamp'];
        $vipDays = OrderTimeline::benefitDays((int) ($row['vip_days'] ?? 0));
        self::upsertOrderStatus($db, $orderNumber, $payTimeStamp);
        $states = self::calculateStates($payTimeStamp, $vipDays);
        self::persistStatesToDb($db, $orderNumber, $states);

        return ['success' => true];
    }

    /**
     * 计算所有权益的状态（纯计算，不写数据库/Session）
     *
     * @param int $payTimeStamp 付款时间戳
     * @param int $vipDays      会员天数（3 或 7）
     * @param int|null $now     当前时间戳（可选，便于测试）
     * @return array 权益状态数组，键为权益 ID，值为状态字符串
     */
    public static function calculateStates(int $payTimeStamp, int $vipDays, ?int $now = null): array
    {
        $now = $now ?? time();

        if ($payTimeStamp <= 0) {
            return [];
        }

        $vipDays = OrderTimeline::benefitDays($vipDays);
        $elapsed = max(0, $now - $payTimeStamp);

        $states = [
            'v_page_state' => '1of3',
            'v_top_state' => '1of3',
            'v_first_state' => '1of2',
            'v_a4_poster_state' => '1of3',
            'v_phone_poster_state' => '1of3',
            'v_sms_state' => '1of2',
            'v_baidu_submit_state' => '1of3',
            'v_baidu_seo_state' => '1of3',
            'v_douyin_submit_state' => '1of3',
            'v_douyin_seo_state' => '1of3',
            'v_ai_edit_state' => '1of4',
            'v_PYQ_state' => '1of5',
            'v_pdf_state' => '1of3',
        ];

        if ($elapsed > 900) {
            $states['v_page_state'] = '2of3';
            $states['v_a4_poster_state'] = '2of3';
            $states['v_phone_poster_state'] = '2of3';
            $states['v_baidu_submit_state'] = '2of3';
            $states['v_douyin_submit_state'] = '2of3';
            $states['v_ai_edit_state'] = '2of4';
            $states['v_PYQ_state'] = '2of5';
            $states['v_pdf_state'] = '2of3';
        }

        if ($elapsed > 1800) {
            $states['v_page_state'] = '3of3';
            $states['v_top_state'] = '2of3';
            $states['v_phone_poster_state'] = '3of3';
            $states['v_PYQ_state'] = '3of5';
        }

        if ($elapsed > 3600) {
            $states['v_first_state'] = '2of2';
            $states['v_a4_poster_state'] = '3of3';
            $states['v_baidu_submit_state'] = '3of3';
            $states['v_douyin_submit_state'] = '3of3';
        }

        if ($elapsed > 7200) {
            $states['v_PYQ_state'] = '4of5';
        }

        if ($elapsed > 21600) {
            $states['v_ai_edit_state'] = '3of4';
        }

        if ($elapsed > 43200) {
            $states['v_baidu_seo_state'] = '2of3';
            $states['v_douyin_seo_state'] = '2of3';
            $states['v_ai_edit_state'] = '4of4';
        }

        $seoThreshold = ($vipDays == 3) ? 93600 : 180000;
        if ($elapsed > $seoThreshold) {
            $states['v_baidu_seo_state'] = '3of3';
            $states['v_douyin_seo_state'] = '3of3';
            $states['v_PYQ_state'] = '5of5';
        }

        if ($elapsed > ($vipDays * 86400)) {
            $states['v_top_state'] = '3of3';
            $states['v_sms_state'] = '2of2';
            $states['v_pdf_state'] = '3of3';
        }

        return $states;
    }

    /**
     * 更新或插入订单状态记录（原子 upsert，依赖 order_number UNIQUE 索引）
     */
    public static function upsertOrderStatus(Database $db, string $orderNumber, ?int $payTimeStamp): void
    {
        if ($payTimeStamp === null) {
            return;
        }

        $updatedAt = date('Y-m-d H:i:s');
        $db->insertIgnore('wx_order_status', [
            'order_number' => $orderNumber,
            'last_update_time' => $updatedAt,
        ]);
        $db->update('wx_order_status', [
            'last_update_time' => $updatedAt,
        ], 'order_number = ?', [$orderNumber]);
    }

    /**
     * 批量写入权益状态到 wx_order_status 表
     */
    public static function persistStatesToDb(Database $db, string $orderNumber, array $states): void
    {
        if (empty($states) || empty($orderNumber)) {
            return;
        }

        $allowedColumns = [
            'v_page_state', 'v_top_state', 'v_first_state', 'v_a4_poster_state',
            'v_phone_poster_state', 'v_sms_state', 'v_baidu_submit_state',
            'v_baidu_seo_state', 'v_douyin_submit_state', 'v_douyin_seo_state',
            'v_ai_edit_state', 'v_PYQ_state', 'v_pdf_state',
        ];

        // 读取当前状态，禁止倒退
        $current = $db->getRow(
            "SELECT order_number, " . implode(', ', $allowedColumns) . " FROM wx_order_status WHERE order_number = ?",
            [$orderNumber]
        );

        $updates = [];

        foreach ($states as $column => $value) {
            if (!in_array($column, $allowedColumns, true)) {
                Logger::channel('default')->warning("[OrderBenefitService] persistStatesToDb 非法列名被跳过: {$column}");
                continue;
            }
            // 状态前向检查：仅允许步骤递增（如 "1of3" → "2of3"，不允许 "3of3" → "1of3"）
            if ($current && isset($current[$column])) {
                $newStep = (int)explode('of', (string)$value)[0];
                $curStep = (int)explode('of', (string)$current[$column])[0];
                if ($newStep < $curStep) {
                    continue; // 阻止回退
                }
            }
            $updates[$column] = (string) $value;
        }

        if (empty($updates)) {
            return;
        }

        $db->update('wx_order_status', $updates, 'order_number = ?', [$orderNumber]);
    }

    /**
     * 构建权益进度页面的完整数据（标题、描述、状态样式等）
     *
     * XSS 安全契约（FE-01 / W7-7）：
     *   - 返回数组中 'desc' 字段为受信任 HTML，view 端按 raw 输出（绕过 View::e()）。
     *   - 本方法与 benefitCatalog 内的 desc 仅允许插入服务端硬编码 token：$orderNumber（字母数字 ID）、
     *     $vipEndTime（已格式化日期）、$paySpecies（DOG/CAT 枚举）、$slug、$ebookLink、$vipDays。
     *   - 严禁拼接任何用户可控字段（pay_petname / pay_name / pay_lostarea / pay_lostlocation /
     *     pay_content / pay_furcolor / pay_petsize / pay_pettype / pay_petsex / pay_photos /
     *     aftersales_request 等），否则立即触发 Stored XSS。
     *   - 守护测试：tests/unit/OrderBenefitServiceXssContractTest.php 静态扫描本文件源码，
     *     新增违例会立即 fail。
     *   - 想加链接？继续用 <a href='...'>，并保证 href 内变量是上述白名单 token 之一。
     */
    public static function buildBenefitsList(
        array $states,
        int $vipDays,
        string $vipEndTime,
        string $orderNumber,
        string $paySpecies,
        ?string $planKey = null
    ): array
    {
        $planKey = $planKey ?? self::planKeyFromVipDays($vipDays);
        $benefits = [];
        foreach (self::benefitCatalog($vipDays, $vipEndTime, $orderNumber, $paySpecies) as $id => $definition) {
            $homepageFeature = self::homepageFeatureAlias($id);
            if ($homepageFeature !== null && !self::planIncludesHomepageFeature($planKey, $homepageFeature)) {
                continue;
            }
            $state = (string) ($states[$definition['state']] ?? '');
            $copy = $definition['copy'][$state] ?? ['', ''];
            $benefits[] = array_merge([
                'id' => $id,
                'icon' => $definition['icon'],
                'name' => $definition['name'],
                'title' => $copy[0],
                'desc' => $copy[1],
                'statusClass' => $definition['status'][$state] ?? ($definition['default_status'] ?? 'status-active'),
            ], $definition['extra'] ?? []);
        }
        return $benefits;
    }

    /**
     * @param array<string,mixed> $order
     */
    public static function planKeyFromOrder(array $order, int $vipDays): string
    {
        $enhanced = ConfigLoader::getPlans('enhanced');
        $enhancedDays = (int) ($enhanced['days'] ?? 7);
        $enhancedPrice = round((float) ($enhanced['price'] ?? 198), 2);
        $payPlan = round((float) ($order['pay_plan'] ?? 0), 2);
        if ($vipDays === $enhancedDays || $payPlan === $enhancedPrice) {
            return 'enhanced';
        }
        return 'standard';
    }

    private static function planKeyFromVipDays(int $vipDays): string
    {
        $enhancedDays = (int) (ConfigLoader::getPlans('enhanced')['days'] ?? 7);
        return $vipDays === $enhancedDays ? 'enhanced' : 'standard';
    }

    private static function homepageFeatureAlias(string $benefitId): ?string
    {
        $aliases = [
            'v_PYQ' => '微信朋友圈广告体验',
            'v_douyin_submit' => '抖音收录提交',
            'v_douyin_seo' => '抖音收录提交',
        ];
        return $aliases[$benefitId] ?? null;
    }

    private static function planIncludesHomepageFeature(string $planKey, string $featureName): bool
    {
        $plan = ConfigLoader::getPlans($planKey);
        foreach ($plan['features'] ?? [] as $feature) {
            if (($feature['name'] ?? '') === $featureName) {
                return true;
            }
        }
        return false;
    }

    /**
     * Trusted benefit copy keyed by the state-machine value that selects it.
     *
     * @return array<string,array{
     *   state:string,
     *   icon:string,
     *   name:string,
     *   copy:array<string,array{0:string,1:string}>,
     *   status:array<string,string>,
     *   default_status?:string,
     *   extra?:array{extraClass:string}
     * }>
     */
    private static function benefitCatalog(int $vipDays, string $vipEndTime, string $orderNumber, string $paySpecies): array
    {
        $escVipDays = htmlspecialchars((string) $vipDays);
        $vFirstText = '优先审核';
        $vipPYQDesc = $vipDays == 3
            ? '(24小时或1000人次，以先到为准)'
            : '(48小时或2000人次，以先到为准)';
        $ebookSlugs = ['DOG' => 'FindMyDog', 'CAT' => 'FindMyCat'];
        $slug = $ebookSlugs[$paySpecies] ?? 'FindMyPet';
        $ebookLink = 'https://www.weixunchong.com/app/public/ebook/' . $slug . '.pdf?utm=' . $orderNumber
            . (isset($ebookSlugs[$paySpecies]) ? '' : '&state=link_error');

        return [
            'v_page' => [
                'state' => 'v_page_state', 'icon' => '🌐', 'name' => '寻宠专用网页 1个',
                'copy' => [
                    '1of3' => ['审核中', '请耐心等候。'],
                    '2of3' => ['制作中', '请耐心等候。'],
                    '3of3' => ['已完成', '链接：<a href=\'https://www.weixunchong.com/page/' . $orderNumber . '.html\'>https://www.weixunchong.com/page/' . $orderNumber . '.html</a>'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-done'],
            ],
            'v_first' => [
                'state' => 'v_first_state', 'icon' => '⚡', 'name' => htmlspecialchars($vFirstText) . ' 1次',
                'copy' => [
                    '1of2' => ['生效中', '权益生效中，系统正在优先审核您提交的信息。'],
                    '2of2' => ['已完成', '您的' . $vFirstText . '权益已使用完毕。'],
                ],
                'status' => ['2of2' => 'status-done'],
            ],
            'v_top' => [
                'state' => 'v_top_state', 'icon' => '📌', 'name' => '同城置顶 ' . $escVipDays . '天',
                'copy' => [
                    '1of3' => ['审核中', ''],
                    '2of3' => ['生效中', '同城置顶权益生效中，<a href=\'https://www.weixunchong.com/app/\'>点击查看</a>。<br>到期时间：' . $vipEndTime],
                    '3of3' => ['已到期', '您的同城置顶权益已于' . $vipEndTime . '到期。'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-expired'],
            ],
            'v_sms' => [
                'state' => 'v_sms_state', 'icon' => '💬', 'name' => '订单进度 ' . $escVipDays . '天',
                'copy' => [
                    '1of2' => ['生效中', '请以订单页状态为准。短信仅在已配置时作为辅助提醒。'],
                    '2of2' => ['已到期', '请以订单页状态为准；短信仅在已配置时作为辅助提醒。'],
                ],
                'status' => ['2of2' => 'status-expired'],
            ],
            'v_a4_poster' => [
                'state' => 'v_a4_poster_state', 'icon' => '🖼️', 'name' => 'A4电子海报 1张',
                'copy' => [
                    '1of3' => ['已受理', '您的A4电子海报制作业务已受理，请耐心等候。'],
                    '2of3' => ['制作中', '请耐心等候。'],
                    '3of3' => ['已完成', 'A4电子海报已制作完成。打开后使用浏览器打印功能，可打印 A4 或另存为 PDF：<a href=\'https://www.weixunchong.com/haibao/a4/' . $orderNumber . '\'>https://www.weixunchong.com/haibao/a4/' . $orderNumber . '</a><br>该链接有效期至' . $vipEndTime . '，过期7天后删除，请及时保存。'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-done'],
            ],
            'v_phone_poster' => [
                'state' => 'v_phone_poster_state', 'icon' => '📱', 'name' => '手机电子海报 1张',
                'copy' => [
                    '1of3' => ['已受理', '办事人员已经受理您的手机电子海报制作业务，请耐心等候。'],
                    '2of3' => ['制作中', '请耐心等候。'],
                    '3of3' => ['已完成', '手机电子海报已制作完成。打开后使用手机长截屏保存本页：<a href=\'https://www.weixunchong.com/haibao/phone/' . $orderNumber . '\'>https://www.weixunchong.com/haibao/phone/' . $orderNumber . '</a><br>该链接有效期至' . $vipEndTime . '，过期7天后删除，请及时保存。'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-done'],
            ],
            'v_baidu_submit' => [
                'state' => 'v_baidu_submit_state', 'icon' => '🔍', 'name' => '提交百度收录 1次',
                'copy' => [
                    '1of3' => ['等待提交', '寻宠专页生成后将尝试提交到百度站长平台，请耐心等候。'],
                    '2of3' => ['提交中', '正在尝试将您的寻宠专页网址提交到百度，请耐心等候。'],
                    '3of3' => ['已发起提交', '工具已发起提交尝试。<strong>是否收录由百度决定</strong>，请前往 www.baidu.com 或百度 App 搜索您的寻宠专页标题自行查询。 <a href=\'https://ziyuan.baidu.com/college/\'>百度官方说明</a>'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-done'],
            ],
            'v_baidu_seo' => [
                'state' => 'v_baidu_seo_state', 'icon' => '📈', 'name' => '百度排名优化 1次',
                'copy' => [
                    '1of3' => ['等待处理', '请耐心等候。'],
                    '2of3' => ['处理中', '正在周期性尝试提交您的寻宠专页，请耐心等候。'],
                    '3of3' => ['周期结束', '本权益提交周期已结束。<strong>是否收录由百度决定</strong>，请前往 www.baidu.com 或百度 App 搜索查询；通常部分页面可在 24 小时内收录，某些情况下更长或不被收录，以平台官方为准。'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-done'],
                'extra' => ['extraClass' => 'vip_days_' . $escVipDays],
            ],
            'v_douyin_submit' => [
                'state' => 'v_douyin_submit_state', 'icon' => '🎵', 'name' => '提交头条搜索(抖音)收录 1次',
                'copy' => [
                    '1of3' => ['等待提交', '寻宠专页生成后将尝试提交到头条搜索资源平台，请耐心等候。'],
                    '2of3' => ['提交中', '正在尝试将您的寻宠专页网址提交到头条搜索(抖音)，请耐心等候。'],
                    '3of3' => ['已发起提交', '工具已发起提交尝试。<strong>是否收录由头条搜索决定</strong>，请前往 www.toutiao.com 或抖音 APP 搜索您的寻宠专页标题自行查询。 <a href=\'https://zhanzhang.toutiao.com/page/outer/docs/26886\'>平台官方说明</a>'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-done'],
            ],
            'v_douyin_seo' => [
                'state' => 'v_douyin_seo_state', 'icon' => '📊', 'name' => '头条搜索(抖音)排名优化 1次',
                'copy' => [
                    '1of3' => ['等待处理', '请耐心等候。'],
                    '2of3' => ['处理中', '正在周期性尝试提交您的寻宠专页，请耐心等候。'],
                    '3of3' => ['周期结束', '本权益提交周期已结束。<strong>是否收录由头条搜索决定</strong>，请前往 www.toutiao.com 或抖音 APP 搜索查询；通常部分页面可在 24 小时内收录，某些情况下更长或不被收录，以平台官方为准。'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-done'],
                'extra' => ['extraClass' => 'vip_days_' . $escVipDays],
            ],
            'v_PYQ' => [
                'state' => 'v_PYQ_state', 'icon' => '👥', 'name' => '同城微信朋友圈群发',
                'copy' => [
                    '1of5' => ['已受理', '等待生成创意素材，请耐心等候。'],
                    '2of5' => ['素材生成中', '系统正在为您生成朋友圈创意素材，请耐心等候。'],
                    '3of5' => ['素材准备中', '请耐心等候，素材准备完成后可在订单页查看。'],
                    '4of5' => ['创意可分享', '寻宠创意素材已生成，<strong>请复制以下链接主动发送到朋友圈/微信群</strong>（工具不代为投放广告），配套转发红包体验额度' . $vipPYQDesc . '。<a href=\'https://www.weixunchong.com/wxpreview/' . $orderNumber . '\'>点此查看创意</a>。'],
                    '5of5' => ['已结束', '配套转发红包体验额度' . $vipPYQDesc . '已使用完毕/已到期。<br><a href=\'https://www.weixunchong.com/wxpreview/' . $orderNumber . '\'>历史创意预览</a>。'],
                ],
                'status' => ['4of5' => 'status-active', '5of5' => 'status-expired'],
                'default_status' => 'status-processing',
            ],
            'v_pdf' => [
                'state' => 'v_pdf_state', 'icon' => '📚', 'name' => '寻宠指南电子书',
                'copy' => [
                    '1of3' => ['处理中', '正在生成PDF电子书授权下载链接，请稍候!'],
                    '2of3' => ['立即下载', '请将此链接复制到浏览器即可下载：<a href=\'' . $ebookLink . '\'>' . $ebookLink . '</a><br>此链接有效期至：' . $vipEndTime . '，请尽快下载保存!'],
                    '3of3' => ['已到期', '本权益已于' . $vipEndTime . '到期，下载链接将在7天后失效。 <a href=\'' . $ebookLink . '\'>历史缓存</a>'],
                ],
                'status' => ['1of3' => 'status-processing', '3of3' => 'status-expired'],
            ],
        ];
    }

    private static function normalizeSyncSnapshot(array $row): array
    {
        $snapshot = OrderTimeline::snapshot($row);
        $messages = [
            OrderState::PENDINGPAY => '待付款',
            OrderState::USING => '使用中',
            OrderState::FINISHED => '已完成',
            OrderState::CANCELED => '已关闭',
        ];
        return [
            'order_state' => $snapshot['order_state'],
            'order_msg' => $messages[$snapshot['order_state']] ?? '',
            'pay_time_stamp' => $snapshot['pay_time_stamp'],
        ];
    }
}
