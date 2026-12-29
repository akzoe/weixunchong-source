<?php
/**
 * HomePrefillService — 首页表单预填数据的存储 / 读取 / 过期清理
 *
 * 背景（2026-04-27 T3 抽取）：
 *   原本 `BuyController` 与 `PublishController` 各自维护一份
 *   `HOME_PREFILL_SESSION_KEY` const 与读写逻辑（共 ~120 行重复代码）。
 *   抽取为 service 后：
 *     - 唯一 SESSION_KEY 来源
 *     - 唯一字段白名单 / TTL 校验逻辑
 *     - controller 仅负责 HTTP edge（接收 Request / 返回 Response）
 *
 * 数据流：
 *   首页 form submit → BuyController::pay
 *     → HomePrefillService::store($request)             // 写 session
 *   待付款续付签发 checkout
 *     → HomePrefillService::restoreThisOrder(...)       // 这一单盖过草稿，并绑定订单号
 *   GET /app/（支付恢复 / checkout 返回）
 *     → HomeController::index
 *     → HomePrefillService::getRaw()                    // 读 session → jsData.homePrefill
 *
 * TTL：默认 86400 秒（24h），可由 `voucher.home_prefill_ttl` 配置覆盖
 */
class HomePrefillService
{
    public const SESSION_KEY = 'wxc_home_publish_prefill';
    public const RESTORE_ORDER_SESSION_KEY = 'wxc_restore_this_order';

    /** @var array<string,int> */
    private const FIELD_LIMITS = [
        'pet_name'      => 50,
        'breed'         => 50,
        'color'         => 50,
        'lost_date'     => 10,
        'lost_area'     => 100,
        'lost_location' => 200,
        'contact_name'  => 20,
        'contact_phone' => 11,
        'description'   => 500,
    ];

    /**
     * @param array<string,mixed> $raw
     * @return array<string,string>
     */
    private static function normalize(array $raw): array
    {
        $normalized = [];
        foreach (self::FIELD_LIMITS as $field => $limit) {
            $normalized[$field] = InputFilter::sanitizeString($raw[$field] ?? '', $limit);
        }

        return $normalized;
    }

    /**
     * @param array<string,mixed> $raw
     * @param mixed $photosInput
     * @return array<string,mixed>
     */
    private static function assemblePrefill(array $raw, $photosInput): array
    {
        $species = strtoupper(InputFilter::sanitizeString((string) ($raw['species'] ?? ''), 10));
        if (!HomeFormFields::isValidSpecies($species)) {
            $species = '';
        }

        $gender = InputFilter::sanitizeString((string) ($raw['gender'] ?? ''), 10);
        if (!in_array($gender, HomeFormFields::GENDERS, true)) {
            $gender = '';
        }

        $size = InputFilter::sanitizeString((string) ($raw['size'] ?? ''), 10);
        if (!in_array($size, HomeFormFields::SIZES, true)) {
            $size = '';
        }

        $lostDate = InputFilter::sanitizeString((string) ($raw['lost_date'] ?? ''), 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $lostDate)) {
            $lostDate = '';
        } else {
            $parts = explode('-', $lostDate);
            if (count($parts) !== 3 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {
                $lostDate = '';
            }
        }

        $contactPhone = InputFilter::sanitizeString((string) ($raw['contact_phone'] ?? ''), 11);
        if (!InputFilter::validatePhone($contactPhone)) {
            $contactPhone = '';
        }

        if (!is_array($photosInput)) {
            $photosInput = [];
        }
        $photos = [];
        foreach (array_slice($photosInput, 0, 9) as $url) {
            if (!is_scalar($url)) {
                continue;
            }
            $cleanUrl = InputFilter::sanitizeString((string)$url, 500);
            if ($cleanUrl !== '' && InputFilter::isAllowedPhotoUrl($cleanUrl)) {
                $photos[] = $cleanUrl;
            }
        }

        return array_merge(
            self::normalize($raw),
            [
                'species'       => $species,
                'gender'        => $gender,
                'size'          => $size,
                'lost_date'     => $lostDate,
                'contact_phone' => $contactPhone,
                'photos'        => $photos,
                'captured_at'   => time(),
            ]
        );
    }

    /** @param array<string,mixed> $prefill */
    private static function hasCoreData(array $prefill): bool
    {
        return $prefill['pet_name'] !== '' || $prefill['lost_location'] !== '' || !empty($prefill['photos']);
    }

    /**
     * 从首页 form post 抽取并 sanitize 后存入 session。
     * 仅当含有"核心数据"（pet_name / lost_location / photos 任一非空）时写入。
     */
    public static function store(Request $request): void
    {
        self::pruneIfExpired();

        $prefill = self::assemblePrefill($request->post(), $request->post('pay_photos', []));
        if (!self::hasCoreData($prefill)) {
            return;
        }

        $_SESSION[self::SESSION_KEY] = $prefill;
    }

    /**
     * 待付款续付快照写入首页预填，并绑定这一单订单号。
     * 订单号只放在独立 session key，不进入 getRaw()。
     *
     * @param array<string,mixed> $snapshot
     */
    public static function restoreThisOrder(array $snapshot, string $orderNumber): void
    {
        self::pruneIfExpired();

        $photosInput = $snapshot['photos'] ?? $snapshot['pay_photos'] ?? [];
        $prefill = self::assemblePrefill($snapshot, $photosInput);
        $planType = trim((string) ($snapshot['plan_type'] ?? ''));
        if (ConfigLoader::isValidPlan($planType)) {
            $prefill['plan_type'] = $planType;
        }
        if (!self::hasCoreData($prefill)) {
            return;
        }

        $_SESSION[self::SESSION_KEY] = $prefill;
        $orderNumber = trim($orderNumber);
        if (InputFilter::validateOrderNumber($orderNumber)) {
            $_SESSION[self::RESTORE_ORDER_SESSION_KEY] = $orderNumber;
        }
    }

    public static function restoreOrderNumber(): string
    {
        self::pruneIfExpired();
        $orderNumber = trim((string) ($_SESSION[self::RESTORE_ORDER_SESSION_KEY] ?? ''));
        return InputFilter::validateOrderNumber($orderNumber) ? $orderNumber : '';
    }

    public static function clearRestoreOrderNumber(): void
    {
        unset($_SESSION[self::RESTORE_ORDER_SESSION_KEY]);
    }

    /**
     * 取原始 prefill（不做物种过滤），用于 BuyController::preview 等场景。
     * 过期则返回 null 并清理 session。
     */
    public static function getRaw(): ?array
    {
        self::pruneIfExpired();
        $prefill = $_SESSION[self::SESSION_KEY] ?? null;
        return is_array($prefill) ? $prefill : null;
    }

    /**
     * TTL 过期则清理。被 store / getRaw 透明调用。
     */
    private static function pruneIfExpired(): void
    {
        $prefill = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($prefill)) {
            unset($_SESSION[self::SESSION_KEY], $_SESSION[self::RESTORE_ORDER_SESSION_KEY]);
            return;
        }

        $capturedAt = (int)($prefill['captured_at'] ?? 0);
        $ttl = ConfigLoader::getTimeout('voucher.home_prefill_ttl', 86400);
        if ($capturedAt <= 0 || (time() - $capturedAt) > $ttl) {
            unset($_SESSION[self::SESSION_KEY], $_SESSION[self::RESTORE_ORDER_SESSION_KEY]);
        }
    }
}
