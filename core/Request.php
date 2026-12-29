<?php

class Request
{
    private string $method;
    private string $uri;
    private array $query;
    private array $post;
    private array $server;
    private array $headers;

    public function __construct()
    {
        $this->method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $this->uri = $this->parseUri();
        $this->query = $_GET;
        $this->post = $_POST;
        $this->server = $_SERVER;
        $this->headers = $this->parseHeaders();
    }

    private function parseUri(): string
    {
        // Rewrite parameters are still request input: ?_route[]=... must not
        // crash before the front controller's exception boundary.
        $route = $_GET['_route'] ?? null;
        $uri = is_string($route) ? $route : ($_SERVER['REQUEST_URI'] ?? '/');
        if (!is_string($uri)) {
            $uri = '/';
        }

        if (($pos = strpos($uri, '?')) !== false) {
            $uri = substr($uri, 0, $pos);
        }

        $uri = preg_replace('#^/app(?=/|$)#', '', $uri);

        return '/' . ltrim($uri, '/');
    }

    private function parseHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (strpos($key, 'HTTP_') === 0) {
                $name = str_replace('_', '-', substr($key, 5));
                $headers[$name] = $value;
            }
        }
        return $headers;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function uri(): string
    {
        return $this->uri;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function isGet(): bool
    {
        return $this->method === 'GET';
    }

    public function isAjax(): bool
    {
        return ($this->headers['X-REQUESTED-WITH'] ?? '') === 'XMLHttpRequest';
    }

    public function query(?string $key = null, $default = null)
    {
        return $this->getParam($this->query, $key, $default);
    }

    public function post(?string $key = null, $default = null)
    {
        return $this->getParam($this->post, $key, $default);
    }

    public function input(string $key, $default = null)
    {
        return $this->guardArray($this->post[$key] ?? $this->query[$key] ?? $default, $default);
    }

    /** 从参数数组中取值，$key 为 null 时返回整个数组 */
    private function getParam(array $source, ?string $key, $default)
    {
        return $key === null ? $source : $this->guardArray($source[$key] ?? $default, $default);
    }

    /** 期望标量时拒绝数组输入，防止类型混淆 */
    private function guardArray($value, $default)
    {
        return is_array($value) && !is_array($default) ? $default : $value;
    }

    public function header(string $name, $default = null): ?string
    {
        $name = strtoupper(str_replace('_', '-', $name));
        return $this->headers[$name] ?? $default;
    }

    public function host(): string
    {
        $host = strtolower(trim((string) ($this->header('Host', '') ?? '')));
        if ($host === '' || preg_match('/[^a-z0-9.\-:\[\]]/', $host) === 1) {
            $host = strtolower(trim((string) ($this->server['SERVER_NAME'] ?? '127.0.0.1')));
        }
        if ($host === '' || preg_match('/[^a-z0-9.\-:\[\]]/', $host) === 1) {
            return '127.0.0.1';
        }
        return $host;
    }

    public function isHttps(): bool
    {
        if (!empty($this->server['HTTPS']) && $this->server['HTTPS'] !== 'off') {
            return true;
        }
        $remoteAddr = $this->server['REMOTE_ADDR'] ?? '0.0.0.0';
        if (!$this->isTrustedProxy($remoteAddr)) {
            return false;
        }

        return ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    public function userAgent(): string
    {
        return $this->server['HTTP_USER_AGENT'] ?? '';
    }

    public function ip(): string
    {
        $remoteAddr = $this->server['REMOTE_ADDR'] ?? '0.0.0.0';
        if (!$this->isTrustedProxy($remoteAddr)) {
            return $remoteAddr;
        }

        $candidate = $remoteAddr;
        $trustedHeaders = $this->trustedHeaders();
        if (in_array('X-REAL-IP', $trustedHeaders, true) && !empty($this->server['HTTP_X_REAL_IP'])) {
            $candidate = trim((string) $this->server['HTTP_X_REAL_IP']);
        } elseif (in_array('X-FORWARDED-FOR', $trustedHeaders, true) && !empty($this->server['HTTP_X_FORWARDED_FOR'])) {
            $candidate = trim(explode(',', (string) $this->server['HTTP_X_FORWARDED_FOR'])[0]);
        }

        return filter_var($candidate, FILTER_VALIDATE_IP) ? $candidate : $remoteAddr;
    }

    private function isTrustedProxy(string $remoteAddr): bool
    {
        $trusted = $this->configList('TRUSTED_PROXIES');
        foreach ($trusted as $proxy) {
            if ($proxy === $remoteAddr) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] */
    private function trustedHeaders(): array
    {
        $headers = $this->configList('TRUSTED_HEADERS');
        if (empty($headers)) {
            return ['X-REAL-IP', 'X-FORWARDED-FOR'];
        }
        return array_map(static function (string $header): string {
            return strtoupper(str_replace('_', '-', $header));
        }, $headers);
    }

    /** @return string[] */
    private function configList(string $key): array
    {
        if (!class_exists('EnvConfig', false)) {
            $path = __DIR__ . '/EnvConfig.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
        $value = class_exists('EnvConfig', false) ? EnvConfig::get($key, []) : [];
        if (is_array($value)) {
            return array_values(array_filter(array_map('strval', $value), static fn($v) => trim($v) !== ''));
        }
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), static fn($v) => $v !== ''));
    }
}
