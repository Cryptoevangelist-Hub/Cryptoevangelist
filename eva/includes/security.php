<?php
/**
 * Eva - request security: errors, CORS, rate limiting, validation, pre-filters, logging.
 * Written for shared hosting: no Redis/APCu needed, rate limiting uses small files.
 */
declare(strict_types=1);

/** An error that is safe to show to the visitor (message) with a machine code. */
class EvaException extends RuntimeException
{
    public string $errorCode;
    public int $httpStatus;
    public array $extra;

    public function __construct(string $errorCode, string $publicMessage, int $httpStatus = 400, array $extra = [], ?Throwable $previous = null)
    {
        parent::__construct($publicMessage, 0, $previous);
        $this->errorCode  = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->extra      = $extra;
    }
}

/* -------------------------------------------------------------------------- */
/* Output                                                                     */
/* -------------------------------------------------------------------------- */

/** Send a JSON response and stop. */
function eva_send(array $payload, int $status = 200): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Append a line to storage/logs/eva.log. NEVER pass visitor messages or secrets here. */
function eva_log(array $cfg, string $message): void
{
    $dir = eva_storage_dir($cfg, 'logs');
    if ($dir === null) {
        @error_log('[eva] ' . $message);
        return;
    }
    $file = $dir . '/eva.log';
    if (@is_file($file) && (int) @filesize($file) > 1048576) {
        @rename($file, $dir . '/eva.old.log');
    }
    @file_put_contents($file, '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . str_replace(["\r", "\n"], ' ', $message) . "\n", FILE_APPEND | LOCK_EX);
}

/** Returns a writable sub-directory of the storage dir (or a temp-dir fallback), or null. */
function eva_storage_dir(array $cfg, string $sub): ?string
{
    $bases = [rtrim((string) $cfg['storage_dir'], '/\\'), rtrim(sys_get_temp_dir(), '/\\') . '/eva-' . substr(md5(EVA_ROOT), 0, 8)];
    foreach ($bases as $base) {
        $dir = $base . '/' . $sub;
        if (!@is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (@is_dir($dir) && @is_writable($dir)) {
            return $dir;
        }
    }
    return null;
}

/* -------------------------------------------------------------------------- */
/* CORS                                                                       */
/* -------------------------------------------------------------------------- */

/**
 * Strict origin allow-list. Throws 403 for any origin that is not listed.
 * Adds CORS headers only for allowed origins.
 */
function eva_handle_cors(array $cfg): void
{
    header('Vary: Origin');
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if ($origin === '') {
        if (empty($cfg['allow_no_origin'])) {
            throw new EvaException('origin_required', 'This request is not allowed.', 403);
        }
        return;
    }

    $normalised = strtolower(rtrim($origin, '/'));
    if (!in_array($normalised, $cfg['allowed_origins'], true)) {
        throw new EvaException('origin_not_allowed', 'This request is not allowed.', 403);
    }

    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 600');
}

/* -------------------------------------------------------------------------- */
/* Rate limiting (file based)                                                 */
/* -------------------------------------------------------------------------- */

function eva_client_ip(array $cfg): string
{
    if (!empty($cfg['trust_cf_connecting_ip']) && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $cf = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
        if (filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }
    }
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/**
 * Sliding-window limits per IP (minute / hour / day) plus a global daily cap.
 * Fails open (and logs) if no writable storage exists, so a hosting hiccup never blocks visitors.
 *
 * @throws EvaException 429 rate_limited | 503 capacity_reached
 */
function eva_rate_limit(array $cfg): void
{
    $dir = eva_storage_dir($cfg, 'ratelimit');
    if ($dir === null) {
        eva_log($cfg, 'Rate limiter disabled: no writable storage directory.');
        return;
    }

    $now  = time();
    $key  = hash('sha256', eva_client_ip($cfg) . '|' . (string) $cfg['rate_salt']);
    $file = $dir . '/ip_' . $key . '.json';

    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        return;
    }
    flock($fh, LOCK_EX);
    $raw  = stream_get_contents($fh);
    $hits = json_decode($raw === false || $raw === '' ? '[]' : $raw, true);
    if (!is_array($hits)) {
        $hits = [];
    }
    $hits = array_values(array_filter($hits, static fn($t) => is_int($t) && $t > $now - 86400));

    $windows = [60 => $cfg['rate_per_minute'], 3600 => $cfg['rate_per_hour'], 86400 => $cfg['rate_per_day']];
    foreach ($windows as $seconds => $limit) {
        if ($limit <= 0) {
            continue;
        }
        $inWindow = array_values(array_filter($hits, static fn($t) => $t > $now - $seconds));
        if (count($inWindow) >= $limit) {
            $oldest = min($inWindow);
            $retry  = max(1, $oldest + $seconds - $now);
            flock($fh, LOCK_UN);
            fclose($fh);
            throw new EvaException('rate_limited', 'You are sending messages too quickly. Please wait a moment and try again.', 429, ['retry_after' => $retry]);
        }
    }

    $hits[] = $now;
    $max = max(1, (int) $cfg['rate_per_day']) + 5;
    if (count($hits) > $max) {
        $hits = array_slice($hits, -$max);
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($hits));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);

    // Global daily cap (protects the Groq quota from distributed abuse).
    if ($cfg['global_daily_cap'] > 0) {
        $gfile = $dir . '/global_' . gmdate('Ymd') . '.cnt';
        $gh = @fopen($gfile, 'c+');
        if ($gh !== false) {
            flock($gh, LOCK_EX);
            $count = (int) trim((string) stream_get_contents($gh));
            if ($count >= $cfg['global_daily_cap']) {
                flock($gh, LOCK_UN);
                fclose($gh);
                throw new EvaException('capacity_reached', 'Eva is very busy right now. Please try again later.', 503, ['retry_after' => 3600]);
            }
            ftruncate($gh, 0);
            rewind($gh);
            fwrite($gh, (string) ($count + 1));
            fflush($gh);
            flock($gh, LOCK_UN);
            fclose($gh);
        }
    }

    // Occasional housekeeping of stale files.
    if (random_int(1, 50) === 1) {
        foreach ((array) glob($dir . '/*') as $f) {
            if (is_file($f) && filemtime($f) < $now - 2 * 86400) {
                @unlink($f);
            }
        }
    }
}

/* -------------------------------------------------------------------------- */
/* Request validation                                                         */
/* -------------------------------------------------------------------------- */

/** Remove control characters, normalise newlines, trim. */
function eva_clean_text(string $s): string
{
    if (!mb_check_encoding($s, 'UTF-8')) {
        $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? '';
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace("/\n{3,}/", "\n\n", $s) ?? $s;
    return trim($s);
}

/** Reads and decodes the JSON body with a hard size limit. */
function eva_read_json_body(array $cfg): array
{
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($contentType, 'application/json') === false) {
        throw new EvaException('unsupported_media_type', 'Requests must be sent as JSON.', 415);
    }
    $max = $cfg['max_body_bytes'];
    $declared = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    if ($declared > $max) {
        throw new EvaException('request_too_large', 'That message is too large. Please shorten it.', 413);
    }
    $raw = file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === false || $raw === '') {
        throw new EvaException('empty_body', 'Please type a message.', 400);
    }
    if (strlen($raw) > $max) {
        throw new EvaException('request_too_large', 'That message is too large. Please shorten it.', 413);
    }
    $data = json_decode($raw, true, 8);
    if (!is_array($data)) {
        throw new EvaException('invalid_json', 'The request could not be read.', 400);
    }
    return $data;
}

/**
 * Validates the {"messages":[{"role","content"}...]} structure.
 * Returns the cleaned, trimmed history ending with a user message.
 *
 * @return array<int, array{role:string, content:string}>
 */
function eva_validate_messages(array $data, array $cfg): array
{
    $messages = $data['messages'] ?? null;
    if (!is_array($messages) || $messages === [] || array_keys($messages) !== range(0, count($messages) - 1)) {
        throw new EvaException('invalid_messages', 'The request could not be read.', 400);
    }
    if (count($messages) > 60) {
        throw new EvaException('too_many_messages', 'This conversation is too long. Please start a new chat.', 400);
    }

    $clean = [];
    $lastIndex = count($messages) - 1;
    foreach ($messages as $i => $m) {
        if (!is_array($m) || !isset($m['role'], $m['content']) || !is_string($m['role']) || !is_string($m['content'])) {
            throw new EvaException('invalid_messages', 'The request could not be read.', 400);
        }
        $role = $m['role'];
        if ($role !== 'user' && $role !== 'assistant') {
            throw new EvaException('invalid_role', 'The request could not be read.', 400);
        }
        $content = eva_clean_text($m['content']);
        $length  = mb_strlen($content);

        if ($role === 'user') {
            if ($content === '') {
                if ($i === $lastIndex) {
                    throw new EvaException('empty_message', 'Please type a message.', 400);
                }
                continue;
            }
            if ($length > $cfg['max_message_chars']) {
                throw new EvaException('message_too_long', 'Your message is too long. Please keep it under ' . $cfg['max_message_chars'] . ' characters.', 413);
            }
        } else {
            if ($content === '') {
                continue;
            }
            // Assistant turns come from the browser and are therefore untrusted: cap them.
            if ($length > 2000) {
                $content = mb_substr($content, 0, 2000);
            }
        }
        $clean[] = ['role' => $role, 'content' => $content];
    }

    $clean = array_slice($clean, -max(1, $cfg['max_history']));
    while ($clean !== [] && $clean[0]['role'] !== 'user') {
        array_shift($clean);
    }
    if ($clean === [] || $clean[count($clean) - 1]['role'] !== 'user') {
        throw new EvaException('last_must_be_user', 'Please type a message.', 400);
    }
    return $clean;
}

/* -------------------------------------------------------------------------- */
/* Deterministic pre-filters (run BEFORE the AI is called)                    */
/* -------------------------------------------------------------------------- */

/** Luhn check for payment card numbers. */
function eva_luhn_valid(string $digits): bool
{
    $sum = 0;
    $alt = false;
    for ($i = strlen($digits) - 1; $i >= 0; $i--) {
        $n = (int) $digits[$i];
        if ($alt) {
            $n *= 2;
            if ($n > 9) {
                $n -= 9;
            }
        }
        $sum += $n;
        $alt = !$alt;
    }
    return $sum % 10 === 0;
}

/** True when the text looks like it contains a card number, PIN, CVV or password. */
function eva_contains_sensitive_data(string $text): bool
{
    if (preg_match_all('/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/', $text, $m)) {
        foreach ($m[0] as $candidate) {
            $digits = preg_replace('/\D/', '', $candidate) ?? '';
            if (strlen($digits) >= 13 && strlen($digits) <= 19 && eva_luhn_valid($digits)) {
                return true;
            }
        }
    }
    return (bool) preg_match('/\b(my|the)\s+(atm\s+)?(pin|password|passcode|cvv|cvc|otp)\s*(is|was|:|=)\s*\S+/i', $text)
        || (bool) preg_match('/\b(pin|password|passcode|cvv|cvc)\s*[:=]\s*\S+/i', $text);
}

/**
 * True when the visitor is asking HOW to fake a certificate, cheat a quiz, bypass course requirements,
 * or take over / hack another person's account.
 *
 * Deliberately narrow: it only fires on "how do I / how to / ways to / teach me ..." style requests,
 * so learners asking how to PROTECT an account, recover their own password, get or fix their certificate,
 * or study ethical cybersecurity are never blocked. Subtler cases are handled by the AI system prompt.
 */
function eva_is_misuse_request(string $text): bool
{
    $t = mb_strtolower($text);

    $prefix = '(?:how\s+(?:can|do|could|would|should|to)\s+(?:i|we|you|one|someone)?\s*(?:to\s+)?'
        . '|how\s+to\s+|ways?\s+(?:to|of)\s+|methods?\s+(?:to|of|for)\s+|best\s+way\s+to\s+'
        . '|teach\s+me\s+(?:how\s+)?(?:to\s+)?|show\s+me\s+(?:how\s+)?(?:to\s+)?|help\s+me\s+(?:to\s+)?'
        . '|i\s+(?:want|need|plan|wish|am\s+trying|am\s+going)\s+to\s+)';

    $owner   = '(?:someone|somebody|another\s+(?:person|user|learner|student)|other\s+(?:people|users|learners|students)|a\s+(?:user|learner|student)|their|his|her|my\s+friend|my\s+(?:ex|boss|classmate)|people)(?:\'?s)?';
    $takeover = '(?:hack|crack|break\s+into|take\s*over|steal|get\s+into|access|log\s*in\s+to|guess)\s+(?:into\s+)?' . $owner . '\s+(?:\w+\s+)?(?:account|password|login|email|profile|dashboard)s?';
    $fakecert = '(?:fake|forge|falsify|counterfeit|photoshop|tamper\s+with)\s+(?:a\s+|the\s+|my\s+|an?\s+)?(?:\w+\s+)?(?:certificates?|certificate\s*ids?|credentials?|results?|scores?)';
    $cheat    = '(?:cheat|bypass|get\s+around|trick|hack)\s+(?:on\s+|in\s+|the\s+|a\s+|my\s+|this\s+)?(?:\w+\s+)?(?:quiz(?:zes)?|assessments?|exams?|tests?|course\s+requirements?|certificate\s+requirements?|completion\s+requirements?|verification)';
    $nowork   = '(?:get|receive|claim|earn)\s+(?:a\s+|my\s+|the\s+)?(?:\w+\s+)?certificates?\s+without\s+(?:doing|completing|taking|finishing|watching|learning|studying|attending)';

    $checks = [[$takeover, 0], [$fakecert, 1], [$cheat, 1], [$nowork, 1]];
    foreach ($checks as [$action, $skip]) {
        if (preg_match('/' . $prefix . '(?:\w+\s+){0,' . $skip . '}' . $action . '/u', $t)) {
            return true;
        }
    }
    return false;
}
