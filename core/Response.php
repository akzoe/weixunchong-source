<?php
/**
 * HTTP 响应封装
 */
require_once __DIR__ . '/modules/HttpSecurityHeaders/SecurityHeaders.php';

class Response
{
    private int $statusCode = 200;
    private array $headers = [];
    private string $content = '';

    public function status(int $code): self
    {
        $this->statusCode = $code;
        return $this;
    }

    public function header(string $name, string $value): self
    {
        $this->assertHeaderSafe($name);
        $this->assertHeaderSafe($value);
        $this->headers[$name] = $value;
        return $this;
    }

    public function content(string $content): self
    {
        $this->content = $content;
        return $this;
    }

    public function json(array $data, int $status = 200): self
    {
        $this->statusCode = $status;
        $this->headers['Content-Type'] = 'application/json; charset=utf-8';
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            $this->statusCode = 500;
            Logger::channel('default')->error("[Response] json_encode 失败: " . json_last_error_msg());
            $this->content = json_encode(['success' => false, 'message' => '响应编码失败'], JSON_UNESCAPED_UNICODE);
        } else {
            $this->content = $encoded;
        }
        return $this;
    }

    public function html(string $html, int $status = 200): self
    {
        $this->statusCode = $status;
        $this->headers['Content-Type'] = 'text/html; charset=utf-8';
        $this->content = $html;
        return $this;
    }

    public function redirect(string $url, int $status = 302): self
    {
        $this->assertHeaderSafe($url);
        $this->statusCode = $status;
        $this->headers['Location'] = $url;
        return $this;
    }

    private function assertHeaderSafe(string $value): void
    {
        if (strpbrk($value, "\r\n") !== false) {
            throw new InvalidArgumentException('HTTP header value contains newline characters');
        }
    }

    public function send(): void
    {
        http_response_code($this->statusCode);

        SecurityHeaders::send();
        header('Content-Security-Policy: ' . self::frontendContentSecurityPolicy());

        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }

        echo $this->content;
    }

    public static function frontendContentSecurityPolicy(): string
    {
        $connectSources = [
            "'self'",
            'https://api.weixin.qq.com',
            'ws://127.0.0.1:*',
            'ws://localhost:*',
        ];

        return "default-src 'self'; "
            . "script-src 'self' https://res.wx.qq.com; "
            . "style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data: https: blob:; "
            . "font-src 'self' data:; "
            . 'connect-src ' . implode(' ', $connectSources) . '; '
            . "frame-ancestors 'self'";
    }

    public static function success(array $data = [], string $message = 'success'): self
    {
        return (new self())->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ]);
    }

    public static function error(string $message, int $code = 400, array $data = []): self
    {
        return (new self())->json([
            'success' => false,
            'message' => $message,
            'data' => $data,
        ], $code);
    }
}
