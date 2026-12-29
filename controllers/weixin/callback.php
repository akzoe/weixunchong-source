<?php
/**
 * @preserved 优先保留路径：/weixin/callback 仍可能被外部微信 CALLBACK_URL 或老链接命中。
 *            本文件 = 302 跳转到 /app/login/callback（AuthController）。
 *            正确操作只有 "保持 6 行纯重定向"，绝对不应该合并到 AuthController。
 * @see controllers/AuthController.php::callback()
 */
$target = '/app/login/callback';
if (!empty($_SERVER['QUERY_STRING'])) {
    $target .= '?' . $_SERVER['QUERY_STRING'];
}
header('Location: ' . $target, true, 302);
exit;
