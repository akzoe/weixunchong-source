<?php

declare(strict_types=1);

final class NotifyFailureClassifier
{
    private const TEMPORARY_MARKERS = [
        'Deadlock',
        'Lock wait timeout',
        'Connection refused',
        'Gone away',
        'Too many connections',
    ];

    public static function isTemporary(Throwable $error): bool
    {
        $message = $error->getMessage();
        foreach (self::TEMPORARY_MARKERS as $marker) {
            if (stripos($message, $marker) !== false) {
                return true;
            }
        }
        return false;
    }
}
