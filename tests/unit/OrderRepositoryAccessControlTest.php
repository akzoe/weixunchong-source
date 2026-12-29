<?php

use PHPUnit\Framework\TestCase;

/**
 * OWASP A01:2021 Broken Access Control 守护测试。
 *
 * 静态扫描 OrderRepository 的公开方法签名，确保不存在「仅按 ID/Number/Code/Token
 * 单参数查询」的不鉴权接口（IDOR footgun）。
 *
 * 历史背景：findByOrderNumber(string) 在 2026-05-08 删除前是孤儿 footgun（零真实
 * 调用方），但其存在本身就是合规风险——任何未来开发者直接调用都会引入越权。本测
 * 试守护「by-id 查询必须同时接受资源主体 ID（openid / phone / token）」的契约。
 *
 * 例外：列表类查询（findListPageByOpenid 等）已自带主体 ID；按状态 / 城市等次级条件
 * 查询参数列已含主体 ID，不在守护范围。
 */
final class OrderRepositoryAccessControlTest extends TestCase
{
    /**
     * 方法名出现 By<资源标识> 即视作「按资源标识查询」的风险信号。
     * 不限定 find 前缀（get/load/query 等同样危险），也不因 By...And<复合条件> 而豁免
     * —— 是否越权由参数列是否含主体决定，绝不靠命名启发式提前放过。
     */
    private const ID_LIKE_NAME = '/By(OrderNumber|Id|Code|Token|TradeNo|TransactionId|VoucherCode)/i';

    private static function looksLikeByIdQuery(string $name): bool
    {
        return preg_match(self::ID_LIKE_NAME, $name) === 1;
    }

    /** @param string[] $paramNames */
    private static function hasSubjectParam(array $paramNames): bool
    {
        foreach ($paramNames as $paramName) {
            if (preg_match('/openid|phone|userId|user_id|token|role/i', $paramName)) {
                return true;
            }
        }
        return false;
    }

    public function testNoUnauthenticatedByIdQueryExists(): void
    {
        $repoFile = dirname(__DIR__, 2) . '/core/modules/OrderRecords/OrderRepository.php';
        $this->assertFileExists($repoFile);

        $reflection = new ReflectionClass(OrderRepository::class);
        $offenders = [];

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->getDeclaringClass()->getName() !== OrderRepository::class) {
                continue;
            }

            $name = $method->getName();
            if (!self::looksLikeByIdQuery($name)) {
                continue;
            }

            $params = array_map(static fn(ReflectionParameter $p) => $p->getName(), $method->getParameters());
            if (!self::hasSubjectParam($params)) {
                $offenders[] = sprintf('%s(%s)', $name, implode(', ', $params));
            }
        }

        $this->assertEmpty(
            $offenders,
            "OrderRepository 出现疑似 IDOR footgun 接口（by-id 查询无主体 ID 参数）：\n  - "
            . implode("\n  - ", $offenders)
            . "\n\n修复：把 method 重命名为 findByXxxAnd<Subject>(...) 并加 \$openid/\$phone 参数；"
            . "公开页场景请在控制器层直接写 SQL 并加 @public-by-design 注释。"
        );
    }

    public function testScannerFlagsByIdRegardlessOfPrefixOrCompoundCondition(): void
    {
        // 守护「守护器」自身：旧 find.*By...(?!.*And) 命名启发式会放过两类真实越权命名——
        //   ① 非 find 前缀（getByOrderNumber / loadByCode）
        //   ② By<资源标识>And<非主体条件>（findByIdAndStatus，And 后是 Status 而非 openid/phone）
        // 现在一律识别为 by-id 查询，交由参数主体检查裁决，不靠命名提前豁免。
        self::assertTrue(self::looksLikeByIdQuery('getByOrderNumber'), '非 find 前缀的 by-id 查询须被识别');
        self::assertTrue(self::looksLikeByIdQuery('findByIdAndStatus'), 'By<标识>And<非主体> 须被识别（不得因含 And 放过）');
        self::assertTrue(self::looksLikeByIdQuery('findByVoucherCode'), 'by-code 查询须被识别');

        // 越权判定 = 像 by-id 查询 且 参数列无主体
        self::assertFalse(self::hasSubjectParam(['id', 'status']), 'id+status 不含主体，应判为越权');
        self::assertTrue(self::hasSubjectParam(['orderNumber', 'openid']), 'orderNumber+openid 含主体');

        // 主体在场即安全（不误报）：findByOrderNumberAndOpenid 不算越权
        self::assertTrue(
            self::looksLikeByIdQuery('findByOrderNumberAndOpenid') && self::hasSubjectParam(['orderNumber', 'openid']),
            '带主体的复合查询不得被误报'
        );
    }

    public function testDetailLookupExistsAndRequiresBothParams(): void
    {
        $reflection = new ReflectionClass(OrderRepository::class);
        $this->assertTrue($reflection->hasMethod('findDetailByOrderNumberAndOpenid'));

        $method = $reflection->getMethod('findDetailByOrderNumberAndOpenid');
        $this->assertSame(2, $method->getNumberOfRequiredParameters(),
            'findDetailByOrderNumberAndOpenid 必须强制接受两个参数');
    }

    /**
     * G07-AC1：订单列表数据源四查询空主体必须 fail-closed——返回空集且零 DB 访问。
     * 毒化全局 Database 单例：任何触库调用直接抛异常，证明守卫先于查询。
     */
    public function testListQueriesFailClosedWithoutSubjectAndNeverTouchDb(): void
    {
        $property = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $previous = $property->getValue();
        $property->setValue(null, new class {
            public function __call(string $name, array $args)
            {
                throw new RuntimeException("空主体不得触库：{$name}");
            }
        });

        try {
            $repo = new OrderRepository();
            $this->assertSame([], $repo->findAccountProjectionRowsByOpenid(''));
            $this->assertSame([], $repo->findListRowsByOpenidAndOrderNumbers('', ['20260416150813abcdef12']));
            $this->assertSame([], $repo->findListRowsByOpenidAndOrderNumbers('oSomeone', []));
            $this->assertSame([], $repo->findListPageByOpenid('', 21));
            $this->assertSame([], $repo->findPendingVouchersAsOrderRows(''));
        } finally {
            $property->setValue(null, $previous);
        }
    }

    /**
     * G07-AC1：列表查询 SQL 必须携带主体过滤列（openid / user_openid）。
     * 源码级钉死，防止未来把 WHERE 主体条件改成可选参数。
     */
    public function testListQuerySqlAlwaysFiltersBySubjectColumn(): void
    {
        $repo = (string) file_get_contents(dirname(__DIR__, 2) . '/core/modules/OrderRecords/OrderRepository.php');

        foreach ([
            ['findAccountProjectionRowsByOpenid', 'openid = ?'],
            ['findListRowsByOpenidAndOrderNumbers', 'openid = ? AND order_number IN'],
            ['findListPageByOpenid', 'openid = ?'],
            ['findPendingVouchersAsOrderRows', 'v.user_openid = ?'],
        ] as [$method, $needle]) {
            $start = strpos($repo, "public function {$method}(");
            $this->assertIsInt($start, "{$method} 应存在");
            $body = substr($repo, $start, strpos($repo, 'public function', $start + 10) ?: null);
            $this->assertStringContainsString($needle, (string) $body, "{$method} SQL 缺主体过滤 {$needle}");
        }
    }
}
