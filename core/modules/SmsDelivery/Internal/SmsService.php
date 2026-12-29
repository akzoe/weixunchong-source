<?php
/**
 * 短信发送服务（认领验证码和交易通知）
 *
 * 设计目标（与 SearchSubmitService 一致）：
 * 1. 在 .env.php 未配置 SMS 凭证时静默跳过（返回 skipped=true，不抛异常）；
 * 2. 业务通知由 sms:process 核对状态后发送；
 * 3. 仅发送给"已与本平台建立购买关系的用户手机号"，不接受外部任意号码（严防成为接码/骚扰链路）；
 * 4. 单手机号发送频率限制（默认 1 条/分钟），双重保护避免误用。
 *
 * 当前实现：腾讯云 SMS（V3 签名）。如需切换阿里云 SMS，仅替换 sendTencent() 即可。
 *
 * 配置（.env.php）：
 *   SMS_PROVIDER         = 'tencent'     // 'tencent' | ''（留空 = 关闭）
 *   SMS_TENCENT_SECRET_ID
 *   SMS_TENCENT_SECRET_KEY
 *   SMS_TENCENT_SDK_APP_ID
 *   SMS_TENCENT_SIGN_NAME            // 已审核签名（如"微寻宠"）
 *   SMS_TENCENT_REGION   = 'ap-guangzhou'
 *
 * 模板（templates 数组）由调用方按业务名传入对应 template_id 与变量。
 * 模板必须先在腾讯云控制台审核通过，杜绝运行时拼装文案绕过监管。
 *
 * @see https://cloud.tencent.com/document/api/382/55981
 */
class SmsService
{
    private const RATE_LIMIT_KEY_PREFIX = 'sms_send_';
    private const RATE_LIMIT_PER_MINUTE = 1;

    /**
     * 向已购买用户发送站内通知短信。
     *
     * @param string $phone        11 位大陆手机号，来自业务记录
     * @param string $templateName 调用方约定的业务模板名（如 'pet_found_notice'）
     * @param array  $vars         模板变量数组（按腾讯云模板顺序，如 ['张先生', '北京市朝阳区']）
     * @param array  $options      专用入口核实属主和联系方式后才可跳过历史客户查询
     * @return array{skipped:bool, success?:bool, reason?:string, provider_code?:string}
     */
    public static function send(string $phone, string $templateName, array $vars = [], array $options = []): array
    {
        $provider = EnvConfig::get('SMS_PROVIDER', '');
        if ($provider === '') {
            return ['skipped' => true, 'reason' => 'sms_disabled'];
        }

        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            Logger::channel('sms')->warning('invalid phone format: ' . LogSanitizer::phone($phone));
            return ['skipped' => false, 'success' => false, 'reason' => 'invalid_phone'];
        }

        // 3. 用户关系校验（仅向已购用户发送）
        if (empty($options['skip_user_check'])) {
            if (!self::isCustomer($phone)) {
                Logger::channel('sms')->warning('phone ' . LogSanitizer::phone($phone) . ' is not an existing customer, refusing to send');
                return ['skipped' => false, 'success' => false, 'reason' => 'not_customer'];
            }
        }

        if (!self::passRateLimit($phone)) {
            return ['skipped' => false, 'success' => false, 'reason' => 'rate_limited'];
        }

        // 5. 模板映射（调用方负责传入正确的 templateName，未定义则拒绝）
        try {
            $templates = ConfigLoader::load('sms_templates');
        } catch (Throwable $e) {
            Logger::channel('sms')->error('sms_templates config load failed: ' . $e->getMessage());
            return ['skipped' => false, 'success' => false, 'reason' => 'templates_config_missing'];
        }
        if (!isset($templates[$templateName])) {
            Logger::channel('sms')->error('unknown template name: ' . $templateName);
            return ['skipped' => false, 'success' => false, 'reason' => 'unknown_template'];
        }
        if (!empty($templates[$templateName]['service_notice'])
            && (empty($options['service_notice']) || $vars !== [] || !SmsDelivery::noticesEnabled())) {
            return ['skipped' => true, 'reason' => 'service_notice_not_allowed'];
        }
        $templateId = $templates[$templateName]['id'] ?? '';
        if ($templateName === 'delivery_claim_otp') {
            $templateId = EnvConfig::get('SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP', $templateId);
        } elseif ($templateName === 'delivery_public_expiry_reminder') {
            $templateId = EnvConfig::get('SMS_TENCENT_TEMPLATE_DELIVERY_PUBLIC_EXPIRY_REMINDER', $templateId);
        }
        $templateId = trim((string) $templateId);
        if ($templateId === '') {
            return ['skipped' => false, 'success' => false, 'reason' => 'template_not_configured'];
        }

        if ($provider === 'tencent') {
            return self::sendTencent($phone, $templateId, $vars);
        }

        return ['skipped' => false, 'success' => false, 'reason' => "provider_unsupported_{$provider}"];
    }

    /**
     * 校验手机号是否为本平台已购客户。
     * 同时在 wx_voucher.user_phone 和 wx_submitted_info.pay_number 中查找。
     */
    private static function isCustomer(string $phone): bool
    {
        try {
            $db = Database::getInstance();
            $row = $db->getRow(
                "SELECT (SELECT COUNT(*) FROM wx_voucher WHERE user_phone = ?) +
                        (SELECT COUNT(*) FROM wx_submitted_info WHERE pay_number = ?) AS c",
                [$phone, $phone]
            );
            return ((int)($row['c'] ?? 0)) > 0;
        } catch (Exception $e) {
            Logger::channel('sms')->error('isCustomer query failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 简单频率限制（文件存储，沿用 RateLimiter）。
     */
    private static function passRateLimit(string $phone): bool
    {
        if (!class_exists('RateLimiter')) {
            return true; // 无限流器时降级放行（生产应该总是有）
        }
        return RateLimiter::check(self::RATE_LIMIT_KEY_PREFIX . md5($phone), self::RATE_LIMIT_PER_MINUTE, 60);
    }

    /**
     * 腾讯云 SMS 实际发送（V3 签名）。
     */
    private static function sendTencent(string $phone, string $templateId, array $vars): array
    {
        $secretId   = EnvConfig::get('SMS_TENCENT_SECRET_ID', '');
        $secretKey  = EnvConfig::get('SMS_TENCENT_SECRET_KEY', '');
        $sdkAppId   = EnvConfig::get('SMS_TENCENT_SDK_APP_ID', '');
        $signName   = EnvConfig::get('SMS_TENCENT_SIGN_NAME', '');
        $region     = EnvConfig::get('SMS_TENCENT_REGION', 'ap-guangzhou');

        if ($secretId === '' || $secretKey === '' || $sdkAppId === '' || $signName === '') {
            return ['skipped' => true, 'reason' => 'tencent_credentials_missing'];
        }

        $endpoint  = 'sms.tencentcloudapi.com';
        $service   = 'sms';
        $action    = 'SendSms';
        $version   = '2021-01-11';
        $timestamp = time();
        $date      = gmdate('Y-m-d', $timestamp);

        $payload = json_encode([
            'PhoneNumberSet'   => ['+86' . $phone],
            'SmsSdkAppId'      => $sdkAppId,
            'SignName'         => $signName,
            'TemplateId'       => $templateId,
            'TemplateParamSet' => array_map('strval', $vars),
        ], JSON_UNESCAPED_UNICODE);

        // V3 签名（参考腾讯云官方文档）
        $hashedRequestPayload = hash('sha256', $payload);
        $canonicalRequest = "POST\n/\n\ncontent-type:application/json; charset=utf-8\nhost:{$endpoint}\n\ncontent-type;host\n{$hashedRequestPayload}";
        $stringToSign = "TC3-HMAC-SHA256\n{$timestamp}\n{$date}/{$service}/tc3_request\n" . hash('sha256', $canonicalRequest);

        $secretDate    = hash_hmac('sha256', $date, "TC3{$secretKey}", true);
        $secretService = hash_hmac('sha256', $service, $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature     = hash_hmac('sha256', $stringToSign, $secretSigning);

        $authorization = "TC3-HMAC-SHA256 Credential={$secretId}/{$date}/{$service}/tc3_request, "
                       . "SignedHeaders=content-type;host, Signature={$signature}";

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://{$endpoint}/");
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json; charset=utf-8',
            'Host: ' . $endpoint,
            'Authorization: ' . $authorization,
            'X-TC-Action: ' . $action,
            'X-TC-Timestamp: ' . $timestamp,
            'X-TC-Version: ' . $version,
            'X-TC-Region: ' . $region,
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== 0 || $httpCode !== 200) {
            Logger::channel('sms')->error(sprintf(
                '[tencent] transport_error phone=%s curl_errno=%d http=%d',
                LogSanitizer::phone($phone),
                $errno,
                $httpCode
            ));
            return ['skipped' => false, 'success' => false, 'reason' => 'curl_or_http_error'];
        }

        return self::interpretTencentSendResponse(
            is_string($response) ? $response : '',
            $httpCode,
            $phone,
            $templateId
        );
    }

    /**
     * @return array<string,mixed>
     */
    private static function interpretTencentSendResponse(string $response, int $httpCode, string $phone, string $templateId): array
    {
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            Logger::channel('sms')->error(sprintf(
                '[tencent] invalid_response phone=%s http=%d',
                LogSanitizer::phone($phone),
                $httpCode
            ));
            return ['skipped' => false, 'success' => false, 'reason' => 'invalid_response'];
        }

        $responseBody = $decoded['Response'] ?? null;
        if (!is_array($responseBody)) {
            return ['skipped' => false, 'success' => false, 'reason' => 'invalid_response'];
        }
        $error = $responseBody['Error'] ?? null;
        $statusSet = $responseBody['SendStatusSet'][0] ?? null;
        $code = is_array($error) && isset($error['Code'])
            ? (string) $error['Code']
            : (is_array($statusSet) ? (string) ($statusSet['Code'] ?? '') : '');
        if ($code === 'Ok') {
            Logger::channel('sms')->info(sprintf(
                '[tencent] success phone=%s template=%s',
                LogSanitizer::phone($phone),
                $templateId
            ));
            return ['skipped' => false, 'success' => true, 'provider_code' => 'Ok'];
        }

        $providerCode = self::safeProviderCode($code);
        Logger::channel('sms')->error(sprintf(
            '[tencent] api_error phone=%s code=%s',
            LogSanitizer::phone($phone),
            $providerCode
        ));
        return [
            'skipped' => false,
            'success' => false,
            'reason' => 'api_error',
            'provider_code' => $providerCode,
        ];
    }

    private static function safeProviderCode(string $code): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $code) ?: 'unknown';
        return substr($safe, 0, 64);
    }
}
