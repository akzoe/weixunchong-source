<?php
/**
 * AI 润色服务 —— OpenAI Chat Completions 兼容协议
 *
 * 职责：
 *   1. 从 wx_submitted_info 读取提交数据
 *   2. 组装寻宠文案润色 prompt
 *   3. 调用兼容 OpenAI 的第三方 AI 网关
 *   4. 回写 ai_polished_text / ai_polished_at / ai_polish_status
 *
 * 设计约束：
 *   - 失败静默（不抛异常阻断主流程）
 *   - 短超时（默认 15s）
 *   - 结果保留 ≤500 字符，与 pay_content 长度上限一致
 *   - 通过 AI_ENABLED 总开关控制启停
 */
require_once __DIR__ . '/../../../Config.php';
require_once __DIR__ . '/../../LogPrivacy/LogSanitizer.php';

final class AiPolishFailure extends RuntimeException
{
    /** @var string */
    private $reason;

    public function __construct(string $reason)
    {
        $this->reason = $reason;
        parent::__construct($reason);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}

class AiPolishService
{
    private const DEFAULT_TIMEOUT = 15;
    private const MAX_OUTPUT_LEN = 500;
    private const DEFAULT_PENDING_STALE_SECONDS = 900;
    private const DEFAULT_FAILED_RETRY_SECONDS = 60;
    private const SYSTEM_PROMPT = '你是一名资深寻宠文案编辑。请根据用户提供的宠物信息，润色出一段真诚、简洁、利于社交传播的寻宠文案。要求：(1) 不超过 500 字；(2) 不使用"保证找回""100% 有效"等绝对化词语；(3) 保留全部事实信息（品种/毛色/走失时间/走失地点/联系人手机号）；(4) 语气温和、突出主人焦急的情感；(5) 仅输出润色后的正文，不要前言、解释或 Markdown 标记。';
    private const FAILURE_CONFIG_MISSING = 'config_missing';
    private const FAILURE_URL_INVALID = 'url_invalid';
    private const FAILURE_TRANSPORT = 'transport_failed';
    private const FAILURE_HTTP_AUTH = 'http_auth_failed';
    private const FAILURE_HTTP_RATE_LIMITED = 'http_rate_limited';
    private const FAILURE_HTTP_UPSTREAM = 'http_upstream_failed';
    private const FAILURE_HTTP_REJECTED = 'http_rejected';
    private const FAILURE_HTTP_UNEXPECTED = 'http_unexpected';
    private const FAILURE_RESPONSE = 'response_invalid';
    private const FAILURE_CONTENT = 'content_empty';

    /**
     * 对指定订单执行润色（同步调用；调用方自行决定同步/异步时机）
     *
     * @return array{success:bool, status:string, message?:string}
     */
    public static function polishSubmission(int $orderId): array
    {
        if (!self::isEnabled()) {
            return ['success' => false, 'status' => 'skipped', 'message' => 'AI disabled'];
        }

        $db = Database::getInstance();
        $row = $db->getRow(
            "SELECT id, order_number, pay_species, pay_petname, pay_pettype, pay_petsex, pay_petsize,
                    pay_furcolor, pay_losttime, pay_lostarea, pay_lostlocation, pay_number, pay_content,
                    ai_polish_status, updated_at
               FROM wx_submitted_info WHERE id = ?",
            [$orderId]
        );

        if (!$row) {
            return ['success' => false, 'status' => 'failed', 'message' => 'order not found'];
        }
        if ($row['ai_polish_status'] === 'done') {
            return ['success' => true, 'status' => 'done', 'message' => 'already polished'];
        }

        $claimAt = self::claimPolishSlot($db, $orderId);
        if ($claimAt === null) {
            $latest = self::loadSubmission($db, $orderId);
            return self::busyResult($latest ?: $row);
        }

        try {
            $polished = self::callApi(self::buildUserPrompt($row));
            $polished = self::sanitizeOutput($polished);
            if ($polished === '') {
                throw new AiPolishFailure(self::FAILURE_CONTENT);
            }

            $doneAt = date('Y-m-d H:i:s');
            $affected = $db->update(
                'wx_submitted_info',
                [
                    'ai_polished_text'  => $polished,
                    'ai_polished_at'    => $doneAt,
                    'ai_polish_status'  => 'done',
                    'updated_at'        => $doneAt,
                ],
                'id = ? AND ai_polish_status = ? AND updated_at = ?',
                [$orderId, 'pending', $claimAt]
            );
            if ((int) $affected !== 1) {
                Logger::channel('default')->warning('[AiPolish] claim lost before done order=' . LogSanitizer::orderNumber($row['order_number']));
                return ['success' => false, 'status' => 'skipped', 'message' => 'claim_lost'];
            }

            Logger::channel('default')->info('[AiPolish] done order=' . LogSanitizer::orderNumber($row['order_number']) . ' len=' . mb_strlen($polished));
            return ['success' => true, 'status' => 'done'];

        } catch (\Throwable $e) {
            $failedAt = date('Y-m-d H:i:s');
            $affected = $db->update(
                'wx_submitted_info',
                [
                    'ai_polish_status' => 'failed',
                    'updated_at'       => $failedAt,
                ],
                'id = ? AND ai_polish_status = ? AND updated_at = ?',
                [$orderId, 'pending', $claimAt]
            );
            if ((int) $affected !== 1) {
                Logger::channel('default')->warning('[AiPolish] claim lost before failure order=' . LogSanitizer::orderNumber($row['order_number']));
                return ['success' => false, 'status' => 'skipped', 'message' => 'claim_lost'];
            }
            Logger::channel('default')->error('[AiPolish] failed order=' . LogSanitizer::orderNumber($row['order_number']) . ' error=' . self::failureReason($e));
            return ['success' => false, 'status' => 'failed', 'message' => 'AI polish failed'];
        }
    }

    /** @return array<string,mixed>|null */
    private static function loadSubmission(Database $db, int $orderId): ?array
    {
        $row = $db->getRow(
            "SELECT id, order_number, pay_species, pay_petname, pay_pettype, pay_petsex, pay_petsize,
                    pay_furcolor, pay_losttime, pay_lostarea, pay_lostlocation, pay_number, pay_content,
                    ai_polish_status, updated_at
               FROM wx_submitted_info WHERE id = ?",
            [$orderId]
        );

        return $row ?: null;
    }

    /**
     * Atomic claim: exactly one caller may move idle/failed/stale-pending to pending.
     * The returned timestamp is the lease token used by the final done/failed write.
     */
    private static function claimPolishSlot(Database $db, int $orderId): ?string
    {
        $now = time();
        $claimAt = date('Y-m-d H:i:s', $now);
        $pendingCutoff = date('Y-m-d H:i:s', $now - self::pendingStaleSeconds());
        $failedCutoff = date('Y-m-d H:i:s', $now - self::failedRetrySeconds());

        $affected = $db->update(
            'wx_submitted_info',
            [
                'ai_polish_status' => 'pending',
                'updated_at' => $claimAt,
            ],
            "id = ? AND (
                ai_polish_status IS NULL
                OR ai_polish_status = ''
                OR ai_polish_status = 'skipped'
                OR (ai_polish_status = 'failed' AND (updated_at IS NULL OR updated_at <= ?))
                OR (ai_polish_status = 'pending' AND (updated_at IS NULL OR updated_at <= ?))
            )",
            [$orderId, $failedCutoff, $pendingCutoff]
        );

        return (int) $affected === 1 ? $claimAt : null;
    }

    /** @param array<string,mixed> $row */
    private static function busyResult(array $row): array
    {
        $status = (string) ($row['ai_polish_status'] ?? '');
        if ($status === 'done') {
            return ['success' => true, 'status' => 'done', 'message' => 'already polished'];
        }
        if ($status === 'failed' && !self::isRetryDue($row, self::failedRetrySeconds())) {
            return ['success' => false, 'status' => 'retry_later', 'message' => 'AI polish retry not due'];
        }

        return ['success' => false, 'status' => 'in_progress', 'message' => 'AI polish already pending'];
    }

    /** @param array<string,mixed> $row */
    private static function isRetryDue(array $row, int $delaySeconds): bool
    {
        $updatedAt = trim((string) ($row['updated_at'] ?? ''));
        if ($updatedAt === '') {
            return true;
        }

        $ts = strtotime($updatedAt);
        if ($ts === false) {
            return false;
        }

        return $ts <= time() - $delaySeconds;
    }

    private static function pendingStaleSeconds(): int
    {
        return max(30, min(86400, (int) EnvConfig::get('AI_POLISH_PENDING_STALE_SECONDS', self::DEFAULT_PENDING_STALE_SECONDS)));
    }

    private static function failedRetrySeconds(): int
    {
        return max(0, min(86400, (int) EnvConfig::get('AI_POLISH_FAILED_RETRY_SECONDS', self::DEFAULT_FAILED_RETRY_SECONDS)));
    }

    /**
     * 组装用户 prompt（不暴露 openid 等敏感字段）
     */
    private static function buildUserPrompt(array $row): string
    {
        $species = ($row['pay_species'] === 'CAT') ? '猫咪' : (($row['pay_species'] === 'DOG') ? '狗狗' : '宠物');
        $fields = [
            "物种：{$species}",
            "名字：" . ($row['pay_petname'] ?: '未取名'),
            "品种：" . ($row['pay_pettype'] ?: '未知'),
            "性别：" . ($row['pay_petsex'] ?: '未知'),
            "体型：" . ($row['pay_petsize'] ?: '未知'),
            "毛色：" . ($row['pay_furcolor'] ?: '未知'),
            "走失时间：" . ($row['pay_losttime'] ?: '未知'),
            "走失区域：" . ($row['pay_lostarea'] ?: '未知'),
            "走失地点：" . ($row['pay_lostlocation'] ?: '未知'),
            "联系电话：" . ($row['pay_number'] ?: '未知'),
            "主人自述特征：" . ($row['pay_content'] ?: '（无）'),
        ];
        return "请根据以下信息润色寻宠文案：\n" . implode("\n", $fields);
    }

    /**
     * 调用 OpenAI Chat Completions 兼容接口
     *
     * @throws Exception 网络、HTTP、JSON 或业务错误
     */
    private static function callApi(string $userPrompt): string
    {
        $raw = self::fetchHttpResponse($userPrompt);

        return self::parseApiResponse($raw);
    }

    /**
     * @throws Exception
     */
    private static function fetchHttpResponse(string $userPrompt): string
    {
        $url = (string) EnvConfig::get('AI_API_BASE', '');
        $key = (string) EnvConfig::get('AI_API_KEY', '');
        $model = (string) EnvConfig::get('AI_MODEL', '');
        $timeout = (int) EnvConfig::get('AI_TIMEOUT', self::DEFAULT_TIMEOUT);

        if ($url === '' || $key === '' || $model === '') {
            throw new AiPolishFailure(self::FAILURE_CONFIG_MISSING);
        }
        $parts = parse_url($url);
        if (!self::isAllowedApiUrl($parts)) {
            throw new AiPolishFailure(self::FAILURE_URL_INVALID);
        }

        $payload = json_encode([
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user',   'content' => $userPrompt],
            ],
            'temperature' => 0.7,
            'max_tokens' => 800,
        ], JSON_UNESCAPED_UNICODE);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => max(5, min(60, $timeout)),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $key,
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            throw new AiPolishFailure(self::FAILURE_TRANSPORT);
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new AiPolishFailure(self::httpFailureReason($httpCode));
        }

        return (string) $resp;
    }

    /** @param array<string,mixed>|false $parts */
    private static function isAllowedApiUrl($parts): bool
    {
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http'
            && !Config::isProduction()
            && getenv('APP_ENV') === 'testing'
            && in_array((string) $parts['host'], ['127.0.0.1', 'localhost'], true);
    }

    private static function httpFailureReason(int $httpCode): string
    {
        if ($httpCode === 401 || $httpCode === 403) {
            return self::FAILURE_HTTP_AUTH;
        }
        if ($httpCode === 429) {
            return self::FAILURE_HTTP_RATE_LIMITED;
        }
        if ($httpCode >= 500 && $httpCode < 600) {
            return self::FAILURE_HTTP_UPSTREAM;
        }
        if ($httpCode >= 400 && $httpCode < 500) {
            return self::FAILURE_HTTP_REJECTED;
        }

        return self::FAILURE_HTTP_UNEXPECTED;
    }

    /**
     * @throws Exception
     */
    private static function parseApiResponse(string $raw): string
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new AiPolishFailure(self::FAILURE_RESPONSE);
        }

        // Guard each level of the choices chain before accessing nested keys
        if (!isset($data['choices'][0])
            || !is_array($data['choices'][0])
            || !isset($data['choices'][0]['message'])
            || !is_array($data['choices'][0]['message'])
        ) {
            throw new AiPolishFailure(self::FAILURE_RESPONSE);
        }

        $choice = $data['choices'][0];
        if (!isset($choice['message']['content'])) {
            throw new AiPolishFailure(self::FAILURE_RESPONSE);
        }
        $rawContent = $choice['message']['content'];
        if (!is_string($rawContent) || $rawContent === '') {
            throw new AiPolishFailure(self::FAILURE_CONTENT);
        }

        return $rawContent;
    }

    /**
     * 清理 AI 输出：去除 Markdown、限长、规范化空白
     */
    private static function sanitizeOutput(string $text): string
    {
        $text = trim($text);
        // 去除常见 Markdown 包裹（```...``` / 前导 #）
        $text = preg_replace('/^```[a-zA-Z]*\s*|```$/u', '', $text) ?? $text;
        $text = preg_replace('/^#+\s*/mu', '', $text) ?? $text;
        // 合并多余空行
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
        $text = trim($text);
        if (mb_strlen($text) > self::MAX_OUTPUT_LEN) {
            $text = mb_substr($text, 0, self::MAX_OUTPUT_LEN);
        }
        return $text;
    }

    private static function failureReason(\Throwable $error): string
    {
        return $error instanceof AiPolishFailure ? $error->reason() : 'unexpected_error';
    }

    public static function isEnabled(): bool
    {
        $v = EnvConfig::get('AI_ENABLED', false);
        return $v === true || $v === 1 || $v === '1' || $v === 'true';
    }

}
