<?php
declare(strict_types=1);

if (isset($_GET['__ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ai-polish-php-s';
    return true;
}

$capturePath = isset($_GET['capture']) ? (string) $_GET['capture'] : '';
$mode = isset($_GET['mode']) ? (string) $_GET['mode'] : 'success';
$body = (string) file_get_contents('php://input');
$headers = function_exists('getallheaders') ? getallheaders() : [];

if ($capturePath !== '' && is_dir(dirname($capturePath))) {
    file_put_contents($capturePath, json_encode([
        'body' => $body,
        'headers' => is_array($headers) ? $headers : [],
    ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json; charset=utf-8');

switch ($mode) {
    case 'invalid_json':
        echo '{invalid';
        break;
    case 'empty_choices':
        echo '{"choices":[]}';
        break;
    case 'null_choice':
        echo '{"choices":[null]}';
        break;
    case 'numeric_content':
        echo '{"choices":[{"message":{"content":123}}]}';
        break;
    case 'http_500':
        http_response_code(500);
        echo '{"error":"fixture failure"}';
        break;
    case 'http_401':
        http_response_code(401);
        echo '{"error":"unauthorized"}';
        break;
    case 'http_403':
        http_response_code(403);
        echo '{"error":"forbidden"}';
        break;
    case 'http_429':
        http_response_code(429);
        echo '{"error":"rate limited"}';
        break;
    case 'http_400':
        http_response_code(400);
        echo '{"error":"bad request"}';
        break;
    case 'http_302':
        http_response_code(302);
        header('Location: /elsewhere');
        echo '{"error":"redirect"}';
        break;
    case 'missing_choices':
        echo '{"id":"chatcmpl-1","object":"chat.completion"}';
        break;
    case 'no_message':
        echo '{"choices":[{"index":0,"finish_reason":"stop"}]}';
        break;
    case 'empty_content':
        echo '{"choices":[{"message":{"content":""}}]}';
        break;
    case 'sanitize':
        echo json_encode([
            'choices' => [[
                'message' => [
                    'content' => "```markdown\n# 标题\n\n\n\n" . str_repeat('啊', 600) . "\n```",
                ],
            ]],
        ], JSON_UNESCAPED_UNICODE);
        break;
    default:
        echo '{"choices":[{"message":{"content":"润色后的寻宠文案"}}]}';
        break;
}
