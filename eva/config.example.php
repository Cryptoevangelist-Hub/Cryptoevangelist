<?php
/**
 * Eva - example configuration (Crypto Evangelist Hub).
 *
 * 1. Copy this file to ONE of:
 *      /home/master/applications/YOUR_APP_FOLDER/eva-config.php   (best: above public_html), or
 *      /path/to/public_html/eva/config.local.php
 * 2. Fill in the values below. Only the settings you want to change are needed.
 * 3. NEVER commit the filled-in copy to Git and never put these values in JavaScript.
 *
 * Environment variables (GROQ_API_KEY, GROQ_MODEL, EVA_DB_HOST, EVA_DB_NAME,
 * EVA_DB_USER, EVA_DB_PASS, EVA_ALLOWED_ORIGINS ...) override this file if your
 * host lets you set them.
 */
return [
    // ---- Groq ----
    'groq_api_key'    => 'PASTE_YOUR_GROQ_API_KEY_HERE',   // from https://console.groq.com/keys
    'groq_model'      => 'llama-3.3-70b-versatile',        // change here when Groq retires/adds models; no code edits needed
    'groq_max_tokens' => 450,                              // use ~1500 for reasoning models such as openai/gpt-oss-120b
    'groq_timeout'    => 25,                               // keep below the widget timeout (35 s)

    // ---- Database (Cloudways: Application Management > Access Details) ----
    'db_host' => 'localhost',
    'db_name' => 'PASTE_DATABASE_NAME_HERE',
    'db_user' => 'PASTE_DATABASE_USERNAME_HERE',
    'db_pass' => 'PASTE_DATABASE_PASSWORD_HERE',

    // ---- Which websites may call the chat endpoint ----
    'allowed_origins' => [
        'https://cryptoevangelist.ai',
        'https://www.cryptoevangelist.ai',
    ],

    // ---- REQUIRED: the real support WhatsApp number (not stated in the knowledge base) ----
    'whatsapp_number' => '+234 811 055 4568',
    'whatsapp_url'    => 'https://wa.me/2348110554568',     // wa.me/<country code + number, digits only>

    // ---- Abuse protection (per visitor IP) ----
    'rate_per_minute'  => 12,
    'rate_per_hour'    => 60,
    'rate_per_day'     => 200,
    'global_daily_cap' => 3000,        // total chats/day for the whole site (protects your Groq quota)
    'rate_salt'        => 'type-any-long-random-text-here',

    // Set true ONLY if cryptoevangelist.ai is proxied through Cloudflare (or another proxy that sets CF-Connecting-IP):
    'trust_cf_connecting_ip' => false,
];
