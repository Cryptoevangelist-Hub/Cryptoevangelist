<?php
/**
 * Eva - intent detection and reply enforcement.
 *
 * These deterministic checks guarantee the most important platform rules even if the AI forgets them:
 * (1) password / login help always starts with the official password-recovery link,
 * (2) only official links, the official WhatsApp number and the official support email are ever shown,
 * (3) the WhatsApp number / support contacts appear ONLY when Eva cannot answer (or the visitor asks for a person).
 */
declare(strict_types=1);

/** Visitor forgot / cannot reset a password, or cannot log in. */
function eva_wants_password_help(string $text): bool
{
    $t = mb_strtolower($text);
    return (bool) (
        preg_match('/\b(forgot|forget|forgotten|reset|recover\w*|lost|change|resetting)\b.{0,30}\bpass\s?word\b/u', $t)
        || preg_match('/\bpass\s?word\b.{0,40}\b(reset|recover\w*|forgot\w*|not\s+work\w*|wrong|expired)\b/u', $t)
        || preg_match('/\b(can\'?t|cannot|can\s+not|unable\s+to|not\s+able\s+to|couldn\'?t|could\s+not|won\'?t|fail(ed|ing)?\s+to)\s+(log\s?in|login|sign\s?in|access\s+my\s+account|get\s+into\s+my\s+account)\b/u', $t)
        || preg_match('/\b(log\s?in|login|sign\s?in)\s+(problem|issue|error|trouble|failed)\b/u', $t)
        || preg_match('/\blocked\s+out\b/u', $t)
    );
}

/** Visitor wants a person, human support, or to report a problem / make an enquiry. */
function eva_wants_human(string $text): bool
{
    return (bool) preg_match(
        '/\b(whatsapp|human|real\s+person|representative|agent|support\s+(team|agent|staff|person)|customer\s+(care|support|service)|help\s+centre|help\s+center|speak\s+(to|with)|talk\s+(to|with)|chat\s+with\s+(a|someone|support)|contact\s+(you|us|support|someone|the\s+team)|reach\s+(you|support|someone)|call\s+(you|me)|report\s+(a|the|this)\s+(bug|problem|issue|error)|email\s+(you|support|us))\b/iu',
        $text
    );
}

/** The visitor says the suggested steps did not work (so only staff can help now). */
function eva_steps_failed(string $text): bool
{
    return (bool) preg_match(
        '/\b(still\s+(can\'?t|cannot|not|having|stuck|no|unable|doesn\'?t|does\s+not|isn\'?t|won\'?t|failing|fails|nothing|the\s+same)|already\s+(tried|did|done)|i\s+(have\s+)?tried\s+(that|all|everything|it)|(didn\'?t|did\s+not|doesn\'?t|does\s+not|not)\s+(help|work(ed)?)|nothing\s+(works|helps|worked)|no\s+luck|same\s+(problem|issue|error)|that\s+didn\'?t\s+help|no\s+(reset\s+)?email\s+(came|arrived|received))\b/iu',
        $text
    );
}

/** Model signal (hidden from the visitor): "I cannot fully answer / only staff can help". */
const EVA_SUPPORT_MARKER = '/\[{1,2}\s*SUPPORT\s*\]{1,2}/i';

/** The reply already contains the official WhatsApp link or number (the word "WhatsApp" alone does not count). */
function eva_reply_mentions_whatsapp(string $reply, array $cfg): bool
{
    $url = rtrim((string) $cfg['whatsapp_url'], '/');
    if ($url !== '' && stripos($reply, $url) !== false) {
        return true;
    }
    $digits = preg_replace('/\D/', '', (string) $cfg['whatsapp_number']) ?? '';
    if ($digits === '') {
        return false;
    }
    $replyDigits = preg_replace('/\D/', '', $reply) ?? '';
    $local = '0' . substr($digits, 3); // 0XXXXXXXXXX form of a +234 number
    return strpos($replyDigits, $digits) !== false || strpos($replyDigits, $local) !== false;
}

/** Hostnames that count as "our own website" (with and without www). */
function eva_site_hosts(array $cfg): array
{
    $h = strtolower((string) parse_url((string) $cfg['site_url'], PHP_URL_HOST));
    $h = preg_replace('/^www\./', '', $h) ?? $h;
    return [$h, 'www.' . $h];
}

/**
 * Clean the model's reply and enforce the confirmed platform facts.
 *  - links that are not official (config) or not in the knowledge Eva received are removed / replaced
 *  - unknown phone numbers are replaced by the official one
 *  - password help always starts with the password-recovery link
 *  - a visitor who wants a person always gets the official contacts
 *
 * @param array<int,string> $allowedUrls normalised URLs found in the knowledge for this answer
 */
function eva_enforce_reply(string $reply, string $lastUserText, array $cfg, array $allowedUrls = []): string
{
    $reply = trim($reply);
    $reply = preg_replace('/<think>.*?<\/think>/s', '', $reply) ?? $reply;
    $reply = trim(str_replace(['```', '**'], ['', ''], $reply)); // widget renders plain text

    // The model ends its reply with [[SUPPORT]] when it cannot fully answer. The marker is never shown.
    $handoff = (bool) preg_match(EVA_SUPPORT_MARKER, $reply);
    $reply   = trim(preg_replace(EVA_SUPPORT_MARKER, '', $reply) ?? $reply);

    $official = array_map(static fn($u) => rtrim((string) $u, '/'), array_merge(
        [(string) $cfg['site_url'], (string) $cfg['whatsapp_url']],
        array_values((array) $cfg['links']),
        $allowedUrls
    ));
    $siteHosts = eva_site_hosts($cfg);

    // URLs
    $reply = preg_replace_callback('~https?://[^\s<>"\')\]]+~i', static function (array $m) use ($official, $cfg, $siteHosts): string {
        $url     = $m[0];
        $trail   = '';
        while ($url !== '' && strpos('.,;:!?', substr($url, -1)) !== false) {
            $trail = substr($url, -1) . $trail;
            $url   = substr($url, 0, -1);
        }
        $norm = rtrim($url, '/');
        if (in_array($norm, $official, true)) {
            return $url . $trail;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (in_array($host, $siteHosts, true)) {
            return rtrim((string) $cfg['site_url'], '/') . $trail; // unknown page on our site -> home page
        }
        if ($host === 'wa.me') {
            return (string) $cfg['whatsapp_url'] . $trail;
        }
        return ''; // never show links we do not control
    }, $reply) ?? $reply;

    // Phone numbers (Nigerian formats)
    $officialDigits = preg_replace('/\D/', '', (string) $cfg['whatsapp_number']) ?? '';
    $reply = preg_replace_callback('/(?<![\d\/])(?:\+?234[\s-]?|0)[789][01]\d[\s-]?\d{3}[\s-]?\d{4}(?!\d)/', static function (array $m) use ($officialDigits, $cfg): string {
        $d = preg_replace('/\D/', '', $m[0]) ?? '';
        if ($d !== '' && $d[0] === '0') {
            $d = '234' . substr($d, 1);
        }
        return $d === $officialDigits ? $m[0] : (string) $cfg['whatsapp_number'];
    }, $reply) ?? $reply;

    // E-mail addresses: only the official support address may appear.
    $reply = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', (string) $cfg['support_email'], $reply) ?? $reply;

    $reply = trim(preg_replace('/[ \t]{2,}/', ' ', $reply) ?? $reply);
    $reply = trim(preg_replace("/\n{3,}/", "\n\n", $reply) ?? $reply);

    // Password / login rule: the recovery link comes FIRST.
    $resetUrl = (string) $cfg['links']['password_reset'];
    if (eva_wants_password_help($lastUserText) && stripos($reply, 'forgot-password') === false) {
        $reply = 'You can reset your password here: ' . $resetUrl . "\n\n" . $reply;
    }

    // Support contacts are shown ONLY when Eva cannot answer: the model asked for it ([[SUPPORT]]), the visitor
    // asked for a person, the visitor says the steps did not work, or the reply already points to WhatsApp.
    if (!$handoff) {
        $handoff = eva_wants_human($lastUserText)
            || eva_steps_failed($lastUserText)
            || eva_reply_mentions_whatsapp($reply, $cfg)
            || stripos($reply, 'whatsapp') !== false;
    }
    if ($handoff && !eva_reply_mentions_whatsapp($reply, $cfg)) {
        $reply .= "\n\nFor further help, you can reach the Crypto Evangelist Hub support team on WhatsApp: " . $cfg['whatsapp_number'] . ' (' . $cfg['whatsapp_url'] . ') or by email at ' . $cfg['support_email'] . '.';
    }

    return $reply;
}

/**
 * Buttons shown under the reply.
 *
 * @return array<int, array{type:string,label:string,url:string}>
 */
function eva_build_actions(string $lastUserText, string $reply, array $cfg): array
{
    $actions = [];
    if (eva_wants_password_help($lastUserText) || stripos($reply, 'forgot-password') !== false) {
        $actions[] = ['type' => 'reset', 'label' => 'Reset my password', 'url' => (string) $cfg['links']['password_reset']];
    }
    if (eva_reply_mentions_whatsapp($reply, $cfg)) {
        $actions[] = ['type' => 'whatsapp', 'label' => 'Chat on WhatsApp', 'url' => (string) $cfg['whatsapp_url']];
    }
    return $actions;
}
