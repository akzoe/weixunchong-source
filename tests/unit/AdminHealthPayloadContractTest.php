<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminHealthPayloadContractTest extends TestCase
{
    public function testPublicHealthPayloadHidesOperationalCounters(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/RuntimeHealth/HealthCheck.php');
        $methodPosition = strpos($source, 'public static function buildPayload');
        self::assertIsInt($methodPosition);
        $detailsPosition = strpos($source, 'if ($detailed)', (int) $methodPosition);

        self::assertIsInt($detailsPosition, 'HealthCheck must gate operational details behind $detailed');
        self::assertStringContainsString("EnvConfig::get('ADMIN_HEALTH_TOKEN'", $source);
        self::assertStringContainsString("EnvConfig::get('DEPLOY_HEALTH_TOKEN'", $source);
        self::assertStringContainsString('HTTP_X_HEALTH_TOKEN', $source);
        self::assertStringNotContainsString("\$query['token']", $source);
        self::assertStringContainsString("'detailed' => $" . 'detailed', $source);

        $publicSource = substr($source, (int) $methodPosition, (int) $detailsPosition - (int) $methodPosition);
        self::assertStringNotContainsString("'pending_queue' =>", $publicSource);
        self::assertStringNotContainsString("'disk_free_mb' =>", $publicSource);
        self::assertStringNotContainsString("'classmap_missing' =>", $publicSource);
    }

    public function testDetailedAuthorizationRejectsQueryTokenAndAcceptsHeaderToken(): void
    {
        $previous = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($previous, [
            'ADMIN_HEALTH_TOKEN' => 'header-only-secret',
            'DEPLOY_HEALTH_TOKEN' => '',
        ]));

        try {
            self::assertFalse(HealthCheck::isDetailedRequest([]));
            self::assertFalse(HealthCheck::isDetailedRequest(['HTTP_X_HEALTH_TOKEN' => 'wrong-secret']));
            self::assertTrue(HealthCheck::isDetailedRequest(['HTTP_X_HEALTH_TOKEN' => 'header-only-secret']));
        } finally {
            EnvConfig::setForTesting($previous);
        }
    }

    public function testCoarseHealthStatusStillTracksDeployStopThresholds(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/RuntimeHealth/HealthCheck.php');

        self::assertStringContainsString(
            'public static function buildPayload(bool $detailed, ?RuntimeHealthSnapshot $snapshot = null)',
            $source
        );
        self::assertStringContainsString('self::databaseCollector()', $source);
        self::assertStringContainsString("\$checks['queue'] = \$queueFact->isAvailable()", $source);
        self::assertStringContainsString("\$checks['disk'] = \$diskFact->isAvailable()", $source);
        self::assertStringContainsString("EnvConfig::get('HEALTH_DISK_FREE_MIN_MB', 500)", $source);
        self::assertStringContainsString("EnvConfig::get('HEALTH_PENDING_QUEUE_MAX', 50)", $source);
        self::assertStringContainsString("\$checks['db'] = \$databaseFact->isAvailable()", $source);
        self::assertStringContainsString("self::applyRequiredFactCheck('managed_delivery'", $source);
        self::assertStringContainsString("self::applyRequiredFactCheck('refund_pending'", $source);
        self::assertStringContainsString("self::applyRequiredFactCheck('managed_aftersales'", $source);
        self::assertStringContainsString('$checks[\'classmap_ok\'] = empty($missingClasses);', $source);
    }

    public function testEndpointStaysThinHttpAdapter(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/admin/health.php');

        self::assertStringContainsString("require_once APP_ROOT . '/core/modules/RuntimeHealth/HealthCheck.php';", $source);
        self::assertStringContainsString('HealthCheck::isDetailedRequest($_SERVER)', $source);
        self::assertStringContainsString('HealthCheck::buildPayload($detailed)', $source);
        self::assertStringNotContainsString("'pending_queue' =>", $source);
        self::assertStringNotContainsString("'disk_free_mb' =>", $source);
        self::assertStringNotContainsString("'classmap_missing' =>", $source);
    }
}
