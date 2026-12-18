<?php
/**
 * Eva - test page.
 * Open https://cryptoevangelist.ai/eva/ after installing to check the widget end-to-end.
 * You may delete this file in production; the widget works without it.
 */
declare(strict_types=1);

header('X-Robots-Tag: noindex, nofollow');
$base     = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/eva/index.php')), '/');
$endpoint = $base . '/chat.php';
$asset    = $base . '/assets/chat.js?v=1';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Eva test page | Crypto Evangelist Hub</title>
<style>
  body { margin: 0; font: 16px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #1b2733; background: #f6f8fa; }
  main { max-width: 720px; margin: 0 auto; padding: 40px 20px 120px; }
  h1 { font-size: 26px; margin: 0 0 8px; color: #14283c; }
  code, pre { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 13.5px; }
  pre { background: #14283c; color: #e8eef4; padding: 16px; border-radius: 10px; overflow-x: auto; }
  button { font: inherit; padding: 10px 16px; border-radius: 8px; border: 1.5px solid #14283c; background: #fff; color: #14283c; cursor: pointer; }
</style>
</head>
<body>
<main>
  <h1>Eva test page</h1>
  <p>This page only exists to check that the Eva chat widget works on your server. Use the "Ask Eva" button at the bottom-right of the screen, or:</p>
  <p><button type="button" onclick="window.RPEva && window.RPEva.open()">Open Eva</button></p>
  <p>To add Eva to any page of the Crypto Evangelist Hub website, paste this before the closing <code>&lt;/body&gt;</code> tag:</p>
<pre>&lt;script&gt;
  window.RP_CHAT_ENDPOINT = "https://cryptoevangelist.ai/eva/chat.php";
&lt;/script&gt;
&lt;script src="https://cryptoevangelist.ai/eva/assets/chat.js?v=1" defer&gt;&lt;/script&gt;</pre>
</main>

<script>window.RP_CHAT_ENDPOINT = <?= json_encode($endpoint, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= htmlspecialchars($asset, ENT_QUOTES, 'UTF-8') ?>" defer></script>
</body>
</html>
