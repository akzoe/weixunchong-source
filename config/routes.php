<?php
/**
 * 路由配置入口 (Loader)
 *
 * 实际路由定义已按业务模块拆分到 config/routes/*.php。
 * 修改某个模块的路由只需打开对应文件，不必在巨型单文件中滚动。
 *
 * 模块加载顺序保持与原单文件一致。
 */

if (!isset($router)) {
    http_response_code(403);
    exit('Forbidden');
}

// 业务模块（顺序影响路径匹配）
$routeModules = [
    'home',      // /
    'buy',       // /buy/*
    'voucher',   // /voucher/*
    'payment',   // /notify/*  /payment/*
    'api',       // /api/*  /upload/*
    'account',   // /user (rename B1 2026-05-08, 旧 /account/* 已删)
    'order',     // /order  /orders  /aftersales
    'auth',      // /auth/*
    'delivery',  // /delivery/public/* (站根 /p/{opaque} rewrite 落点)
    'poster',    // /poster/* (走 nginx rewrite 从 /page/{n}.html, /haibao/{type}/{n} 转入)
];

foreach ($routeModules as $module) {
    require __DIR__ . '/routes/' . $module . '.php';
}
