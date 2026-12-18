<?php
ob_start();
session_start();
require_once '../db.php';

// Dates are filtered in West Africa Time unless db.php already chose a timezone.
if (date_default_timezone_get() === 'UTC') {
    date_default_timezone_set('Africa/Lagos');
}

// Admin page: never cache, never frame.
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, max-age=0');

const CP_STATUSES = ['all', 'active', 'expired', 'exhausted', 'disabled'];
const CP_RANGES   = ['all', 'today', 'yesterday', '7d', '30d', 'this_month', 'last_month', 'this_year', 'custom'];
const CP_BASIS    = ['created', 'expires'];
const CP_PER_PAGE = [10, 20, 50, 100];
const CP_ACTIONS  = ['create', 'update', 'toggle', 'delete'];
const CP_SORTS    = [
    'newest' => 'c.created_at DESC, c.id DESC',
    'usage'  => 'c.redemptions_count DESC, c.id DESC',
    'expiry' => '(c.expires_at IS NULL) ASC, c.expires_at ASC, c.id DESC',
    'code'   => 'c.code ASC',
];

// -------------------------------------------------------------
// HELPERS
// -------------------------------------------------------------
function is_ajax(): bool
{
    return isset($_GET['ajax'])
        || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
}

function json_out(array $data, int $code = 200): void
{
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}

function fail(string $message, int $code = 422): void
{
    json_out(['ok' => false, 'type' => 'danger', 'message' => $message], $code);
}

/** Run a prepared write statement. Throws on failure (exception code = MySQL errno). */
function db_exec(mysqli $conn, string $sql, string $types = '', array $params = []): int
{
    $st = $conn->prepare($sql);
    if (!$st) { throw new RuntimeException($conn->error, $conn->errno); }
    if ($types !== '') { $st->bind_param($types, ...$params); }
    if (!$st->execute()) {
        $err = $st->error;
        $no  = $st->errno;
        $st->close();
        throw new RuntimeException($err, $no);
    }
    $n = $st->affected_rows;
    $st->close();
    return (int)$n;
}

/** Run a prepared SELECT and return all rows. Throws on failure. */
function db_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $st = $conn->prepare($sql);
    if (!$st) { throw new RuntimeException($conn->error, $conn->errno); }
    if ($types !== '') { $st->bind_param($types, ...$params); }
    if (!$st->execute()) {
        $err = $st->error;
        $no  = $st->errno;
        $st->close();
        throw new RuntimeException($err, $no);
    }
    $res  = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}

function str_param(array $src, string $key, string $default = ''): string
{
    $v = $src[$key] ?? $default;
    return is_string($v) ? $v : $default;
}

function valid_date(string $s): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : '';
}

function fmt_date(?string $s, string $format = 'j M Y'): string
{
    $ts = $s ? strtotime($s) : false;
    return $ts ? date($format, $ts) : '';
}

function currency_symbol(mysqli $conn): string
{
    $rows = db_rows($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
    $s = trim((string)($rows[0]['setting_value'] ?? ''));
    return $s === '' ? '₦' : $s;
}

function read_filters(array $src): array
{
    $status = str_param($src, 'status', 'all');
    if (!in_array($status, CP_STATUSES, true)) { $status = 'all'; }

    $range = str_param($src, 'range', 'all');
    if (!in_array($range, CP_RANGES, true)) { $range = 'all'; }

    $basis = str_param($src, 'basis', 'created');
    if (!in_array($basis, CP_BASIS, true)) { $basis = 'created'; }

    $sort = str_param($src, 'sort', 'newest');
    if (!isset(CP_SORTS[$sort])) { $sort = 'newest'; }

    $from = $to = '';
    if ($range === 'custom') {
        $from = valid_date(str_param($src, 'from'));
        $to   = valid_date(str_param($src, 'to'));
        if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }
    }

    $per_page = (int)str_param($src, 'per_page', '20');
    if (!in_array($per_page, CP_PER_PAGE, true)) { $per_page = 20; }

    return [
        'search'   => mb_substr(trim(str_param($src, 'search')), 0, 64),
        'status'   => $status,
        'range'    => $range,
        'from'     => $from,
        'to'       => $to,
        'basis'    => $basis,
        'sort'     => $sort,
        'per_page' => $per_page,
        'page'     => max(1, (int)str_param($src, 'page', '1')),
    ];
}

/** Returns [start, end) as 'Y-m-d H:i:s' strings (or null for open ended). */
function resolve_date_range(array $f): array
{
    $tz    = new DateTimeZone(date_default_timezone_get());
    $today = new DateTimeImmutable('today', $tz);
    $start = $end = null;

    switch ($f['range']) {
        case 'today':      $start = $today; $end = $today->modify('+1 day'); break;
        case 'yesterday':  $start = $today->modify('-1 day'); $end = $today; break;
        case '7d':         $start = $today->modify('-6 days'); $end = $today->modify('+1 day'); break;
        case '30d':        $start = $today->modify('-29 days'); $end = $today->modify('+1 day'); break;
        case 'this_month': $start = $today->modify('first day of this month'); $end = $start->modify('+1 month'); break;
        case 'last_month': $end = $today->modify('first day of this month'); $start = $end->modify('-1 month'); break;
        case 'this_year':  $start = new DateTimeImmutable($today->format('Y') . '-01-01 00:00:00', $tz); $end = $start->modify('+1 year'); break;
        case 'custom':
            if ($f['from'] !== '') { $start = new DateTimeImmutable($f['from'] . ' 00:00:00', $tz); }
            if ($f['to'] !== '')   { $end = (new DateTimeImmutable($f['to'] . ' 00:00:00', $tz))->modify('+1 day'); }
            break;
    }

    return [$start ? $start->format('Y-m-d H:i:s') : null, $end ? $end->format('Y-m-d H:i:s') : null];
}

/**
 * WHERE clause. $full=false gives only the date part (used by KPI cards).
 * Status rules mirror the badge priority: Expired > Exhausted > Disabled > Active.
 * Returns [sql, types, params].
 */
function build_where(array $f, string $now, bool $full): array
{
    $w = ['1=1'];
    $params = [];
    $types = '';

    $col = ($f['basis'] === 'expires') ? 'c.expires_at' : 'c.created_at';
    [$start, $end] = resolve_date_range($f);
    if ($start !== null) { $w[] = "$col >= ?"; $params[] = $start; $types .= 's'; }
    if ($end !== null)   { $w[] = "$col < ?";  $params[] = $end;   $types .= 's'; }

    if ($full) {
        $exhausted   = '(c.max_redemptions > 0 AND c.redemptions_count >= c.max_redemptions)';
        $not_expired = '(c.expires_at IS NULL OR c.expires_at >= ?)';

        switch ($f['status']) {
            case 'active':
                $w[] = "c.is_active = 1 AND $not_expired AND NOT $exhausted";
                $params[] = $now; $types .= 's';
                break;
            case 'expired':
                $w[] = '(c.expires_at IS NOT NULL AND c.expires_at < ?)';
                $params[] = $now; $types .= 's';
                break;
            case 'exhausted':
                $w[] = "$not_expired AND $exhausted";
                $params[] = $now; $types .= 's';
                break;
            case 'disabled':
                $w[] = "c.is_active = 0 AND $not_expired AND NOT $exhausted";
                $params[] = $now; $types .= 's';
                break;
        }

        if ($f['search'] !== '') {
            $w[] = 'c.code LIKE ?';
            $params[] = '%' . addcslashes($f['search'], '%_\\') . '%';
            $types .= 's';
        }
    }

    return [implode(' AND ', $w), $types, $params];
}

function coupon_status(array $r, string $now): array
{
    $expired   = !empty($r['expires_at']) && (string)$r['expires_at'] < $now;
    $max       = (int)$r['max_redemptions'];
    $exhausted = $max > 0 && (int)$r['redemptions_count'] >= $max;

    if ($expired)                 { return ['expired', 'Expired']; }
    if ($exhausted)               { return ['exhausted', 'Exhausted']; }
    if ((int)$r['is_active'] !== 1) { return ['disabled', 'Disabled']; }
    return ['active', 'Active'];
}

function build_payload(mysqli $conn, array $f): array
{
    $now    = date('Y-m-d H:i:s');
    $symbol = currency_symbol($conn);

    // KPI cards follow the selected date range
    [$kw, $kt, $kp] = build_where($f, $now, false);
    $k = db_rows($conn, "
        SELECT COALESCE(SUM(c.is_active = 1
                    AND (c.expires_at IS NULL OR c.expires_at >= ?)
                    AND (c.max_redemptions = 0 OR c.redemptions_count < c.max_redemptions)), 0) AS active,
               COALESCE(SUM(c.redemptions_count), 0) AS redemptions
        FROM coupons c WHERE $kw", 's' . $kt, array_merge([$now], $kp))[0] ?? [];

    // Attributed sales: all-time uses every coupon code on a paid order (as before);
    // with a date filter it counts paid orders that used the coupons in that filtered set.
    $sales = 0.0;
    try {
        if ($f['range'] === 'all') {
            $sales = (float)(db_rows($conn, "SELECT COALESCE(SUM(net_amount), 0) AS s FROM orders WHERE payment_status = 'Paid' AND coupon_code IS NOT NULL AND coupon_code != ''")[0]['s'] ?? 0);
        } else {
            $sales = (float)(db_rows($conn, "
                SELECT COALESCE(SUM(o.net_amount), 0) AS s
                FROM orders o JOIN coupons c ON o.coupon_code = c.code
                WHERE o.payment_status = 'Paid' AND $kw", $kt, $kp)[0]['s'] ?? 0);
        }
    } catch (Throwable $e) {
        error_log('[coupons admin] sales KPI failed: ' . $e->getMessage());
    }

    [$where, $types, $params] = build_where($f, $now, true);

    $total = (int)(db_rows($conn, "SELECT COUNT(*) AS total FROM coupons c WHERE $where", $types, $params)[0]['total'] ?? 0);

    $per    = $f['per_page'];
    $pages  = max(1, (int)ceil($total / $per));
    $page   = min($f['page'], $pages);
    $offset = ($page - 1) * $per;

    $rows = db_rows($conn, "
        SELECT c.*,
               CASE
                   WHEN c.applicable_to = 'book' AND c.item_id IS NOT NULL THEN b.title
                   WHEN c.applicable_to = 'course' AND c.item_id IS NOT NULL THEN crs.title
                   ELSE NULL
               END AS item_title
        FROM coupons c
        LEFT JOIN books b ON (c.applicable_to = 'book' AND c.item_id = b.id)
        LEFT JOIN courses crs ON (c.applicable_to = 'course' AND c.item_id = crs.id)
        WHERE $where
        ORDER BY " . CP_SORTS[$f['sort']] . '
        LIMIT ? OFFSET ?', $types . 'ii', array_merge($params, [$per, $offset]));

    $coupons = [];
    foreach ($rows as $r) {
        [$status, $status_label] = coupon_status($r, $now);
        $max  = (int)$r['max_redemptions'];
        $used = (int)$r['redemptions_count'];

        $coupons[] = [
            'id'          => (int)$r['id'],
            'code'        => (string)$r['code'],
            'expires'     => !empty($r['expires_at']) ? 'Expires ' . fmt_date($r['expires_at']) : 'No expiration date',
            'created'     => fmt_date($r['created_at'] ?? null),
            'discount'    => $r['discount_type'] === 'percentage'
                                ? (string)(float)$r['discount_value'] . '%'
                                : $symbol . number_format((float)$r['discount_value'], 0),
            'applies'     => ($r['applicable_to'] === 'all')
                                ? 'All products'
                                : (!empty($r['item_title'])
                                    ? ucfirst((string)$r['applicable_to']) . ': ' . $r['item_title']
                                    : ($r['applicable_to'] === 'book' ? 'All books / guides' : 'All courses')),
            'usage'       => $used . '/' . ($max > 0 ? $max : '∞'),
            'pct'         => $max > 0 ? min(100, (int)round($used / $max * 100)) : null,
            'status'      => $status,
            'status_text' => $status_label,
            'is_active'       => (int)$r['is_active'] === 1,
            'once'            => !empty($r['once_per_user']),
            'discount_type'   => (string)$r['discount_type'],
            'discount_value'  => (float)$r['discount_value'],
            'applicable_to'   => (string)$r['applicable_to'],
            'item_id'         => $r['item_id'] !== null ? (int)$r['item_id'] : null,
            'max_redemptions' => $max,
            'expires_raw'     => !empty($r['expires_at']) ? date('Y-m-d', strtotime($r['expires_at'])) : '',
        ];
    }

    return [
        'coupons'    => $coupons,
        'currency'   => $symbol,
        'kpis'       => [
            'active'      => (int)($k['active'] ?? 0),
            'redemptions' => (int)($k['redemptions'] ?? 0),
            'sales'       => $symbol . number_format($sales, 0),
        ],
        'pagination' => [
            'page'     => $page,
            'pages'    => $pages,
            'total'    => $total,
            'per_page' => $per,
            'from'     => $total ? $offset + 1 : 0,
            'to'       => $total ? $offset + count($coupons) : 0,
        ],
        'filters'    => array_merge($f, ['page' => $page]),
    ];
}

// -------------------------------------------------------------
// 1. SECURITY CHECK (Admin only)
// -------------------------------------------------------------
$is_post = ($_SERVER['REQUEST_METHOD'] === 'POST');

if (empty($_SESSION['user_id'])) {
    if ($is_post || is_ajax()) {
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Your session has expired. Please log in again.', 'redirect' => '../login.php'], 401);
    }
    header('Location: ../login.php');
    exit;
}

$admin_id = (int)$_SESSION['user_id'];
$u_stmt = $conn->prepare('SELECT role FROM users WHERE id = ?');
$u_stmt->bind_param('i', $admin_id);
$u_stmt->execute();
$role_data = $u_stmt->get_result()->fetch_assoc();
$u_stmt->close();

if (!$role_data || $role_data['role'] !== 'Admin') {
    if ($is_post || is_ajax()) {
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Access denied.'], 403);
    }
    http_response_code(403);
    die('Access Denied: Super Admin permissions required.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// -------------------------------------------------------------
// 2. ACTIONS (CREATE, TOGGLE, DELETE) - AJAX POST, CSRF protected
// -------------------------------------------------------------
if ($is_post) {
    if (!hash_equals($csrf_token, str_param($_POST, 'csrf_token'))) {
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Security token expired. Please refresh the page and try again.'], 419);
    }

    $action = str_param($_POST, 'action');
    if (!in_array($action, CP_ACTIONS, true)) {
        fail('Invalid request.', 400);
    }

    try {
        // A. Create or Update coupon
        if ($action === 'create' || $action === 'update') {
            $edit_id = ($action === 'update') ? (int)str_param($_POST, 'coupon_id', '0') : 0;
            $prev_row = null;
            if ($action === 'update') {
                if ($edit_id < 1) { fail('Invalid coupon.', 400); }
                $prev_row = db_rows($conn, 'SELECT id, expires_at FROM coupons WHERE id = ? LIMIT 1', 'i', [$edit_id])[0] ?? null;
                if (!$prev_row) { fail('Coupon not found. It may have been deleted.', 404); }
            }

            $code = strtoupper(trim(str_param($_POST, 'code')));
            if (!preg_match('/^[A-Z0-9_-]{2,32}$/', $code)) {
                fail('Use 2 to 32 characters for the code: letters, numbers, dashes or underscores.');
            }

            $type = str_param($_POST, 'discount_type');
            if (!in_array($type, ['percentage', 'fixed'], true)) { $type = 'percentage'; }

            $raw_value = str_param($_POST, 'discount_value');
            $value = is_numeric($raw_value) ? round((float)$raw_value, 2) : 0.0;
            if ($value <= 0) {
                fail('Enter a discount value greater than 0.');
            }
            if ($type === 'percentage' && $value > 100) {
                fail('A percentage discount cannot be more than 100%.');
            }
            if ($value > 1000000000) {
                fail('That discount value is too large.');
            }

            $applicable = str_param($_POST, 'applicable_to');
            if (!in_array($applicable, ['all', 'book', 'course'], true)) { $applicable = 'all'; }

            $item_id = null;
            if ($applicable !== 'all') {
                $raw_item = (int)str_param($_POST, 'item_id', '0');
                if ($raw_item > 0) {
                    $tbl = ($applicable === 'book') ? 'books' : 'courses';
                    if (!db_rows($conn, "SELECT id FROM $tbl WHERE id = ? LIMIT 1", 'i', [$raw_item])) {
                        fail("The selected $applicable could not be found.");
                    }
                    $item_id = $raw_item;
                }
            }

            $max_use = max(0, min(1000000, (int)str_param($_POST, 'max_redemptions', '0'))); // 0 = unlimited
            $once    = isset($_POST['once_per_user']) ? 1 : 0;

            $expires_at = null;
            $raw_date = trim(str_param($_POST, 'expires_at'));
            if ($raw_date !== '') {
                $d = valid_date($raw_date);
                if ($d === '') { fail('Enter a valid expiry date.'); }
                $prev_date = !empty($prev_row['expires_at']) ? substr((string)$prev_row['expires_at'], 0, 10) : '';
                if ($d < date('Y-m-d') && $d !== $prev_date) {
                    fail('The expiry date cannot be in the past.');
                }
                $expires_at = $d . ' 23:59:59';
            }

            $dup_sql    = ($action === 'update') ? 'SELECT id FROM coupons WHERE code = ? AND id != ? LIMIT 1' : 'SELECT id FROM coupons WHERE code = ? LIMIT 1';
            $dup_types  = ($action === 'update') ? 'si' : 's';
            $dup_params = ($action === 'update') ? [$code, $edit_id] : [$code];
            if (db_rows($conn, $dup_sql, $dup_types, $dup_params)) {
                fail("A coupon with code $code already exists.", 409);
            }

            try {
                if ($action === 'create') {
                    db_exec($conn,
                        'INSERT INTO coupons (code, discount_type, discount_value, applicable_to, item_id, max_redemptions, once_per_user, expires_at, is_active, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())',
                        'ssdsiiis', [$code, $type, $value, $applicable, $item_id, $max_use, $once, $expires_at]);
                    json_out(['ok' => true, 'type' => 'success', 'message' => "Coupon $code created successfully."]);
                } else {
                    db_exec($conn,
                        'UPDATE coupons SET code = ?, discount_type = ?, discount_value = ?, applicable_to = ?, item_id = ?, max_redemptions = ?, once_per_user = ?, expires_at = ? WHERE id = ?',
                        'ssdsiiisi', [$code, $type, $value, $applicable, $item_id, $max_use, $once, $expires_at, $edit_id]);
                    json_out(['ok' => true, 'type' => 'success', 'message' => "Coupon $code updated successfully."]);
                }
            } catch (RuntimeException $e) {
                if ((int)$e->getCode() === 1062) {
                    fail("A coupon with code $code already exists.", 409);
                }
                throw $e;
            }
        }

        $cid = (int)str_param($_POST, 'coupon_id', '0');
        if ($cid < 1) { fail('Invalid coupon.', 400); }

        $existing = db_rows($conn, 'SELECT code FROM coupons WHERE id = ? LIMIT 1', 'i', [$cid])[0] ?? null;
        if (!$existing) { fail('Coupon not found. It may have been deleted already.', 404); }
        $code = (string)$existing['code'];

        // B. Toggle active state
        if ($action === 'toggle') {
            $new_state = (str_param($_POST, 'new_state') === '1') ? 1 : 0;
            db_exec($conn, 'UPDATE coupons SET is_active = ? WHERE id = ?', 'ii', [$new_state, $cid]);
            json_out(['ok' => true, 'type' => 'success', 'message' => "Coupon $code " . ($new_state ? 'activated.' : 'deactivated.')]);
        }

        // C. Delete
        if ($action === 'delete') {
            db_exec($conn, 'DELETE FROM coupons WHERE id = ?', 'i', [$cid]);
            json_out(['ok' => true, 'type' => 'warning', 'message' => "Coupon $code deleted successfully."]);
        }
    } catch (Throwable $e) {
        error_log('[coupons admin] ' . $action . ' failed: ' . $e->getMessage());
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Something went wrong. No changes were saved.'], 500);
    }
}

// -------------------------------------------------------------
// 3. DATA (JSON for AJAX, embedded for first paint)
// -------------------------------------------------------------
$filters = read_filters($_GET);

try {
    $payload = build_payload($conn, $filters);
} catch (Throwable $e) {
    error_log('[coupons admin] list failed: ' . $e->getMessage());
    if (is_ajax()) {
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Could not load coupons.'], 500);
    }
    http_response_code(500);
    die('Could not load coupons.');
}

if (is_ajax()) {
    json_out($payload);
}

// Catalog items for the specific Book / Course dropdown in the Create modal
$catalog_items = ['book' => [], 'course' => []];
try {
    foreach (db_rows($conn, "SELECT id, title, status FROM books WHERE status != 'Disabled' ORDER BY title ASC") as $b) {
        $catalog_items['book'][] = [
            'id'    => (int)$b['id'],
            'title' => (string)$b['title'] . ($b['status'] !== 'Active' ? ' (' . $b['status'] . ')' : ''),
        ];
    }
    foreach (db_rows($conn, "SELECT id, title, status FROM courses WHERE status != 'Disabled' ORDER BY title ASC") as $crs) {
        $catalog_items['course'][] = [
            'id'    => (int)$crs['id'],
            'title' => (string)$crs['title'] . ($crs['status'] !== 'Active' ? ' (' . $crs['status'] . ')' : ''),
        ];
    }
} catch (Throwable $e) {
    error_log('[coupons admin] catalog fetch failed: ' . $e->getMessage());
}

$json_flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Coupons Management - CEH Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="robots" content="noindex,nofollow">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">

    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">

    <!-- Night Mode -->
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>

    <style>
        :root {
            --om-card: #ffffff;
            --om-soft: #f6f7f9;
            --om-hover: #fafbfc;
            --om-line: #e6e8ec;
            --om-text: #111827;
            --om-muted: #6b7280;
            --om-faint: #9ca3af;
            --om-ink: #111827;
            --om-ink-text: #ffffff;
            --om-accent: #0f766e;
            --om-accent-soft: #e6f4f1;
            --om-green: #15803d;   --om-green-bg: #e7f6ec;
            --om-amber: #a16207;   --om-amber-bg: #fdf3d7;
            --om-red: #b91c1c;     --om-red-bg: #fde8e8;
            --om-slate: #475569;   --om-slate-bg: #eceff3;
            --om-blue: #1d4ed8;    --om-blue-bg: #e5edff;
            --om-shadow: 0 1px 2px rgba(17, 24, 39, .04);
            --om-pop: 0 24px 60px rgba(17, 24, 39, .22);
        }
        html.night-mode {
            --om-card: #1b2434;
            --om-soft: #111a29;
            --om-hover: #1f2a3c;
            --om-line: #2c384c;
            --om-text: #f1f5f9;
            --om-muted: #94a3b8;
            --om-faint: #64748b;
            --om-ink: #f1f5f9;
            --om-ink-text: #0f172a;
            --om-accent: #2dd4bf;
            --om-accent-soft: rgba(45, 212, 191, .12);
            --om-green: #4ade80;   --om-green-bg: rgba(74, 222, 128, .12);
            --om-amber: #facc15;   --om-amber-bg: rgba(250, 204, 21, .12);
            --om-red: #f87171;     --om-red-bg: rgba(248, 113, 113, .13);
            --om-slate: #cbd5e1;   --om-slate-bg: rgba(148, 163, 184, .15);
            --om-blue: #93c5fd;    --om-blue-bg: rgba(147, 197, 253, .13);
            --om-shadow: none;
        }
        html.night-mode body { background-color: #0f172a !important; color: #f1f5f9 !important; }
        html.night-mode .om-page input, html.night-mode .om-page select,
        html.night-mode .om-modal input, html.night-mode .om-modal select { color-scheme: dark; }

        .om-page [hidden], .om-modal[hidden] { display: none !important; }
        .om-modal [hidden] { display: none !important; }
        .om-page, .om-modal, .om-toasts { font-feature-settings: "tnum" 1, "cv11" 1; }
        .om-page *, .om-modal * { box-sizing: border-box; }
        .om-page button, .om-modal button { font-family: inherit; cursor: pointer; }
        .om-page button:focus-visible, .om-modal button:focus-visible, .om-page a:focus-visible,
        .om-page input:focus-visible, .om-page select:focus-visible { outline: 2px solid var(--om-accent); outline-offset: 2px; }

        /* Header */
        .om-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 24px; }
        .om-title { display: flex; align-items: center; gap: 10px; }
        .om-title h1 { margin: 0; font-size: 1.625rem; line-height: 1.2; font-weight: 700; letter-spacing: -.02em; color: var(--om-text); }
        .om-tag { font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 999px; background: var(--om-accent-soft); color: var(--om-accent); }
        .om-sub-head { margin: 6px 0 0; font-size: 14px; color: var(--om-muted); }

        /* Buttons */
        .om-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; height: 40px; padding: 0 16px; border-radius: 10px; font-size: 13px; font-weight: 600; border: 1px solid var(--om-line); background: var(--om-card); color: var(--om-text); transition: background .15s, opacity .15s; text-decoration: none; white-space: nowrap; }
        .om-btn:hover { background: var(--om-soft); text-decoration: none; color: var(--om-text); }
        .om-btn ion-icon { font-size: 16px; }
        .om-btn-primary { background: var(--om-ink); border-color: var(--om-ink); color: var(--om-ink-text); }
        .om-btn-primary:hover { background: var(--om-ink); color: var(--om-ink-text); opacity: .88; }
        .om-btn-danger { background: #dc2626; border-color: #dc2626; color: #fff; }
        .om-btn-danger:hover { background: #b91c1c; color: #fff; }
        .om-btn:disabled { opacity: .5; cursor: not-allowed; }
        .om-btn-sm { height: 32px; padding: 0 12px; font-size: 12px; border-radius: 8px; }
        .om-btn-sm.is-danger { color: var(--om-red); }
        .om-btn-sm.is-danger:hover { background: var(--om-red-bg); color: var(--om-red); }

        /* KPI cards */
        .om-kpis { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-bottom: 20px; }
        @media (max-width: 640px) { .om-kpis { grid-template-columns: 1fr; } }
        .om-kpi { background: var(--om-card); border: 1px solid var(--om-line); border-radius: 14px; padding: 16px 18px; box-shadow: var(--om-shadow); min-width: 0; }
        .om-kpi-label { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--om-muted); font-weight: 500; }
        .om-kpi-icon { width: 26px; height: 26px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; font-size: 15px; flex: none; }
        .om-kpi-value { margin-top: 10px; font-size: 1.625rem; line-height: 1.1; font-weight: 700; letter-spacing: -.02em; color: var(--om-text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .i-green { background: var(--om-green-bg); color: var(--om-green); }
        .i-blue  { background: var(--om-blue-bg);  color: var(--om-blue); }
        .i-teal  { background: var(--om-accent-soft); color: var(--om-accent); }

        .om-card { background: var(--om-card); border: 1px solid var(--om-line); border-radius: 16px; box-shadow: var(--om-shadow); }

        /* Toolbar */
        .om-toolbar { padding: 14px; margin-bottom: 16px; display: flex; flex-direction: column; gap: 12px; }
        .om-toolbar-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
        .om-search { position: relative; flex: 1 1 260px; min-width: 200px; }
        .om-search ion-icon { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: var(--om-faint); font-size: 17px; pointer-events: none; }
        .om-input, .om-select { height: 40px; border: 1px solid var(--om-line); border-radius: 10px; background: var(--om-card); color: var(--om-text); font-size: 13px; padding: 0 12px; outline: none; transition: border-color .15s, box-shadow .15s; width: auto; }
        .om-input:focus, .om-select:focus { border-color: var(--om-accent); box-shadow: 0 0 0 3px var(--om-accent-soft); }
        .om-search .om-input { width: 100%; padding-left: 38px; }
        .om-select { padding-right: 28px; }
        .om-custom { display: flex; align-items: center; gap: 8px; color: var(--om-muted); font-size: 13px; }
        .om-tabs { display: flex; flex-wrap: wrap; gap: 6px; }
        .om-tab { height: 32px; padding: 0 14px; border-radius: 999px; border: 1px solid transparent; background: transparent; color: var(--om-muted); font-size: 13px; font-weight: 600; transition: background .15s, color .15s; }
        .om-tab:hover { background: var(--om-soft); color: var(--om-text); }
        .om-tab.is-active { background: var(--om-ink); color: var(--om-ink-text); }

        /* Table */
        .om-table-card { position: relative; overflow: hidden; }
        .om-progress { position: absolute; top: 0; left: 0; right: 0; height: 2px; overflow: hidden; opacity: 0; transition: opacity .15s; z-index: 2; }
        .om-progress::after { content: ""; position: absolute; inset: 0; width: 35%; background: var(--om-accent); animation: om-slide 1s ease-in-out infinite; }
        .is-loading .om-progress { opacity: 1; }
        .is-loading .om-table tbody { opacity: .45; pointer-events: none; }
        @keyframes om-slide { from { transform: translateX(-100%); } to { transform: translateX(300%); } }
        .om-table-wrap { overflow-x: auto; }
        .om-table { width: 100%; border-collapse: collapse; text-align: left; }
        .om-table th { padding: 12px 20px; font-size: 12px; font-weight: 600; color: var(--om-muted); background: var(--om-soft); border-bottom: 1px solid var(--om-line); white-space: nowrap; }
        .om-table td { padding: 14px 20px; border-bottom: 1px solid var(--om-line); font-size: 13px; vertical-align: middle; color: var(--om-text); }
        .om-table tbody tr { transition: background .12s; }
        .om-table tbody tr:hover { background: var(--om-hover); }
        .om-table tbody tr:last-child td { border-bottom: 0; }
        .om-code-row { display: flex; align-items: center; gap: 6px; }
        .om-code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-weight: 700; font-size: 14px; }
        .om-copy { width: 26px; height: 26px; border-radius: 7px; border: 0; background: transparent; color: var(--om-faint); font-size: 15px; display: inline-flex; align-items: center; justify-content: center; }
        .om-copy:hover { background: var(--om-soft); color: var(--om-text); }
        .om-meta { color: var(--om-faint); font-size: 12px; margin-top: 2px; }
        .om-amount { font-weight: 700; font-size: 14px; }
        .om-right { text-align: right !important; }
        .om-bar { width: 96px; height: 5px; border-radius: 999px; background: var(--om-slate-bg); overflow: hidden; margin-top: 6px; }
        .om-bar > span { display: block; height: 100%; background: var(--om-accent); border-radius: 999px; }
        .om-actions-cell { display: flex; justify-content: flex-end; gap: 6px; }
        @media (max-width: 760px) { .om-hide-sm { display: none; } .om-table td, .om-table th { padding: 12px 14px; } }

        .om-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .om-pill::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
        .s-active { background: var(--om-green-bg); color: var(--om-green); }
        .s-exhausted { background: var(--om-amber-bg); color: var(--om-amber); }
        .s-disabled { background: var(--om-red-bg); color: var(--om-red); }
        .s-expired { background: var(--om-slate-bg); color: var(--om-slate); }

        .om-empty { padding: 56px 20px; text-align: center; color: var(--om-muted); }
        .om-empty ion-icon { font-size: 34px; color: var(--om-faint); }
        .om-empty p { margin: 8px 0 0; font-weight: 500; }

        /* Footer / pagination */
        .om-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 20px; border-top: 1px solid var(--om-line); background: var(--om-soft); font-size: 13px; color: var(--om-muted); }
        .om-foot b { color: var(--om-text); font-weight: 600; }
        .om-foot-right { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .om-foot-right .om-select { height: 34px; font-size: 12px; }
        .om-pager { display: flex; align-items: center; gap: 4px; }
        .om-page-btn { min-width: 34px; height: 34px; padding: 0 10px; border-radius: 9px; border: 1px solid transparent; background: transparent; color: var(--om-text); font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; gap: 4px; transition: background .12s; }
        .om-page-btn:hover:not(:disabled):not(.is-current) { background: var(--om-card); border-color: var(--om-line); }
        .om-page-btn.is-current { background: var(--om-ink); color: var(--om-ink-text); }
        .om-page-btn:disabled { opacity: .35; cursor: not-allowed; }
        .om-gap { color: var(--om-faint); padding: 0 4px; }

        /* Modals (create + confirm) */
        .om-modal { position: fixed; inset: 0; z-index: 10000; background: rgba(15, 23, 42, .5); display: flex; align-items: center; justify-content: center; padding: 20px; overflow-y: auto; }
        .om-modal-box { width: 100%; max-width: 460px; background: var(--om-card); border: 1px solid var(--om-line); border-radius: 18px; padding: 24px; box-shadow: var(--om-pop); color: var(--om-text); margin: auto; }
        .om-modal-box.is-sm { max-width: 400px; padding: 22px; border-radius: 16px; }
        .om-modal-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 18px; }
        .om-modal-head h3 { margin: 0; font-size: 1.125rem; font-weight: 700; color: var(--om-text); }
        .om-x { width: 34px; height: 34px; border-radius: 9px; border: 0; background: transparent; color: var(--om-muted); font-size: 22px; display: inline-flex; align-items: center; justify-content: center; }
        .om-x:hover { background: var(--om-soft); color: var(--om-text); }
        .om-modal-box h4 { margin: 0 0 6px; font-size: 16px; font-weight: 700; color: var(--om-text); }
        .om-modal-box p.om-p { margin: 0 0 18px; font-size: 14px; color: var(--om-muted); line-height: 1.5; word-break: break-word; }
        .om-form { display: flex; flex-direction: column; gap: 16px; }
        .om-grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .om-field label.om-label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: var(--om-text); }
        .om-field .om-input, .om-field .om-select { width: 100%; }
        .om-hint { font-size: 12px; color: var(--om-faint); margin-top: 5px; }
        .om-code-input { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; text-transform: uppercase; letter-spacing: .02em; }
        .om-check { display: flex; align-items: center; gap: 10px; font-size: 13px; font-weight: 500; cursor: pointer; }
        .om-check input { width: 16px; height: 16px; accent-color: var(--om-accent); }
        .om-form-error { display: flex; gap: 8px; align-items: flex-start; padding: 10px 12px; border-radius: 10px; background: var(--om-red-bg); color: var(--om-red); font-size: 13px; line-height: 1.4; }
        .om-form-error ion-icon { font-size: 17px; flex: none; margin-top: 1px; }
        .om-modal-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 4px; }

        /* Toasts */
        .om-toasts { position: fixed; top: 18px; right: 18px; z-index: 10020; display: flex; flex-direction: column; gap: 10px; width: min(380px, calc(100vw - 36px)); pointer-events: none; }
        .om-toast { pointer-events: auto; display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; background: var(--om-card); border: 1px solid var(--om-line); box-shadow: var(--om-pop); font-size: 13px; line-height: 1.45; color: var(--om-text); animation: om-toast-in .22s ease-out; }
        .om-toast ion-icon { font-size: 18px; margin-top: 1px; flex: none; }
        .om-toast.t-success ion-icon { color: var(--om-green); }
        .om-toast.t-warning ion-icon { color: var(--om-amber); }
        .om-toast.t-danger ion-icon  { color: var(--om-red); }
        .om-toast.t-info ion-icon    { color: var(--om-blue); }
        .om-toast.is-leaving { opacity: 0; transform: translateX(12px); transition: all .2s; }
        @keyframes om-toast-in { from { opacity: 0; transform: translateX(12px); } to { opacity: 1; transform: none; } }

        @media (prefers-reduced-motion: reduce) {
            .om-toast, .om-progress::after { transition: none; animation: none; }
        }
    </style>
</head>

<body class="bg-gray-50 text-gray-800">
    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content py-8">
            <div class="container max-w-6xl mx-auto px-4 sm:px-6 om-page">

                <!-- Header -->
                <div class="om-head">
                    <div>
                        <div class="om-title">
                            <h1>Coupons</h1>
                            <span class="om-tag">Monetization</span>
                        </div>
                        <p class="om-sub-head">Create, manage and track discount campaigns.</p>
                    </div>
                    <button type="button" id="om-new" class="om-btn om-btn-primary">
                        <ion-icon name="add-outline"></ion-icon> New coupon
                    </button>
                </div>

                <!-- KPIs -->
                <div class="om-kpis">
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-green"><ion-icon name="pricetag"></ion-icon></span>Active coupons</div>
                        <div class="om-kpi-value" id="k-active">0</div>
                    </div>
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-blue"><ion-icon name="ticket"></ion-icon></span>Redemptions</div>
                        <div class="om-kpi-value" id="k-redemptions">0</div>
                    </div>
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-teal"><ion-icon name="wallet-outline"></ion-icon></span>Attributed sales</div>
                        <div class="om-kpi-value" id="k-sales">0</div>
                    </div>
                </div>

                <!-- Filters -->
                <div class="om-card om-toolbar">
                    <div class="om-toolbar-row">
                        <label class="om-search">
                            <ion-icon name="search-outline"></ion-icon>
                            <input id="f-search" class="om-input" type="search" maxlength="64" autocomplete="off" placeholder="Search coupon codes..." aria-label="Search coupon codes">
                        </label>

                        <select id="f-sort" class="om-select" aria-label="Sort by">
                            <option value="newest">Newest first</option>
                            <option value="usage">Most redeemed</option>
                            <option value="expiry">Expiring soonest</option>
                            <option value="code">Code (A–Z)</option>
                        </select>

                        <select id="f-range" class="om-select" aria-label="Date range">
                            <option value="all">All time</option>
                            <option value="today">Today</option>
                            <option value="yesterday">Yesterday</option>
                            <option value="7d">Last 7 days</option>
                            <option value="30d">Last 30 days</option>
                            <option value="this_month">This month</option>
                            <option value="last_month">Last month</option>
                            <option value="this_year">This year</option>
                            <option value="custom">Custom range...</option>
                        </select>

                        <select id="f-basis" class="om-select" aria-label="Date applies to" hidden>
                            <option value="created">By created date</option>
                            <option value="expires">By expiry date</option>
                        </select>

                        <div id="f-custom" class="om-custom" hidden>
                            <input id="f-from" class="om-input" type="date" aria-label="From date">
                            <span>to</span>
                            <input id="f-to" class="om-input" type="date" aria-label="To date">
                        </div>

                        <button id="f-reset" type="button" class="om-btn" hidden>
                            <ion-icon name="close-outline"></ion-icon> Clear filters
                        </button>
                    </div>

                    <div class="om-tabs" id="f-status" role="group" aria-label="Coupon status">
                        <button type="button" class="om-tab" data-status="all">All</button>
                        <button type="button" class="om-tab" data-status="active">Active</button>
                        <button type="button" class="om-tab" data-status="expired">Expired</button>
                        <button type="button" class="om-tab" data-status="exhausted">Exhausted</button>
                        <button type="button" class="om-tab" data-status="disabled">Disabled</button>
                    </div>
                </div>

                <!-- Table -->
                <div class="om-card om-table-card" id="om-table-card">
                    <div class="om-progress"></div>
                    <div class="om-table-wrap">
                        <table class="om-table">
                            <thead>
                                <tr>
                                    <th>Coupon</th>
                                    <th>Discount</th>
                                    <th>Usage</th>
                                    <th>Status</th>
                                    <th class="om-right">Action</th>
                                </tr>
                            </thead>
                            <tbody id="om-body"></tbody>
                        </table>
                    </div>
                    <div class="om-foot">
                        <span id="om-showing"></span>
                        <div class="om-foot-right">
                            <select id="f-per" class="om-select" aria-label="Rows per page">
                                <option value="10">10 per page</option>
                                <option value="20">20 per page</option>
                                <option value="50">50 per page</option>
                                <option value="100">100 per page</option>
                            </select>
                            <nav id="om-pager" class="om-pager" aria-label="Pagination"></nav>
                        </div>
                    </div>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
    </div>

    <!-- Create coupon -->
    <div class="om-modal" id="om-create" role="dialog" aria-modal="true" aria-labelledby="om-create-title" hidden>
        <div class="om-modal-box">
            <div class="om-modal-head">
                <h3 id="om-create-title">Create new coupon</h3>
                <button type="button" class="om-x" id="om-create-close" aria-label="Close"><ion-icon name="close-outline"></ion-icon></button>
            </div>

            <form class="om-form" id="om-create-form" autocomplete="off" novalidate>
                <input type="hidden" name="coupon_id" id="c-id" value="">
                <div class="om-field">
                    <label class="om-label" for="c-code">Coupon code</label>
                    <input id="c-code" name="code" class="om-input om-code-input" type="text" maxlength="32" placeholder="e.g. WELCOME20" required>
                    <div class="om-hint">Letters, numbers, dashes or underscores. Saved in capitals.</div>
                </div>

                <div class="om-grid2">
                    <div class="om-field">
                        <label class="om-label" for="c-type">Discount type</label>
                        <select id="c-type" name="discount_type" class="om-select">
                            <option value="percentage">Percentage (%)</option>
                            <option value="fixed" id="c-fixed-opt">Fixed amount</option>
                        </select>
                    </div>
                    <div class="om-field">
                        <label class="om-label" for="c-value">Discount value</label>
                        <input id="c-value" name="discount_value" class="om-input" type="number" step="0.01" min="0.01" placeholder="e.g. 20 or 1000" required>
                    </div>
                </div>

                <div class="om-grid2">
                    <div class="om-field">
                        <label class="om-label" for="c-max">Max redemptions</label>
                        <input id="c-max" name="max_redemptions" class="om-input" type="number" min="0" step="1" value="100">
                        <div class="om-hint">Use 0 for unlimited.</div>
                    </div>
                    <div class="om-field">
                        <label class="om-label" for="c-applies">Applies to</label>
                        <select id="c-applies" name="applicable_to" class="om-select">
                            <option value="all">All products</option>
                            <option value="book">Books / guides only</option>
                            <option value="course">Courses only</option>
                        </select>
                    </div>
                </div>
				
				<div class="om-field" id="c-item-wrap" hidden>
                    <label class="om-label" for="c-item">Specific <span id="c-item-kind">book / guide</span> (optional)</label>
                    <select id="c-item" name="item_id" class="om-select"></select>
                    <div class="om-hint">Leave on "All" to apply to every item in this type, or choose one specific title.</div>
                </div>

                <label class="om-check">
                    <input type="checkbox" id="c-once" name="once_per_user" value="1" checked>
                    <span>Limit to once per customer account</span>
                </label>

                <div class="om-field">
                    <label class="om-label" for="c-exp">Expiry date (optional)</label>
                    <input id="c-exp" name="expires_at" class="om-input" type="date">
                </div>

                <div class="om-form-error" id="om-create-error" role="alert" hidden>
                    <ion-icon name="alert-circle"></ion-icon><span></span>
                </div>

                <div class="om-modal-actions">
                    <button type="button" class="om-btn" id="om-create-cancel">Cancel</button>
                    <button type="submit" class="om-btn om-btn-primary" id="om-create-submit">Create coupon</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Confirm dialog -->
    <div class="om-modal" id="om-confirm" role="alertdialog" aria-modal="true" aria-labelledby="om-c-title" hidden>
        <div class="om-modal-box is-sm">
            <h4 id="om-c-title"></h4>
            <p class="om-p" id="om-c-text"></p>
            <div class="om-modal-actions">
                <button type="button" class="om-btn" id="om-c-cancel">Cancel</button>
                <button type="button" class="om-btn om-btn-danger" id="om-c-ok">Confirm</button>
            </div>
        </div>
    </div>

    <div class="om-toasts" id="om-toasts" aria-live="polite"></div>

    <?php include 'includes/footer.php'; ?>

    <script>
    (function () {
        'use strict';

        var ENDPOINT = location.pathname;   // works with the pretty (extension-less) URL
        var CSRF = document.querySelector('meta[name="csrf-token"]').content;
        var INITIAL = <?php echo json_encode($payload, $json_flags); ?>;
        var CATALOG = <?php echo json_encode($catalog_items, $json_flags); ?>;

        var DEFAULTS = { search: '', status: 'all', range: 'all', from: '', to: '', basis: 'created', sort: 'newest', per_page: 20, page: 1 };
        var state = Object.assign({}, DEFAULTS, INITIAL.filters);
        var data = INITIAL;
        var ctrl = null;
        var lastFocus = null;

        var $ = function (s, r) { return (r || document).querySelector(s); };
        var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
        var esc = function (s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        };
        var num = function (n) { return Number(n || 0).toLocaleString(); };
        var statusKey = function (s) { return ['active', 'expired', 'exhausted', 'disabled'].indexOf(s) > -1 ? s : 'expired'; };

        var el = {
            card: $('#om-table-card'), body: $('#om-body'), showing: $('#om-showing'), pager: $('#om-pager'),
            search: $('#f-search'), sort: $('#f-sort'), range: $('#f-range'), basis: $('#f-basis'), custom: $('#f-custom'),
            from: $('#f-from'), to: $('#f-to'), per: $('#f-per'), reset: $('#f-reset'), tabs: $$('#f-status .om-tab'),
            toasts: $('#om-toasts'),
            create: $('#om-create'), form: $('#om-create-form'), formError: $('#om-create-error'), submit: $('#om-create-submit'),
            confirm: $('#om-confirm'), cTitle: $('#om-c-title'), cText: $('#om-c-text'), cOk: $('#om-c-ok'), cCancel: $('#om-c-cancel')
        };

        /* ---------- Query string helpers ---------- */
        function params(includePage) {
            var p = new URLSearchParams();
            if (state.search) p.set('search', state.search);
            if (state.status !== 'all') p.set('status', state.status);
            if (state.sort !== 'newest') p.set('sort', state.sort);
            if (state.range !== 'all') {
                p.set('range', state.range);
                if (state.basis !== 'created') p.set('basis', state.basis);
                if (state.range === 'custom') {
                    if (state.from) p.set('from', state.from);
                    if (state.to) p.set('to', state.to);
                }
            }
            if (Number(state.per_page) !== 20) p.set('per_page', state.per_page);
            if (includePage && state.page > 1) p.set('page', state.page);
            return p;
        }
        function urlFor(p, extra) {
            var q = p.toString();
            if (extra) q += (q ? '&' : '') + extra;
            return ENDPOINT + (q ? '?' + q : '');
        }

        /* ---------- Toasts ---------- */
        function toast(type, msg) {
            var icons = { success: 'checkmark-circle', warning: 'alert-circle', danger: 'close-circle', info: 'information-circle' };
            if (!icons[type]) type = 'info';
            var t = document.createElement('div');
            t.className = 'om-toast t-' + type;
            t.setAttribute('role', 'status');
            t.innerHTML = '<ion-icon name="' + icons[type] + '"></ion-icon><div>' + esc(msg) + '</div>';
            el.toasts.appendChild(t);
            setTimeout(function () {
                t.classList.add('is-leaving');
                setTimeout(function () { t.remove(); }, 220);
            }, 4800);
        }

        /* ---------- Loading ---------- */
        function load(mode) {
            if (ctrl) ctrl.abort();
            var mine = ctrl = new AbortController();
            el.card.classList.add('is-loading');

            return fetch(urlFor(params(true), 'ajax=1'), {
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                credentials: 'same-origin',
                signal: mine.signal
            }).then(function (res) {
                if (res.status === 401 || res.status === 403) {
                    return res.json().catch(function () { return {}; }).then(function (j) {
                        if (j.redirect) { location.href = j.redirect; } else { toast('danger', j.message || 'Access denied.'); }
                        throw new Error('handled');
                    });
                }
                if (!res.ok) throw new Error('load');
                return res.json();
            }).then(function (json) {
                data = json;
                state.page = json.pagination.page;
                render();
                if (mode !== 'none') {
                    history[mode === 'replace' ? 'replaceState' : 'pushState']({}, '', urlFor(params(true)));
                }
            }).catch(function (e) {
                if (e.name === 'AbortError' || e.message === 'handled') return;
                toast('danger', 'Could not load coupons. Please try again.');
            }).then(function () {
                if (mine === ctrl) el.card.classList.remove('is-loading');
            });
        }

        function applyFilters() { state.page = 1; load('push'); }

        /* ---------- Rendering ---------- */
        function render() {
            var k = data.kpis;
            $('#k-active').textContent = num(k.active);
            $('#k-redemptions').textContent = num(k.redemptions);
            $('#k-sales').textContent = k.sales;
            $('#c-fixed-opt').textContent = 'Fixed amount (' + data.currency + ')';

            renderRows();
            renderPager();
            syncControls();
        }

        function renderRows() {
            if (!data.coupons.length) {
                el.body.innerHTML = '<tr><td colspan="5"><div class="om-empty"><ion-icon name="pricetag-outline"></ion-icon>' +
                    '<p>No coupons match these filters.</p></div></td></tr>';
                return;
            }
            el.body.innerHTML = data.coupons.map(function (c) {
                var bar = c.pct === null ? '' : '<div class="om-bar" aria-hidden="true"><span style="width:' + Number(c.pct) + '%"></span></div>';
                return '<tr data-id="' + c.id + '" data-code="' + esc(c.code) + '">' +
                    '<td><div class="om-code-row"><span class="om-code">' + esc(c.code) + '</span>' +
                        '<button type="button" class="om-copy" data-copy aria-label="Copy code"><ion-icon name="copy-outline"></ion-icon></button></div>' +
                        '<div class="om-meta">' + esc(c.expires) + (c.once ? ' &middot; Once per customer' : '') + '</div></td>' +
                    '<td><div class="om-amount">' + esc(c.discount) + '</div><div class="om-meta">' + esc(c.applies) + '</div></td>' +
                    '<td><div class="om-amount" style="font-size:13px">' + esc(c.usage) + '</div>' + bar + '</td>' +
                    '<td><span class="om-pill s-' + statusKey(c.status) + '">' + esc(c.status_text) + '</span></td>' +
                    '<td><div class="om-actions-cell">' +
                        '<button type="button" class="om-btn om-btn-sm" data-act="edit">Edit</button>' +
                        '<button type="button" class="om-btn om-btn-sm" data-act="toggle" data-state="' + (c.is_active ? '0' : '1') + '">' + (c.is_active ? 'Deactivate' : 'Activate') + '</button>' +
                        '<button type="button" class="om-btn om-btn-sm is-danger" data-act="delete">Delete</button>' +
                    '</div></td>' +
                '</tr>';
            }).join('');
        }

        function pageList(cur, total) {
            var set = {};
            [1, total, cur - 1, cur, cur + 1].forEach(function (n) { if (n >= 1 && n <= total) set[n] = true; });
            var list = Object.keys(set).map(Number).sort(function (a, b) { return a - b; });
            var out = [];
            list.forEach(function (n, i) {
                if (i && n - list[i - 1] > 1) out.push('gap');
                out.push(n);
            });
            return out;
        }

        function renderPager() {
            var pg = data.pagination;
            el.showing.innerHTML = pg.total
                ? 'Showing <b>' + num(pg.from) + '&ndash;' + num(pg.to) + '</b> of <b>' + num(pg.total) + '</b> coupons'
                : 'No coupons';

            if (pg.pages <= 1) { el.pager.innerHTML = ''; return; }

            var html = '<button type="button" class="om-page-btn" data-page="' + (pg.page - 1) + '"' + (pg.page <= 1 ? ' disabled' : '') + ' aria-label="Previous page"><ion-icon name="chevron-back-outline"></ion-icon></button>';
            pageList(pg.page, pg.pages).forEach(function (n) {
                if (n === 'gap') { html += '<span class="om-gap">&hellip;</span>'; return; }
                html += '<button type="button" class="om-page-btn' + (n === pg.page ? ' is-current' : '') + '" data-page="' + n + '"' +
                        (n === pg.page ? ' aria-current="page"' : '') + '>' + n + '</button>';
            });
            html += '<button type="button" class="om-page-btn" data-page="' + (pg.page + 1) + '"' + (pg.page >= pg.pages ? ' disabled' : '') + ' aria-label="Next page"><ion-icon name="chevron-forward-outline"></ion-icon></button>';
            el.pager.innerHTML = html;
        }

        function syncControls() {
            if (document.activeElement !== el.search) el.search.value = state.search;
            el.sort.value = state.sort;
            el.range.value = state.range;
            el.basis.value = state.basis;
            el.basis.hidden = state.range === 'all';
            el.per.value = String(state.per_page);
            el.from.value = state.from;
            el.to.value = state.to;
            el.from.max = state.to || '';
            el.to.min = state.from || '';
            el.custom.hidden = state.range !== 'custom';
            el.tabs.forEach(function (b) {
                var on = b.dataset.status === state.status;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            el.reset.hidden = !(state.search || state.status !== 'all' || state.range !== 'all');
        }

        /* ---------- Confirm dialog ---------- */
        var confirmDone = null;
        function confirmDialog(title, text, okLabel) {
            return new Promise(function (resolve) {
                el.cTitle.textContent = title;
                el.cText.textContent = text;
                el.cOk.textContent = okLabel;
                el.confirm.hidden = false;
                el.cCancel.focus();
                confirmDone = function (v) {
                    el.confirm.hidden = true;
                    confirmDone = null;
                    resolve(v);
                };
            });
        }
        el.cOk.addEventListener('click', function () { if (confirmDone) confirmDone(true); });
        el.cCancel.addEventListener('click', function () { if (confirmDone) confirmDone(false); });
        el.confirm.addEventListener('click', function (e) { if (e.target === el.confirm && confirmDone) confirmDone(false); });

        /* ---------- POST helper ---------- */
        function post(fd) {
            fd.append('csrf_token', CSRF);
            return fetch(ENDPOINT, {
                method: 'POST', body: fd, credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).then(function (res) {
                return res.json().catch(function () { return null; });
            }).then(function (j) {
                if (!j) throw new Error('bad');
                if (j.redirect) { location.href = j.redirect; throw new Error('handled'); }
                return j;
            });
        }

        /* ---------- Row actions ---------- */
        function rowAction(tr, act, btn) {
            var id = tr.dataset.id, code = tr.dataset.code;
            var ask = act === 'delete'
                ? confirmDialog('Delete coupon?', 'Delete coupon ' + code + '? This cannot be undone.', 'Delete coupon')
                : Promise.resolve(true);

            return ask.then(function (yes) {
                if (!yes) return;
                $$('button', tr).forEach(function (b) { b.disabled = true; });

                var fd = new FormData();
                fd.append('action', act);
                fd.append('coupon_id', id);
                if (act === 'toggle') fd.append('new_state', btn.dataset.state);

                return post(fd).then(function (j) {
                    toast(j.type || (j.ok ? 'success' : 'danger'), j.message || 'Done.');
                    return load('none');
                }).catch(function (e) {
                    if (e.message !== 'handled') toast('danger', 'Request failed. Please try again.');
                    $$('button', tr).forEach(function (b) { b.disabled = false; });
                });
            });
        }

        el.body.addEventListener('click', function (e) {
            var tr = e.target.closest('tr[data-id]');
            if (!tr) return;

            if (e.target.closest('[data-copy]')) {
                var code = tr.dataset.code;
                var done = function () { toast('info', 'Copied ' + code); };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(code).then(done, function () { toast('danger', 'Could not copy the code.'); });
                } else {
                    toast('danger', 'Copy is not available in this browser.');
                }
                return;
            }

            var b = e.target.closest('[data-act]');
            if (!b || b.disabled) return;
            if (b.dataset.act === 'edit') {
                var cid = Number(tr.dataset.id);
                var coupon = data.coupons.filter(function (x) { return Number(x.id) === cid; })[0];
                if (coupon) openEdit(coupon);
                return;
            }
            rowAction(tr, b.dataset.act, b);
        });

        /* ---------- Create modal ---------- */
        function syncTargetPicker() {
            var kind = $('#c-applies').value;
            var wrap = $('#c-item-wrap');
            var sel  = $('#c-item');
            if (kind !== 'book' && kind !== 'course') {
                wrap.hidden = true;
                sel.innerHTML = '';
                return;
            }
            $('#c-item-kind').textContent = (kind === 'book') ? 'book / guide' : 'course';
            var list = CATALOG[kind] || [];
            var allLabel = (kind === 'book') ? 'All books / guides' : 'All courses';
            sel.innerHTML = '<option value="">' + allLabel + '</option>' + list.map(function (it) {
                return '<option value="' + it.id + '">' + esc(it.title) + '</option>';
            }).join('');
            wrap.hidden = false;
        }
        $('#c-applies').addEventListener('change', syncTargetPicker);

        function openCreate() {
            lastFocus = document.activeElement;
            el.form.reset();
            $('#c-id').value = '';
            $('#om-create-title').textContent = 'Create new coupon';
            el.submit.textContent = 'Create coupon';
            syncTargetPicker();
            el.formError.hidden = true;
            el.submit.disabled = false;
            el.create.hidden = false;
            document.body.style.overflow = 'hidden';
            $('#c-code').focus();
        }

        function openEdit(c) {
            lastFocus = document.activeElement;
            el.form.reset();
            $('#c-id').value = String(c.id);
            $('#c-code').value = c.code;
            $('#c-type').value = c.discount_type;
            $('#c-value').value = c.discount_value;
            $('#c-max').value = c.max_redemptions;
            $('#c-applies').value = c.applicable_to;
            syncTargetPicker();
            if ($('#c-item')) {
                $('#c-item').value = c.item_id ? String(c.item_id) : '';
            }
            $('#c-once').checked = !!c.once;
            $('#c-exp').value = c.expires_raw || '';

            $('#om-create-title').textContent = 'Edit coupon';
            el.submit.textContent = 'Save changes';
            el.formError.hidden = true;
            el.submit.disabled = false;
            el.create.hidden = false;
            document.body.style.overflow = 'hidden';
            $('#c-code').focus();
        }
        function closeCreate() {
            if (el.create.hidden) return;
            el.create.hidden = true;
            document.body.style.overflow = '';
            if (lastFocus && lastFocus.focus) lastFocus.focus();
        }
        function showFormError(msg) {
            $('span', el.formError).textContent = msg;
            el.formError.hidden = false;
        }

        $('#om-new').addEventListener('click', openCreate);
        $('#om-create-close').addEventListener('click', closeCreate);
        $('#om-create-cancel').addEventListener('click', closeCreate);
        el.create.addEventListener('mousedown', function (e) { if (e.target === el.create) closeCreate(); });

        $('#c-code').addEventListener('input', function (e) {
            var pos = e.target.selectionStart;
            e.target.value = e.target.value.toUpperCase().replace(/[^A-Z0-9_-]/g, '');
            e.target.setSelectionRange(pos, pos);
        });

        el.form.addEventListener('submit', function (e) {
            e.preventDefault();
            el.formError.hidden = true;

            var fd = new FormData(el.form);
            var code = String(fd.get('code') || '').trim();
            var val = parseFloat(fd.get('discount_value'));
            if (!/^[A-Za-z0-9_-]{2,32}$/.test(code)) { showFormError('Use 2 to 32 characters for the code: letters, numbers, dashes or underscores.'); return; }
            if (!(val > 0)) { showFormError('Enter a discount value greater than 0.'); return; }
            if (fd.get('discount_type') === 'percentage' && val > 100) { showFormError('A percentage discount cannot be more than 100%.'); return; }

            var isEdit = Number($('#c-id').value || 0) > 0;
            fd.append('action', isEdit ? 'update' : 'create');
            el.submit.disabled = true;

            post(fd).then(function (j) {
                if (!j.ok) { showFormError(j.message || 'Could not save the coupon.'); el.submit.disabled = false; return; }
                closeCreate();
                toast(j.type || 'success', j.message);
                if (!isEdit) {
                    state.sort = 'newest';
                    state.page = 1;
                    return load('push');
                }
                return load('none');
            }).catch(function (err) {
                if (err.message !== 'handled') showFormError('Request failed. Please try again.');
                el.submit.disabled = false;
            });
        });

        /* ---------- Filter events ---------- */
        var debounceTimer = null;
        function commitSearch() {
            var v = el.search.value.trim();
            if (v !== state.search) { state.search = v; applyFilters(); }
        }
        el.search.addEventListener('input', function () {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(commitSearch, 350);
        });
        el.search.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { clearTimeout(debounceTimer); commitSearch(); }
        });

        el.sort.addEventListener('change', function () { state.sort = el.sort.value; applyFilters(); });
        el.per.addEventListener('change', function () { state.per_page = Number(el.per.value); applyFilters(); });
        el.basis.addEventListener('change', function () { state.basis = el.basis.value; applyFilters(); });

        el.range.addEventListener('change', function () {
            state.range = el.range.value;
            if (state.range !== 'custom') { state.from = ''; state.to = ''; }
            el.custom.hidden = state.range !== 'custom';
            el.basis.hidden = state.range === 'all';
            if (state.range === 'custom' && !state.from && !state.to) { el.from.focus(); return; } // wait for dates
            applyFilters();
        });
        el.from.addEventListener('change', function () { state.from = el.from.value; applyFilters(); });
        el.to.addEventListener('change', function () { state.to = el.to.value; applyFilters(); });

        el.tabs.forEach(function (b) {
            b.addEventListener('click', function () { state.status = b.dataset.status; applyFilters(); });
        });

        el.reset.addEventListener('click', function () {
            var per = state.per_page, sort = state.sort;
            state = Object.assign({}, DEFAULTS, { per_page: per, sort: sort });
            applyFilters();
        });

        el.pager.addEventListener('click', function (e) {
            var b = e.target.closest('[data-page]');
            if (!b || b.disabled) return;
            state.page = Number(b.dataset.page);
            load('push');
            el.card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });

        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            if (confirmDone) confirmDone(false);
            else closeCreate();
        });

        window.addEventListener('popstate', function () {
            var q = new URLSearchParams(location.search);
            state = Object.assign({}, DEFAULTS, {
                search: q.get('search') || '',
                status: q.get('status') || 'all',
                sort: q.get('sort') || 'newest',
                range: q.get('range') || 'all',
                basis: q.get('basis') || 'created',
                from: q.get('from') || '',
                to: q.get('to') || '',
                per_page: Number(q.get('per_page')) || 20,
                page: Math.max(1, Number(q.get('page')) || 1)
            });
            load('none');
        });

        /* ---------- First paint (data is embedded, no extra request) ---------- */
        render();
        history.replaceState({}, '', urlFor(params(true)));
    })();
    </script>
</body>
</html>