<?php

declare(strict_types=1);

/**
 * Test-only php://input fixture.
 *
 * Production roots keep their historical zero-argument request contract. Tests
 * provide the HTTP request body through the same stream those roots read.
 */
final class PhpInputFixture
{
    private static string $body = '';

    /** @var resource|null */
    public $context;

    private int $offset = 0;

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withBody(string $body, callable $callback)
    {
        self::$body = $body;
        if (!stream_wrapper_unregister('php')) {
            throw new RuntimeException('Unable to replace php stream wrapper for test input.');
        }

        try {
            if (!stream_wrapper_register('php', self::class)) {
                throw new RuntimeException('Unable to register php stream wrapper for test input.');
            }
            return $callback();
        } finally {
            stream_wrapper_restore('php');
            self::$body = '';
        }
    }

    /** @param mixed $openedPath */
    public function stream_open(string $path, string $mode, int $options, &$openedPath): bool
    {
        $this->offset = 0;
        return $path === 'php://input';
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$body, $this->offset, $count);
        $this->offset += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->offset >= strlen(self::$body);
    }

    /** @return array<string,int> */
    public function stream_stat(): array
    {
        return [];
    }
}
