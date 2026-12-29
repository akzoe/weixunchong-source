<?php
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/Internal/AiPolishService.php';
require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../OrderRecords/OrderFoundingChannel.php';
require_once __DIR__ . '/../OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../OrderRecords/OrderState.php';
require_once __DIR__ . '/../OrderRecords/AftersalesState.php';
/**
 * SubmissionService — 宠物信息提交核心业务逻辑
 *
 * 从 VoucherController::submitUse() 提取。卡券发布 HTTP 已删除，本服务不再有前台入口。
 * 职责：表单验证、卡券核销、订单创建。历史核销引擎仍供测试与补偿路径调用。
 */

class SubmissionService
{
    public const FAILURE_VOUCHER_UNAVAILABLE = 'voucher_unavailable';
    public const FAILURE_VOUCHER_ALREADY_USED = 'voucher_already_used';
    public const FAILURE_VOUCHER_EXPIRED = 'voucher_expired';
    public const FAILURE_VOUCHER_REFUNDING = 'voucher_refunding';
    public const FAILURE_VOUCHER_REFUNDED = 'voucher_refunded';
    public const FAILURE_VOUCHER_STATE_CHANGED = 'voucher_state_changed';

    /**
     * 提交即立单（#410）：表单提交成功时把待支付订单写入 `wx_submitted_info`，
     * 使订单在「我的订单」立即可见且可从列表续付。
     *
     * @param string              $openid      下单主体 openid（匿名可为 ''）
     * @param string              $orderNumber 本次 checkout 的订单号（同 out_trade_no）
     * @param string              $phone       已校验的手机号
     * @param string              $planType    已校验的套餐 key
     * @param array<string,mixed> $summary     HomePrefillService::getRaw() 快照（可为空数组）
     * @param string              $species     已校验的物种码（'' 时回退 summary.species）
     * @return int 订单行自增 id
     */
    public static function createPendingPayOrder(
        string $openid,
        string $orderNumber,
        string $phone,
        string $planType,
        array $summary,
        string $species = ''
    ): int {
        return (new OrderRepository())->insertPendingPayOrder(
            [
                'order_number' => $orderNumber,
                'openid' => $openid,
                'submit_time' => date('Y-m-d H:i:s'),
                'pay_time' => null,
                'pay_time_stamp' => 0,
                'order_state' => OrderState::PENDINGPAY,
                'order_msg' => '待付款',
                'aftersales_state' => AftersalesState::NOT_APPLIED,
                'trade_state' => 'PENDING',
                'trade_msg' => '待支付',
            ] + self::pendingPayFields($phone, $planType, $summary, $species)
        );
    }

    /**
     * #412 复投复用：把已立待支付订单行的表单载荷刷新为本次提交内容。
     * 用户改动了非身份字段（宠物名/照片等）时订单草稿跟随新提交；
     * 守卫保证只作用未付行（已付/已关闭返回 0）。
     */
    public static function refreshPendingPayOrder(
        string $openid,
        string $orderNumber,
        string $phone,
        string $planType,
        array $summary,
        string $species = ''
    ): int {
        return (new OrderRepository())->updatePendingPayOrderFields(
            $orderNumber,
            $openid,
            self::pendingPayFields($phone, $planType, $summary, $species)
        );
    }

    /** @return array<string,mixed> summary → pay_* 列映射（立单与复投刷新共用） */
    private static function pendingPayFields(string $phone, string $planType, array $summary, string $species): array
    {
        $planConfig = VoucherService::getPlanConfig();
        $plan = $planConfig[$planType] ?? $planConfig['standard'];
        $lostArea = (string) ($summary['lost_area'] ?? '');
        [$lostProvince, $lostCity] = self::parseLostAreaParts($lostArea);
        $photos = $summary['photos'] ?? [];
        if (!is_array($photos)) {
            $photos = [];
        }
        $species = $species !== '' ? $species : strtoupper(trim((string) ($summary['species'] ?? '')));

        return [
            'pay_name' => (string) ($summary['contact_name'] ?? ''),
            'pay_number' => $phone,
            'pay_species' => $species,
            'pay_petname' => (string) ($summary['pet_name'] ?? ''),
            'pay_losttime' => (string) ($summary['lost_date'] ?? ''),
            'pay_lostarea' => $lostArea,
            'pay_province' => $lostProvince,
            'pay_city' => $lostCity,
            'pay_lostlocation' => (string) ($summary['lost_location'] ?? ''),
            'pay_photos' => json_encode(array_values($photos), JSON_UNESCAPED_UNICODE),
            'pay_content' => (string) ($summary['description'] ?? ''),
            'pay_pettype' => (string) ($summary['breed'] ?? ''),
            'pay_petsex' => (string) ($summary['gender'] ?? ''),
            'pay_petsize' => (string) ($summary['size'] ?? ''),
            'pay_furcolor' => (string) ($summary['color'] ?? ''),
            'pay_plan' => (float) ($plan['price'] ?? 0),
            'vip_days' => (int) ($plan['days'] ?? 3),
        ];
    }

    /**
     * 核销卡券并创建订单（事务）
     *
     * @param string $openid   用户 openid
     * @param Request $request 当前 HTTP 请求（用于读取表单数据）
     * @return array{success: bool, order_number?: string, redirect?: string, message?: string}
     * @throws Exception 业务异常
     */
    public static function redeemVoucher(string $openid, Request $request): array
    {
        $db = Database::getInstance();
        $voucherRepo = new VoucherRepository($db);
        $refundRepo = new RefundRequestRepository($db);
        $orderRepo = new OrderRepository($db);
        $code = InputFilter::post('voucher_code') ?: InputFilter::get('code');

        if (empty($code)) {
            $pendingVouchers = $voucherRepo->findPendingByOpenid($openid, 2);
            if (count($pendingVouchers) > 1) {
                // M6: 标记型异常，PublishController catch 识别后跳"待使用"卡券列表，让用户挑选
                throw new Exception('MULTIPLE_PENDING_VOUCHERS:您有多张待使用卡券，请到我的订单选择具体卡券后再核销');
            }
            $code = $pendingVouchers[0]['voucher_code'] ?? null;
        }

        if (empty($code)) {
            throw new Exception('未找到可用卡券');
        }

        $db->beginTransaction();

        try {
            // 账户锁在卡券锁之前：注销、领取与核销按同一 subject 串行。
            (new AccountSubjectWriteGuard($db))->lockActiveAccount($openid);
            $voucher = $voucherRepo->findByCodeAndOpenidForUpdate((string) $code, $openid);

            if (!$voucher) {
                throw new DomainException(self::FAILURE_VOUCHER_UNAVAILABLE);
            }

            if ($refundRepo->findBlockingByVoucherId((int) $voucher['id'], true)) {
                throw new DomainException(self::FAILURE_VOUCHER_REFUNDING);
            }

            $pendingBlock = VoucherService::pendingBlockReason($voucher);
            if ($pendingBlock !== null) {
                $outcomes = [
                    VoucherService::PENDING_BLOCK_USED => self::FAILURE_VOUCHER_ALREADY_USED,
                    VoucherService::PENDING_BLOCK_EXPIRED => self::FAILURE_VOUCHER_EXPIRED,
                    VoucherService::PENDING_BLOCK_REFUNDING => self::FAILURE_VOUCHER_REFUNDING,
                    VoucherService::PENDING_BLOCK_REFUNDED => self::FAILURE_VOUCHER_REFUNDED,
                    VoucherService::PENDING_BLOCK_INVALID => self::FAILURE_VOUCHER_STATE_CHANGED,
                ];
                throw new DomainException($outcomes[$pendingBlock] ?? self::FAILURE_VOUCHER_STATE_CHANGED);
            }

            $formData = self::validateSubmitForm($request);

            $planConfig = VoucherService::getPlanConfig();
            $plan = $planConfig[$voucher['plan_type']] ?? $planConfig['standard'];

            $redeemedAt = time();
            $redeemedAtText = date('Y-m-d H:i:s', $redeemedAt);

            $orderFields = [
                'pay_name' => $formData['contactName'],
                'pay_number' => $formData['phone'],
                'pay_species' => $formData['species'],
                'pay_petname' => $formData['petName'],
                'pay_losttime' => $formData['lostTime'],
                'pay_lostarea' => $formData['lostArea'],
                'pay_province' => $formData['lostProvince'],
                'pay_city' => $formData['lostCity'],
                'pay_lostlocation' => $formData['lostLocation'],
                'pay_photos' => $formData['photos'],
                'pay_content' => $formData['petFeature'],
                'pay_pettype' => $formData['breed'],
                'pay_petsex' => $formData['gender'],
                'pay_petsize' => $formData['size'],
                'pay_furcolor' => $formData['color'],
                'pay_plan' => $voucher['price'],
                'vip_days' => $plan['days'] ?? 3,
                'pay_time' => $redeemedAtText,
                'pay_time_stamp' => $redeemedAt,
                'order_state' => OrderState::USING,
                'order_msg' => '生效中',
                'aftersales_state' => AftersalesState::NOT_APPLIED,
                'trade_state' => 'SUCCESS',
                'trade_code' => 0,
                'trade_msg' => OrderFoundingChannel::VOUCHER_TRADE_MSG
            ];

            // #410：表单提交时已立的待支付订单行（卡券 out_trade_no = 提交订单号）优先复用，
            // 同一笔购买不得出现两条订单。
            $outTradeNo = trim((string) ($voucher['out_trade_no'] ?? ''));
            $pendingRow = $outTradeNo !== ''
                ? $orderRepo->findResumeCheckoutSnapshotByOrderNumberAndOpenid($outTradeNo, $openid)
                : null;
            $pendingOrderId = is_array($pendingRow) && (int) ($pendingRow['pay_time_stamp'] ?? 0) <= 0
                ? (int) ($pendingRow['id'] ?? 0)
                : 0;

            if ($pendingOrderId > 0) {
                $orderNumber = $outTradeNo;
                $affected = $orderRepo->completePendingOrderRedemption($orderNumber, $openid, $orderFields);
                if ($affected === 0) {
                    // 并发下该行已被其他路径结算：拒绝核销，卡券保持 pending 可重试。
                    throw new DomainException(self::FAILURE_VOUCHER_STATE_CHANGED);
                }
                $orderId = $pendingOrderId;
            } else {
                $orderNumber = VoucherService::generateOrderNumber();
                $orderId = $orderRepo->insertFromVoucherRedemption(
                    ['order_number' => $orderNumber, 'openid' => $openid, 'submit_time' => $redeemedAtText]
                    + $orderFields
                );
            }

            $affected = $voucherRepo->transitionStatus(
                (int) $voucher['id'],
                VoucherStatus::PENDING,
                VoucherStatus::USED,
                [
                    'use_time' => date('Y-m-d H:i:s'),
                    'order_id' => $orderId,
                ]
            );
            if ($affected === 0) {
                throw new DomainException(self::FAILURE_VOUCHER_STATE_CHANGED);
            }

            // 更新关联草稿状态为 converted（若存在关联草稿）
            // 单点 SQL：不抽 DraftRepository（Phase 6 已确立"1 SQL 不抽 repo"判例）
            if (!empty($voucher['draft_id'])) {
                $db->update(
                    'wx_drafts',
                    [
                        'status'     => 'converted',
                        'updated_at' => date('Y-m-d H:i:s'),
                    ],
                    'id = ? AND status = ?',
                    [(int) $voucher['draft_id'], 'active']
                );
                Logger::channel('voucher')->info('[SubmissionService] Draft ' . (int) $voucher['draft_id'] . ' marked as converted');
            }

            $db->commit();

            Logger::channel('voucher')->info("[SubmissionService::redeemVoucher] Voucher used: code=" . LogSanitizer::voucherCode($code) . ", openid=" . LogSanitizer::openid($openid) . ", order=" . LogSanitizer::orderNumber($orderNumber));

            // AI 润色 + 短信通知：响应发送后异步执行，不阻塞用户 redirect
            // B4 (2026-05-08)：原本 triggerAiPolish 在 redeemVoucher 内部提前调 fastcgi_finish_request,
            // 导致 controller 设置的 Location header / json body 未发送。现改为 register_shutdown_function:
            // PHP shutdown 阶段 controller 响应已组装完成 → fastcgi_finish_request flush 响应 → 跑 AI/SMS
            $phone = (string) $formData['phone'];
            register_shutdown_function(function () use ($orderId, $phone, $orderNumber) {
                @ignore_user_abort(true);
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                self::triggerAiPolish((int) $orderId);
                self::triggerSmsNotice($phone, $orderNumber);
            });

            return [
                'success' => true,
                'order_number' => $orderNumber,
                'redirect' => "/app/order?n={$orderNumber}",
            ];

        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollback();
            }
            throw $e;
        }
    }

    /**
     * 验证核销表单输入，返回清洗后的数据
     */
    public static function validateSubmitForm(Request $request): array
    {
        $species = self::validateSpecies();
        $phone = self::validatePhone();
        [$lostArea, $lostProvince, $lostCity] = self::validateLostArea();
        $lostLocation = self::validateLostLocation();
        $lostTime = self::parseLostTime();
        $petName = self::validatePetName();
        $breed = self::validateBreed();
        $gender = self::validateGender();
        $size = self::validateSize();
        $color = self::validateColor();
        $contactName = self::validateContactName();
        $petFeature = self::validatePetFeature();
        $photos = self::parsePhotos($request);

        return compact(
            'species',
            'phone',
            'lostArea',
            'lostProvince',
            'lostCity',
            'lostLocation',
            'lostTime',
            'petName',
            'breed',
            'gender',
            'size',
            'color',
            'contactName',
            'petFeature',
            'photos'
        );
    }

    private static function validateSpecies(): string
    {
        $speciesInput = strtolower(InputFilter::post('species', 'cat'));
        $validSpecies = array_map('strtolower', array_keys(ConfigLoader::getSpecies()));
        if (!in_array($speciesInput, $validSpecies, true)) {
            $speciesInput = 'cat';
        }
        return strtoupper($speciesInput);
    }

    private static function validatePhone(): string
    {
        $phone = InputFilter::post('phone') ?: InputFilter::post('contact_phone');
        if (empty($phone) || !InputFilter::validatePhone($phone)) {
            throw new Exception('请填写有效的手机号');
        }
        return $phone;
    }

    /**
     * @return array{0:string,1:string,2:string}
     */
    private static function validateLostArea(): array
    {
        $lostArea = View::lostAreaStored(InputFilter::post('lost_area'));
        if (mb_strlen($lostArea) > 100) {
            throw new Exception('走失区域信息过长');
        }
        [$lostProvince, $lostCity] = self::parseLostAreaParts($lostArea);
        return [$lostArea, $lostProvince, $lostCity];
    }

    private static function validateLostLocation(): string
    {
        $lostLocation = InputFilter::post('lost_location');
        if (empty($lostLocation)) {
            throw new Exception('请填写走失地点');
        }
        if (mb_strlen($lostLocation) > 200) {
            throw new Exception('走失地点信息过长');
        }
        return $lostLocation;
    }

    private static function validatePetName(): string
    {
        $petName = trim(InputFilter::post('pet_name'));
        if ($petName === '') {
            throw new Exception('请填写宠物名字');
        }
        if (mb_strlen($petName) > 50) {
            throw new Exception('宠物名字过长');
        }
        return $petName;
    }

    private static function validateBreed(): string
    {
        $breed = InputFilter::post('breed');
        if (mb_strlen($breed) > 50) {
            throw new Exception('品种信息过长');
        }
        return $breed;
    }

    private static function validateGender(): string
    {
        $gender = InputFilter::post('gender');
        if ($gender !== '' && !in_array($gender, ['公', '母', '未知'], true)) {
            $gender = '';
        }
        return $gender;
    }

    private static function validateSize(): string
    {
        $size = InputFilter::post('size');
        if ($size !== '' && !in_array($size, ['小型', '中型', '大型'], true)) {
            $size = '';
        }
        return $size;
    }

    private static function validateColor(): string
    {
        $color = InputFilter::post('color');
        if (mb_strlen($color) > 50) {
            throw new Exception('毛色信息过长');
        }
        return $color;
    }

    private static function validateContactName(): string
    {
        $contactName = InputFilter::post('contact_name') ?: InputFilter::post('name');
        if (mb_strlen($contactName) > 20) {
            throw new Exception('联系人称呼过长');
        }
        return $contactName;
    }

    private static function validatePetFeature(): string
    {
        $petFeature = InputFilter::post('pet_feature') ?: InputFilter::post('description');
        if (mb_strlen($petFeature) > 500) {
            throw new Exception('特征描述过长');
        }
        return $petFeature;
    }

    /**
     * @return array{0:string,1:string}
     */
    private static function parseLostAreaParts(string $lostArea): array
    {
        $parts = preg_split('/[\s\/／,，]+/u', trim($lostArea)) ?: [];
        $parts = array_values(array_filter($parts, static fn($part) => $part !== ''));

        return [
            (string) ($parts[0] ?? ''),
            (string) ($parts[1] ?? ''),
        ];
    }

    /**
     * 解析并验证走失时间
     */
    private static function parseLostTime(): string
    {
        $lostTime = InputFilter::post('lost_time') ?: InputFilter::post('lost_date', date('Y-m-d'));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $lostTime)) {
            return date('Y-m-d');
        }

        $dateParts = explode('-', substr($lostTime, 0, 10));
        if (count($dateParts) === 3 && !checkdate((int)$dateParts[1], (int)$dateParts[2], (int)$dateParts[0])) {
            return date('Y-m-d');
        }

        if (strtotime(substr($lostTime, 0, 10)) > time()) {
            return date('Y-m-d');
        }

        return $lostTime;
    }

    /**
     * 解析并验证照片输入
     */
    private static function parsePhotos(Request $request): string
    {
        $post = $request->post(null);
        $input = !empty($post['photos']) ? $post['photos'] : (isset($post['pay_photos']) ? $post['pay_photos'] : '');

        if (!is_array($input)) {
            $input = trim((string) $input) === '' ? [] : [(string) $input];
        }

        if (count($input) > 9) {
            throw new Exception('照片数量不能超过9张');
        }

        $clean = [];
        foreach ($input as $url) {
            if (is_string($url) && mb_strlen($url, 'UTF-8') <= 500 && InputFilter::isAllowedPhotoUrl($url)) {
                $clean[] = InputFilter::sanitizeString($url);
            }
        }
        if ($clean === []) {
            throw new Exception('请至少上传 1 张宠物照片');
        }

        return json_encode($clean, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 触发 AI 润色（由调用方 register_shutdown_function 包裹，本函数专心跱 AI）
     *
     * 策略：
     *   - 任何异常静默吞掉，不报错予主流程
     *   - fastcgi_finish_request 由上层 register_shutdown_function 统一负责
     */
    private static function triggerAiPolish(int $orderId): void
    {
        if (!AiPolishService::isEnabled()) {
            return;
        }
        try {
            AiPolishService::polishSubmission($orderId);
        } catch (\Throwable $e) {
            Logger::channel('default')->warning('[SubmissionService::triggerAiPolish] ' . $e->getMessage());
        }
    }

    /**
     * 触发“订单完成”短信通知（fire-and-forget）
     *
     * 策略：
     *   - SmsDelivery::send 已对未配置/空模板 ID 静默 fallback，调用安全
     *   - 任何异常均静默吞掉（不阻断核销主流程）
     *   - 模板审核通过 + 配置 SMS_PROVIDER 后自动生效，零代码改动
     */
    private static function triggerSmsNotice(string $phone, string $orderNumber): void
    {
        try {
            SmsDelivery::send($phone, 'order_completed_notice', [$orderNumber]);
        } catch (\Throwable $e) {
            Logger::channel('default')->warning('[SubmissionService::triggerSmsNotice] ' . $e->getMessage());
        }
    }
}
