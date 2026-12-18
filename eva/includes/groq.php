<?php
/**
 * Eva - Groq chat-completions client (OpenAI-compatible API) using cURL.
 * The API key is read from server-side configuration only.
 */
declare(strict_types=1);

/**
 * Sends the system prompt + conversation to Groq and returns the assistant text.
 *
 * @param array<int, array{role:string, content:string}> $messages
 * @throws EvaException ai_not_configured | ai_busy | ai_unavailable (all safe to show)
 */
function eva_groq_chat(array $cfg, string $systemPrompt, array $messages): string
{
    $key = $cfg['groq_api_key'];
    if ($key === '' || stripos($key, 'PASTE_YOUR') !== false) {
        eva_log($cfg, 'Groq API key is missing or still the placeholder.');
        throw new EvaException('ai_not_configured', 'Eva is not available right now.', 503);
    }
    if (!function_exists('curl_init')) {
        eva_log($cfg, 'PHP cURL extension is not enabled.');
        throw new EvaException('ai_unavailable', 'Eva is not available right now.', 503);
    }

    $url  = (string) $cfg['groq_api_url'];
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    if (stripos($url, 'https://') !== 0 && !$isLocal) {
        eva_log($cfg, 'groq_api_url must use https.');
        throw new EvaException('ai_unavailable', 'Eva is not available right now.', 503);
    }

    $payload = [
        'model'       => $cfg['groq_model'],
        'messages'    => array_merge([['role' => 'system', 'content' => $systemPrompt]], $messages),
        'temperature' => $cfg['groq_temperature'],
        'stream'      => false,
    ];
    $payload[$cfg['groq_token_param']] = $cfg['groq_max_tokens'];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $cfg['groq_timeout'],
        CURLOPT_CONNECTTIMEOUT => $cfg['groq_connect_timeout'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno  = curl_errno($ch);
    $error  = curl_error($ch);
    curl_close($ch);

    if ($body === false || $errno !== 0) {
        eva_log($cfg, "Groq transport error ($errno): $error");
        throw new EvaException('ai_unavailable', 'Eva is not available right now.', 503);
    }

    if ($status === 401 || $status === 403) {
        eva_log($cfg, "Groq rejected the API key (HTTP $status). Check GROQ key in config.");
        throw new EvaException('ai_not_configured', 'Eva is not available right now.', 503);
    }
    if ($status === 429) {
        eva_log($cfg, 'Groq rate limit reached (HTTP 429).');
        throw new EvaException('ai_busy', 'Eva is very busy at the moment. Please try again shortly.', 503, ['retry_after' => 30]);
    }
    if ($status < 200 || $status >= 300) {
        // Never forward the upstream body to the visitor; keep a short copy in the private log.
        eva_log($cfg, "Groq HTTP $status: " . substr(preg_replace('/\s+/', ' ', (string) $body) ?? '', 0, 300));
        throw new EvaException('ai_unavailable', 'Eva is not available right now.', 503);
    }

    $json = json_decode((string) $body, true);
    $text = is_array($json) ? ($json['choices'][0]['message']['content'] ?? null) : null;
    if (!is_string($text)) {
        eva_log($cfg, 'Groq returned an unexpected response shape.');
        throw new EvaException('ai_unavailable', 'Eva is not available right now.', 503);
    }

    // Some reasoning models wrap their thinking in <think> tags: never show it.
    $text = trim(preg_replace('/<think>.*?<\/think>/s', '', $text) ?? $text);
    if ($text === '') {
        eva_log($cfg, 'Groq returned an empty message.');
        throw new EvaException('ai_unavailable', 'Eva is not available right now.', 503);
    }
    return $text;
}
