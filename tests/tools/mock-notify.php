<?php
/**
 * 支付回调模拟工具（mock-notify）
 *
 * 用于在本地测试环境生成合法签名的支付回调负载，便于端到端链路验证。
 *
 * 用法：
 *   php tests/tools/mock-notify.php --channel=wechat-v2 --order=<order_number> --amount=138 [--openid=oX...] [--attach=p=138...]
 *   php tests/tools/mock-notify.php --channel=wechat-v3 --order=<order_number> --amount=138 [--openid=oX...] [--attach=p=138...]
 *   php tests/tools/mock-notify.php --channel=alipay    --order=<order_number> --amount=138 [--passback=p=138...]
 *
 * 输出：
 *   将生成的负载打印到 stdout（微信 V2 输出 XML，微信 V3 输出 JSON body 并在 stderr 打印建议 headers，支付宝输出 form-urlencoded）
 *
 * 注意：
 *   - 依赖 .env.php.test 中配置的 API_KEY（微信）或 ALIPAY_PRIVATE_KEY（支付宝）
 *   - 支付宝沙箱密钥必须填入 .env.php.test 才能生成真实签名；否则输出占位串
 *   - 仅供测试使用，请勿用于生产
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "This tool runs in CLI only.\n");
    exit(1);
}

define('APP_ROOT', dirname(__DIR__, 2));

// 优先加载测试环境配置；否则走 EnvConfig 默认 fallback。
$testEnv = APP_ROOT . '/.env.php.test';
if (is_file($testEnv)) {
    putenv('APP_CONFIG_PATH=' . $testEnv);
}

spl_autoload_register(function ($class) {
    $file = APP_ROOT . '/core/' . $class . '.php';
    if (file_exists($file)) {
        require_once $file;
    }
});

function mockNotifyNonce(int $length = 16): string
{
    return substr(bin2hex(random_bytes((int) ceil($length / 2))), 0, $length);
}

/** @param array<string,mixed> $params */
function mockNotifyWechatSign(array $params, string $key): string
{
    unset($params['sign']);
    ksort($params);
    $parts = [];
    foreach ($params as $name => $value) {
        if ($value !== '' && !is_array($value)) {
            $parts[] = $name . '=' . $value;
        }
    }
    return strtoupper(md5(implode('&', $parts) . '&key=' . $key));
}

/** @param array<string,mixed> $params */
function mockNotifyWechatXml(array $params): string
{
    $xml = '<xml>';
    foreach ($params as $name => $value) {
        $xml .= is_numeric($value)
            ? '<' . $name . '>' . $value . '</' . $name . '>'
            : '<' . $name . '><![CDATA[' . $value . ']]></' . $name . '>';
    }
    return $xml . '</xml>';
}

// 解析参数
$opts = getopt('', [
    'channel:', 'order:', 'amount:', 'openid::', 'attach::',
    'passback::', 'transaction::', 'help',
]);

if (isset($opts['help']) || empty($opts['channel']) || empty($opts['order']) || !isset($opts['amount'])) {
    fwrite(STDERR, <<<USAGE
mock-notify.php — 生成合法签名的支付回调负载

Usage:
  --channel=wechat-v2|wechat-v3|alipay    必填，回调渠道
  --order=<order_number>        必填，订单号
  --amount=<元>                 必填，金额（元）
  --openid=<openid>             可选，微信 openid（默认从配置取）
  --attach=<str>                可选，微信 attach 字段（默认 p=13800000000&au=1&sp=CAT）
  --passback=<str>              可选，支付宝 passback_params（URL-encoded）
  --transaction=<id>            可选，交易号（默认自动生成）

Examples:
  php tests/tools/mock-notify.php --channel=wechat-v2 --order=20260417120000deadbeef --amount=138
  php tests/tools/mock-notify.php --channel=wechat-v3 --order=20260417120000deadbeef --amount=138
  php tests/tools/mock-notify.php --channel=alipay --order=20260417120000deadbeef --amount=198 --passback="p=13800138000&au=1&sp=DOG"

USAGE);
    exit(1);
}

$channel = (string)$opts['channel'];
$order = (string)$opts['order'];
$amount = (float)$opts['amount'];
$totalFee = (int) round($amount * 100); // 分
$openid = $opts['openid'] ?? 'oX' . bin2hex(random_bytes(14));
$transaction = $opts['transaction'] ?? '4200' . date('YmdHis') . substr(bin2hex(random_bytes(4)), 0, 8);
$attach = $opts['attach'] ?? 'p=13800000000&au=1&sp=CAT';
$passback = $opts['passback'] ?? $attach;

switch ($channel) {
    case 'wechat-v2':
        $cfg = EnvConfig::all();
        $apiKey = $cfg['API_KEY'] ?? '';
        if ($apiKey === '') {
            fwrite(STDERR, "错误：.env.php.test 中缺失 API_KEY\n");
            exit(2);
        }

        $params = [
            'appid'         => $cfg['WECHAT_APP_ID'] ?? 'TEST_APPID',
            'mch_id'        => $cfg['MCHID'] ?? '1900000000',
            'nonce_str'     => mockNotifyNonce(16),
            'result_code'   => 'SUCCESS',
            'return_code'   => 'SUCCESS',
            'openid'        => $openid,
            'out_trade_no'  => $order,
            'transaction_id'=> $transaction,
            'total_fee'     => (string)$totalFee,
            'time_end'      => date('YmdHis'),
            'trade_type'    => 'JSAPI',
            'attach'        => $attach,
        ];
        $params['sign'] = mockNotifyWechatSign($params, $apiKey);

        echo mockNotifyWechatXml($params) . "\n";
        break;

    case 'wechat-v3':
        $cfg = EnvConfig::all();
        $apiV3Key = $cfg['API_V3_KEY'] ?? '';
        if ($apiV3Key === '' || strlen($apiV3Key) !== 32) {
            fwrite(STDERR, "错误：.env.php.test 中缺失 API_V3_KEY（需 32 字节）\n");
            exit(2);
        }
        if (!in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            fwrite(STDERR, "错误：当前 PHP 不支持 aes-256-gcm\n");
            exit(2);
        }

        // V3 resource 原文：商户关注的订单字段
        $resourcePlain = json_encode([
            'mchid'          => $cfg['MCHID'] ?? '1900000000',
            'appid'          => $cfg['WECHAT_APP_ID'] ?? 'TEST_APPID',
            'out_trade_no'   => $order,
            'transaction_id' => $transaction,
            'trade_type'     => 'JSAPI',
            'trade_state'    => 'SUCCESS',
            'trade_state_desc' => '支付成功',
            'bank_type'      => 'OTHERS',
            'attach'         => $attach,
            'success_time'   => date(DATE_RFC3339),
            'payer'          => ['openid' => $openid],
            'amount'         => [
                'total'          => $totalFee,
                'payer_total'    => $totalFee,
                'currency'       => 'CNY',
                'payer_currency' => 'CNY',
            ],
        ], JSON_UNESCAPED_UNICODE);

        $nonceStr = bin2hex(random_bytes(6));  // 12 字符
        $associated = 'transaction';
        $cipherTag = '';
        $encrypted = openssl_encrypt(
            $resourcePlain,
            'aes-256-gcm',
            $apiV3Key,
            OPENSSL_RAW_DATA,
            $nonceStr,
            $cipherTag,
            $associated
        );
        if ($encrypted === false) {
            fwrite(STDERR, "错误：openssl_encrypt 失败\n");
            exit(2);
        }
        $ciphertext = base64_encode($encrypted . $cipherTag);  // 微信约定 ciphertext 包含 GCM tag

        $body = json_encode([
            'id'           => bin2hex(random_bytes(16)),
            'create_time'  => date(DATE_RFC3339),
            'resource_type'=> 'encrypt-resource',
            'event_type'   => 'TRANSACTION.SUCCESS',
            'summary'      => '支付成功',
            'resource'     => [
                'original_type'   => 'transaction',
                'algorithm'       => 'AEAD_AES_256_GCM',
                'ciphertext'      => $ciphertext,
                'associated_data' => $associated,
                'nonce'           => $nonceStr,
            ],
        ], JSON_UNESCAPED_UNICODE);

        // 计算可选签名头（依赖测试商户私钥 + 证书序列号）
        $timestampHdr = (string)time();
        $nonceHdr     = bin2hex(random_bytes(8));
        $privateKeyPath = $cfg['WECHAT_TEST_PRIVATE_KEY_PATH'] ?? '';
        $certSerial     = $cfg['WECHAT_TEST_PLATFORM_SERIAL'] ?? 'MOCK_SERIAL';
        $signature = 'MOCK_SIGNATURE_PLACEHOLDER';
        if ($privateKeyPath !== '' && is_file($privateKeyPath)) {
            $pkey = openssl_pkey_get_private('file://' . $privateKeyPath);
            if ($pkey !== false) {
                $message = "$timestampHdr\n$nonceHdr\n$body\n";
                openssl_sign($message, $raw, $pkey, OPENSSL_ALGO_SHA256);
                $signature = base64_encode($raw);
            } else {
                fwrite(STDERR, "警告：WECHAT_TEST_PRIVATE_KEY_PATH 无法加载，使用占位签名\n");
            }
        } else {
            fwrite(STDERR, "提示：未配置 WECHAT_TEST_PRIVATE_KEY_PATH，仅输出未签名 body\n");
        }

        // 建议 headers 发送到 stderr，避免污染 stdout
        fwrite(STDERR, "# 建议 curl headers：\n");
        fwrite(STDERR, "#   -H 'Wechatpay-Timestamp: $timestampHdr'\n");
        fwrite(STDERR, "#   -H 'Wechatpay-Nonce: $nonceHdr'\n");
        fwrite(STDERR, "#   -H 'Wechatpay-Serial: $certSerial'\n");
        fwrite(STDERR, "#   -H 'Wechatpay-Signature: $signature'\n");
        fwrite(STDERR, "#   -H 'Content-Type: application/json'\n");

        echo $body . "\n";
        break;

    case 'alipay':
        $cfg = EnvConfig::all();
        $privateKey = $cfg['ALIPAY_PRIVATE_KEY'] ?? '';

        $params = [
            'app_id'          => $cfg['ALIPAY_APP_ID'] ?? '2021000000000000',
            'trade_no'        => $transaction,
            'out_trade_no'    => $order,
            'trade_status'    => 'TRADE_SUCCESS',
            'total_amount'    => number_format($amount, 2, '.', ''),
            'gmt_payment'     => date('Y-m-d H:i:s'),
            'passback_params' => urlencode($passback),
            'notify_time'     => date('Y-m-d H:i:s'),
            'notify_type'     => 'trade_status_sync',
            'notify_id'       => bin2hex(random_bytes(16)),
            'charset'         => 'utf-8',
            'sign_type'       => 'RSA2',
        ];

        // 支付宝签名：按字母序拼接后 RSA2 签名
        if ($privateKey !== '' && function_exists('openssl_sign')) {
            ksort($params);
            $signContent = urldecode(http_build_query($params));
            // 加载 PKCS#8 或 PKCS#1 格式私钥
            $pkey = openssl_pkey_get_private($privateKey);
            if ($pkey === false) {
                // 尝试包装为 PEM 格式
                $formatted = "-----BEGIN RSA PRIVATE KEY-----\n"
                    . chunk_split($privateKey, 64, "\n")
                    . "-----END RSA PRIVATE KEY-----";
                $pkey = openssl_pkey_get_private($formatted);
            }
            if ($pkey !== false) {
                openssl_sign($signContent, $sign, $pkey, OPENSSL_ALGO_SHA256);
                $params['sign'] = base64_encode($sign);
            } else {
                fwrite(STDERR, "警告：ALIPAY_PRIVATE_KEY 无法加载，使用占位签名\n");
                $params['sign'] = 'MOCK_SIGNATURE_PLACEHOLDER';
            }
        } else {
            fwrite(STDERR, "警告：未配置 ALIPAY_PRIVATE_KEY，使用占位签名\n");
            $params['sign'] = 'MOCK_SIGNATURE_PLACEHOLDER';
        }

        echo http_build_query($params) . "\n";
        break;

    default:
        fwrite(STDERR, "错误：不支持的 channel='{$channel}'（支持：wechat-v2 / wechat-v3 / alipay）\n");
        exit(3);
}
