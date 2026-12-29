<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/helper/ViewHelper.php';

/** Read representation for the same-origin WF panel. Never serialize a raw workbench row. */
final class AdminWorkspaceResponse
{
    public static function requested(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
            && ($_SERVER['HTTP_X_WXC_WORKSPACE'] ?? '') === '1'
            && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
    }

    public static function project(string $page, array $view): array
    {
        switch ($page) {
            case 'home':
                return self::only($view, ['gmv_today', 'generated_at', 'tasks', 'health_signals']);
            case 'orders':
            case 'refund':
                $list = $view['collection'];
                $rows = [];
                foreach ($list['rows'] as $row) {
                    $safe = [
                        'row' => self::only($row['row'], ['id', 'status']),
                        'fields' => self::only($row['fields'], ['code', 'amount', 'user', 'plan_channel', 'time', 'reason', 'created_at']),
                        'actions' => self::rows($row['actions'], ['key', 'label', 'tone']),
                    ];
                    if (isset($row['status'])) {
                        $safe['status'] = self::only($row['status'], ['label', 'tone']);
                    }
                    $safe['decision'] = self::only($row['decision'], ['evidence', 'history', 'risk', 'recommended_action', 'audit_summary']);
                    $rows[] = $safe;
                }
                return [
                    'rows' => $rows,
                    'status' => $list['filter']['status'],
                    'errors' => $list['filter']['errors'] ?? [],
                    'pagination' => self::pagination($list),
                    'stats' => $view['statusStats'] ?? $view['stats'] ?? [],
                ];
            case 'aftersales':
                return [
                    'status' => $view['status'],
                    'pagination' => self::pagination($view),
                    'rows' => self::rows($view['cases'], ['id', 'state', 'label', 'delivery_id', 'pet_name', 'request_message', 'requested_at', 'user_message']),
                    'reported_clues' => self::reportedClues($view['reported_clues']),
                    'clues_available' => $view['clues_available'],
                ];
            case 'managed-refunds':
                return [
                    'status' => $view['status'],
                    'pagination' => self::pagination($view),
                    'rows' => self::rows($view['refunds'], ['case_id', 'pet_name', 'label', 'refund_no', 'refund_amount', 'approved_at', 'can_approve', 'order_tail']),
                ];
            case 'system':
                return self::only($view, ['operationsWorkspace', 'indexStatus', 'systemInfo', 'healthSignals']);
        }
        throw new InvalidArgumentException('Unknown workspace page');
    }

    private static function reportedClues(array $rows): array
    {
        return array_values(array_map(static function (array $row): array {
            $phone = trim((string) ($row['contact'] ?? ''));
            return self::only($row, ['id', 'created_at', 'body']) + [
                'contact' => preg_match('/^1[0-9]{10}$/D', $phone) ? ViewHelper::maskPhone($phone) : '',
            ];
        }, $rows));
    }

    private static function pagination(array $data): array
    {
        return self::only($data['pagination'], ['page', 'total', 'total_pages']);
    }

    private static function only(array $data, array $keys): array
    {
        return array_intersect_key($data, array_flip($keys));
    }

    private static function rows(array $rows, array $keys): array
    {
        return array_values(array_map(static fn(array $row): array => self::only($row, $keys), $rows));
    }
}
