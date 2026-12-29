<?php
/**
 * CLI: 法务合规禁用文案静态扫描
 *
 * 基于 LEGAL.md §3.1 定义的禁用表述清单，扫描前台视图 + 静态资源，
 * 发现在用户可见文案中出现的违规词，退出码 1。
 *
 * 扫描范围（默认）：
 *   · views/**\/*.php
 *   · assets/css/**\/*.css
 *   · assets/js/**\/*.js
 *   · public/**\/*.html
 *
 * 不扫描：
 *   · dashboard/**（内部后台无对外暴露）
 *   · LEGAL.md / docs/**（文档本身需要引用这些词）
 *   · 本脚本自身
 *   · *.min.*（第三方构建产物）
 *
 * 用法：
 *   php tools/check_forbidden_words.php            # 扫描默认范围
 *   php tools/check_forbidden_words.php --verbose  # 打印每条命中的上下文
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit("CLI only.\n");

$verbose = in_array('--verbose', $_SERVER['argv'], true);

// ── 禁用词表（摘自 LEGAL.md §3.1）──
$forbidden = [
    // 绝对化用语
    '最专业', '最快', '最好', '最有效', '最权威',
    '第一', '唯一', '独家', '顶级', '极致', '完美', '终极', '巅峰',
    // 效果承诺
    '保证找回', '确保找到', '确保找回', '必定成功', '一定能找到', '绝对有效',
    '包找回', '承诺效果', '保证结果', '100%有效', '100%找回',
    // 平台化表述
    '为你发布', '平台发布', '我们帮你传播', '平台传播',
    '发布到全网', '平台服务', '我们帮你找回', '平台保障',
];

$root = dirname(__DIR__);
$includePatterns = [
    '/views/',
    '/assets/css/',
    '/assets/js/',
    '/public/',
];
$excludePatterns = [
    '/admin/',
    '/docs/',
    '/node_modules/',
    '/vendor/',
    '/assets/weui-v2/',
    '/tools/check_forbidden_words.php',
    '/LEGAL.md',
    '/AGENTS.md',
    '/README.md',
    '.min.',
    '/tests/',
    '/tasks/',
];
$extensions = ['php', 'html', 'htm', 'css', 'js', 'md'];

// 递归收集候选文件
$files = [];
$iter = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
    static function (SplFileInfo $entry) use ($root, $includePatterns): bool {
        if (!$entry->isDir()) return true;
        $dir = substr($entry->getPathname(), strlen($root)) . '/';
        foreach ($includePatterns as $prefix) {
            if (strpos($dir, $prefix) === 0 || strpos($prefix, $dir) === 0) return true;
        }
        return false;
    }
));
foreach ($iter as $f) {
    $path = (string) $f;
    $rel = str_replace($root, '', $path);
    if (!in_array(pathinfo($path, PATHINFO_EXTENSION), $extensions, true)) continue;
    $matched = false;
    foreach ($includePatterns as $p) {
        if (strpos($rel, $p) === 0) { $matched = true; break; }
    }
    if (!$matched) continue;
    foreach ($excludePatterns as $p) {
        if (strpos($rel, $p) !== false) { $matched = false; break; }
    }
    if ($matched) $files[] = $path;
}

$hitCount = 0;
$hits = [];
foreach ($files as $file) {
    $content = @file_get_contents($file);
    if ($content === false) continue;
    foreach ($forbidden as $word) {
        if (strpos($content, $word) === false) continue;
        // 定位行号
        $lines = explode("\n", $content);
        foreach ($lines as $i => $line) {
            if (strpos($line, $word) === false) continue;
            // 跳过注释行（PHP/JS/CSS 通用：* // #）
            $trimmed = ltrim($line);
            if ($trimmed === '' || $trimmed[0] === '*'
                || strpos($trimmed, '//') === 0
                || strpos($trimmed, '#') === 0
                || strpos($trimmed, '/*') === 0) {
                continue;
            }
            $hitCount++;
            $hits[] = [
                'file' => str_replace($root . '/', '', $file),
                'line' => $i + 1,
                'word' => $word,
                'context' => trim($line),
            ];
        }
    }
}

if ($hitCount === 0) {
    echo "[OK] 未发现违规文案。扫描文件数: " . count($files) . "\n";
    exit(0);
}

echo "[FAIL] 发现 {$hitCount} 条违规文案，违反 LEGAL.md §3.1 禁用表述清单：\n\n";
foreach ($hits as $h) {
    echo "  {$h['file']}:{$h['line']}  ❌ {$h['word']}\n";
    if ($verbose) {
        $excerpt = function_exists('mb_substr') ? mb_substr($h['context'], 0, 120) : substr($h['context'], 0, 360);
        echo "    > " . $excerpt . "\n";
    }
}
echo "\n请参照 LEGAL.md §3.2 推荐表述清单改写，然后重新运行本脚本。\n";
exit(1);
