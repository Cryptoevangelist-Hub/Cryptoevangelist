<?php
/**
 * Eva - administrator area (PLACEHOLDER).
 *
 * The chatbot does not depend on this folder. Until a real, authenticated dashboard is built,
 * this file refuses every request, and admin/.htaccess also blocks direct web access.
 *
 * When you build the dashboard (add / edit / delete / activate / deactivate rows in
 * knowledge_base, courses and faqs), it must:
 *   - require a login (password_hash + session, with CSRF tokens on every form),
 *   - use a SEPARATE database user that has INSERT/UPDATE/DELETE (the chat endpoint only needs SELECT),
 *   - only be reachable over HTTPS and ideally restricted by IP or HTTP Basic Auth in cPanel,
 *   - keep using PDO prepared statements (see includes/database.php).
 * The `status` ('active' / 'inactive') and `is_pinned` columns already support activation and pinning.
 */
declare(strict_types=1);

http_response_code(403);
header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
echo "Forbidden.\n";
