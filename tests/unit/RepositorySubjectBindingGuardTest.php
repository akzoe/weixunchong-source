<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 资源查询必须绑主体（openid / user_phone / signed token）。单参 by-id 只允许
 * 已评审的内部锁/快照，新增必须进 allowlist 并写明前置已按主体锁定。
 */
final class RepositorySubjectBindingGuardTest extends TestCase
{
    /**
     * Class::method => 为什么可以没有 openid/phone/token。
     *
     * @var array<string,string>
     */
    private const BY_ID_ALLOWLIST = [
        'OrderRepository::findDueForSearchSubmit' => '搜索引擎补偿队列按时间窗扫全表，不是按用户取资源',
        'RefundRequestRepository::findBlockingByVoucherId' => '调用方已用 openid 锁定卡券后再传入 voucher_id',
        'RefundRequestRepository::findLatestByVoucherId' => '调用方已用 openid 锁定卡券后再传入 voucher_id',
        'RefundRequestRepository::findGatewayPreconditionById' => '退款执行器在已批准退款单上按主键取网关快照，不暴露给用户 by-id HTTP',
        'RefundRequestRepository::lockGatewayPreconditionById' => '同上，短事务领取 dispatch ownership',
        'VoucherRepository::findRefundPayloadByOrderId' => '售后申请已用 order_number+openid 鉴权后再读 order_id',
        'VoucherRepository::findRefundUpdateSnapshotForUpdate' => '退款状态机在已锁定 voucher 行上按主键 FOR UPDATE',
        'VoucherRepository::lockAdminRefundVoucherById' => 'Admin 已登录且经二级密码/审计闸门后按券主键锁定，无公开 by-id HTTP',
        'VoucherRepository::lockForAdminVerification' => 'Admin 核销路径，主体是后台会话而非用户 openid',
        'RefundRequestRepository::lockStatusById' => '退款状态机内部按已批准请求主键推进，不暴露给用户 by-id HTTP',
        'RefundRequestRepository::lockForAdminReview' => 'Admin 审核路径，主体是后台会话而非用户 openid',
    ];

    public function testFindMethodsBindSubjectOrAreAllowlisted(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/core/modules', FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isFile() && substr($fileInfo->getFilename(), -14) === 'Repository.php') {
                $files[] = $fileInfo->getPathname();
            }
        }
        self::assertNotEmpty($files, '必须扫到 repository 文件');

        $violations = [];
        $seenAllowlist = [];

        foreach ($files as $path) {
            $relative = substr($path, strlen($root) + 1);
            $source = (string) file_get_contents($path);
            if (!preg_match('/^final class (\w+Repository)\b/m', $source, $classHit)) {
                continue;
            }
            $class = $classHit[1];
            foreach ($this->publicQueryMethods($source) as $method => $params) {
                $key = $class . '::' . $method;
                if (isset(self::BY_ID_ALLOWLIST[$key])) {
                    $seenAllowlist[$key] = true;
                    continue;
                }
                if ($this->hasSubjectParam($params)) {
                    continue;
                }
                if ($this->isIdentifierOnlyQuery($params)) {
                    $violations[] = $relative . ' ' . $key . '(' . $params . ') 是单参 by-id 查询；绑 openid/phone/token，或加入 BY_ID_ALLOWLIST 并写明前置主体锁';
                }
            }
        }

        $stale = array_diff(array_keys(self::BY_ID_ALLOWLIST), array_keys($seenAllowlist));
        self::assertSame([], $stale, 'allowlist 含已删除方法：' . implode(', ', $stale));
        self::assertSame([], $violations, implode("\n", $violations));
    }

    /**
     * @return array<string,string> method => raw param list
     */
    private function publicQueryMethods(string $source): array
    {
        $methods = [];
        if (preg_match_all(
            '/public function ((?:find|lock|get)\w+)\s*\(([^)]*)\)/',
            $source,
            $hits,
            PREG_SET_ORDER
        ) !== false) {
            foreach ($hits as $hit) {
                $methods[$hit[1]] = trim($hit[2]);
            }
        }
        return $methods;
    }

    private function hasSubjectParam(string $params): bool
    {
        return preg_match(
            '/\$(openid|user_phone|phone|public_id|publicId|token|claim_token|outTradeNo|refundNo|code|voucherCode|orderNumber|orderNumbers)\b/',
            $params
        ) === 1;
    }

    private function isIdentifierOnlyQuery(string $params): bool
    {
        if ($params === '') {
            return true;
        }
        $parts = array_map('trim', explode(',', $params));
        $identity = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (preg_match('/^(\??bool|bool)\s+\$forUpdate/', $part) === 1) {
                continue;
            }
            if (preg_match('/^(\??int|int)\s+\$limit/', $part) === 1) {
                continue;
            }
            $identity[] = $part;
        }
        if ($identity === []) {
            return true;
        }
        foreach ($identity as $part) {
            if (preg_match('/^(\??int|int)\s+\$(id|.+Id)\b/', $part) !== 1) {
                return false;
            }
        }
        return true;
    }
}
