<?php
declare(strict_types=1);

final class CheckoutHandoffResult
{
    public const PAGE = 'page';
    public const REDIRECT = 'redirect';
    public const ERROR = 'error';

    public string $kind;
    public int $status;
    public string $location;
    public string $view;
    public string $message;

    /** @var array<string,mixed> */
    public array $data;

    /** @param array<string,mixed> $data */
    private function __construct(
        string $kind,
        int $status,
        string $location = '',
        string $view = '',
        string $message = '',
        array $data = []
    ) {
        $this->kind = $kind;
        $this->status = $status;
        $this->location = $location;
        $this->view = $view;
        $this->message = $message;
        $this->data = $data;
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self(self::REDIRECT, $status, $location);
    }

    /** @param array<string,mixed> $data */
    public static function page(string $view, array $data, int $status = 200): self
    {
        return new self(self::PAGE, $status, '', $view, '', $data);
    }

    /** @param array<string,mixed> $data */
    public static function error(int $status, string $message, array $data = []): self
    {
        return new self(self::ERROR, $status, '', '', $message, $data);
    }
}
