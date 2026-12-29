<?php
declare(strict_types=1);

/**
 * canonical 记录型 fake Database（Q-03 收敛，2026-07-03 热核审查）。
 *
 * 单测隔离真库的唯一基建：此前 6 个测试文件各自内嵌「extends Database + 空构造 +
 * 可配置 getRow + 记录 updates/inserts」近亲类，每写一个新契约测试就繁殖一份。
 * 守卫 TestHarnessContractTest::testUnitTestsUseCanonicalFakeDatabase 禁止顶层再直接
 * extends Database（领域行为请子类化本类）。
 *
 * 用法：
 *   new RecordingFakeDatabase(['id' => 1])                 // getRow 固定返回
 *   new RecordingFakeDatabase(null)                        // getRow 查无此行
 *   new RecordingFakeDatabase(fn($sql, $p) => ...)         // 按 SQL 路由（callable 可抛异常模拟故障）
 * 断言面：updates / inserts / insertIgnores / deletes 结构化记录；calls 为跨方法时序流水
 * （'update:表名' / 'begin' / 'commit' / 'rollback'）；insert 返回 nextInsertId。
 */
class RecordingFakeDatabase extends Database
{
    /** @var callable|array<string,mixed>|null */
    private $rowProvider;

    /** @var callable|array<int,array<string,mixed>> */
    private $allProvider;

    /** @var array<int, array{table:string,data:array,where:string,params:array}> */
    public array $updates = [];

    /** @var array<int, array{table:string,data:array}> */
    public array $inserts = [];

    /** @var array<int, array{table:string,data:array}> */
    public array $insertIgnores = [];

    /** @var array<int, array{table:string,where:string,params:array}> */
    public array $deletes = [];

    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<int, array{sql:string,params:array}> */
    public array $queries = [];

    public int $nextInsertId = 1;

    private bool $inTx = false;

    /** @param callable|array<string,mixed>|null $rowProvider */
    public function __construct($rowProvider = null, $allProvider = [])
    {
        $this->rowProvider = $rowProvider;
        $this->allProvider = $allProvider;
    }

    /** @param callable|array<string,mixed>|null $rowProvider */
    public function setRowProvider($rowProvider): void
    {
        $this->rowProvider = $rowProvider;
    }

    /** @param callable|array<int,array<string,mixed>> $allProvider */
    public function setAllProvider($allProvider): void
    {
        $this->allProvider = $allProvider;
    }

    public function getRow($sql, $params = [])
    {
        $this->assertParamArity((string) $sql, $params);
        $this->queries[] = ['sql' => (string) $sql, 'params' => $params];
        if (is_callable($this->rowProvider)) {
            return ($this->rowProvider)((string) $sql, $params);
        }
        return $this->rowProvider;
    }

    public function getAll($sql, $params = [])
    {
        $this->assertParamArity((string) $sql, $params);
        $this->queries[] = ['sql' => (string) $sql, 'params' => $params];
        if (is_callable($this->allProvider)) {
            return ($this->allProvider)((string) $sql, $params);
        }
        return $this->allProvider;
    }

    public function getRowStrict($sql, $params = [])
    {
        return $this->getRow($sql, $params);
    }

    public function getAllStrict($sql, $params = [])
    {
        return $this->getAll($sql, $params);
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        $this->assertParamArity((string) $where, $whereParams);
        $this->updates[] = ['table' => (string) $table, 'data' => $data, 'where' => (string) $where, 'params' => $whereParams];
        $this->calls[] = 'update:' . (string) $table;
        return 1;
    }

    public function insert($table, $data)
    {
        $this->inserts[] = ['table' => (string) $table, 'data' => $data];
        $this->calls[] = 'insert:' . (string) $table;
        return $this->nextInsertId;
    }

    public function insertIgnore($table, $data)
    {
        $this->insertIgnores[] = ['table' => (string) $table, 'data' => $data];
        $this->calls[] = 'insertIgnore:' . (string) $table;
        return 1;
    }

    public function delete($table, $where, $params = [])
    {
        $this->assertParamArity((string) $where, $params);
        $this->deletes[] = ['table' => (string) $table, 'where' => (string) $where, 'params' => $params];
        $this->calls[] = 'delete:' . (string) $table;
        return 1;
    }

    /** @param array<int,mixed> $params */
    private function assertParamArity(string $sql, array $params): void
    {
        $need = substr_count($sql, '?');
        if ($need !== count($params)) {
            throw new RuntimeException(
                'RecordingFakeDatabase param arity mismatch: ' . $need . ' placeholders, '
                . count($params) . ' params in ' . $sql
            );
        }
    }

    public function beginTransaction()
    {
        $this->inTx = true;
        $this->calls[] = 'begin';
        return true;
    }

    public function commit()
    {
        $this->inTx = false;
        $this->calls[] = 'commit';
        return true;
    }

    public function rollback()
    {
        $this->inTx = false;
        $this->calls[] = 'rollback';
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }
}
