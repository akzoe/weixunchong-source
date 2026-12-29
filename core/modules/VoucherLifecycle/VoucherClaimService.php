<?php
/**
 * VoucherClaimService — 匿名支付 voucher → 网页微信 OpenID 绑定
 *
 * 背景：
 *   微信外 H5 / 支付宝用户支付时没有 openid，voucher 入库时 user_openid IS NULL。
 *   旧链路（PhoneBindingService + /app/phone + SMS）已下线；现统一通过
 *   一次性 claim_token 链接完成 OpenID 绑定。
 *
 * 入口：GET /app/voucher/claim?code=<voucher_code>&token=<plaintext_claim_token>
 *   → 当前会话必须已 OAuth（外层 controller 触发 OAuth 跳转）
 *   → 校验 token 通过后把 voucher 与同订单的 wx_submitted_info 写入当前 openid
 *
 * 安全模型：
 *   - claim_token 由 PaymentReturn 在匿名支付成功页时签发，存 sha256 hash（VoucherClaimService::issueClaimToken）
 *   - 当前用 hash_equals 时序安全比较
 *   - 一次绑定后 voucher.user_openid 不为 NULL，再次扫码会进入 idempotent / conflict 分支
 *   - 不再做任何手机号/短信交互
 */

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';

class VoucherClaimService
{
    public const REASON_INVALID_PARAMS    = 'invalid_params';
    public const REASON_VOUCHER_NOT_FOUND = 'voucher_not_found';
    public const REASON_TOKEN_MISMATCH    = 'token_mismatch';
    public const REASON_ALREADY_OWNED     = 'already_owned';        // 已是当前 openid
    public const REASON_OWNED_BY_OTHER    = 'owned_by_other';       // 被他人绑定
    public const REASON_NOT_PENDING       = 'not_pending';          // 非 pending / 已过期
    public const REASON_DB_ERROR          = 'db_error';
    public const REASON_OK                = 'ok';

    public static function issueClaimToken(string $voucherCode): string
    {
        if ($voucherCode === '') {
            return '';
        }

        $token = self::generateClaimToken();
        $hash = hash('sha256', $token);

        $affected = (new VoucherRepository())->issueClaimTokenHashIfEmpty($voucherCode, $hash);

        return $affected === 1 ? $token : '';
    }

    public static function verifyClaimToken(string $voucherCode, string $token): bool
    {
        if ($voucherCode === '' || $token === '') {
            return false;
        }

        $stored = (new VoucherRepository())->findClaimTokenHashByCode($voucherCode);
        if ($stored === '') {
            return false;
        }

        return hash_equals($stored, hash('sha256', $token));
    }

    /**
     * 把 voucher 与同订单 wx_submitted_info 关联到 openid。
     *
     * @return array{
     *   success: bool,
     *   reason: string,
     *   voucher_code: string,
     *   order_number: string,
     *   bound_voucher: int,
     *   bound_submissions: int,
     * }
     */
    public static function claim(string $voucherCode, string $token, string $openid): array
    {
        $base = [
            'success' => false,
            'reason' => self::REASON_INVALID_PARAMS,
            'voucher_code' => $voucherCode,
            'order_number' => '',
            'bound_voucher' => 0,
            'bound_submissions' => 0,
        ];

        if ($voucherCode === '' || $token === '' || $openid === '') {
            return $base;
        }

        $db = Database::getInstance();
        $voucherRepo = new VoucherRepository($db);
        $orderRepo = new OrderRepository($db);
        $row = $voucherRepo->findClaimPayloadByCodeForAnonymousClaim($voucherCode);
        if (!$row) {
            $base['reason'] = self::REASON_VOUCHER_NOT_FOUND;
            return $base;
        }

        $orderNumber = (string) ($row['out_trade_no'] ?? '');
        $base['order_number'] = $orderNumber;

        // 归属判定先于状态门：同人已核销券再点收藏链接应幂等跳订单，而非「已失效」死路；
        // 他人则先答归属（owned_by_other）再谈状态。
        $existingOpenid = $row['user_openid'] !== null ? (string) $row['user_openid'] : '';
        if ($existingOpenid !== '') {
            if (hash_equals($existingOpenid, $openid)) {
                // 同人重复扫码必须补写仍为空的订单属主；成功才算完整权属。
                return self::recoverOwnedClaim($db, $orderRepo, $voucherCode, $orderNumber, $openid, $base);
            }
            $base['reason'] = self::REASON_OWNED_BY_OTHER;
            Logger::channel('voucher')->warning(
                '[VoucherClaim] owned by other: voucher=' . LogSanitizer::voucherCode($voucherCode)
                . ', existing=' . LogSanitizer::openid($existingOpenid)
                . ', request=' . LogSanitizer::openid($openid)
            );
            return $base;
        }

        try {
            self::assertPending($row, '领取');
        } catch (Throwable $e) {
            $base['reason'] = self::REASON_NOT_PENDING;
            return $base;
        }

        $storedHash = (string) ($row['claim_token_hash'] ?? '');
        $actualHash = hash('sha256', $token);
        if ($storedHash === '' || !hash_equals($storedHash, $actualHash)) {
            $base['reason'] = self::REASON_TOKEN_MISMATCH;
            Logger::channel('voucher')->warning(
                '[VoucherClaim] token mismatch: voucher=' . LogSanitizer::voucherCode($voucherCode)
                . ', openid=' . LogSanitizer::openid($openid)
            );
            return $base;
        }

        try {
            $writeResult = $db->runInTransaction(static function () use (
                $db,
                $voucherRepo,
                $orderRepo,
                $voucherCode,
                $orderNumber,
                $openid
            ): array {
                return self::bindClaim($db, $voucherRepo, $orderRepo, $voucherCode, $orderNumber, $openid);
            });
        } catch (Throwable $e) {
            Logger::channel('voucher')->error(
                '[VoucherClaim] account-bound write failed: ' . $e->getMessage()
                . ' voucher=' . LogSanitizer::voucherCode($voucherCode)
            );
            $base['reason'] = self::REASON_DB_ERROR;
            return $base;
        }

        $base = array_merge($base, $writeResult);
        if ($base['reason'] !== self::REASON_OK) {
            return $base;
        }

        Logger::channel('voucher')->info(
            '[VoucherClaim] success: voucher=' . LogSanitizer::voucherCode($voucherCode)
            . ', order=' . LogSanitizer::orderNumber($orderNumber)
            . ', openid=' . LogSanitizer::openid($openid)
            . ', submissions=' . $base['bound_submissions']
        );

        return $base;
    }

    /**
     * @return array{success:bool,reason:string,bound_voucher:int,bound_submissions:int}
     */
    private static function bindClaim(
        Database $db,
        VoucherRepository $voucherRepo,
        OrderRepository $orderRepo,
        string $voucherCode,
        string $orderNumber,
        string $openid
    ): array {
        // 账户锁在卡券/订单锁之前：注销与领取按同一 subject 串行。
        (new AccountSubjectWriteGuard($db))->lockActiveAccount($openid);
        $now = date('Y-m-d H:i:s');
        $affected = $voucherRepo->bindClaimOpenidIfEmpty($voucherCode, $openid, $now);

        if ($affected !== 1) {
            // 并发被另一会话写入 — 重新读一次决定 reason。
            $latestOpenid = (string) ($voucherRepo->findOwnerOpenidByCode($voucherCode) ?? '');
            $sameOwner = $latestOpenid !== '' && hash_equals($latestOpenid, $openid);
            if (!$sameOwner) {
                return [
                    'success' => false,
                    'reason' => self::REASON_OWNED_BY_OTHER,
                    'bound_voucher' => 0,
                    'bound_submissions' => 0,
                ];
            }
            return [
                'success' => true,
                'reason' => self::REASON_ALREADY_OWNED,
                'bound_voucher' => 0,
                'bound_submissions' => self::attachOrderOpenid($orderRepo, $orderNumber, $openid),
            ];
        }

        return [
            'success' => true,
            'reason' => self::REASON_OK,
            'bound_voucher' => 1,
            'bound_submissions' => self::attachOrderOpenid($orderRepo, $orderNumber, $openid),
        ];
    }

    /**
     * @param array{success:bool,reason:string,voucher_code:string,order_number:string,bound_voucher:int,bound_submissions:int} $base
     * @return array{success:bool,reason:string,voucher_code:string,order_number:string,bound_voucher:int,bound_submissions:int}
     */
    private static function recoverOwnedClaim(
        Database $db,
        OrderRepository $orderRepo,
        string $voucherCode,
        string $orderNumber,
        string $openid,
        array $base
    ): array {
        try {
            $boundSubmissions = (int) $db->runInTransaction(static function () use (
                $db,
                $orderRepo,
                $orderNumber,
                $openid
            ): int {
                (new AccountSubjectWriteGuard($db))->lockActiveAccount($openid);
                return self::attachOrderOpenid($orderRepo, $orderNumber, $openid);
            });
        } catch (Throwable $e) {
            Logger::channel('voucher')->error(
                '[VoucherClaim] owned-claim recovery failed: ' . $e->getMessage()
                . ' voucher=' . LogSanitizer::voucherCode($voucherCode)
            );
            $base['reason'] = self::REASON_DB_ERROR;
            return $base;
        }

        $base['success'] = true;
        $base['reason'] = self::REASON_ALREADY_OWNED;
        $base['bound_submissions'] = $boundSubmissions;
        return $base;
    }

    private static function attachOrderOpenid(
        OrderRepository $orderRepo,
        string $orderNumber,
        string $openid
    ): int {
        if ($orderNumber === '') {
            return 0;
        }
        return (int) $orderRepo->attachOpenidIfEmptyByOrderNumber($orderNumber, $openid);
    }

    private static function assertPending(array $voucher, string $action): void
    {
        VoucherService::assertPending($voucher, $action);
    }

    private static function generateClaimToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    /**
     * 构造对外可分享的 claim URL（绝对地址，供二维码 / 短信链接使用）。
     */
    public static function buildClaimUrl(string $voucherCode, string $token): string
    {
        $params = http_build_query([
            'code' => $voucherCode,
            'token' => $token,
        ]);
        return Config::getSiteUrl('/app/voucher/claim?' . $params);
    }
}
