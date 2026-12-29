<?php

declare(strict_types=1);

/**
 * Decodes cross-channel payment metadata carried by WeChat attach or Alipay passback_params.
 */
final class PaymentMetadataCodec
{
    /** @return array{phone:string,auto_use:int,species:string,draft_id:int|null} */
    public static function decode(string $metadata): array
    {
        $default = [
            'phone' => '',
            'auto_use' => 0,
            'species' => '',
            'draft_id' => null,
        ];

        if ($metadata === '' || $metadata === 'pay') {
            return $default;
        }

        parse_str($metadata, $parsed);
        if (!empty($parsed['p']) || !empty($parsed['au']) || !empty($parsed['sp']) || !empty($parsed['d'])) {
            return [
                'phone' => (string) ($parsed['p'] ?? ''),
                'auto_use' => !empty($parsed['au']) ? 1 : 0,
                'species' => strtoupper(mb_substr((string) ($parsed['sp'] ?? ''), 0, 10)),
                'draft_id' => !empty($parsed['d']) ? (int) $parsed['d'] : null,
            ];
        }

        $legacy = json_decode($metadata, true);
        if (is_array($legacy) && !empty($legacy['p'])) {
            return [
                'phone' => (string) $legacy['p'],
                'auto_use' => 0,
                'species' => '',
                'draft_id' => null,
            ];
        }

        return $default;
    }
}
