<?php

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../InputSafety/InputFilter.php';
require_once __DIR__ . '/Internal/AdminFilterState.php';
require_once __DIR__ . '/Internal/AdminCollectionPresentation.php';

/** Deep module for admin collection query and presentation orchestration. */
final class AdminCollectionWorkbench
{
    private const ORDER_COLUMNS = 'id, voucher_code, user_openid, plan_type, price, status, purchase_time, user_phone, payment_channel';
    private const REFUND_COLUMNS = 'r.id, r.voucher_id, r.voucher_code, r.refund_no, r.refund_amount, r.refund_reason, r.status, r.admin_note, r.approved_by, r.retry_count, r.next_retry_at, r.last_error, r.created_at, r.approved_at, r.refund_time, r.updated_at';

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function orders(array $query, int $pageSize): array
    {
        $query['keyword'] = InputFilter::sanitizeString($query['keyword'] ?? '', 100);
        $filter = AdminFilterState::orders($query, $pageSize);
        $criteria = $filter->criteria();
        if (!empty($criteria['errors'])) {
            $filterModel = $filter->viewModel(0);
            return [
                'state' => 'invalid',
                'filter' => $filterModel,
                'pagination' => $filterModel['pagination'],
                'rows' => [],
            ];
        }
        $keyword = $criteria['keyword'];
        $status = $criteria['status'];
        $advanced = $criteria['advanced'];
        $where = 'WHERE 1=1';
        $params = [];

        if ($keyword !== '') {
            $pattern = '%' . addcslashes($keyword, '\\%_') . '%';
            $where .= ' AND (voucher_code LIKE ? OR user_phone LIKE ? OR user_openid LIKE ?)';
            array_push($params, ...array_fill(0, 3, $pattern));
        }
        if ($status !== '') {
            $where .= ' AND status = ?';
            $params[] = $status;
        }
        if (!empty($advanced['date_from'])) { $where .= ' AND purchase_time >= ?'; $params[] = $advanced['date_from'] . ' 00:00:00'; }
        if (!empty($advanced['date_to'])) { $where .= ' AND purchase_time <= ?'; $params[] = $advanced['date_to'] . ' 23:59:59'; }
        if (isset($advanced['amount_min']) && $advanced['amount_min'] !== '') { $where .= ' AND price >= ?'; $params[] = round((float) $advanced['amount_min'], 2); }
        if (isset($advanced['amount_max']) && $advanced['amount_max'] !== '') { $where .= ' AND price <= ?'; $params[] = round((float) $advanced['amount_max'], 2); }
        if (!empty($advanced['channel'])) { $where .= ' AND payment_channel = ?'; $params[] = $advanced['channel']; }
        if (!empty($advanced['subject'])) {
            $pattern = '%' . addcslashes($advanced['subject'], '\\%_') . '%';
            $where .= ' AND (user_phone LIKE ? OR user_openid LIKE ?)';
            $params[] = $pattern;
            $params[] = $pattern;
        }

        $totalRow = $this->db->getRowStrict('SELECT COUNT(*) as total FROM wx_voucher ' . $where, $params);
        $total = (int) ($totalRow['total'] ?? 0);
        $filter = $filter->clampPage($total);
        $criteria = $filter->criteria();
        $filterModel = $filter->viewModel($total);
        $records = $this->db->getAllStrict(
            'SELECT ' . self::ORDER_COLUMNS . ' FROM wx_voucher ' . $where . ' ORDER BY id DESC LIMIT ? OFFSET ?',
            array_merge($params, [$criteria['page_size'], $criteria['offset']])
        );

        return [
            'state' => $records === [] ? 'empty' : 'ready',
            'filter' => $filterModel,
            'pagination' => $filterModel['pagination'],
            'rows' => array_map([AdminCollectionPresentation::class, 'order'], $records),
        ];
    }

    public function refunds(array $query, int $pageSize): array
    {
        $query['keyword'] = InputFilter::sanitizeString($query['keyword'] ?? '', 100);
        $filter = AdminFilterState::refunds($query, $pageSize);
        $criteria = $filter->criteria();
        if (!empty($criteria['errors'])) {
            $filterModel = $filter->viewModel(0);
            return [
                'state' => 'invalid',
                'filter' => $filterModel,
                'pagination' => $filterModel['pagination'],
                'rows' => [],
            ];
        }
        $where = 'WHERE 1=1';
        $params = [];

        if ($criteria['status'] !== 'all') {
            $where .= ' AND r.status = ?';
            $params[] = $criteria['status'];
        }
        if ($criteria['keyword'] !== '') {
            $pattern = '%' . addcslashes($criteria['keyword'], '\\%_') . '%';
            $where .= ' AND (r.voucher_code LIKE ? OR r.refund_no LIKE ?)';
            $params[] = $pattern;
            $params[] = $pattern;
        }
        $advanced = $criteria['advanced'];
        if (!empty($advanced['date_from'])) { $where .= ' AND r.created_at >= ?'; $params[] = $advanced['date_from'] . ' 00:00:00'; }
        if (!empty($advanced['date_to'])) { $where .= ' AND r.created_at <= ?'; $params[] = $advanced['date_to'] . ' 23:59:59'; }
        if (isset($advanced['amount_min']) && $advanced['amount_min'] !== '') { $where .= ' AND r.refund_amount >= ?'; $params[] = round((float) $advanced['amount_min'], 2); }
        if (isset($advanced['amount_max']) && $advanced['amount_max'] !== '') { $where .= ' AND r.refund_amount <= ?'; $params[] = round((float) $advanced['amount_max'], 2); }
        if (!empty($advanced['channel'])) { $where .= ' AND v.payment_channel = ?'; $params[] = $advanced['channel']; }
        if (!empty($advanced['subject'])) {
            $pattern = '%' . addcslashes($advanced['subject'], '\\%_') . '%';
            $where .= ' AND (v.user_phone LIKE ? OR v.user_openid LIKE ?)';
            $params[] = $pattern;
            $params[] = $pattern;
        }

        $from = 'FROM wx_refund_requests r LEFT JOIN wx_voucher v ON r.voucher_id = v.id ';
        $totalRow = $this->db->getRowStrict('SELECT COUNT(*) as total ' . $from . $where, $params);
        $total = (int) ($totalRow['total'] ?? 0);
        $filter = $filter->clampPage($total);
        $criteria = $filter->criteria();
        $filterModel = $filter->viewModel($total);
        $records = $this->db->getAllStrict(
            'SELECT ' . self::REFUND_COLUMNS . ', v.plan_type, v.price AS original_amount, v.payment_channel, v.expire_time, v.purchase_time '
                . $from . $where . ' ORDER BY r.created_at DESC LIMIT ? OFFSET ?',
            array_merge($params, [$criteria['page_size'], $criteria['offset']])
        );

        return [
            'state' => $records === [] ? 'empty' : 'ready',
            'filter' => $filterModel,
            'pagination' => $filterModel['pagination'],
            'rows' => array_map([AdminCollectionPresentation::class, 'refund'], $records),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function refundStatusSummary(): array
    {
        $row = $this->db->getRow(
            "SELECT
                COUNT(*) as total,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
                SUM(CASE WHEN status = 'refunding' THEN 1 ELSE 0 END) as refunding,
                SUM(CASE WHEN status = 'pending' THEN refund_amount ELSE 0 END) as pending_amount,
                SUM(CASE WHEN status = 'completed' THEN refund_amount ELSE 0 END) as completed_amount
            FROM wx_refund_requests"
        );

        return is_array($row) ? $row : [];
    }

    /**
     * @return array<string,int>
     */
    public function voucherStatusCounts(): array
    {
        $stats = ['pending' => 0, 'used' => 0, 'refunded' => 0, 'refunding' => 0, 'expired' => 0];
        foreach ($this->db->getAll('SELECT status, COUNT(*) AS n FROM wx_voucher GROUP BY status') as $row) {
            $status = (string) ($row['status'] ?? '');
            if (isset($stats[$status])) {
                $stats[$status] = (int) $row['n'];
            }
        }
        $stats['total'] = array_sum($stats);

        return $stats;
    }
}
