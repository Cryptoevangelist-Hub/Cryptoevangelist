<?php
/**
 * Mock Groq server for local testing (router script for `php -S`).
 * Never deploy this. It simulates the OpenAI-compatible endpoint and records every request.
 */
declare(strict_types=1);

$log  = getenv('MOCK_LOG') ?: sys_get_temp_dir() . '/mock_groq.log';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

header('Content-Type: application/json');

if ($path === '/__last') {
    $lines = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    echo json_encode(['count' => count($lines), 'last' => $lines ? json_decode((string) end($lines), true) : null]);
    return;
}
if ($path === '/__reset') {
    @unlink($log);
    echo '{"ok":true}';
    return;
}
if ($path !== '/openai/v1/chat/completions' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(404);
    echo '{"error":{"message":"not found"}}';
    return;
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
file_put_contents($log, json_encode(['auth' => $auth, 'body' => $body]) . "\n", FILE_APPEND | LOCK_EX);

if ($auth !== 'Bearer good-key') {
    http_response_code(401);
    echo json_encode(['error' => ['message' => 'Invalid API Key', 'type' => 'invalid_request_error']]);
    return;
}

$msgs = $body['messages'] ?? [];
$last = $msgs ? (string) end($msgs)['content'] : '';

$reply = static function (string $text): void {
    echo json_encode(['choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text]]]]);
};

if (strpos($last, 'MOCK_429') !== false) { http_response_code(429); echo '{"error":{"message":"rate limit"}}'; return; }
if (strpos($last, 'MOCK_500') !== false) { http_response_code(500); echo '{"error":{"message":"internal secret details"}}'; return; }
if (strpos($last, 'MOCK_BADSHAPE') !== false) { echo '{"foo":1}'; return; }
if (strpos($last, 'MOCK_EMPTY') !== false) { $reply(''); return; }
if (strpos($last, 'MOCK_SLOW') !== false) { sleep(5); $reply('too late'); return; }
if (strpos($last, 'MOCK_THINK') !== false) { $reply("<think>private reasoning</think>Visible answer only."); return; }
if (strpos($last, 'MOCK_XSS') !== false) {
    $reply('<img src=x onerror="window.__xss=1"> <script>window.__xss=1</script> Reset here: https://cryptoevangelist.ai/forgot-password.');
    return;
}
if (strpos($last, 'MOCK_SUPPORT') !== false) { $reply("I cannot confirm that detail.\n[[SUPPORT]]"); return; }
if (strpos($last, 'MOCK_WA') !== false) { $reply('Please message us on WhatsApp and we will help.'); return; }
if (strpos($last, 'MOCK_BADURL') !== false) {
    $reply("Visit https://evil.example/pay or https://cryptoevangelist.ai/secret-admin, call 08099998888 or +234 801 234 5678 or 0801 234 5678, email scam@evil.example or Support@cryptoevangelist.ai. Real course: https://cryptoevangelist.ai/course-details?id=25 and fake course: https://cryptoevangelist.ai/course-details?id=999.");
    return;
}

$reply('Happy to help with **that**. Which skill would you like to learn first?');
