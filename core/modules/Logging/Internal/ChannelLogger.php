<?php
/**
 * ChannelLogger — PSR-3 兼容的单 channel file logger。
 *
 * 一条日志写入固定 $filePath，格式：
 *     [YYYY-MM-DD HH:II:SS][LEVEL][channel] message req_id=xxxxxxxx
 *
 * 向后兼容：保留 `[LEVEL][xxx]` 前缀风格，现有 grep 告警规则（按 LEVEL 或
 * channel 关键字过滤）无需修改。
 */
class ChannelLogger extends \Psr\Log\AbstractLogger
{
    private string $channel;
    private string $filePath;

    public function __construct(string $channel, string $filePath)
    {
        $this->channel = $channel;
        $this->filePath = $filePath;
    }

    /**
     * @param mixed  $level    PSR-3 level（字符串如 'error'/'info' 或 LogLevel 常量）
     * @param string $message  消息模板，可含 {placeholder}
     * @param array  $context  替换 placeholder 的上下文；标量会被插值，其他忽略
     */
    public function log($level, $message, array $context = []): void
    {
        $timestamp = date('Y-m-d H:i:s');
        $levelUpper = strtoupper((string) $level);
        $requestId = Logger::requestId();
        $rendered = $this->interpolate((string) $message, $context);
        $line = sprintf(
            "[%s][%s][%s] %s req_id=%s\n",
            $timestamp,
            $levelUpper,
            $this->channel,
            $rendered,
            $requestId
        );
        $this->ensureDir();
        @file_put_contents($this->filePath, $line, FILE_APPEND | LOCK_EX);
    }

    private function interpolate(string $message, array $context): string
    {
        if (empty($context)) {
            return $message;
        }
        $replace = [];
        foreach ($context as $key => $val) {
            if (is_scalar($val) || $val === null) {
                $replace['{' . $key . '}'] = (string) $val;
            }
        }
        return $replace ? strtr($message, $replace) : $message;
    }

    private function ensureDir(): void
    {
        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }
}
