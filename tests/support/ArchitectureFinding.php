<?php
declare(strict_types=1);

/** 可比较的静态架构违例证据。 */
final class ArchitectureFinding
{
    /** @var string */
    public $rule;

    /** @var string */
    public $path;

    /** @var int */
    public $line;

    /** @var string */
    public $evidence;

    public function __construct(string $rule, string $path, int $line, string $evidence)
    {
        $this->rule = $rule;
        $this->path = $path;
        $this->line = $line;
        $this->evidence = $evidence;
    }

    public function key(): string
    {
        return $this->rule . '|' . $this->path . '|' . $this->line . '|' . $this->evidence;
    }
}
