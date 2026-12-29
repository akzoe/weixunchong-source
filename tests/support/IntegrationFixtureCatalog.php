<?php
declare(strict_types=1);

/**
 * Production-shaped integration fixtures behind a small scenario interface.
 *
 * Ordinary tests should use the scenario methods and cleanup(). Raw SQL stays
 * inside this implementation. faultInjectionSql() is the deliberate narrow
 * escape hatch for lock/concurrency and corrupted-state tests only.
 */
final class IntegrationFixtureCatalog
{
    private Database $db;
    private string $scope;

    /** @var array<int,array{order_number:string,voucher_code:string}> */
    private array $identities = [];

    /** @var string[] */
    private array $userOpenids = [];

    /** @var int[] */
    private array $refundRequestIds = [];

    public function __construct(Database $db, string $scope = 'ITFX')
    {
        $dbName = (string) (EnvConfig::get('DB_NAME') ?? '');
        if (PHP_SAPI !== 'cli' || preg_match('/_test$/', $dbName) !== 1) {
            throw new LogicException('Integration fixtures require a CLI *_test database');
        }

        $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $scope));
        $this->db = $db;
        $this->scope = trim($normalized, '_') !== '' ? trim($normalized, '_') : 'ITFX';
    }

    /**
     * Create a paid order and its bound voucher.
     *
     * @param array<string,mixed> $options Identity keys: order_number,
     *        voucher_code, openid. Row overrides: order, voucher, user.
     * @return array{order_id:int,order_number:string,voucher_id:int,voucher_code:string,openid:string}
     */
    public function paidOrder(array $options = []): array
    {
        $token = $this->token((string) ($options['suffix'] ?? 'PAID'));
        $orderNumber = (string) ($options['order_number'] ?? $this->orderNumber($token));
        $voucherCode = (string) ($options['voucher_code'] ?? $this->voucherCode($token));
        $openid = (string) ($options['openid'] ?? ('o' . $this->scope . '_' . $token));
        $now = date('Y-m-d H:i:s');
        $paidAt = time() - 3600;

        $this->resetIdentity($orderNumber, $voucherCode);
        $this->ensureUser($openid, $this->rowOverrides($options, 'user'));

        $order = array_merge([
            'order_number' => $orderNumber,
            'openid' => $openid,
            'pay_name' => 'Integration Fixture',
            'pay_number' => '13800138000',
            'pay_species' => 'CAT',
            'pay_petname' => 'Fixture Pet',
            'pay_pettype' => '中华田园猫',
            'pay_petsex' => '母',
            'pay_petsize' => '小型',
            'pay_furcolor' => '白色',
            'pay_losttime' => date('Y-m-d', strtotime('-1 day')),
            'pay_lostarea' => '上海市 浦东新区',
            'pay_province' => '上海市',
            'pay_city' => '上海市',
            'pay_district' => '浦东新区',
            'pay_lostlocation' => '测试地点',
            'pay_content' => 'Production-compatible integration fixture.',
            'pay_photos' => '[]',
            'pay_plan' => 138.00,
            'vip_days' => 7,
            'order_state' => 'USING',
            'order_msg' => '生效中',
            'submit_time' => $now,
            'pay_time' => date('Y-m-d H:i:s', $paidAt),
            'pay_time_stamp' => $paidAt,
            'trade_state' => 'SUCCESS',
            'trade_code' => 0,
            'trade_msg' => 'Integration fixture paid',
            'aftersales_state' => 'NOT_APPLIED',
            'ai_polished_text' => '',
            'ai_polish_status' => 'done',
        ], $this->rowOverrides($options, 'order'));
        $order['order_number'] = $orderNumber;
        $order['openid'] = $openid;
        $orderId = (int) $this->db->insert('wx_submitted_info', $order);

        $voucher = array_merge($this->voucherDefaults($voucherCode, $openid, $orderNumber), [
            'status' => 'used',
            'auto_use' => 1,
            'auto_use_species' => (string) ($order['pay_species'] ?? 'CAT'),
            'use_time' => $now,
            'order_id' => $orderId,
            'purchase_time' => date('Y-m-d H:i:s', $paidAt),
        ], $this->rowOverrides($options, 'voucher'));
        $voucher['voucher_code'] = $voucherCode;
        $voucher['user_openid'] = $openid;
        $voucher['out_trade_no'] = $orderNumber;
        $voucherId = (int) $this->db->insert('wx_voucher', $voucher);

        return [
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'voucher_id' => $voucherId,
            'voucher_code' => $voucherCode,
            'openid' => $openid,
        ];
    }

    /**
     * Create a paid, unused voucher eligible for refund.
     *
     * @param array<string,mixed> $options Identity keys: order_number,
     *        voucher_code, openid. Row overrides: voucher, user.
     * @return array{voucher_id:int,voucher_code:string,order_number:string,openid:string}
     */
    public function refundableVoucher(array $options = []): array
    {
        $token = $this->token((string) ($options['suffix'] ?? 'VOUCHER'));
        $orderNumber = (string) ($options['order_number'] ?? $this->orderNumber($token));
        $voucherCode = (string) ($options['voucher_code'] ?? $this->voucherCode($token));
        $openid = (string) ($options['openid'] ?? ('o' . $this->scope . '_' . $token));

        $this->resetIdentity($orderNumber, $voucherCode);
        if ($openid !== '') {
            $this->ensureUser($openid, $this->rowOverrides($options, 'user'));
        }

        $voucher = array_merge(
            $this->voucherDefaults($voucherCode, $openid !== '' ? $openid : null, $orderNumber),
            $this->rowOverrides($options, 'voucher')
        );
        $voucher['voucher_code'] = $voucherCode;
        if ($openid !== '') {
            $voucher['user_openid'] = $openid;
        }
        $voucherId = (int) $this->db->insert('wx_voucher', $voucher);

        return [
            'voucher_id' => $voucherId,
            'voucher_code' => $voucherCode,
            'order_number' => $orderNumber,
            'openid' => $openid,
        ];
    }

    /**
     * Create a refundable voucher plus a pending refund request.
     *
     * @param array<string,mixed> $options Same identity keys as
     *        refundableVoucher(); row overrides: voucher, refund, user.
     * @return array{voucher_id:int,voucher_code:string,order_number:string,openid:string,request_id:int}
     */
    public function pendingRefund(array $options = []): array
    {
        $fixture = $this->refundableVoucher($options);
        $refund = array_merge([
            'voucher_id' => $fixture['voucher_id'],
            'voucher_code' => $fixture['voucher_code'],
            'user_openid' => $fixture['openid'] !== '' ? $fixture['openid'] : null,
            'user_phone' => '13800138000',
            'refund_reason' => 'Integration fixture refund',
            'refund_amount' => 138.00,
            'status' => 'pending',
        ], $this->rowOverrides($options, 'refund'));
        $refund['voucher_id'] = $fixture['voucher_id'];
        $refund['voucher_code'] = $fixture['voucher_code'];
        $requestId = (int) $this->db->insert('wx_refund_requests', $refund);
        $this->refundRequestIds[] = $requestId;

        return $fixture + ['request_id' => $requestId];
    }

    /**
     * Create a live admin user and authenticated admin session.
     *
     * @param array<string,mixed> $options Keys: openid, username,
     *        admin_username; row overrides: user.
     * @return array{openid:string,admin_username:string}
     */
    public function adminSession(array $options = []): array
    {
        $openid = (string) ($options['openid'] ?? ('o' . $this->scope . '_ADMIN'));
        $adminUsername = (string) ($options['admin_username'] ?? 'fixture_admin');
        $user = array_merge([
            'username' => (string) ($options['username'] ?? 'Integration Admin'),
            'admin_role' => 'admin',
        ], $this->rowOverrides($options, 'user'));
        $user['admin_role'] = 'admin';
        $this->ensureUser($openid, $user);

        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_username'] = $adminUsername;
        $_SESSION['admin_role'] = 'admin';
        $_SESSION['admin_openid'] = $openid;
        $_SESSION['admin_ip'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $_SESSION['admin_ua'] = $_SERVER['HTTP_USER_AGENT'] ?? 'PHPUnit';

        return ['openid' => $openid, 'admin_username' => $adminUsername];
    }

    /** Remove every row created through this catalog, in FK-safe order. */
    public function cleanup(): void
    {
        foreach (array_values(array_unique($this->refundRequestIds)) as $requestId) {
            $this->executeFixtureSql('DELETE FROM wx_refund_requests WHERE id = ?', [$requestId]);
        }
        foreach (array_reverse($this->identities) as $identity) {
            $this->deleteIdentity($identity['order_number'], $identity['voucher_code']);
        }
        foreach (array_values(array_unique($this->userOpenids)) as $openid) {
            $this->executeFixtureSql('DELETE FROM wx_users WHERE openid = ?', [$openid]);
        }
        $this->identities = [];
        $this->userOpenids = [];
        $this->refundRequestIds = [];
    }

    /**
     * Deliberate escape hatch for concurrency and corrupted-state tests only.
     * INSERT/DELETE and arbitrary session mutation remain unavailable.
     *
     * @param mixed[] $params
     * @return mixed
     */
    public function faultInjectionSql(string $sql, array $params = [])
    {
        if (strpos($sql, ';') !== false
            || (preg_match('/^\s*UPDATE\s+wx_[A-Za-z0-9_]+\s+SET\b/i', $sql) !== 1
                && preg_match('/^\s*SET\s+SESSION\s+innodb_lock_wait_timeout\s*=\s*(?:\?|[1-9]\d*)\s*$/i', $sql) !== 1)) {
            throw new InvalidArgumentException('Fault injection only permits wx_* UPDATE or lock wait timeout');
        }

        return $this->executeFixtureSql($sql, $params);
    }

    /** @param array<string,mixed> $overrides */
    private function ensureUser(string $openid, array $overrides = []): void
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'openid' => $openid,
            'username' => 'Integration Fixture',
            'avatar_url' => '',
            'admin_role' => null,
            'registration_time' => $now,
            'last_visit_time' => $now,
        ], $overrides);
        $row['openid'] = $openid;

        $existing = $this->db->getRow('SELECT id FROM wx_users WHERE openid = ?', [$openid]);
        if ($existing === null) {
            $this->db->insert('wx_users', $row);
        } elseif ($overrides !== []) {
            unset($row['openid'], $row['registration_time']);
            $this->db->update('wx_users', $row, 'openid = ?', [$openid]);
        }
        $this->userOpenids[] = $openid;
    }

    /** @return array<string,mixed> */
    private function voucherDefaults(string $voucherCode, ?string $openid, string $orderNumber): array
    {
        return [
            'voucher_code' => $voucherCode,
            'user_openid' => $openid,
            'user_phone' => '13800138000',
            'plan_type' => 'standard',
            'price' => 138.00,
            'status' => 'pending',
            'auto_use' => 0,
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
            'wx_transaction_id' => 'WX_' . substr(hash('sha256', $voucherCode), 0, 24),
            'out_trade_no' => $orderNumber,
            'source' => 'integration_fixture',
            'payment_channel' => 'wechat',
            'ip' => '127.0.0.1',
        ];
    }

    private function resetIdentity(string $orderNumber, string $voucherCode): void
    {
        $this->deleteIdentity($orderNumber, $voucherCode);
        $this->identities[] = [
            'order_number' => $orderNumber,
            'voucher_code' => $voucherCode,
        ];
    }

    private function deleteIdentity(string $orderNumber, string $voucherCode): void
    {
        $this->executeFixtureSql('DELETE FROM wx_refund_requests WHERE voucher_code = ?', [$voucherCode]);
        $this->executeFixtureSql('DELETE FROM wx_order_status WHERE order_number = ?', [$orderNumber]);
        $this->executeFixtureSql('DELETE FROM wx_voucher WHERE voucher_code = ? OR out_trade_no = ?', [$voucherCode, $orderNumber]);
        $this->executeFixtureSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
        $this->executeFixtureSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', [$orderNumber]);
    }

    /** @param array<string,mixed> $options @return array<string,mixed> */
    private function rowOverrides(array $options, string $key): array
    {
        $value = $options[$key] ?? [];
        if (!is_array($value)) {
            throw new InvalidArgumentException($key . ' fixture overrides must be an array');
        }
        return $value;
    }

    private function token(string $suffix): string
    {
        $token = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', $suffix));
        return substr(trim($token, '_') !== '' ? trim($token, '_') : 'ROW', 0, 24);
    }

    private function orderNumber(string $token): string
    {
        return 'IT' . substr(hash('sha256', $this->scope . ':O:' . $token), 0, 30);
    }

    private function voucherCode(string $token): string
    {
        return substr($this->scope . '_' . $token, 0, 32);
    }

    /**
     * @param mixed[] $params
     * @return mixed
     */
    private function executeFixtureSql(string $sql, array $params = [])
    {
        if (method_exists($this->db, 'executeTestSql')) {
            return $this->db->executeTestSql($sql, $params);
        }

        // Isolated stage-E worktree compatibility. The target branch provides
        // executeTestSql(); callers still cannot cross this private seam.
        return $this->db->query($sql, $params);
    }
}
