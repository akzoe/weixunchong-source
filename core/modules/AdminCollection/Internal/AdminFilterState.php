<?php

/** Canonical admin collection filter/query state. */
final class AdminFilterState
{
    private string $pageKey;
    private string $status;
    private string $keyword;
    private int $page;
    private int $pageSize;
    private array $ticket;
    private array $statusLabels;
    private array $advanced;
    private array $errors;

    private function __construct(string $pageKey, string $status, string $keyword, int $page, int $pageSize, array $ticket, array $statusLabels, array $advanced, array $errors)
    {
        $this->pageKey = $pageKey;
        $this->status = $status;
        $this->keyword = $keyword;
        $this->page = $page;
        $this->pageSize = max(1, $pageSize);
        $this->ticket = $ticket;
        $this->statusLabels = $statusLabels;
        $this->advanced = $advanced;
        $this->errors = $errors;
    }

    public static function orders(array $query, int $pageSize): self
    {
        $labels = ['' => '全部状态', 'pending' => '待核验', 'used' => '已核验', 'refunding' => '退款中', 'refunded' => '已退款', 'expired' => '已过期'];
        $status = isset($labels[(string) ($query['status'] ?? '')]) ? (string) ($query['status'] ?? '') : '';
        return self::fromQuery('orders', $status, (string) ($query['keyword'] ?? ''), $query, $pageSize, $labels);
    }

    public static function refunds(array $query, int $pageSize): self
    {
        $labels = ['all' => '全部', 'pending' => '待审核', 'approved' => '已批准', 'refunding' => '退款中', 'rejected' => '已拒绝', 'completed' => '已完成', 'failed' => '失败'];
        $status = isset($labels[(string) ($query['status'] ?? 'all')]) ? (string) ($query['status'] ?? 'all') : 'all';
        return self::fromQuery('refund', $status, (string) ($query['keyword'] ?? ''), $query, $pageSize, $labels);
    }

    private static function fromQuery(string $key, string $status, string $keyword, array $query, int $pageSize, array $labels): self
    {
        $keyword = trim($keyword);
        $keyword = function_exists('mb_substr') ? mb_substr($keyword, 0, 100) : substr($keyword, 0, 100);
        $ticket = [];
        if (isset($query['dt_k'], $query['dt_t'], $query['dt_s'])) {
            foreach (['dt_k', 'dt_t', 'dt_s'] as $name) {
                $ticket[$name] = (string) $query[$name];
            }
        }
        $advanced = [];
        foreach (['date_from', 'date_to'] as $name) {
            $value = (string) ($query[$name] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) $advanced[$name] = $value;
        }
        foreach (['amount_min', 'amount_max'] as $name) {
            $value = filter_var($query[$name] ?? null, FILTER_VALIDATE_FLOAT);
            if ($value !== false && $value >= 0) $advanced[$name] = number_format((float) $value, 2, '.', '');
        }
        $channel = (string) ($query['channel'] ?? '');
        if (in_array($channel, ['wechat', 'alipay'], true)) $advanced['channel'] = $channel;
        $subject = trim((string) ($query['subject'] ?? ''));
        if ($subject !== '') $advanced['subject'] = function_exists('mb_substr') ? mb_substr($subject, 0, 100) : substr($subject, 0, 100);
        $errors = [];
        if (isset($advanced['date_from'], $advanced['date_to']) && $advanced['date_from'] > $advanced['date_to']) {
            $errors['date_range'] = '开始日期不能晚于结束日期。';
        }
        if (isset($advanced['amount_min'], $advanced['amount_max']) && (float) $advanced['amount_min'] > (float) $advanced['amount_max']) {
            $errors['amount_range'] = '最低金额不能高于最高金额。';
        }
        return new self($key, $status, $keyword, min(max(1, (int) ($query['p'] ?? 1)), 100000), $pageSize, $ticket, $labels, $advanced, $errors);
    }

    public function clampPage(int $total): self
    {
        $totalPages = max(1, (int) ceil(max(0, $total) / $this->pageSize));
        $page = min($this->page, $totalPages);
        if ($page === $this->page) {
            return $this;
        }
        return new self($this->pageKey, $this->status, $this->keyword, $page, $this->pageSize, $this->ticket, $this->statusLabels, $this->advanced, $this->errors);
    }

    public function criteria(): array
    {
        $criteria = [
            'status' => $this->status,
            'keyword' => $this->keyword,
            'advanced' => $this->advanced,
            'page' => $this->page,
            'page_size' => $this->pageSize,
            'offset' => ($this->page - 1) * $this->pageSize,
        ];
        if ($this->errors !== []) {
            $criteria['errors'] = $this->errors;
        }
        return $criteria;
    }

    public function viewModel(int $total): array
    {
        $total = max(0, $total);
        $totalPages = max(1, (int) ceil($total / $this->pageSize));
        $statusLinks = [];
        foreach (array_keys($this->statusLabels) as $status) {
            $statusLinks[$status] = $this->query([
                'status' => $this->isDefaultStatus($status) ? null : $status,
                'p' => null,
            ]);
        }

        return [
            'status' => $this->status,
            'keyword' => $this->keyword,
            'advanced' => $this->advanced,
            'errors' => $this->errors,
            'ticket' => $this->ticket,
            'context_label' => $this->contextLabel($total, $totalPages),
            'has_active_filters' => !$this->isDefaultStatus($this->status) || $this->keyword !== '' || $this->advanced !== [],
            'links' => [
                'clear' => $this->clearQuery(),
                'clear_keyword' => $this->query(['keyword' => null, 'p' => null]),
                'status' => $statusLinks,
                'page_base' => $this->pageBaseQuery(),
            ],
            'pagination' => [
                'page' => $this->page,
                'page_size' => $this->pageSize,
                'offset' => ($this->page - 1) * $this->pageSize,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    private function query(array $overrides = []): string
    {
        $params = ['page' => $this->pageKey];
        if (!$this->isDefaultStatus($this->status)) $params['status'] = $this->status;
        if ($this->keyword !== '') $params['keyword'] = $this->keyword;
        foreach ($this->advanced as $key => $value) $params[$key] = $value;
        if ($this->page > 1) $params['p'] = $this->page;
        foreach ($this->ticket as $key => $value) $params[$key] = $value;
        foreach ($overrides as $key => $value) {
            if ($value === null || $value === '' || ($key === 'p' && (int) $value <= 1)) unset($params[$key]);
            else $params[$key] = $value;
        }
        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private function clearQuery(): string
    {
        $params = ['page' => $this->pageKey] + $this->ticket;
        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private function pageBaseQuery(): string
    {
        $query = $this->query(['p' => null]);
        return $query . ($query === '' ? '' : '&') . 'p=';
    }

    private function contextLabel(int $total, int $totalPages): string
    {
        if ($this->errors !== []) {
            return '筛选条件有误 · 请修正后重新查询';
        }
        $parts = [$this->statusLabels[$this->status] ?? '全部状态'];
        if ($this->keyword !== '') $parts[] = '关键词「' . $this->keyword . '」';
        if ($this->advanced !== []) $parts[] = '更多筛选 ' . count($this->advanced) . ' 项';
        $parts[] = $total . ' 条';
        $parts[] = '第 ' . $this->page . ' / ' . $totalPages . ' 页';
        return implode(' · ', $parts);
    }

    private function isDefaultStatus(string $status): bool
    {
        return $status === '' || ($this->pageKey === 'refund' && $status === 'all');
    }
}
