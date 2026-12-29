<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../support/ArchitectureFinding.php';

/**
 * 架构守卫要求全量扫描零违规，禁止通过修改基线豁免新依赖。
 *
 * 扫描仅使用 token_get_all()，只将可静态解析的类引用和 literal include/require
 * 作为证据；动态类名、反射、变量方法和容器 alias 交由人工 review。
 */
final class ArchitectureGuardTest extends TestCase
{
    /** @var string[] */
    private const SCAN_DIRECTORIES = [
        'core',
        'controllers',
        'admin',
        'views',
    ];

    private const BASELINE_FILE = APP_ROOT . '/tests/fixtures/architecture-guard-baseline.json';

    /** @var string|null */
    private $fixtureRoot;

    public function testHardBoundariesHaveNoViolations(): void
    {
        $hardRules = [
            'core-reverse-dependency',
            'controller-to-controller',
            'view-sql',
            'view-repository',
            'view-database-singleton',
            'literal-include-cycle',
        ];
        $violations = array_values(array_filter($this->scan(APP_ROOT), static function (array $violation) use ($hardRules): bool {
            return in_array($violation['rule'], $hardRules, true);
        }));

        self::assertSame([], $violations, '硬禁止必须在整个扫描范围内为零。');
    }

    public function testArchitectureDebtMatchesTheReviewedBaselineExactly(): void
    {
        $actual = $this->baselineKeys($this->scan(APP_ROOT));
        $expected = $this->baselineKeys($this->baseline());

        self::assertSame($expected, $actual, $this->baselineDriftMessage($actual, $expected));
    }

    public function testPhp74DockerGateSyntaxChecksTheContractSources(): void
    {
        $dockerGate = (string) file_get_contents(APP_ROOT . '/tools/ci-php74-docker.sh');
        self::assertStringContainsString('ArchitectureGuardTest.php', $dockerGate);
        self::assertStringContainsString('ArchitectureFinding.php', $dockerGate);
        self::assertStringContainsString('php -l tests/unit/ArchitectureGuardTest.php', $dockerGate);
    }

    public function testReviewedBaselineHasNoExceptions(): void
    {
        self::assertSame([], $this->baseline());
    }

    public function testApiUploadUsesTheUploadControllerEntrypoint(): void
    {
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/api.php');
        $api = (string) file_get_contents(APP_ROOT . '/controllers/ApiController.php');

        self::assertStringContainsString("'/api/upload', 'Upload@apiImage'", $routes);
        self::assertStringNotContainsString('function upload(', $api);
        self::assertStringNotContainsString('UploadController.php', $api);
    }

    public function testNewViolationCannotBeApprovedByEditingTheBaseline(): void
    {
        $root = $this->createFixtureRoot(['core/payment/Bad.php' =>
            '<?php class Bad { public function run() { return Database::getInstance(); } }']);
        $violations = $this->scan($root);
        self::assertNotEmpty($violations);
        $this->expectException(UnexpectedValueException::class);
        $this->parseBaseline(json_encode($violations, JSON_THROW_ON_ERROR));
    }

    /** @dataProvider invalidBaselines */
    public function testInvalidBaselineFailsClosed(string $contents): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->parseBaseline($contents);
    }

    public static function invalidBaselines(): array
    {
        return [[''], ['{}'], ['null'], ['['], ['[{}]'], ['[false]']];
    }

    /** @return array<string,array{0:string,1:array<string,string>,2:array<string,string>}> */
    public static function ruleContractProvider(): array
    {
        return [
            'core reverse dependency' => [
                'core-reverse-dependency',
                [
                    'admin/AdminPageDefinition.php' => "<?php\nclass AdminPageDefinition {}\n",
                    'core/Bad.php' => "<?php\nclass Bad { public function make(): AdminPageDefinition { return new AdminPageDefinition(); } }\n",
                ],
                [
                    'admin/AdminPageDefinition.php' => "<?php\nclass AdminPageDefinition {}\n",
                    'core/Bad.php' => "<?php\nclass Bad {}\n",
                ],
            ],
            'controller to controller' => [
                'controller-to-controller',
                [
                    'controllers/OtherController.php' => "<?php\nclass OtherController {}\n",
                    'controllers/BadController.php' => "<?php\nclass BadController { public function make() { return new OtherController(); } }\n",
                ],
                [
                    'controllers/OtherController.php' => "<?php\nclass OtherController {}\n",
                    'controllers/BadController.php' => "<?php\nclass BadController {}\n",
                ],
            ],
            'view SQL' => ['view-sql', ['views/pages/bad.php' => "<?php\n\$row = \$db->getRow('SELECT id FROM wx_orders');\n"], ['views/pages/bad.php' => "<?php\n\$title = '订单';\n"]],
            'view repository' => ['view-repository', ['views/pages/bad.php' => "<?php\n\$repo = new OrderRepository();\n"], ['views/pages/bad.php' => "<?php\n\$title = '订单';\n"]],
            'view database singleton' => ['view-database-singleton', ['views/pages/bad.php' => "<?php\n\$db = Database::getInstance();\n"], ['views/pages/bad.php' => "<?php\n\$title = '订单';\n"]],
            'literal include cycle' => [
                'literal-include-cycle',
                ['core/a.php' => "<?php\nrequire_once __DIR__ . '/b.php';\n", 'core/b.php' => "<?php\ninclude __DIR__ . '/a.php';\n"],
                ['core/a.php' => "<?php\nclass A {}\n", 'core/b.php' => "<?php\nclass B {}\n"],
            ],
            'repository payment leaf' => [
                'repository-payment-leaf',
                ['core/payment/WxpayBase.php' => "<?php\nclass WxpayBase {}\n", 'core/repository/BadRepository.php' => "<?php\nclass BadRepository { public function run() { return WxpayBase::parseAttach(''); } }\n"],
                ['core/payment/WxpayBase.php' => "<?php\nclass WxpayBase {}\n", 'core/repository/BadRepository.php' => "<?php\nclass BadRepository {}\n"],
            ],
            'repository account lifecycle' => [
                'repository-account-lifecycle',
                ['core/account/AccountTerminationLifecycle.php' => "<?php\nclass AccountTerminationLifecycle {}\n", 'core/repository/BadRepository.php' => "<?php\nclass BadRepository { public function run() { return new AccountTerminationLifecycle(); } }\n"],
                ['core/account/AccountTerminationLifecycle.php' => "<?php\nclass AccountTerminationLifecycle {}\n", 'core/repository/BadRepository.php' => "<?php\nclass BadRepository {}\n"],
            ],
            'deep module database singleton' => ['deep-module-database-singleton', ['core/payment/Bad.php' => "<?php\nclass Bad { public function run() { return Database::getInstance(); } }\n"], ['core/payment/Bad.php' => "<?php\nclass Bad {}\n"]],
            'admin raw collection row' => ['admin-collection-source', ['admin/views/orders/index.php' => "<?php\n\$id = \$row['source']['id'];\n"], ['admin/views/orders/index.php' => "<?php\n\$id = \$row['id'];\n"]],
            'generic provider payload' => ['generic-template-provider-payload', ['views/pages/payment.php' => "<?php\n\$url = \$payload['mweb_url'];\n"], ['views/pages/payment.php' => "<?php\n\$url = \$payment['checkout_url'];\n"]],
        ];
    }

    /**
     * 每条规则均先证明真实合同 RED，再由移除该证据的同构 fixture 证明 GREEN。
     *
     * @dataProvider ruleContractProvider
     * @param array<string,string> $badFiles
     * @param array<string,string> $goodFiles
     */
    public function testEachRuleRejectsViolationAndAcceptsItsRepair(string $rule, array $badFiles, array $goodFiles): void
    {
        $badRoot = $this->createFixtureRoot($badFiles);
        try {
            $this->assertArchitectureContract($badRoot, []);
            self::fail('违反 ' . $rule . ' 的 fixture 必须被架构合同拒绝。');
        } catch (PHPUnit\Framework\AssertionFailedError $error) {
            self::assertStringContainsString($rule, $error->getMessage());
        }
        $this->removeDirectory($badRoot);
        $this->fixtureRoot = null;

        $goodRoot = $this->createFixtureRoot($goodFiles);
        $this->assertArchitectureContract($goodRoot, []);
    }

    public function testTokenScannerRejectsHardBoundaryFixture(): void
    {
        $root = $this->createFixtureRoot([
            'admin/AdminPageDefinition.php' => "<?php\nclass AdminPageDefinition {}\n",
            'controllers/OtherController.php' => "<?php\nclass OtherController {}\n",
            'controllers/BadController.php' => "<?php\nclass BadController { public function make() { return new OtherController(); } }\n",
            'views/pages/bad.php' => "<?php\n\$db = Database::getInstance();\n\$row = \$db->getRow('SELECT id FROM wx_orders');\n\$repo = new OrderRepository();\n",
            'core/Bad.php' => "<?php\nclass Bad { public function make(\\OtherController \$controller): \\AdminPageDefinition { require (APP_ROOT . '/controllers/OtherController.php'); return new \\AdminPageDefinition(); } }\n",
            'core/Repeated.php' => "<?php\nclass Repeated { public function make() { return [new \\AdminPageDefinition(), new \\AdminPageDefinition()]; } }\n",
            'core/NoDependency.php' => "<?php\nfunction AdminPageDefinition() { return 1; }\nconst AdminPageDefinition = 1;\n",
        ]);

        $violations = $this->formatViolations($this->scan($root));
        self::assertContains('controller-to-controller|controllers/BadController.php|2|OtherController', $violations);
        self::assertContains('core-reverse-dependency|core/Bad.php|2|OtherController', $violations);
        self::assertContains('core-reverse-dependency|core/Bad.php|2|AdminPageDefinition', $violations);
        self::assertContains('core-reverse-dependency|core/Bad.php|2|controllers/OtherController.php', $violations);
        self::assertCount(2, array_filter($violations, static function (string $entry): bool {
            return $entry === 'core-reverse-dependency|core/Repeated.php|2|AdminPageDefinition';
        }));
        self::assertNotContains('core-reverse-dependency|core/NoDependency.php|2|AdminPageDefinition', $violations);
        self::assertNotContains('core-reverse-dependency|core/NoDependency.php|3|AdminPageDefinition', $violations);
        self::assertContains('view-database-singleton|views/pages/bad.php|2|Database::getInstance', $violations);
        self::assertContains('view-sql|views/pages/bad.php|3|SELECT', $violations);
        self::assertContains('view-repository|views/pages/bad.php|4|OrderRepository', $violations);
    }

    public function testTokenScannerRejectsLiteralIncludeCycleButIgnoresDynamicInclude(): void
    {
        $root = $this->createFixtureRoot([
            'core/a.php' => "<?php\nrequire_once __DIR__ . '/b.php';\n",
            'core/b.php' => "<?php\ninclude __DIR__ . '/a.php';\n",
            'core/dynamic.php' => "<?php\ninclude \$path;\n",
        ]);

        $violations = $this->formatViolations($this->scan($root));
        self::assertContains('literal-include-cycle|core/b.php|2|core/a.php -> core/b.php -> core/a.php', $violations);
        self::assertCount(1, array_filter($violations, static function (string $entry): bool {
            return strpos($entry, 'literal-include-cycle|') === 0;
        }));
    }

    public function testBaselineIdentityRejectsMovedAndExpandedViolations(): void
    {
        $original = [[
            'rule' => 'repository-payment-leaf',
            'path' => 'core/repository/LegacyRepository.php',
            'line' => 8,
            'subject' => 'WxpayBase',
        ]];
        $moved = [[
            'rule' => 'repository-payment-leaf',
            'path' => 'core/repository/LegacyRepository.php',
            'line' => 99,
            'subject' => 'WxpayBase',
        ]];
        $expanded = [$original[0], $moved[0]];

        self::assertNotSame($this->baselineKeys($original), $this->baselineKeys($moved));
        self::assertNotSame($this->baselineKeys($original), $this->baselineKeys($expanded));
    }

    public function testTokenScannerRecordsIncrementalViolationsWithExactCoordinates(): void
    {
        $root = $this->createFixtureRoot([
            'core/payment/WxpayBase.php' => "<?php\nclass WxpayBase {}\n",
            'core/account/AccountTerminationLifecycle.php' => "<?php\nclass AccountTerminationLifecycle {}\n",
            'core/repository/BadRepository.php' => "<?php\nclass BadRepository { public function run() { WxpayBase::parseAttach(''); return new AccountTerminationLifecycle(); } }\n",
            'core/payment/DeepModule.php' => "<?php\nclass DeepModule { public function run() { return Database::getInstance(); } }\n",
            'core/service/BadService.php' => "<?php\nclass BadService { public function run() { return Database::getInstance(); } }\n",
            'core/payment/CustomGateway.php' => "<?php\nclass CustomGateway implements PaymentGateway {}\n",
            'core/repository/GatewayRepository.php' => "<?php\nclass GatewayRepository { public function run() { return new CustomGateway(); } }\n",
            'admin/views/orders/index.php' => "<?php\n\$id = \$row['source']['id'];\n",
            'views/pages/payment.php' => "<?php\n\$url = \$payload['mweb_url']; \$code = \$payload['code_url'];\n",
        ]);

        $violations = $this->formatViolations($this->scan($root));
        self::assertContains('repository-payment-leaf|core/repository/BadRepository.php|2|WxpayBase', $violations);
        self::assertContains('repository-payment-leaf|core/repository/GatewayRepository.php|2|CustomGateway', $violations);
        self::assertContains('repository-account-lifecycle|core/repository/BadRepository.php|2|AccountTerminationLifecycle', $violations);
        self::assertContains('deep-module-database-singleton|core/payment/DeepModule.php|2|Database::getInstance', $violations);
        self::assertContains('deep-module-database-singleton|core/service/BadService.php|2|Database::getInstance', $violations);
        self::assertContains('admin-collection-source|admin/views/orders/index.php|2|source', $violations);
        self::assertContains('generic-template-provider-payload|views/pages/payment.php|2|mweb_url', $violations);
        self::assertContains('generic-template-provider-payload|views/pages/payment.php|2|code_url', $violations);
    }

    protected function tearDown(): void
    {
        if ($this->fixtureRoot !== null && is_dir($this->fixtureRoot)) {
            $this->removeDirectory($this->fixtureRoot);
        }
        $this->fixtureRoot = null;
        parent::tearDown();
    }

    /** @return array<int,array{rule:string,path:string,line:int,subject:string}> */
    private function scan(string $root): array
    {
        $files = $this->phpFiles($root);
        $classMap = $this->classMap($files);
        $providerLeaves = $this->providerLeafClasses($files);
        $violations = [];
        $includeGraph = [];

        foreach ($files as $relative => $file) {
            $tokens = token_get_all((string) file_get_contents($file));
            $references = $this->classReferences($tokens, $classMap);
            $includes = $this->literalIncludes($tokens, $file, $root);
            $includeGraph[$relative] = $includes;

            if (strpos($relative, 'core/') === 0) {
                foreach ($references as $reference) {
                    if (!isset($classMap[$reference['name']])) {
                        continue;
                    }
                    $target = $classMap[$reference['name']];
                    if ($this->isPresentationPath($target)) {
                        $violations[] = $this->violation('core-reverse-dependency', $relative, $reference['line'], $reference['name']);
                    }
                }
                foreach ($includes as $line => $target) {
                    if ($this->isPresentationPath($target)) {
                        $violations[] = $this->violation('core-reverse-dependency', $relative, (int) $line, $target);
                    }
                }
            }

            if (strpos($relative, 'controllers/') === 0 || strpos($relative, 'admin/controllers/') === 0) {
                foreach ($references as $reference) {
                    if (!isset($classMap[$reference['name']])) {
                        continue;
                    }
                    $target = $classMap[$reference['name']];
                    if ((strpos($target, 'controllers/') === 0 || strpos($target, 'admin/controllers/') === 0) && $target !== $relative) {
                        $violations[] = $this->violation('controller-to-controller', $relative, $reference['line'], $reference['name']);
                    }
                }
            }

            if (strpos($relative, 'views/') === 0 || strpos($relative, 'admin/views/') === 0) {
                foreach ($this->viewViolations($tokens, $relative, $classMap) as $violation) {
                    $violations[] = $violation;
                }
            }

            if (strpos($relative, 'core/repository/') === 0) {
                foreach ($references as $reference) {
                    if ($this->isProviderLeaf($reference['name'], $providerLeaves)) {
                        $violations[] = $this->violation('repository-payment-leaf', $relative, $reference['line'], $reference['name']);
                    }
                    if ($reference['name'] === 'AccountTerminationLifecycle') {
                        $violations[] = $this->violation('repository-account-lifecycle', $relative, $reference['line'], $reference['name']);
                    }
                }
            }

            if ($this->isDeepModule($relative)) {
                foreach ($this->databaseSingletonLines($tokens) as $line) {
                    $violations[] = $this->violation('deep-module-database-singleton', $relative, $line, 'Database::getInstance');
                }
            }

            if (strpos($relative, 'admin/views/orders/') === 0 || strpos($relative, 'admin/views/refund/') === 0) {
                foreach ($this->arrayKeyLines($tokens, ['source']) as $match) {
                    $violations[] = $this->violation('admin-collection-source', $relative, $match['line'], $match['key']);
                }
            }

            if (strpos($relative, 'views/') === 0) {
                foreach ($this->arrayKeyLines($tokens, ['mweb_url', 'code_url', 'prepay_id', 'passback_params', 'attach']) as $match) {
                    $violations[] = $this->violation('generic-template-provider-payload', $relative, $match['line'], $match['key']);
                }
            }
        }

        foreach ($this->includeCycles($includeGraph) as $cycle) {
            $violations[] = $this->violation('literal-include-cycle', $cycle['path'], $cycle['line'], $cycle['subject']);
        }

        usort($violations, static function (array $left, array $right): int {
            return strcmp(
                $left['rule'] . '|' . $left['path'] . '|' . $left['line'] . '|' . $left['subject'],
                $right['rule'] . '|' . $right['path'] . '|' . $right['line'] . '|' . $right['subject']
            );
        });

        return $violations;
    }

    /** @param array<int,array{rule:string,path:string,line:int,subject:string}> $baseline */
    private function assertArchitectureContract(string $root, array $baseline): void
    {
        $hardRules = [
            'core-reverse-dependency',
            'controller-to-controller',
            'view-sql',
            'view-repository',
            'view-database-singleton',
            'literal-include-cycle',
        ];
        $actual = $this->scan($root);
        $hardViolations = array_values(array_filter($actual, static function (array $violation) use ($hardRules): bool {
            return in_array($violation['rule'], $hardRules, true);
        }));
        self::assertSame([], $hardViolations, '硬禁止必须在整个扫描范围内为零：' . implode(', ', $this->formatViolations($hardViolations)));
        self::assertSame(
            $this->baselineKeys($baseline),
            $this->baselineKeys($actual),
            $this->baselineDriftMessage($this->baselineKeys($actual), $this->baselineKeys($baseline))
        );
    }

    private function isPresentationPath(string $relative): bool
    {
        return strpos($relative, 'controllers/') === 0
            || strpos($relative, 'admin/') === 0
            || strpos($relative, 'views/') === 0;
    }

    /** @return array<string,string> */
    private function phpFiles(string $root): array
    {
        $files = [];
        foreach (self::SCAN_DIRECTORIES as $directory) {
            $path = $root . '/' . $directory;
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'php') {
                    continue;
                }
                $file = $fileInfo->getPathname();
                $files[$this->relativePath($root, $file)] = $file;
            }
        }
        ksort($files);
        return $files;
    }

    /** @param array<string,string> $files @return array<string,string> */
    private function classMap(array $files): array
    {
        $map = [];
        foreach ($files as $relative => $file) {
            $tokens = token_get_all((string) file_get_contents($file));
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_CLASS, T_INTERFACE, T_TRAIT], true)) {
                    continue;
                }
                $next = $this->nextToken($tokens, $i + 1);
                if ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                    $map[$tokens[$next][1]] = $relative;
                }
            }
        }
        ksort($map);
        return $map;
    }

    /** @param array<int,mixed> $tokens @param array<string,string> $classMap @return array<int,array{name:string,line:int}> */
    private function classReferences(array $tokens, array $classMap): array
    {
        $references = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i])) {
                continue;
            }
            $id = $tokens[$i][0];
            if (in_array($id, [T_NEW, T_EXTENDS, T_IMPLEMENTS, T_INSTANCEOF], true)) {
                $reference = $this->classReferenceAt($tokens, $i + 1);
                if ($reference !== null) {
                    $references[] = $reference;
                }
                continue;
            }
            if ($id === T_STRING) {
                $next = $this->nextToken($tokens, $i + 1);
                if ($next !== null && $this->tokenText($tokens[$next]) === '::') {
                    $references[] = ['name' => $tokens[$i][1], 'line' => $tokens[$i][2]];
                    continue;
                }
            }
            if (!$this->isTypeReferenceStart($tokens, $i)) {
                continue;
            }
            $reference = $this->classReferenceAt($tokens, $i);
            if ($reference !== null && isset($classMap[$reference['name']])) {
                $references[] = $reference;
            }
        }
        return $references;
    }

    /** @param array<int,mixed> $tokens */
    private function isTypeReferenceStart(array $tokens, int $offset): bool
    {
        $previous = $this->previousToken($tokens, $offset - 1);
        $afterName = $this->tokenAfterPossibleClassName($tokens, $offset);
        if ($previous === null || $afterName === null) {
            return false;
        }
        $previousText = $this->tokenText($tokens[$previous]);
        $nextIsVar = $this->tokenText($tokens[$afterName]) === '$'
            || (is_array($tokens[$afterName]) && $tokens[$afterName][0] === T_VARIABLE);
        return (($previousText === '(' || $previousText === ',') && $nextIsVar)
            || $previousText === ':'
            || ($previousText === '?' && $nextIsVar);
    }

    /** @param array<int,mixed> $tokens */
    private function tokenAfterPossibleClassName(array $tokens, int $offset): ?int
    {
        $nameTokenIds = [T_STRING, T_NS_SEPARATOR];
        foreach (['T_NAME_FULLY_QUALIFIED', 'T_NAME_QUALIFIED', 'T_NAME_RELATIVE'] as $constant) {
            if (defined($constant)) {
                $nameTokenIds[] = constant($constant);
            }
        }
        $count = count($tokens);
        for ($i = $offset; $i < $count; $i++) {
            $part = $tokens[$i];
            if (is_array($part) && in_array($part[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (is_array($part) && in_array($part[0], $nameTokenIds, true)) {
                continue;
            }
            if ($this->tokenText($part) === '\\') {
                continue;
            }
            return $i;
        }
        return null;
    }

    /** @param array<int,mixed> $tokens @return array{name:string,line:int}|null */
    private function classReferenceAt(array $tokens, int $offset): ?array
    {
        $start = $this->nextToken($tokens, $offset);
        if ($start === null) {
            return null;
        }
        $token = $tokens[$start];
        $nameTokenIds = [T_STRING, T_NS_SEPARATOR];
        foreach (['T_NAME_FULLY_QUALIFIED', 'T_NAME_QUALIFIED', 'T_NAME_RELATIVE'] as $constant) {
            if (defined($constant)) {
                $nameTokenIds[] = constant($constant);
            }
        }
        if (
            !is_array($token)
            || (!in_array($token[0], $nameTokenIds, true) && strpos($token[1], '\\') === false)
        ) {
            return null;
        }
        $name = '';
        $line = $token[2];
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            $part = $tokens[$i];
            if (is_array($part) && in_array($part[0], $nameTokenIds, true)) {
                $name .= $part[1];
                continue;
            }
            if ($this->tokenText($part) === '\\') {
                $name .= '\\';
                continue;
            }
            break;
        }
        $name = ltrim($name, '\\');
        if ($name === '') {
            return null;
        }
        $parts = explode('\\', $name);
        return ['name' => end($parts), 'line' => $line];
    }

    /** @param array<int,mixed> $tokens @return array<int,string> */
    private function literalIncludes(array $tokens, string $file, string $root): array
    {
        $includes = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                continue;
            }
            $line = $tokens[$i][2];
            $end = $i + 1;
            while ($end < $count && $tokens[$end] !== ';') {
                $end++;
            }
            $target = $this->resolveLiteralInclude(array_slice($tokens, $i + 1, $end - $i - 1), $file, $root);
            if ($target !== null) {
                $includes[$line] = $target;
            }
            $i = $end;
        }
        return $includes;
    }

    /** @param array<int,mixed> $expression */
    private function resolveLiteralInclude(array $expression, string $file, string $root): ?string
    {
        $meaningful = [];
        foreach ($expression as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $meaningful[] = $token;
        }
        $meaningful = $this->stripOuterParentheses($meaningful);
        if (count($meaningful) === 1 && is_array($meaningful[0]) && $meaningful[0][0] === T_CONSTANT_ENCAPSED_STRING) {
            $candidate = $this->decodeString($meaningful[0][1]);
            return $this->relativeExistingPath(dirname($file) . '/' . $candidate, $root);
        }
        if (
            count($meaningful) === 3
            && is_array($meaningful[0]) && $meaningful[0][0] === T_STRING && $meaningful[0][1] === 'APP_ROOT'
            && $this->tokenText($meaningful[1]) === '.'
            && is_array($meaningful[2]) && $meaningful[2][0] === T_CONSTANT_ENCAPSED_STRING
        ) {
            return $this->relativeExistingPath($root . '/' . ltrim($this->decodeString($meaningful[2][1]), '/'), $root);
        }
        if (
            count($meaningful) === 3
            && is_array($meaningful[0]) && $meaningful[0][0] === T_DIR
            && $this->tokenText($meaningful[1]) === '.'
            && is_array($meaningful[2]) && $meaningful[2][0] === T_CONSTANT_ENCAPSED_STRING
        ) {
            $candidate = $this->decodeString($meaningful[2][1]);
            return $this->relativeExistingPath(dirname($file) . '/' . $candidate, $root);
        }
        return null;
    }

    /** @param array<int,mixed> $tokens @return array<int,mixed> */
    private function stripOuterParentheses(array $tokens): array
    {
        while (count($tokens) >= 2 && $this->tokenText($tokens[0]) === '(' && $this->tokenText($tokens[count($tokens) - 1]) === ')') {
            array_shift($tokens);
            array_pop($tokens);
        }
        return $tokens;
    }

    /** @param array<int,mixed> $tokens @param array<string,string> $classMap @return array<int,array{rule:string,path:string,line:int,subject:string}> */
    private function viewViolations(array $tokens, string $relative, array $classMap): array
    {
        $violations = [];
        foreach ($tokens as $token) {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $value = $this->decodeString($token[1]);
            if (preg_match('/\\b(SELECT|INSERT|UPDATE|DELETE|ALTER|DROP)\\b/i', $value, $matches) === 1) {
                $violations[] = $this->violation('view-sql', $relative, $token[2], strtoupper($matches[1]));
            }
        }
        foreach ($this->classReferences($tokens, $classMap) as $reference) {
            if (substr($reference['name'], -10) === 'Repository') {
                $violations[] = $this->violation('view-repository', $relative, $reference['line'], $reference['name']);
            }
        }
        foreach ($this->databaseSingletonLines($tokens) as $databaseLine) {
            $violations[] = $this->violation('view-database-singleton', $relative, $databaseLine, 'Database::getInstance');
        }
        return $violations;
    }

    /** @param array<int,mixed> $tokens @return int[] */
    private function databaseSingletonLines(array $tokens): array
    {
        $lines = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || $tokens[$i][1] !== 'Database') {
                continue;
            }
            $operator = $this->nextToken($tokens, $i + 1);
            $method = $operator === null ? null : $this->nextToken($tokens, $operator + 1);
            if ($operator !== null && $this->tokenText($tokens[$operator]) === '::' && $method !== null && is_array($tokens[$method]) && $tokens[$method][0] === T_STRING && $tokens[$method][1] === 'getInstance') {
                $lines[] = $tokens[$i][2];
            }
        }
        return $lines;
    }

    /** @param array<int,mixed> $tokens @param string[] $keys @return array<int,array{line:int,key:string}> */
    private function arrayKeyLines(array $tokens, array $keys): array
    {
        $found = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $key = $this->decodeString($tokens[$i][1]);
            if (!in_array($key, $keys, true)) {
                continue;
            }
            $previous = $this->previousToken($tokens, $i - 1);
            $next = $this->nextToken($tokens, $i + 1);
            if ($previous !== null && $this->tokenText($tokens[$previous]) === '[' && $next !== null && $this->tokenText($tokens[$next]) === ']') {
                $found[] = ['line' => $tokens[$i][2], 'key' => $key];
            }
        }
        return $found;
    }

    /** @param array<string,string> $files @return array<string,bool> */
    private function providerLeafClasses(array $files): array
    {
        $providers = ['WxpayBase' => true];
        foreach ($files as $relative => $file) {
            if (strpos($relative, 'core/payment/') !== 0) {
                continue;
            }
            $tokens = token_get_all((string) file_get_contents($file));
            $class = $this->declaredClass($tokens);
            if ($class === null || !$this->implementsGateway($tokens)) {
                continue;
            }
            $providers[$class] = true;
        }
        return $providers;
    }

    /** @param array<int,mixed> $tokens */
    private function declaredClass(array $tokens): ?string
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CLASS) {
                continue;
            }
            $next = $this->nextToken($tokens, $i + 1);
            if ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                return $tokens[$next][1];
            }
        }
        return null;
    }

    /** @param array<int,mixed> $tokens */
    private function implementsGateway(array $tokens): bool
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_IMPLEMENTS) {
                continue;
            }
            for ($j = $i + 1; $j < $count && $this->tokenText($tokens[$j]) !== '{'; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && in_array($tokens[$j][1], ['PaymentGateway', 'RefundGateway'], true)) {
                    return true;
                }
            }
            return false;
        }
        return false;
    }

    /** @param array<string,bool> $providerLeaves */
    private function isProviderLeaf(string $class, array $providerLeaves): bool
    {
        return isset($providerLeaves[$class]);
    }

    private function isDeepModule(string $relative): bool
    {
        return strpos($relative, 'core/account/') === 0
            || strpos($relative, 'core/aftersales/') === 0
            || strpos($relative, 'core/payment/') === 0
            || strpos($relative, 'core/service/') === 0;
    }

    /** @param array<string,array<int,string>> $graph @return array<int,array{path:string,line:int,subject:string}> */
    private function includeCycles(array $graph): array
    {
        $cycles = [];
        $seen = [];
        $visiting = [];
        $walk = function (string $node, array $stack) use (&$walk, &$cycles, &$seen, &$visiting, $graph): void {
            $seen[$node] = true;
            $visiting[$node] = true;
            foreach ($graph[$node] ?? [] as $line => $target) {
                if (isset($visiting[$target])) {
                    $start = array_search($target, $stack, true);
                    $cycle = array_slice($stack, $start === false ? 0 : (int) $start);
                    $cycle[] = $target;
                    $subject = implode(' -> ', $cycle);
                    $key = implode('|', $cycle);
                    if (!isset($cycles[$key])) {
                        $cycles[$key] = ['path' => $node, 'line' => (int) $line, 'subject' => $subject];
                    }
                    continue;
                }
                if (!isset($seen[$target])) {
                    $walk($target, array_merge($stack, [$target]));
                }
            }
            unset($visiting[$node]);
        };
        foreach (array_keys($graph) as $node) {
            if (!isset($seen[$node])) {
                $walk($node, [$node]);
            }
        }
        return array_values($cycles);
    }

    /** @param mixed $token */
    private function tokenText($token): string
    {
        return is_array($token) ? $token[1] : (string) $token;
    }

    /** @param array<int,mixed> $tokens */
    private function nextToken(array $tokens, int $offset): ?int
    {
        $count = count($tokens);
        for ($i = $offset; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $i;
            }
        }
        return null;
    }

    /** @param array<int,mixed> $tokens */
    private function previousToken(array $tokens, int $offset): ?int
    {
        for ($i = $offset; $i >= 0; $i--) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $i;
            }
        }
        return null;
    }

    /** @return array{rule:string,path:string,line:int,subject:string} */
    private function violation(string $rule, string $path, int $line, string $subject): array
    {
        return ['rule' => $rule, 'path' => $path, 'line' => $line, 'subject' => $subject];
    }

    /** @param array<int,array{rule:string,path:string,line:int,subject:string}> $violations @return string[] */
    private function formatViolations(array $violations): array
    {
        $formatted = [];
        foreach ($violations as $violation) {
            $formatted[] = $this->baselineKey($violation);
        }
        sort($formatted);
        return $formatted;
    }

    /** @param array<int,array{rule:string,path:string,line:int,subject:string}> $entries @return string[] */
    private function baselineKeys(array $entries): array
    {
        usort($entries, static function (array $left, array $right): int {
            return strcmp(
                $left['rule'] . '|' . $left['path'] . '|' . $left['subject'] . '|' . $left['line'],
                $right['rule'] . '|' . $right['path'] . '|' . $right['subject'] . '|' . $right['line']
            );
        });

        $keys = [];
        foreach ($entries as $entry) {
            $keys[] = (new ArchitectureFinding(
                $entry['rule'],
                $entry['path'],
                (int) $entry['line'],
                $entry['subject']
            ))->key();
        }
        sort($keys);
        return $keys;
    }

    /** @param array{rule:string,path:string,line:int,subject:string} $entry */
    private function baselineKey(array $entry): string
    {
        return $entry['rule'] . '|' . $entry['path'] . '|' . $entry['line'] . '|' . $entry['subject'];
    }

    /** @param string[] $actual @param string[] $expected */
    private function baselineDriftMessage(array $actual, array $expected): string
    {
        return "增量架构债务基线已漂移。\n"
            . "基线身份为 rule、path、line 与 evidence；移动、扩大和新增都会失败。\n"
            . "新增、扩大或移动的违例不得通过扩大白名单掩盖；完成迁移时应删除对应基线项。\n"
            . "当前：\n" . implode("\n", $actual) . "\n\n基线：\n" . implode("\n", $expected);
    }

    private function relativeExistingPath(string $path, string $root): ?string
    {
        $resolved = realpath($path);
        if ($resolved === false || strpos($resolved, rtrim($root, '/') . '/') !== 0) {
            return null;
        }
        return $this->relativePath($root, $resolved);
    }

    private function relativePath(string $root, string $path): string
    {
        return ltrim(str_replace(rtrim($root, '/'), '', $path), '/');
    }

    private function decodeString(string $literal): string
    {
        $quote = substr($literal, 0, 1);
        $value = substr($literal, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\\\", "\\'"], ["\\", "'"], $value);
        }
        return stripcslashes($value);
    }

    /** @return array<int,array{rule:string,path:string,line:int,subject:string,reason:string,migration_ticket:string}> */
    private function baseline(): array
    {
        $contents = file_get_contents(self::BASELINE_FILE);
        self::assertNotFalse($contents, 'architecture debt baseline must exist');
        return $this->parseBaseline($contents);
    }

    private function parseBaseline(string $contents): array
    {
        // Decode objects as objects. Otherwise {} could pass as an empty list.
        if (json_decode($contents) !== []) {
            throw new UnexpectedValueException('Architecture exceptions are forbidden. Expected [].');
        }
        return [];
    }

    /** @param array<string,string> $files */
    private function createFixtureRoot(array $files): string
    {
        $root = APP_ROOT . '/tmp/' . date('Ymd_His') . '_architecture_guard_' . bin2hex(random_bytes(4)) . '.fixture';
        self::assertTrue(mkdir($root, 0700, true) || is_dir($root));
        $this->fixtureRoot = $root;
        foreach ($files as $relative => $source) {
            $path = $root . '/' . $relative;
            $directory = dirname($path);
            if (!is_dir($directory)) {
                self::assertTrue(mkdir($directory, 0700, true) || is_dir($directory));
            }
            self::assertNotFalse(file_put_contents($path, $source));
        }
        $this->fixtureRoot = $root;
        return $root;
    }

    private function removeDirectory(string $path): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isDir()) {
                rmdir($fileInfo->getPathname());
            } else {
                unlink($fileInfo->getPathname());
            }
        }
        rmdir($path);
    }
}
