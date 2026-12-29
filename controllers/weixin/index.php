<?php
/**
 * @preserved 优先保留路径：/weixin/index.php 仍可能被老链接命中。
 *            本文件 = 302 跳转到 /app/login（AuthController）。
 *            正确操作只有 "保持 6 行纯重定向"，绝对不应该合并。
 * @see controllers/AuthController.php::wechat()
 * @see .htaccess RewriteRule ^controllers/weixin/index\.php$
 */
$target = '/app/login';
if (!empty($_SERVER['QUERY_STRING'])) {
    $target .= '?' . $_SERVER['QUERY_STRING'];
}
header('Location: ' . $target, true, 302);
exit;
