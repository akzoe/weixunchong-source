<?php
/**
 * MySQL 数据库操作类 — 单例模式 + 预处理语句
 */
class Database {
    private static $instance = null;
    private $conn;
    private $config;
    private bool $transactionActive = false;
    /** @var callable[] */
    private array $afterCommit = [];

    /** Best-effort side effects only. A failed hook cannot undo a successful commit. */
    public function afterCommit(callable $operation): void
    {
        if ($this->transactionActive) {
            $this->afterCommit[] = $operation;
            return;
        }
        try {
            $operation();
        } catch (Throwable $error) {
            Logger::channel('default')->error('[Database] post-commit operation failed: ' . get_class($error));
        }
    }

    private const CLI_RECONNECT_ATTEMPTS = 3;
    private const HTTP_RECONNECT_ATTEMPTS = 1;

    /**
     * 表名白名单。写操作必须使用这里的表；普通读查询也只能引用 wx_* 应用表。
     * information_schema 仅保留给 schema verifier / admin health 等显式元数据检查。
     */
    private const ALLOWED_TABLES = [
        'wx_users',
        'wx_voucher',
        'wx_submitted_info',
        'wx_drafts',
        'wx_payment_intents',
        'wx_pending_vouchers',
        'wx_refund_requests',
        'wx_refund_channel_quarantines',
        'wx_order_status',
        'wx_sms_verifications',
        'wx_sms_notices',
        'wx_pet_deliveries',
        'wx_pet_delivery_versions',
        'wx_pet_delivery_jobs',
        'wx_pet_delivery_binding_candidates',
        'wx_pet_delivery_claim_limits',
        'wx_pet_delivery_escalations',
        'wx_pet_delivery_artifact_purges',
        'wx_pet_delivery_public_expiry_reminders',
        'wx_pet_delivery_aftersales',
        'wx_pet_delivery_clues',
        'wx_pet_delivery_refunds',
        'wx_pet_delivery_version_actions',
    ];

    private function __construct() {
        $this->loadConfig();
        $this->connect();
    }

    private function loadConfig() {
        // 防御式加载：遗留脚本可能直接 require Database.php 而未经 index.php 的 autoloader，这里兜底。
        if (!class_exists('EnvConfig', false)) {
            require_once __DIR__ . '/EnvConfig.php';
        }
        $this->config = EnvConfig::all();
        if (empty($this->config)) {
            Logger::channel('default')->error("[Database] 配置文件不存在或为空");
            throw new Exception("Configuration file not found");
        }
    }

    private function connect() {
        $c = $this->config;
        $host     = $c['DB_HOST'] ?? 'localhost';
        $username = $c['DB_USERNAME'] ?? $c['DB_USER'] ?? 'root';
        $password = $c['DB_PASSWORD'] ?? $c['DB_PASS'] ?? '';
        $dbname   = $c['DB_NAME'] ?? '';
        $charset  = $c['DB_CHARSET'] ?? 'utf8mb4';
        $port     = (int) ($c['DB_PORT'] ?? ini_get('mysqli.default_port') ?: 3306);
        $timeout  = max(1, min(30, (int)($c['DB_CONNECT_TIMEOUT'] ?? 2)));

        $this->conn = mysqli_init();
        if (!$this->conn) {
            throw new Exception('Database initialization failed');
        }
        $this->conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, $timeout);
        $this->conn->real_connect($host, $username, $password, $dbname, $port);
        if ($this->conn->connect_error) {
            Logger::channel('default')->error("[Database] MySQL 连接失败: " . $this->conn->connect_error);
            throw new Exception("Database connection failed");
        }
        $this->conn->set_charset($charset);
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** CLI 长连接健康检查 + 自动重连（QXS F-6） */
    public function ensureConnected(): void
    {
        if ($this->isConnectionAlive()) {
            return;
        }

        if ($this->transactionActive) {
            Logger::channel('default')->error('[Database] 事务内连接断开，拒绝自动重连');
            throw new RuntimeException('Database connection lost during active transaction');
        }

        $maxAttempts = self::isCliFamilySapi() ? self::CLI_RECONNECT_ATTEMPTS : self::HTTP_RECONNECT_ATTEMPTS;
        $lastError = 'connection ping failed';

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            Logger::channel('default')->warning(sprintf(
                '[Database] 连接已断开，尝试重连 (%d/%d, sapi=%s)',
                $attempt,
                $maxAttempts,
                PHP_SAPI
            ));

            try {
                $this->connect();
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                Logger::channel('default')->error('[Database] 重连失败: ' . $lastError);
                if ($attempt < $maxAttempts && self::isCliFamilySapi()) {
                    usleep($attempt * 100000);
                }
                continue;
            }

            if ($this->isConnectionAlive()) {
                Logger::channel('default')->info('[Database] 重连成功');
                return;
            }

            $lastError = (string) ($this->conn->error ?? 'connection ping failed after reconnect');
            if ($attempt < $maxAttempts && self::isCliFamilySapi()) {
                usleep($attempt * 100000);
            }
        }

        throw new RuntimeException('Database reconnect failed: ' . $lastError);
    }

    private function validateTableName(string $table): void {
        if (!in_array($table, self::ALLOWED_TABLES, true)) {
            Logger::channel('default')->warning("[Database] 非法表名被拒绝: " . $table);
            throw new InvalidArgumentException("Table name not allowed: " . $table);
        }
    }

    private function validateReadSql(string $sql): void
    {
        $tables = $this->extractReadTables($sql);
        foreach ($tables as $table) {
            $normalized = strtolower($table);
            if ($normalized === 'information_schema' || strpos($normalized, 'information_schema.') === 0) {
                continue;
            }
            if (in_array($table, self::ALLOWED_TABLES, true)) {
                continue;
            }
            Logger::channel('default')->warning('[Database] 非法读表被拒绝: ' . $table);
            throw new InvalidArgumentException('Read table not allowed: ' . $table);
        }
    }

    /**
     * @return string[]
     */
    private function extractReadTables(string $sql): array
    {
        $sql = $this->stripSqlComments($sql);
        $tables = [];
        // FROM / JOIN（含 STRAIGHT_JOIN 下划线连写）后的表（含 schema.table；子查询内部的也会被全局捕获）。
        if (preg_match_all('/\b(?:FROM|(?:STRAIGHT_)?JOIN)\s+((?:`[^`]+`|[A-Za-z0-9_]+)(?:\s*\.\s*(?:`[^`]+`|[A-Za-z0-9_]+))?)/i', $sql, $matches)) {
            foreach ($matches[1] as $token) {
                $table = $this->normalizeTableToken($token);
                if ($table !== '') {
                    $tables[] = $table;
                }
            }
        }
        if (preg_match('/^\s*(?:DESCRIBE|DESC|TABLE)\s+((?:`[^`]+`|[A-Za-z0-9_]+)(?:\s*\.\s*(?:`[^`]+`|[A-Za-z0-9_]+))?)/i', $sql, $match)) {
            $tables[] = $this->normalizeTableToken($match[1]);
        }
        foreach ($this->extractShowTables($sql) as $table) {
            $tables[] = $table;
        }
        foreach ($this->extractExplainTables($sql) as $table) {
            $tables[] = $table;
        }
        // 补：FROM 子句里逗号连接（comma join）的第 2+ 张表，否则会绕过读表白名单。
        foreach ($this->extractCommaJoinTables($sql) as $table) {
            $tables[] = $table;
        }
        return array_values(array_unique($tables));
    }

    /** @return string[] */
    private function extractShowTables(string $sql): array
    {
        if (preg_match('/^\s*SHOW\b/i', $sql) !== 1) {
            return [];
        }

        $identifier = '((?:`[^`]+`|[A-Za-z0-9_]+)(?:\s*\.\s*(?:`[^`]+`|[A-Za-z0-9_]+))?)';
        if (preg_match('/^\s*SHOW\s+CREATE\s+(?:TABLE|VIEW)\s+' . $identifier . '/i', $sql, $match) === 1) {
            return [$this->normalizeTableToken($match[1])];
        }
        if (preg_match('/^\s*SHOW\s+(?:(?:EXTENDED|FULL)\s+)*(?:COLUMNS|FIELDS|INDEX(?:ES)?|KEYS)\s+(?:FROM|IN)\s+' . $identifier . '/i', $sql, $match) === 1) {
            return [$this->normalizeTableToken($match[1])];
        }

        throw new InvalidArgumentException('Read statement not allowed: unscoped SHOW');
    }

    /** @return string[] */
    private function extractExplainTables(string $sql): array
    {
        if (preg_match('/^\s*EXPLAIN\b/i', $sql) !== 1) {
            return [];
        }

        $body = (string) preg_replace('/^\s*EXPLAIN\s+/i', '', $sql, 1);
        do {
            $previous = $body;
            $body = (string) preg_replace('/^\s*FORMAT\s*=\s*[A-Za-z0-9_]+\s*/i', '', $body, 1);
            $body = (string) preg_replace('/^\s*ANALYZE\b\s*/i', '', $body, 1);
        } while ($body !== $previous);

        if (preg_match('/^\s*FOR\s+CONNECTION\b/i', $body) === 1) {
            throw new InvalidArgumentException('Read statement not allowed: EXPLAIN FOR CONNECTION');
        }
        if (preg_match('/^\s*(?:SELECT|WITH)\b/i', $body) === 1) {
            return [];
        }

        $identifier = '((?:`[^`]+`|[A-Za-z0-9_]+)(?:\s*\.\s*(?:`[^`]+`|[A-Za-z0-9_]+))?)';
        if (preg_match('/^\s*UPDATE\s+' . $identifier . '/i', $body, $match) === 1) {
            return [$this->normalizeTableToken($match[1])];
        }
        if (preg_match('/^\s*(?:INSERT|REPLACE)\s+(?:INTO\s+)?' . $identifier . '/i', $body, $match) === 1) {
            return [$this->normalizeTableToken($match[1])];
        }
        if (preg_match('/^\s*DELETE\b/i', $body) === 1) {
            return [];
        }
        if (preg_match('/^\s*' . $identifier . '/i', $body, $match) === 1) {
            return [$this->normalizeTableToken($match[1])];
        }

        throw new InvalidArgumentException('Read statement not allowed: unparsed EXPLAIN');
    }

    /**
     * 剥离 SQL 注释并遮蔽字符串内容，保留反引号标识符与可执行注释内的 SQL。这样注释不能
     * 隐藏真实表名，字符串里的注释符或 FROM 也不会改变读表提取结果。
     */
    private function stripSqlComments(string $sql): string
    {
        $clean = '';
        $length = strlen($sql);

        for ($i = 0; $i < $length;) {
            $char = $sql[$i];
            if ($char === "'" || $char === '"') {
                $i = $this->copyQuotedSqlString($sql, $i, $length, $clean);
                continue;
            }
            if ($char === '`') {
                $i = $this->copyBacktickSqlIdentifier($sql, $i, $length, $clean);
                continue;
            }
            if ($char === '/' && $i + 1 < $length && $sql[$i + 1] === '*') {
                $next = $this->copySqlBlockComment($sql, $i, $clean);
                if ($next === null) {
                    break;
                }
                $i = $next;
                continue;
            }
            if ($char === '#' || $this->isSqlDashComment($sql, $i, $length)) {
                $i = $this->copySqlLineComment($sql, $i, $length, $clean);
                continue;
            }
            $clean .= $char;
            $i++;
        }

        return $clean;
    }

    private function copyQuotedSqlString(string $sql, int $i, int $length, string &$clean): int
    {
        $quote = $sql[$i];
        $clean .= ' ';
        $i++;
        while ($i < $length) {
            $current = $sql[$i];
            if ($current === '\\' && $i + 1 < $length) {
                $clean .= '  ';
                $i += 2;
                continue;
            }
            if ($current === $quote) {
                if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                    $clean .= '  ';
                    $i += 2;
                    continue;
                }
                $clean .= ' ';
                return $i + 1;
            }
            $clean .= ($current === "\n" || $current === "\r") ? $current : ' ';
            $i++;
        }
        return $i;
    }

    private function copyBacktickSqlIdentifier(string $sql, int $i, int $length, string &$clean): int
    {
        $clean .= $sql[$i];
        $i++;
        while ($i < $length) {
            $current = $sql[$i];
            $clean .= $current;
            $i++;
            if ($current !== '`') {
                continue;
            }
            if ($i < $length && $sql[$i] === '`') {
                $clean .= $sql[$i];
                $i++;
                continue;
            }
            break;
        }
        return $i;
    }

    private function copySqlBlockComment(string $sql, int $i, string &$clean): ?int
    {
        $end = strpos($sql, '*/', $i + 2);
        if ($end === false) {
            return null;
        }
        if ($i + 2 < strlen($sql) && $sql[$i + 2] === '!') {
            $body = substr($sql, $i + 3, $end - $i - 3);
            $body = (string) preg_replace('/^[0-9]+\s*/', '', $body);
            $clean .= ' ' . $this->stripSqlComments($body) . ' ';
        } else {
            $comment = substr($sql, $i, $end + 2 - $i);
            $clean .= (string) preg_replace('/[^\r\n]/', ' ', $comment);
        }
        return $end + 2;
    }

    private function isSqlDashComment(string $sql, int $i, int $length): bool
    {
        return $sql[$i] === '-'
            && $i + 1 < $length
            && $sql[$i + 1] === '-'
            && ($i + 2 >= $length || ord($sql[$i + 2]) <= 32);
    }

    private function copySqlLineComment(string $sql, int $i, int $length, string &$clean): int
    {
        while ($i < $length && $sql[$i] !== "\n" && $sql[$i] !== "\r") {
            $clean .= ' ';
            $i++;
        }
        return $i;
    }

    /**
     * 提取 FROM 子句里逗号连接（comma join）的表名。全局 FROM/JOIN 正则只认每个 FROM
     * 后的首表与 JOIN 表，`FROM a, b` 中的 b 会漏检并绕过白名单。这里按顶层逗号切分
     * table_references，对每段取首个表标识符补齐校验。零宽 lookahead 允许外层与内层
     * FROM 重叠匹配，避免派生表的外层子句吞掉内层 comma join。
     *
     * @return string[]
     */
    private function extractCommaJoinTables(string $sql): array
    {
        $tables = [];
        if (!preg_match_all('/(?=\bFROM\b(.*?)(?=\b(?:WHERE|GROUP\s+BY|ORDER\s+BY|HAVING|LIMIT|UNION|INTERSECT|EXCEPT|FOR\s+UPDATE|LOCK\s+IN|INTO|WINDOW|ON\s+DUPLICATE\s+KEY\s+UPDATE)\b|$))/is', $sql, $clauses)) {
            return $tables;
        }
        foreach ($clauses[1] as $clause) {
            foreach ($this->extractCommaJoinTableReferences($clause) as $table) {
                $tables[] = $table;
            }
        }
        return $tables;
    }

    /** @return string[] */
    private function extractCommaJoinTableReferences(string $references): array
    {
        $tables = [];
        foreach ($this->splitTopLevelCommas($references) as $segment) {
            $segment = ltrim($segment);
            if ($segment === '') {
                continue;
            }
            if ($segment[0] === '(') {
                $closing = $this->matchingParenthesisOffset($segment);
                if ($closing !== null) {
                    $inner = trim(substr($segment, 1, $closing - 1));
                    if (preg_match('/^(?:SELECT|WITH)\b/i', $inner) !== 1) {
                        foreach ($this->extractCommaJoinTableReferences($inner) as $table) {
                            $tables[] = $table;
                        }
                    }
                }
                continue;
            }
            if (preg_match('/^((?:`[^`]+`|[A-Za-z0-9_]+)(?:\s*\.\s*(?:`[^`]+`|[A-Za-z0-9_]+))?)/', $segment, $m)) {
                $table = $this->normalizeTableToken($m[1]);
                if ($table !== '') {
                    $tables[] = $table;
                }
            }
        }
        return $tables;
    }

    private function matchingParenthesisOffset(string $value): ?int
    {
        $depth = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            if ($value[$i] === '`') {
                $closing = $this->quotedIdentifierEndOffset($value, $i);
                if ($closing === null) {
                    return null;
                }
                $i = $closing;
                continue;
            }
            if ($value[$i] === '(') {
                $depth++;
            } elseif ($value[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    private function quotedIdentifierEndOffset(string $value, int $offset): ?int
    {
        $length = strlen($value);
        for ($i = $offset + 1; $i < $length; $i++) {
            if ($value[$i] !== '`') {
                continue;
            }
            if ($i + 1 < $length && $value[$i + 1] === '`') {
                $i++;
                continue;
            }
            return $i;
        }
        return null;
    }

    /**
     * 按括号深度为 0 的逗号切分（括号内逗号属于子查询/函数参数，不切）。
     *
     * @return string[]
     */
    private function splitTopLevelCommas(string $clause): array
    {
        $segments = [];
        $current = '';
        $depth = 0;
        $length = strlen($clause);
        for ($i = 0; $i < $length; $i++) {
            $char = $clause[$i];
            if ($char === '`') {
                $closing = $this->quotedIdentifierEndOffset($clause, $i);
                if ($closing !== null) {
                    $current .= substr($clause, $i, $closing - $i + 1);
                    $i = $closing;
                    continue;
                }
            }
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = $depth > 0 ? $depth - 1 : 0;
            }
            if ($char === ',' && $depth === 0) {
                $segments[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $segments[] = $current;
        return $segments;
    }

    private function normalizeTableToken(string $token): string
    {
        $token = trim($token);
        if ($token === '' || $token[0] === '(') {
            return '';
        }

        $parts = array_map(static function (string $part): string {
            return trim($part, " \t\n\r\0\x0B`");
        }, explode('.', preg_replace('/\s+/', '', $token)));

        if (count($parts) >= 2) {
            $schema = $parts[count($parts) - 2];
            $table = $parts[count($parts) - 1];
            if (strcasecmp($schema, 'information_schema') === 0) {
                return 'information_schema.' . $table;
            }
            return $schema . '.' . $table;
        }

        return $parts[0] ?? '';
    }

    /** 验证列名：仅允许字母、数字、下划线 */
    private function validateColumns(array $columns): void {
        foreach ($columns as $col) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $col)) {
                throw new InvalidArgumentException("Invalid column name: " . $col);
            }
        }
    }

    private function isReadSql(string $sql): bool
    {
        $sql = $this->stripSqlComments($sql);
        return preg_match('/^\s*(SELECT|WITH|SHOW|DESCRIBE|DESC|EXPLAIN|TABLE)\b/i', $sql) === 1;
    }

    /**
     * Public fetch APIs may not smuggle DML/DDL through the read-table guard.
     * WITH is only a prefix: its top-level statement can also be UPDATE/DELETE.
     * This is an API boundary, not a replacement for parameter binding or the
     * database account's least-privilege grants.
     */
    private function assertReadStatement(string $sql): void
    {
        $clean = $this->stripSqlComments($sql);
        // Quoted identifiers and string literals are not statement keywords.
        $clean = (string) preg_replace('/`(?:``|[^`])*`/', ' ', $clean);
        preg_match('/^\s*([A-Za-z]+)\b/', $clean, $match);
        $command = strtoupper((string) ($match[1] ?? ''));
        if ($command === 'EXPLAIN') {
            $this->assertExplainDoesNotExecuteWrites($clean);
        }
        if ($command === 'WITH') {
            preg_match_all('/[()]|[A-Za-z_][A-Za-z0-9_]*/', $clean, $tokens);
            $depth = 0;
            foreach ($tokens[0] as $token) {
                if ($token === '(') { $depth++; continue; }
                if ($token === ')') { $depth--; continue; }
                $keyword = strtoupper($token);
                if ($depth === 0 && in_array($keyword, ['SELECT', 'UPDATE', 'DELETE', 'INSERT', 'REPLACE'], true)) {
                    $command = $keyword;
                    break;
                }
            }
        }
        if (!in_array($command, ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'TABLE'], true)
            || preg_match('/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/i', $clean) === 1) {
            throw new InvalidArgumentException('Read statement not allowed: mutation or file output');
        }
    }

    /** Plain EXPLAIN is descriptive; EXPLAIN ANALYZE actually executes SQL. */
    private function assertExplainDoesNotExecuteWrites(string $sql): void
    {
        $body = (string) preg_replace('/^\s*EXPLAIN\s+/i', '', $sql, 1);
        $analyze = false;
        do {
            $previous = $body;
            if (preg_match('/^\s*ANALYZE\b/i', $body) === 1) {
                $analyze = true;
                $body = (string) preg_replace('/^\s*ANALYZE\b\s*/i', '', $body, 1);
            }
            $body = (string) preg_replace('/^\s*FORMAT\s*=\s*[A-Za-z0-9_]+\s*/i', '', $body, 1);
        } while ($body !== $previous);
        if ($analyze) {
            $this->assertReadStatement($body);
        }
    }

    private function prepare(string $sql) {
        if ($this->isReadSql((string) $sql)) {
            $this->validateReadSql((string) $sql);
        }
        $this->ensureConnected();
        $stmt = $this->conn->prepare($sql);
        if ($stmt === false) {
            Logger::channel('default')->error("[Database] prepare 失败: " . $this->conn->error . " - SQL: " . $sql);
        }
        return $stmt;
    }

    public function insert($table, $data) {
        $this->validateTableName($table);
        $columns = array_keys($data);
        $this->validateColumns($columns);
        $values = array_values($data);

        $columnsStr   = implode(', ', array_map(fn($c) => "`$c`", $columns));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        $sql = "INSERT INTO {$table} ({$columnsStr}) VALUES ({$placeholders})";

        return $this->executeStmt($sql, $values, fn($stmt) => $stmt->insert_id, 'insert', $table);
    }

    public function insertIgnore($table, $data) {
        $this->validateTableName($table);
        $columns = array_keys($data);
        $this->validateColumns($columns);
        $values = array_values($data);

        $columnsStr   = implode(', ', array_map(fn($c) => "`$c`", $columns));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        $sql = "INSERT IGNORE INTO {$table} ({$columnsStr}) VALUES ({$placeholders})";

        return $this->executeStmt($sql, $values, fn($stmt) => $stmt->insert_id, 'insertIgnore', $table);
    }

    public function update($table, $data, $where, $whereParams = []) {
        $this->validateTableName($table);
        $columns = array_keys($data);
        $this->validateColumns($columns);
        $this->validateWriteWhere((string) $where);

        $setStr = implode(', ', array_map(fn($c) => "`{$c}` = ?", $columns));
        $sql = "UPDATE {$table} SET {$setStr} WHERE {$where}";
        $params = array_merge(array_values($data), $whereParams);

        return $this->executeStmt($sql, $params, fn($stmt) => $stmt->affected_rows, 'update', $table);
    }

    /**
     * 受控删除：仅限受白名单约束的应用表。where 由受信任的 Repository / Module 提供。
     */
    public function delete(string $table, string $where, array $params = []) {
        $this->validateTableName($table);
        $this->validateWriteWhere($where);
        $sql = "DELETE FROM {$table} WHERE {$where}";

        return $this->executeStmt($sql, $params, fn($stmt) => $stmt->affected_rows, 'delete', $table);
    }

    /**
     * 写入谓词可含 wx_* 子查询，但不得借此读入 schema-qualified 表。
     */
    private function validateWriteWhere(string $where): void
    {
        $sql = $this->stripSqlComments($where);
        if (preg_match(
            '/\b(?:FROM|(?:STRAIGHT_)?JOIN)\s+(?:`[^`]+`|[A-Za-z0-9_]+)\s*\./i',
            $sql
        ) === 1) {
            throw new InvalidArgumentException('Schema-qualified table not allowed in write condition');
        }
        $this->validateReadSql('SELECT 1 WHERE ' . $where);
    }

    /**
     * 仅供测试夹具写入受限的 wx_* 数据，仍经预处理、写表白名单和 SQL 形态检查。
     */
    public function executeTestSql(string $sql, array $params = [])
    {
        if (!self::isCliFamilySapi()
            || (string) ($this->config['ENV'] ?? '') !== 'testing'
            || !preg_match('/_test$/', (string) ($this->config['DB_NAME'] ?? ''))) {
            throw new LogicException('Test SQL is only available to the testing CLI database');
        }

        $cleanSql = $this->stripSqlComments($sql);
        if (preg_match(
            '/\b(?:FROM|UPDATE|INTO|(?:STRAIGHT_)?JOIN)\s+(?:`[^`]+`|[A-Za-z0-9_]+)\s*\./i',
            $cleanSql
        ) === 1) {
            throw new InvalidArgumentException('Schema-qualified table not allowed in test SQL');
        }

        if (preg_match('/^\s*(?:SET\s+SESSION\s+(?:sql_mode|time_zone|innodb_lock_wait_timeout)|DELETE\s+(?:[A-Za-z0-9_]+\s+)?FROM\s+[A-Za-z0-9_]+\s+(?:[A-Za-z0-9_]+\s+)?(?:WHERE|INNER\s+JOIN)\b|UPDATE\s+[A-Za-z0-9_]+\s+SET\b|INSERT\s+INTO\s+[A-Za-z0-9_]+\b)/i', $cleanSql) !== 1) {
            throw new InvalidArgumentException('Test SQL statement not allowed');
        }

        foreach ($this->extractTestSqlTables($cleanSql) as $table) {
            $this->validateTableName($table);
        }

        return $this->executeStmt($sql, $params, fn($stmt) => $stmt->affected_rows, 'testSql');
    }

    /** @return string[] */
    private function extractTestSqlTables(string $sql): array
    {
        $tables = [];
        if (preg_match('/^\s*UPDATE\s+([A-Za-z0-9_]+)/i', $sql, $match) === 1) {
            $tables[] = $match[1];
        }
        if (preg_match_all('/\b(?:FROM|INTO|(?:STRAIGHT_)?JOIN)\s+([A-Za-z0-9_]+)/i', $sql, $matches)) {
            foreach ($matches[1] as $table) {
                $tables[] = (string) $table;
            }
        }
        // FROM/JOIN 正则只覆盖每段的首表；补齐 comma join 的后续 table factor。
        foreach ($this->extractCommaJoinTables($sql) as $table) {
            $tables[] = $table;
        }

        return array_values(array_unique($tables));
    }

    /**
     * 删除超过指定更新时间的 active 草稿。
     */
    public function deleteExpiredActiveDrafts(int $ttlDays): int
    {
        $ttlDays = max(1, min(3650, $ttlDays));
        return (int) $this->delete(
            'wx_drafts',
            "status = 'active' AND updated_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [$ttlDays]
        );
    }

    /**
     * 仅清理已完成满保留期、且存在金额与双交易标识匹配凭证的历史补偿。
     * failed 是未解决的支付证据；不得按年龄丢弃或推定为未支付。
     */
    public function deleteTerminalPendingVouchersBefore(string $cutoff): int
    {
        if ($cutoff === '') {
            return 0;
        }
        return (int) $this->delete(
            'wx_pending_vouchers',
            "status = 'processed' AND created_at < ? AND processed_at < ? "
            . "AND EXISTS (SELECT 1 FROM wx_voucher v "
            . "WHERE v.wx_transaction_id = wx_pending_vouchers.transaction_id "
            . "AND v.out_trade_no = wx_pending_vouchers.out_trade_no "
            . "AND v.price = wx_pending_vouchers.amount) "
            . "AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d "
            . "WHERE d.out_trade_no = wx_pending_vouchers.out_trade_no)",
            [$cutoff, $cutoff]
        );
    }

    /**
     * 删除从未进入退款幂等保护的过期拒绝退款单。
     */
    public function deleteRejectedRefundRequestsWithoutRefundNoBefore(string $cutoff): int
    {
        if ($cutoff === '') {
            return 0;
        }
        return (int) $this->delete(
            'wx_refund_requests',
            "status = 'rejected' AND created_at < ? AND (refund_no IS NULL OR refund_no = '')",
            [$cutoff]
        );
    }

    public function getRow($sql, $params = []) {
        return $this->fetchStmt($sql, $params, fn($result) => $result->fetch_assoc());
    }

    public function getAll($sql, $params = []) {
        return $this->fetchStmt($sql, $params, fn($result) => $result->fetch_all(MYSQLI_ASSOC), []);
    }

    /**
     * Security-sensitive SELECT that distinguishes an empty result from a DB failure.
     *
     * Normal read paths intentionally degrade to null/[] for legacy UI callers. Decisions
     * such as account termination must use these strict variants so prepare/execute/result
     * failures cannot be interpreted as "no blocker".
     */
    public function getRowStrict($sql, $params = []) {
        return $this->fetchStmtStrict(
            (string) $sql,
            $params,
            static fn($result) => $result->fetch_assoc() ?: null
        );
    }

    public function getAllStrict($sql, $params = []) {
        return $this->fetchStmtStrict(
            (string) $sql,
            $params,
            static fn($result) => $result->fetch_all(MYSQLI_ASSOC)
        );
    }

    // --- 内部辅助 ---

    /**
     * 预处理 + 绑定 + 执行，用 $extractor 从 stmt 提取结果。
     * 写操作（insert/update/delete）失败时抛异常。
     */
    private function executeStmt(
        string $sql,
        array $params,
        callable $extractor,
        string $actionLabel = 'query',
        ?string $context = null
    ) {
        $logLabel = $context ? "{$context} {$actionLabel}" : $actionLabel;
        $stmt = $this->prepare($sql);
        if ($stmt === false) {
            Logger::channel('default')->error("[Database] {$logLabel} prepare 失败: " . $this->conn->error);
            throw new Exception("Prepare failed: " . $this->conn->error);
        }

        if (!empty($params)) {
            $stmt->bind_param($this->getParamTypes($params), ...$params);
        }

        if (!$stmt->execute()) {
            Logger::channel('default')->error("[Database] {$logLabel} execute 失败: " . $stmt->error);
            $stmt->close();
            throw new Exception(ucfirst($actionLabel) . " failed");
        }

        $result = $extractor($stmt);
        $stmt->close();
        return $result;
    }

    /**
     * 预处理 + 绑定 + 执行 + get_result，用于 SELECT 查询。
     * 失败时返回 $default（getRow 返回 null，getAll 返回 []）。
     */
    private function fetchStmt(string $sql, array $params, callable $extractor, $default = null) {
        $this->assertReadStatement($sql);
        $this->validateReadSql($sql);
        $stmt = $this->prepare($sql);
        if ($stmt === false) {
            return $default;
        }

        if (!empty($params)) {
            $stmt->bind_param($this->getParamTypes($params), ...$params);
        }

        if (!$stmt->execute()) {
            Logger::channel('default')->error("[Database] execute 失败: " . $stmt->error . " - SQL: " . $sql);
            $stmt->close();
            return $default;
        }

        $result = $extractor($stmt->get_result());
        $stmt->close();
        return $result;
    }

    private function fetchStmtStrict(string $sql, array $params, callable $extractor) {
        $this->assertReadStatement($sql);
        $this->validateReadSql($sql);
        $stmt = $this->prepare($sql);
        if ($stmt === false) {
            throw new RuntimeException('Strict read prepare failed');
        }

        try {
            if (!empty($params)) {
                $bound = $stmt->bind_param($this->getParamTypes($params), ...$params);
                if ($bound === false) {
                    throw new RuntimeException('Strict read bind failed');
                }
            }
            if (!$stmt->execute()) {
                throw new RuntimeException('Strict read execute failed: ' . $stmt->error);
            }
            $result = $stmt->get_result();
            if ($result === false) {
                throw new RuntimeException('Strict read result unavailable');
            }
            return $extractor($result);
        } finally {
            $stmt->close();
        }
    }

    private function getParamTypes(array $params): string {
        $types = '';
        foreach ($params as $param) {
            if (!is_scalar($param) && !is_null($param)) {
                $type = is_object($param) ? get_class($param) : gettype($param);
                throw new InvalidArgumentException('SQL parameter must be scalar or null, got ' . $type);
            }
            if (is_int($param) || is_bool($param)) {
                $types .= 'i';
            } elseif (is_float($param) && !is_nan($param) && !is_infinite($param)) {
                $types .= 'd';
            } else {
                $types .= 's';
            }
        }
        return $types;
    }

    /** phpdbg 是覆盖率用的 CLI 族 SAPI，不是 FPM/Apache 请求。 */
    private static function isCliFamilySapi(): bool
    {
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }

    private function isConnectionAlive(): bool
    {
        if (!$this->conn || !is_object($this->conn) || !method_exists($this->conn, 'ping')) {
            return false;
        }

        try {
            return (bool) @$this->conn->ping();
        } catch (Throwable $ignored) {
            unset($ignored);
            return false;
        }
    }

    public function inTransaction(): bool
    {
        return $this->transactionActive;
    }

    /**
     * Run work inside a transaction without taking ownership of a caller's transaction.
     *
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function runInTransaction(callable $operation)
    {
        $ownsTransaction = !$this->inTransaction();
        if ($ownsTransaction) {
            $this->beginTransaction();
        }

        try {
            $result = $operation();
            if ($ownsTransaction) {
                $this->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->inTransaction()) {
                $this->rollback();
            }
            throw $e;
        }
    }

    public function beginTransaction() {
        if ($this->transactionActive) {
            throw new LogicException('Database transaction already active');
        }

        $this->ensureConnected();

        try {
            $ok = $this->conn->begin_transaction();
        } catch (Throwable $e) {
            Logger::channel('default')->error('[Database] beginTransaction 失败: ' . $e->getMessage());
            throw new RuntimeException('Begin transaction failed: ' . $e->getMessage(), 0, $e);
        }

        if (!$ok) {
            Logger::channel('default')->error('[Database] beginTransaction 失败: ' . $this->conn->error);
            throw new RuntimeException('Begin transaction failed: ' . $this->conn->error);
        }

        $this->transactionActive = true;
    }

    public function commit() {
        if (!$this->transactionActive) {
            throw new LogicException('Cannot commit: no active database transaction');
        }

        try {
            $ok = $this->conn->commit();
        } catch (Throwable $e) {
            Logger::channel('default')->error('[Database] commit 失败: ' . $e->getMessage());
            throw new RuntimeException('Commit failed: ' . $e->getMessage(), 0, $e);
        }

        if (!$ok) {
            Logger::channel('default')->error('[Database] commit 失败: ' . $this->conn->error);
            throw new RuntimeException('Commit failed: ' . $this->conn->error);
        }

        $this->transactionActive = false;
        $callbacks = $this->afterCommit;
        $this->afterCommit = [];
        foreach ($callbacks as $operation) {
            $this->afterCommit($operation);
        }
    }

    public function rollback() {
        $this->afterCommit = [];
        if (!$this->transactionActive) {
            throw new LogicException('Cannot rollback: no active database transaction');
        }

        try {
            $ok = $this->conn->rollback();
        } catch (Throwable $e) {
            Logger::channel('default')->error('[Database] rollback 失败: ' . $e->getMessage());
            throw new RuntimeException('Rollback failed: ' . $e->getMessage(), 0, $e);
        }

        if (!$ok) {
            Logger::channel('default')->error('[Database] rollback 失败: ' . $this->conn->error);
            throw new RuntimeException('Rollback failed: ' . $this->conn->error);
        }

        $this->transactionActive = false;
    }

    private function __clone() {}
    public function __wakeup(): void {}
}
