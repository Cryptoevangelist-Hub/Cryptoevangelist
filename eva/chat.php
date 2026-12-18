<?php
/**
 * Eva - chat API endpoint.
 *
 * POST  application/json  {"messages":[{"role":"user","content":"..."} , ...]}
 *   200 {"ok":true,  "reply":"...", "actions":[{"type","label","url"}]}
 *   4xx/5xx {"ok":false, "error":{"code","message"}, "actions":[...]}
 *
 * GET  -> small health response (no secrets, no configuration details).
 */
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/knowledge.php';
require_once __DIR__ . '/includes/prompt.php';
require_once __DIR__ . '/includes/intents.php';
require_once __DIR__ . '/includes/groq.php';

$cfg = eva_config();

/** Friendly error response (never contains internal details). */
function eva_fail(array $cfg, EvaException $e): void
{
    $status  = $e->httpStatus;
    $message = $e->getMessage();
    $actions = [];

    // If the AI side is down, still hand the visitor a way forward.
    if (in_array($e->errorCode, ['ai_not_configured', 'ai_unavailable', 'ai_busy', 'db_unavailable', 'capacity_reached'], true)) {
        $message = 'Sorry, I am having trouble responding right now. Please try again in a moment, or contact Crypto Evangelist Hub support on WhatsApp: '
            . $cfg['whatsapp_number'] . '.';
        $actions[] = ['type' => 'whatsapp', 'label' => 'Chat on WhatsApp', 'url' => $cfg['whatsapp_url']];
    }
    if (isset($e->extra['retry_after']) && !headers_sent()) {
        header('Retry-After: ' . (int) $e->extra['retry_after']);
    }

    $error = ['code' => $e->errorCode, 'message' => $message];
    eva_send(['ok' => false, 'error' => $error, 'actions' => $actions], $status);
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $warn = [];
        if (strpos((string) $cfg['whatsapp_number'], '000 000') !== false || strpos((string) $cfg['whatsapp_url'], '0000000000') !== false) {
            $warn[] = 'whatsapp_number / whatsapp_url are still the placeholder';
        }
        eva_send(['ok' => true, 'service' => 'Eva chat endpoint', 'note' => 'Send POST requests with JSON.'] + ($warn ? ['setup_warnings' => $warn] : []));
    }

    // 1. Strict origin check (+ CORS headers for allowed origins).
    eva_handle_cors($cfg);

    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    if ($method !== 'POST') {
        header('Allow: POST, OPTIONS, GET');
        throw new EvaException('method_not_allowed', 'This request is not allowed.', 405);
    }

    // 2. Abuse protection before doing any work.
    eva_rate_limit($cfg);

    // 3. Validate structure, size and content.
    $messages = eva_validate_messages(eva_read_json_body($cfg), $cfg);
    $lastUser = $messages[count($messages) - 1]['content'];

    // 4. Deterministic pre-filters: no AI call needed (and sensitive text never leaves the server).
    if (eva_contains_sensitive_data($lastUser)) {
        eva_send([
            'ok'      => true,
            'reply'   => 'Please do not share passwords, verification codes, card numbers or other sensitive details here. Eva never needs them, and neither does Crypto Evangelist Hub support. If you need help with your account, describe the problem in general terms and I will point you to the right steps.',
            'actions' => [],
        ]);
    }
    if (eva_is_misuse_request($lastUser)) {
        eva_send([
            'ok'      => true,
            'reply'   => 'I am sorry, I cannot help with that. Eva is here to help learners get the most from Crypto Evangelist Hub, not to fake certificates, cheat quizzes, bypass course requirements or access anyone else\'s account. If you are struggling with a course, a quiz, your own account or your certificate, tell me what is happening and I will point you to the right steps.',
            'actions' => [],
        ]);
    }

    // 5. Retrieve only the relevant knowledge from MySQL (fallback to built-in core facts if the DB is down).
    try {
        $knowledge = eva_retrieve_knowledge($cfg, $messages);
    } catch (EvaException $e) {
        if ($e->errorCode !== 'db_unavailable') {
            throw $e;
        }
        $knowledge = eva_fallback_knowledge($cfg);
    }

    // 6. Build prompt, call Groq, enforce business rules on the answer.
    $systemPrompt = eva_build_system_prompt($cfg, $knowledge);
    $raw          = eva_groq_chat($cfg, $systemPrompt, $messages);
    $reply        = eva_enforce_reply($raw, $lastUser, $cfg, eva_collect_urls($cfg, $knowledge));

    eva_send([
        'ok'      => true,
        'reply'   => $reply,
        'actions' => eva_build_actions($lastUser, $reply, $cfg),
    ]);
} catch (EvaException $e) {
    eva_fail($cfg, $e);
} catch (Throwable $e) {
    eva_log($cfg, 'Unhandled ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    eva_fail($cfg, new EvaException('server_error', 'Something went wrong. Please try again.', 500));
}
