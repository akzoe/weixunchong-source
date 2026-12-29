<?php

declare(strict_types=1);

final class OpaqueTokenCodec
{
    public static function seal(string $payload, string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $payload,
            'aes-256-gcm',
            hash('sha256', $secret, true),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            return '';
        }
        return rtrim(strtr(base64_encode($iv . $tag . $ciphertext), '+/', '-_'), '=');
    }

    public static function open(string $token, string $secret): ?string
    {
        $token = trim($token);
        if ($token === '' || $secret === '') {
            return null;
        }
        $encoded = strtr($token, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decoded = base64_decode($encoded, true);
        if (!is_string($decoded) || strlen($decoded) <= 28
            || rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $token) {
            return null;
        }
        $payload = openssl_decrypt(
            substr($decoded, 28),
            'aes-256-gcm',
            hash('sha256', $secret, true),
            OPENSSL_RAW_DATA,
            substr($decoded, 0, 12),
            substr($decoded, 12, 16)
        );
        return is_string($payload) ? $payload : null;
    }
}
