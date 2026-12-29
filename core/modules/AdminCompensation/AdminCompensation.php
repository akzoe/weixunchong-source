<?php

require_once __DIR__ . '/../AdminSecurity/DashboardConfig.php';
require_once __DIR__ . '/../AdminSecurity/AdminActor.php';

/**
 * Signed, session-bound snapshot for one Admin funds-compensation candidate set.
 */
final class AdminCompensation
{
    private const MAX_TTL_SECONDS = 300;

    /**
     * @param array<int,array<string,mixed>> $candidates
     * @return array{scope_token:string,selected_count:int,selected_amount:float,expires_at:int}
     */
    public static function confirmableSnapshot(array $candidates, int $ttlSeconds = 120, ?int $now = null): array
    {
        $now = $now ?? time();
        $ttlSeconds = max(1, min($ttlSeconds, self::MAX_TTL_SECONDS));
        $scope = self::scope($candidates);
        $expiresAt = $now + $ttlSeconds;
        $payload = implode('|', [
            $scope['fingerprint'],
            (string) $scope['selected_count'],
            $scope['amount_text'],
            (string) $expiresAt,
            self::subject(),
        ]);
        $signature = hash_hmac('sha256', $payload, self::secret());

        return [
            'scope_token' => rtrim(strtr(base64_encode($payload . '|' . $signature), '+/', '-_'), '='),
            'selected_count' => $scope['selected_count'],
            'selected_amount' => (float) $scope['amount_text'],
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $candidates
     * @return array{valid:bool,reason:string}
     */
    public static function verifySnapshot(string $scopeToken, array $candidates, ?int $now = null): array
    {
        $decoded = base64_decode(strtr($scopeToken, '-_', '+/'), true);
        if (!is_string($decoded)) {
            return ['valid' => false, 'reason' => 'scope_invalid'];
        }
        $parts = explode('|', $decoded);
        if (count($parts) !== 6) {
            return ['valid' => false, 'reason' => 'scope_invalid'];
        }
        [$fingerprint, $countText, $amountText, $expiresAtText, $subject, $signature] = $parts;
        $payload = implode('|', [$fingerprint, $countText, $amountText, $expiresAtText, $subject]);
        if (!hash_equals(hash_hmac('sha256', $payload, self::secret()), $signature)
            || !hash_equals(self::subject(), $subject)
        ) {
            return ['valid' => false, 'reason' => 'scope_invalid'];
        }
        $now = $now ?? time();
        if (!ctype_digit($expiresAtText) || (int) $expiresAtText < $now) {
            return ['valid' => false, 'reason' => 'scope_expired'];
        }
        $current = self::scope($candidates);
        if (!hash_equals($fingerprint, $current['fingerprint'])
            || (int) $countText !== $current['selected_count']
            || !hash_equals($amountText, $current['amount_text'])
        ) {
            return ['valid' => false, 'reason' => 'scope_drift'];
        }

        return ['valid' => true, 'reason' => 'snapshot_matches'];
    }

    /**
     * @param array<int,array<string,mixed>> $candidates
     * @return array{fingerprint:string,selected_count:int,amount_text:string}
     */
    private static function scope(array $candidates): array
    {
        $identities = [];
        $amountCents = 0;
        foreach ($candidates as $candidate) {
            $id = (int) ($candidate['id'] ?? 0);
            $code = trim((string) ($candidate['voucher_code'] ?? ''));
            $status = (string) ($candidate['status'] ?? '');
            $priceCents = (int) round(((float) ($candidate['price'] ?? 0)) * 100);
            if ($id <= 0 || $code === '' || $priceCents <= 0) {
                throw new InvalidArgumentException('invalid compensation candidate');
            }
            $identities[] = implode(':', [$id, hash('sha256', $code), $status, $priceCents]);
            $amountCents += $priceCents;
        }
        sort($identities, SORT_STRING);

        return [
            'fingerprint' => hash('sha256', implode('|', $identities)),
            'selected_count' => count($identities),
            'amount_text' => number_format($amountCents / 100, 2, '.', ''),
        ];
    }

    private static function subject(): string
    {
        return hash('sha256', AdminActor::current() . '|'
            . (string) ($_SESSION['admin_role'] ?? ''));
    }

    private static function secret(): string
    {
        $config = DashboardConfig::reload();
        $secret = (string) ($config['auth']['secondary_password_hash'] ?? '');
        if ($secret === '') {
            throw new RuntimeException('compensation snapshot secret unavailable');
        }
        return hash('sha256', 'admin-compensation|' . $secret, true);
    }
}
