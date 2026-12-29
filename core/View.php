<?php
/**
 * 视图渲染器
 */

class View
{
    private static string $viewPath;
    private static string $layoutPath;
    private static array $shared = [];

    public static function init(array $config): void
    {
        self::$viewPath = $config['path'] ?? __DIR__ . '/../views';
        self::$layoutPath = $config['layout'] ?? 'layouts/base';
    }

    public static function share(string $key, $value): void
    {
        self::$shared[$key] = $value;
    }

    public static function render(string $view, array $data = []): string
    {
        $data = array_merge(self::$shared, $data);
        $pageContent = self::renderPartial($view, $data);
        $data['pageContent'] = $pageContent;
        return self::renderPartial(self::$layoutPath, $data);
    }

    public static function renderPartial(string $view, array $data = []): string
    {
        if (strpos($view, "\0") !== false) {
            throw new RuntimeException('视图路径无效');
        }

        $basePath = realpath(self::$viewPath);
        if ($basePath === false || !is_dir($basePath)) {
            throw new RuntimeException('视图目录不存在: ' . self::$viewPath);
        }

        $relativePath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $view) . '.php';
        $candidateFile = $basePath . DIRECTORY_SEPARATOR . $relativePath;
        $file = realpath($candidateFile);

        if ($file === false || !is_file($file)) {
            throw new RuntimeException("视图文件不存在: $candidateFile");
        }

        $basePrefix = rtrim($basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strpos($file, $basePrefix) !== 0) {
            throw new RuntimeException('视图路径越界: ' . $candidateFile);
        }

        extract($data, EXTR_SKIP);
        ob_start();

        try {
            include $file;
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    public static function component(string $name, array $data = []): string
    {
        return self::renderPartial('components/' . $name, $data);
    }

    public static function e(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        if (mb_strlen($value, 'UTF-8') > 50000) {
            $value = mb_substr($value, 0, 50000, 'UTF-8') . '...';
        }
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    /** The renderer bounds binary assets before encoding. Truncating base64 breaks the whole resource. */
    public static function assetUri(string $uri): string
    {
        if (strncmp($uri, 'data:', 5) !== 0) {
            return self::e($uri);
        }
        return htmlspecialchars($uri, ENT_QUOTES, 'UTF-8');
    }

    public static function assetVersion(string $relativePath): string
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__);
        return self::fileVersion($root . '/assets/' . ltrim($relativePath, '/'));
    }

    public static function fileVersion(string $absolutePath): string
    {
        $mtime = @filemtime($absolutePath);
        return $mtime ? (string) $mtime : '0';
    }

    /**
     * Mark an already-rendered internal fragment as intentional HTML output.
     */
    public static function trustedHtml(?string $value): string
    {
        return $value ?? '';
    }

    public static function displayId(?string $value, int $suffixLength = 6): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $suffixLength = max(1, $suffixLength);
        if (strlen($value) <= $suffixLength) {
            return $value;
        }
        return '••••' . substr($value, -$suffixLength);
    }

    public static function lostAreaDisplay(?string $stored): string
    {
        $parts = preg_split('/\s+/u', trim((string) $stored), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return '';
        }
        $out = [];
        $prev = '';
        foreach ($parts as $part) {
            if ($part === $prev) {
                continue;
            }
            $out[] = $part;
            $prev = $part;
        }
        return implode(' ', $out);
    }

    public static function lostAreaStored(?string $text): string
    {
        $parts = preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return '';
        }
        $municipalities = [
            '北京市' => true,
            '天津市' => true,
            '上海市' => true,
            '重庆市' => true,
        ];
        if (count($parts) === 2 && isset($municipalities[$parts[0]])) {
            return $parts[0] . ' ' . $parts[0] . ' ' . $parts[1];
        }
        return implode(' ', $parts);
    }
}
