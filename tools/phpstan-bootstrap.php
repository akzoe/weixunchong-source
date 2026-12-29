<?php
/**
 * PHPStan bootstrap — 仅定义跨模块共用的常量供静态分析使用。
 *
 * APP_ROOT 在每个 entrypoint（index.php / admin/index.php / bin/console
 * 等）处运行时 define()。PHPStan 不会执行 entrypoint，因此需要静态注入。
 *
 * 严禁在此文件 require 业务代码或启动应用。
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}
