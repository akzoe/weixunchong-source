<?php
/**
 * dev 兼容重定向表 —— deploy/nginx-rewrite.conf 声明的 301/302 兼容跳转的单一声明处。
 *
 * 同源消费方（任一处漂移即由契约测试拦下）：
 *   - tools/php-dev-router.php：php -S 本地路由，复现生产 nginx 同款行为；
 *   - tests/unit/DevRouterRedirectContractTest.php：断言本表与 nginx-rewrite.conf
 *     的 return 301/302 集合等价、与 sitemap.html「17 · 兼容」导航行互相覆盖。
 *
 * 字段（一行对应 nginx 某条 location 内的 return 30x 声明）：
 *   match           location 修饰符语义：'exact'（location =）、'regex'（location ~ / ~*）、
 *                   'prefix'（location ^~ 或裸前缀）；
 *   path            nginx location 参数原文：exact 为字面路径，regex 为正则主体；
 *   pattern         dev 路由对「已解码 URI path」执行的 preg 表达式；
 *                   exact 行省略——由 path 经 preg_quote 机械派生（见文件末尾），
 *                   避免同一匹配规则双份手写漂移；regex/prefix 行仍须手写声明；
 *   method          仅该方法重定向（对应 if ($request_method = X)）；null = 任意方法；
 *   status          301 / 302；
 *   target          Location 基础（dev 用站内相对 URI；生产为 https://$host 绝对地址，
 *                   NginxRedirectSchemeContractTest 钉住生产显式 https 协议）；
 *   suffix_group    追加 pattern 的第 N 捕获组（dashboard → admin 的 $1）；null 无；
 *   preserve_query  true 时把原始 query string 追加到 Location（nginx $is_args$args 语义；
 *                   不二次编码、不带入 fragment）。
 *
 * 生产行为核验：GitHub issue #440 评论串（2026-10-07 生产 GET 实测 curl 结果，
 * 含段边界/方法条件补验）；原始留档为本地副本，曾置于 tmp/（非仓库事实）。
 */
$rows = [
    // location = /app/user/delete { if ($request_method = GET) { return 301 ...#delete-section; } }
    // —— GET 合并到「我的」设置折叠区锚点；POST 等方法不命中 if，继续进 PHP 路由。
    [
        'match' => 'exact',
        'path' => '/app/user/delete',
        'method' => 'GET',
        'status' => 301,
        'target' => '/app/user#delete-section',
        'suffix_group' => null,
        'preserve_query' => false,
    ],
    // location ~ ^/app/dashboard(/.*)?$ { return 301 .../app/admin$1$is_args$args; }
    // —— 历史后台目录改名兜底，段边界严格（/app/dashboardx 不命中）。
    [
        'match' => 'regex',
        'path' => '^/app/dashboard(/.*)?$',
        'pattern' => '#^/app/dashboard(/.*)?$#',
        'method' => null,
        'status' => 301,
        'target' => '/app/admin',
        'suffix_group' => 1,
        'preserve_query' => true,
    ],
    // location = /app/controllers/weixin/*.php { return 302 .../app/login*$is_args$args; }
    // —— legacy 微信入口并入现行登录链；三个文件在仓库中真实存在，
    //    生产用 location = 遮蔽，dev 由本表同款遮蔽。
    [
        'match' => 'exact',
        'path' => '/app/controllers/weixin/index.php',
        'method' => null,
        'status' => 302,
        'target' => '/app/login',
        'suffix_group' => null,
        'preserve_query' => true,
    ],
    [
        'match' => 'exact',
        'path' => '/app/controllers/weixin/login.php',
        'method' => null,
        'status' => 302,
        'target' => '/app/login/start',
        'suffix_group' => null,
        'preserve_query' => true,
    ],
    [
        'match' => 'exact',
        'path' => '/app/controllers/weixin/callback.php',
        'method' => null,
        'status' => 302,
        'target' => '/app/login/callback',
        'suffix_group' => null,
        'preserve_query' => true,
    ],
];

// exact 行的 pattern 一律由 path 派生（preg_quote 字面量 + 首尾锚），不允许手写覆盖：
// location = 语义即字面路径全等，派生式即契约，手写第二份只会引入漂移面。
foreach ($rows as &$row) {
    if ($row['match'] === 'exact') {
        $row['pattern'] = '#^' . preg_quote($row['path'], '#') . '$#';
    }
}
unset($row);

return $rows;
