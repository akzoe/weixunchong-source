<?php
/**
 * Dashboard ticket query helper.
 *
 * 用法：在 view 顶部 require_once 后调用：
 *   $tq = dashboard_ticket_query();         // 例如 "&dt_k=...&dt_t=...&dt_s=..." 或 ""
 *   $tqFirst = dashboard_ticket_query('?'); // 当 ticket 存在时返回 "?dt_k=..."；否则 ""
 *
 * 仅用于首跳兼容；admin/index.php 校验成功后会 302 清除 dt_*，后续依赖 session。
 */
if (!function_exists('dashboard_ticket_query')) {
    /**
     * @param string $prefix 当 ticket 存在时使用的前缀（'&' 或 '?'）；ticket 为空时返回 ''。
     */
    function dashboard_ticket_query(string $prefix = '&'): string
    {
        if (!isset($_GET['dt_k'], $_GET['dt_t'], $_GET['dt_s'])) {
            return '';
        }
        return $prefix . 'dt_k=' . urlencode((string)$_GET['dt_k'])
            . '&dt_t=' . urlencode((string)$_GET['dt_t'])
            . '&dt_s=' . urlencode((string)$_GET['dt_s']);
    }
}
