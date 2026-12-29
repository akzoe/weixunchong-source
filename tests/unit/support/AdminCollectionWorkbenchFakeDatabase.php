<?php

declare(strict_types=1);

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

final class AdminCollectionWorkbenchFakeDatabase extends RecordingFakeDatabase
{
    /** @var array<int, array{method:string,sql:string,params:array}> */
    public array $reads = [];

    /** @var array<int, array<string, mixed>> */
    private array $rows;
    private int $total;

    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(array $rows, int $total)
    {
        parent::__construct();
        $this->rows = $rows;
        $this->total = $total;
    }

    public function getRow($sql, $params = [])
    {
        throw new LogicException('Collection workbench must not use legacy getRow');
    }

    public function getAll($sql, $params = [])
    {
        throw new LogicException('Collection workbench must not use legacy getAll');
    }

    public function getRowStrict($sql, $params = [])
    {
        $this->reads[] = ['method' => 'getRowStrict', 'sql' => (string) $sql, 'params' => $params];
        return ['total' => $this->total];
    }

    public function getAllStrict($sql, $params = [])
    {
        $this->reads[] = ['method' => 'getAllStrict', 'sql' => (string) $sql, 'params' => $params];
        return $this->rows;
    }
}

final class AdminCollectionWorkbenchFailureDatabase extends RecordingFakeDatabase
{
    private string $failureStage;

    public function __construct(string $failureStage)
    {
        parent::__construct();
        $this->failureStage = $failureStage;
    }

    public function getRowStrict($sql, $params = [])
    {
        if ($this->failureStage === 'count') {
            throw new RuntimeException('strict count failed');
        }
        return ['total' => 1];
    }

    public function getAllStrict($sql, $params = [])
    {
        throw new RuntimeException('strict rows failed');
    }
}
