<?php

class ApiController extends Controller
{
    private const VALIDATORS = [
        'phone'        => [InputFilter::class, 'validatePhone'],
        'order_number' => [InputFilter::class, 'validateOrderNumber'],
        'voucher_code' => [VoucherService::class, 'validateCodeFormat'],
    ];

    public function validate(array $params): Response
    {
        unset($params);
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
        if ($r = $this->rateLimit('api_validate', 20)) { return $r; }

        $type  = InputFilter::sanitizeString((string)$this->request->input('type', ''));
        if ($type === '') {
            $type = InputFilter::sanitizeString((string)$this->request->input('field', ''));
        }
        $type = self::normalizeValidationType($type);
        $value = InputFilter::sanitizeString((string)$this->request->input('value', ''));

        if ($type === '' || $value === '') {
            return $this->error('请补充要校验的内容', 400);
        }

        if (!isset(self::VALIDATORS[$type])) {
            return $this->error('暂不支持校验这项内容', 400);
        }

        return $this->json([
            'valid' => call_user_func(self::VALIDATORS[$type], $value),
            'type'  => $type,
        ]);
    }


    private static function normalizeValidationType(string $type): string
    {
        $type = strtolower(trim($type));
        $aliases = [
            'contact_phone' => 'phone',
            'mobile' => 'phone',
            'phone_number' => 'phone',
            'order' => 'order_number',
            'voucher' => 'voucher_code',
        ];

        return $aliases[$type] ?? $type;
    }
}
