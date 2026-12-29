<?php

declare(strict_types=1);

final class AccountTerminationResult
{
    private string $state;
    /** @var array<int,string> */
    private array $facts;
    private string $message;
    private string $fixUrl;
    private string $fixLabel;

    /** @param array<int,string> $facts */
    public function __construct(string $state, array $facts, string $message, string $fixUrl = '', string $fixLabel = '')
    {
        $this->state = $state;
        $this->facts = $facts;
        $this->message = $message;
        $this->fixUrl = $fixUrl;
        $this->fixLabel = $fixLabel;
    }

    public function state(): string
    {
        return $this->state;
    }

    public function isReady(): bool
    {
        return $this->state === 'ready';
    }

    public function isTerminated(): bool
    {
        return $this->state === 'terminated';
    }

    public function fixUrl(): string
    {
        return $this->fixUrl;
    }

    public function message(): string
    {
        return $this->message;
    }

    /** @return array{state:string,facts:array<int,string>,message:string,fix_url:string,fix_label:string} */
    public function toPresentation(): array
    {
        return [
            'state' => $this->state,
            'facts' => $this->facts,
            'message' => $this->message,
            'fix_url' => $this->fixUrl,
            'fix_label' => $this->fixLabel,
        ];
    }
}
