<?php
ob_start();
session_start();
require_once '../db.php';

// Dates are filtered in West Africa Time unless db.php already chose a timezone.
if (date_default_timezone_get() === 'UTC') {
    date_default_timezone_set('Africa/Lagos');
}

// Customer PII page: never cache, never frame.
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, max-age=0');

const CU_TYPES    = ['all', 'paying', 'non_paying'];
const CU_RANGES   = ['all', 'today', 'yesterday', '7d', '30d', 'this_month', 'last_month', 'this_year', 'custom'];
const CU_BASIS    = ['orders', 'signup'];
const CU_PER_PAGE = [10, 20, 50, 100];
const CU_SORTS    = [
    'recent' => 'latest_order_date DESC, total_spent DESC, u.id DESC',
    'spend'  => 'total_spent DESC, latest_order_date DESC, u.id DESC',
    'orders' => 'total_orders DESC, total_spent DESC, u.id DESC',
    'name'   => 'display_name ASC, u.id ASC',
];

// Shared aggregate columns (the same expressions are used by list, count and export).
const CU_SELECT = "
    u.id AS user_id,
    u.first_name,
    u.last_name,
    u.username,
    u.email,
    u.phone,
    u.created_at AS registered_at,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))), ''), u.username) AS display_name,
    COUNT(o.id) AS total_orders,
    SUM(CASE WHEN o.payment_status = 'Paid' THEN o.net_amount ELSE 0 END) AS total_spent,
    MAX(o.created_at) AS latest_order_date";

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

function h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/** Run a prepared SELECT and return all rows. Throws on failure. */
function db_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $st = $conn->prepare($sql);
    if (!$st) { throw new RuntimeException($conn->error); }
    if ($types !== '') { $st->bind_param($types, ...$params); }
    if (!$st->execute()) {
        $err = $st->error;
        $st->close();
        throw new RuntimeException($err);
    }
    $res  = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}

/** Stops spreadsheet apps from running cells that start with = + - @ as formulas. */
function csv_safe($v): string
{
    $v = (string)$v;
    return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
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

function money(string $symbol, $n): string
{
    return $symbol . number_format((float)$n, 2);
}

function fmt_date(?string $s, string $format = 'M d, Y'): string
{
    $ts = $s ? strtotime($s) : false;
    return $ts ? date($format, $ts) : '';
}

function read_filters(array $src): array
{
    $type = str_param($src, 'type', 'all');
    if (!in_array($type, CU_TYPES, true)) { $type = 'all'; }

    $range = str_param($src, 'range', 'all');
    if (!in_array($range, CU_RANGES, true)) { $range = 'all'; }

    $basis = str_param($src, 'basis', 'orders');
    if (!in_array($basis, CU_BASIS, true)) { $basis = 'orders'; }

    $sort = str_param($src, 'sort', 'recent');
    if (!isset(CU_SORTS[$sort])) { $sort = 'recent'; }

    $from = $to = '';
    if ($range === 'custom') {
        $from = valid_date(str_param($src, 'from'));
        $to   = valid_date(str_param($src, 'to'));
        if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }
    }

    $per_page = (int)str_param($src, 'per_page', '20');
    if (!in_array($per_page, CU_PER_PAGE, true)) { $per_page = 20; }

    return [
        'search'   => mb_substr(trim(str_param($src, 'search')), 0, 100),
        'type'     => $type,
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
 * basis "orders": customers who ordered in the range (stats count only those orders).
 * basis "signup": customers who registered in the range (stats stay lifetime).
 */
function build_where(array $f, bool $full): array
{
    $w = ['1=1'];
    $params = [];
    $types = '';

    $col = ($f['basis'] === 'signup') ? 'u.created_at' : 'o.created_at';
    [$start, $end] = resolve_date_range($f);
    if ($start !== null) { $w[] = "$col >= ?"; $params[] = $start; $types .= 's'; }
    if ($end !== null)   { $w[] = "$col < ?";  $params[] = $end;   $types .= 's'; }

    if ($full && $f['search'] !== '') {
        $like = '%' . addcslashes($f['search'], '%_\\') . '%';
        $parts = [
            'u.first_name LIKE ?', 'u.last_name LIKE ?', 'u.email LIKE ?', 'u.username LIKE ?',
            "CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) LIKE ?",
        ];
        for ($i = 0; $i < 5; $i++) { $params[] = $like; }
        $types .= 'sssss';
        if (ctype_digit($f['search']) && strlen($f['search']) <= 18) {
            $parts[] = 'u.id = ?';
            $params[] = (int)$f['search'];
            $types .= 'i';
        }
        $w[] = '(' . implode(' OR ', $parts) . ')';
    }

    return [implode(' AND ', $w), $types, $params];
}

function having_sql(array $f): string
{
    if ($f['type'] === 'paying')     { return 'HAVING total_spent > 0'; }
    if ($f['type'] === 'non_paying') { return 'HAVING total_spent = 0'; }
    return '';
}

function build_payload(mysqli $conn, array $f): array
{
    // KPI cards follow the selected date range
    [$kw, $kt, $kp] = build_where($f, false);
    $k = db_rows($conn, "
        SELECT COUNT(DISTINCT o.user_id) AS customers,
               COUNT(DISTINCT CASE WHEN o.payment_status = 'Paid' THEN o.user_id END) AS paying,
               COALESCE(SUM(CASE WHEN o.payment_status = 'Paid' THEN o.net_amount ELSE 0 END), 0) AS spend
        FROM orders o JOIN users u ON o.user_id = u.id
        WHERE $kw", $kt, $kp)[0] ?? [];

    $sym_rows = db_rows($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
    $symbol = trim((string)($sym_rows[0]['setting_value'] ?? ''));
    if ($symbol === '') { $symbol = '₦'; }

    [$where, $types, $params] = build_where($f, true);
    $having = having_sql($f);

    $total = (int)(db_rows($conn, "
        SELECT COUNT(*) AS total FROM (
            SELECT u.id, SUM(CASE WHEN o.payment_status = 'Paid' THEN o.net_amount ELSE 0 END) AS total_spent
            FROM orders o JOIN users u ON o.user_id = u.id
            WHERE $where GROUP BY u.id $having
        ) t", $types, $params)[0]['total'] ?? 0);

    $per    = $f['per_page'];
    $pages  = max(1, (int)ceil($total / $per));
    $page   = min($f['page'], $pages);
    $offset = ($page - 1) * $per;

    $rows = db_rows($conn, '
        SELECT ' . CU_SELECT . "
        FROM orders o JOIN users u ON o.user_id = u.id
        WHERE $where GROUP BY u.id $having
        ORDER BY " . CU_SORTS[$f['sort']] . '
        LIMIT ? OFFSET ?', $types . 'ii', array_merge($params, [$per, $offset]));

    $customers = [];
    foreach ($rows as $r) {
        $spent = (float)($r['total_spent'] ?? 0);
        $customers[] = [
            'id'         => (int)$r['user_id'],
            'name'       => (string)$r['display_name'],
            'username'   => (string)$r['username'],
            'email'      => (string)($r['email'] ?? ''),
            'phone'      => (string)($r['phone'] ?? ''),
            'orders'     => (int)$r['total_orders'],
            'spent'      => money($symbol, $spent),
            'paying'     => $spent > 0,
            'last_order' => fmt_date($r['latest_order_date'] ?? null),
            'registered' => fmt_date($r['registered_at'] ?? null),
        ];
    }

    return [
        'customers'  => $customers,
        'kpis'       => [
            'customers' => (int)($k['customers'] ?? 0),
            'paying'    => (int)($k['paying'] ?? 0),
            'spend'     => $symbol . number_format((float)($k['spend'] ?? 0), 0),
        ],
        'pagination' => [
            'page'     => $page,
            'pages'    => $pages,
            'total'    => $total,
            'per_page' => $per,
            'from'     => $total ? $offset + 1 : 0,
            'to'       => $total ? $offset + count($customers) : 0,
        ],
        'filters'    => array_merge($f, ['page' => $page]),
    ];
}

// -------------------------------------------------------------
// 1. SECURITY CHECK (Admin only)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    json_out(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

if (empty($_SESSION['user_id'])) {
    if (is_ajax()) {
        json_out(['ok' => false, 'message' => 'Your session has expired. Please log in again.', 'redirect' => '../login.php'], 401);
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
    if (is_ajax()) {
        json_out(['ok' => false, 'message' => 'Access denied.'], 403);
    }
    http_response_code(403);
    die('Access Denied: Customer management requires administrator permissions.');
}

// -------------------------------------------------------------
// 2. ORDER HISTORY FOR ONE CUSTOMER (loaded on demand by the drawer)
// -------------------------------------------------------------
if (str_param($_GET, 'ajax') === 'history') {
    $uid = (int)str_param($_GET, 'user_id', '0');
    if ($uid < 1) { json_out(['ok' => false, 'message' => 'Invalid customer.'], 400); }

    try {
        $sym_rows = db_rows($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
        $symbol = trim((string)($sym_rows[0]['setting_value'] ?? '')) ?: '₦';

        $rows = db_rows($conn, "
            SELECT o.order_ref, o.created_at, o.net_amount, o.payment_status, o.delivery_status,
                   COALESCE(b.title, cs.title, 'Digital Product') AS item_title
            FROM orders o
            LEFT JOIN books b ON (o.item_type = 'book' AND o.item_id = b.id)
            LEFT JOIN courses cs ON (o.item_type = 'course' AND o.item_id = cs.id)
            WHERE o.user_id = ?
            ORDER BY o.created_at DESC, o.id DESC
            LIMIT 200", 'i', [$uid]);

        $orders = [];
        foreach ($rows as $r) {
            $orders[] = [
                'title'    => (string)$r['item_title'],
                'ref'      => (string)$r['order_ref'],
                'date'     => fmt_date($r['created_at'], 'j M Y'),
                'net'      => money($symbol, $r['net_amount']),
                'payment'  => (string)$r['payment_status'],
                'delivery' => (string)$r['delivery_status'],
            ];
        }
        json_out(['ok' => true, 'user_id' => $uid, 'orders' => $orders]);
    } catch (Throwable $e) {
        error_log('[customers admin] history failed: ' . $e->getMessage());
        json_out(['ok' => false, 'message' => 'Could not load order history.'], 500);
    }
}

// -------------------------------------------------------------
// 3. FILTERS
// -------------------------------------------------------------
$filters = read_filters($_GET);

// -------------------------------------------------------------
// 4. CSV EXPORT (all customers matching the filters)
// -------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] !== '') {
    while (ob_get_level() > 0) { ob_end_clean(); }

    $in_period = ($filters['range'] !== 'all' && $filters['basis'] === 'orders');

    $filename = 'CEH_Customers_Directory_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM
    $put = static function (array $row) use ($out) { fputcsv($out, $row, ',', '"', ''); };

    $put([
        'User ID', 'Full Name', 'Username', 'Email', 'Phone',
        $in_period ? 'Orders In Period' : 'Total Orders',
        $in_period ? 'Spend In Period (NGN)' : 'Lifetime Spend (NGN)',
        'Latest Order Date',
    ]);

    [$where, $types, $params] = build_where($filters, true);
    $stmt = $conn->prepare('
        SELECT ' . CU_SELECT . "
        FROM orders o JOIN users u ON o.user_id = u.id
        WHERE $where GROUP BY u.id " . having_sql($filters) . '
        ORDER BY ' . CU_SORTS[$filters['sort']]);
    if ($types !== '') { $stmt->bind_param($types, ...$params); }
    $stmt->execute();
    $res = $stmt->get_result();

    while ($res && ($r = $res->fetch_assoc())) {
        $put([
            $r['user_id'],
            csv_safe($r['display_name']),
            csv_safe($r['username']),
            csv_safe($r['email'] ?? ''),
            csv_safe(($r['phone'] ?? '') ?: 'N/A'),
            $r['total_orders'],
            number_format((float)$r['total_spent'], 2, '.', ''),
            !empty($r['latest_order_date']) ? date('Y-m-d H:i', strtotime($r['latest_order_date'])) : 'N/A',
        ]);
    }
    fclose($out);
    exit;
}

// -------------------------------------------------------------
// 5. DATA (JSON for AJAX, embedded for first paint)
// -------------------------------------------------------------
try {
    $payload = build_payload($conn, $filters);
} catch (Throwable $e) {
    error_log('[customers admin] list failed: ' . $e->getMessage());
    if (is_ajax()) {
        json_out(['ok' => false, 'message' => 'Could not load customers.'], 500);
    }
    http_response_code(500);
    die('Could not load customers.');
}

if (is_ajax()) {
    json_out($payload);
}

$json_flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Customers Management - CEH Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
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
        html.night-mode .om-page input, html.night-mode .om-page select { color-scheme: dark; }

        .om-page [hidden], .om-drawer [hidden], .om-overlay[hidden] { display: none !important; }
        .om-page, .om-drawer, .om-toasts { font-feature-settings: "tnum" 1, "cv11" 1; }
        .om-page *, .om-drawer * { box-sizing: border-box; }
        .om-page button, .om-drawer button { font-family: inherit; cursor: pointer; }
        .om-page button:focus-visible, .om-drawer button:focus-visible, .om-drawer a:focus-visible,
        .om-page a:focus-visible, .om-page input:focus-visible, .om-page select:focus-visible,
        .om-table tr:focus-visible { outline: 2px solid var(--om-accent); outline-offset: 2px; }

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
        .om-input, .om-select { height: 40px; border: 1px solid var(--om-line); border-radius: 10px; background: var(--om-card); color: var(--om-text); font-size: 13px; padding: 0 12px; outline: none; transition: border-color .15s, box-shadow .15s; }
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
        .om-table tbody tr { cursor: pointer; transition: background .12s; }
        .om-table tbody tr:hover { background: var(--om-hover); }
        .om-table tbody tr:last-child td { border-bottom: 0; }
        .om-who { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .om-avatar { width: 36px; height: 36px; border-radius: 50%; background: var(--om-accent-soft); color: var(--om-accent); font-weight: 700; font-size: 13px; display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .om-who-text { min-width: 0; }
        .om-name { font-weight: 600; font-size: 14px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 300px; }
        .om-email { color: var(--om-faint); font-size: 12px; margin-top: 1px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 300px; }
        .om-meta { color: var(--om-faint); font-size: 12px; margin-top: 2px; }
        .om-amount { font-weight: 700; font-size: 14px; }
        .om-right { text-align: right !important; }
        @media (max-width: 760px) { .om-hide-sm { display: none; } .om-table td, .om-table th { padding: 12px 14px; } }

        .om-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .om-pill::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
        .p-paid, .p-delivered { background: var(--om-green-bg); color: var(--om-green); }
        .p-pending { background: var(--om-amber-bg); color: var(--om-amber); }
        .p-failed, .p-revoked { background: var(--om-red-bg); color: var(--om-red); }
        .p-refunded, .p-neutral { background: var(--om-slate-bg); color: var(--om-slate); }
        .om-chev { color: var(--om-faint); font-size: 18px; vertical-align: middle; }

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

        /* Drawer */
        .om-overlay { position: fixed; inset: 0; background: rgba(15, 23, 42, .45); z-index: 9990; opacity: 0; transition: opacity .2s; }
        .om-overlay.is-open { opacity: 1; }
        .om-drawer { position: fixed; top: 0; right: 0; bottom: 0; width: min(480px, 100vw); background: var(--om-card); border-left: 1px solid var(--om-line); box-shadow: var(--om-pop); z-index: 9991; transform: translateX(100%); transition: transform .25s cubic-bezier(.2, .8, .2, 1); display: flex; flex-direction: column; color: var(--om-text); visibility: hidden; }
        .om-drawer.is-open { transform: translateX(0); visibility: visible; }
        .om-drawer-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; padding: 20px 24px; border-bottom: 1px solid var(--om-line); }
        .om-drawer-head small { color: var(--om-muted); font-size: 12px; }
        .om-drawer-head h3 { margin: 2px 0 0; font-size: 1.125rem; font-weight: 700; word-break: break-word; color: var(--om-text); }
        .om-x { width: 34px; height: 34px; border-radius: 9px; border: 0; background: transparent; color: var(--om-muted); font-size: 22px; display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .om-x:hover { background: var(--om-soft); color: var(--om-text); }
        .om-drawer-body { flex: 1; overflow-y: auto; padding: 20px 24px 28px; display: flex; flex-direction: column; gap: 22px; }
        .om-section-title { font-size: 13px; font-weight: 600; color: var(--om-muted); margin: 0 0 8px; }
        .om-box { background: var(--om-soft); border: 1px solid var(--om-line); border-radius: 12px; padding: 14px; }
        .om-grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px 12px; }
        .om-k { display: block; font-size: 12px; color: var(--om-faint); }
        .om-v { font-weight: 600; font-size: 13px; word-break: break-word; color: var(--om-text); }
        .om-v.is-blue { color: var(--om-blue); }
        .om-v.is-green { color: var(--om-green); }
        .om-history { display: flex; flex-direction: column; gap: 8px; }
        .om-h-item { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 12px; background: var(--om-soft); border: 1px solid var(--om-line); border-radius: 10px; }
        .om-h-title { font-weight: 600; font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 220px; }
        .om-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 11px; color: var(--om-faint); margin-top: 2px; }
        .om-h-side { text-align: right; display: flex; flex-direction: column; align-items: flex-end; gap: 4px; flex: none; }
        .om-h-note { font-size: 13px; color: var(--om-muted); padding: 10px 0; }

        /* Toasts */
        .om-toasts { position: fixed; top: 18px; right: 18px; z-index: 10020; display: flex; flex-direction: column; gap: 10px; width: min(380px, calc(100vw - 36px)); pointer-events: none; }
        .om-toast { pointer-events: auto; display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; background: var(--om-card); border: 1px solid var(--om-line); box-shadow: var(--om-pop); font-size: 13px; line-height: 1.45; color: var(--om-text); animation: om-toast-in .22s ease-out; }
        .om-toast ion-icon { font-size: 18px; margin-top: 1px; flex: none; color: var(--om-red); }
        .om-toast.is-leaving { opacity: 0; transform: translateX(12px); transition: all .2s; }
        @keyframes om-toast-in { from { opacity: 0; transform: translateX(12px); } to { opacity: 1; transform: none; } }

        @media (prefers-reduced-motion: reduce) {
            .om-drawer, .om-overlay, .om-toast, .om-progress::after { transition: none; animation: none; }
        }
    </style>
</head>

<body class="bg-gray-50 text-gray-800">
    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content py-8">
            <div class="container max-w-7xl mx-auto px-4 sm:px-6 om-page">

                <!-- Header -->
                <div class="om-head">
                    <div>
                        <div class="om-title">
                            <h1>Customers</h1>
                            <span class="om-tag">Monetization</span>
                        </div>
                        <p class="om-sub-head">Purchaser records and digital resource access.</p>
                    </div>
                    <a id="om-export" class="om-btn om-btn-primary" href="customers?export=1">
                        <ion-icon name="download-outline"></ion-icon> Export CSV
                    </a>
                </div>

                <!-- KPIs -->
                <div class="om-kpis">
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-blue"><ion-icon name="people"></ion-icon></span>Customers</div>
                        <div class="om-kpi-value" id="k-customers">0</div>
                    </div>
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-green"><ion-icon name="checkmark-circle"></ion-icon></span>Paying customers</div>
                        <div class="om-kpi-value" id="k-paying">0</div>
                    </div>
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-teal"><ion-icon name="wallet-outline"></ion-icon></span>Verified spend</div>
                        <div class="om-kpi-value" id="k-spend">0</div>
                    </div>
                </div>

                <!-- Filters -->
                <div class="om-card om-toolbar">
                    <div class="om-toolbar-row">
                        <label class="om-search">
                            <ion-icon name="search-outline"></ion-icon>
                            <input id="f-search" class="om-input" type="search" maxlength="100" autocomplete="off" placeholder="Search name, email, username or ID..." aria-label="Search customers">
                        </label>

                        <select id="f-sort" class="om-select" aria-label="Sort by">
                            <option value="recent">Latest order</option>
                            <option value="spend">Highest spend</option>
                            <option value="orders">Most orders</option>
                            <option value="name">Name (A–Z)</option>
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
                            <option value="orders">By order date</option>
                            <option value="signup">By sign-up date</option>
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

                    <div class="om-tabs" id="f-type" role="group" aria-label="Customer type">
                        <button type="button" class="om-tab" data-type="all">All</button>
                        <button type="button" class="om-tab" data-type="paying">Paying customers</button>
                        <button type="button" class="om-tab" data-type="non_paying">Pending / unpaid only</button>
                    </div>
                </div>

                <!-- Table -->
                <div class="om-card om-table-card" id="om-table-card">
                    <div class="om-progress"></div>
                    <div class="om-table-wrap">
                        <table class="om-table">
                            <thead>
                                <tr>
                                    <th>Customer</th>
                                    <th>Orders</th>
                                    <th>Spent</th>
                                    <th class="om-hide-sm">Last order</th>
                                    <th class="om-hide-sm">Status</th>
                                    <th class="om-right"><span class="sr-only">Open</span></th>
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

    <!-- Customer drawer -->
    <div class="om-overlay" id="om-overlay" hidden></div>
    <aside class="om-drawer" id="om-drawer" role="dialog" aria-modal="true" aria-labelledby="om-drawer-name" aria-hidden="true">
        <div class="om-drawer-head">
            <div>
                <small>Customer profile</small>
                <h3 id="om-drawer-name"></h3>
            </div>
            <button type="button" class="om-x" id="om-drawer-close" aria-label="Close"><ion-icon name="close-outline"></ion-icon></button>
        </div>
        <div class="om-drawer-body" id="om-drawer-body"></div>
    </aside>

    <div class="om-toasts" id="om-toasts" aria-live="polite"></div>

    <?php include 'includes/footer.php'; ?>

    <script>
    (function () {
        'use strict';

        var ENDPOINT = location.pathname;   // works with the pretty (extension-less) URL
        var INITIAL = <?php echo json_encode($payload, $json_flags); ?>;

        var DEFAULTS = { search: '', type: 'all', range: 'all', from: '', to: '', basis: 'orders', sort: 'recent', per_page: 20, page: 1 };
        var state = Object.assign({}, DEFAULTS, INITIAL.filters);
        var data = INITIAL;
        var ctrl = null;
        var openId = null;
        var lastFocus = null;
        var historyCache = {};

        var $ = function (s, r) { return (r || document).querySelector(s); };
        var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
        var esc = function (s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        };
        var num = function (n) { return Number(n || 0).toLocaleString(); };
        var slug = function (s) {
            var k = String(s || '').toLowerCase();
            return ['paid', 'pending', 'failed', 'refunded', 'delivered', 'revoked'].indexOf(k) > -1 ? k : 'neutral';
        };
        var initials = function (name) {
            var p = String(name || '?').trim().split(/\s+/);
            return ((p[0] || '?').charAt(0) + (p.length > 1 ? p[p.length - 1].charAt(0) : '')).toUpperCase();
        };

        var el = {
            card: $('#om-table-card'), body: $('#om-body'), showing: $('#om-showing'), pager: $('#om-pager'),
            search: $('#f-search'), sort: $('#f-sort'), range: $('#f-range'), basis: $('#f-basis'), custom: $('#f-custom'),
            from: $('#f-from'), to: $('#f-to'), per: $('#f-per'), reset: $('#f-reset'), tabs: $$('#f-type .om-tab'),
            exportBtn: $('#om-export'),
            overlay: $('#om-overlay'), drawer: $('#om-drawer'), drawerBody: $('#om-drawer-body'), drawerName: $('#om-drawer-name'),
            toasts: $('#om-toasts')
        };

        /* ---------- Query string helpers ---------- */
        function params(includePage) {
            var p = new URLSearchParams();
            if (state.search) p.set('search', state.search);
            if (state.type !== 'all') p.set('type', state.type);
            if (state.sort !== 'recent') p.set('sort', state.sort);
            if (state.range !== 'all') {
                p.set('range', state.range);
                if (state.basis !== 'orders') p.set('basis', state.basis);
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

        function toast(msg) {
            var t = document.createElement('div');
            t.className = 'om-toast';
            t.setAttribute('role', 'status');
            t.innerHTML = '<ion-icon name="close-circle"></ion-icon><div>' + esc(msg) + '</div>';
            el.toasts.appendChild(t);
            setTimeout(function () {
                t.classList.add('is-leaving');
                setTimeout(function () { t.remove(); }, 220);
            }, 4800);
        }

        function getJson(url, signal) {
            return fetch(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                credentials: 'same-origin',
                signal: signal
            }).then(function (res) {
                if (res.status === 401 || res.status === 403) {
                    return res.json().catch(function () { return {}; }).then(function (j) {
                        if (j.redirect) { location.href = j.redirect; } else { toast(j.message || 'Access denied.'); }
                        throw new Error('handled');
                    });
                }
                if (!res.ok) throw new Error('load');
                return res.json();
            });
        }

        /* ---------- Loading ---------- */
        function load(mode) {
            if (ctrl) ctrl.abort();
            var mine = ctrl = new AbortController();
            el.card.classList.add('is-loading');

            return getJson(urlFor(params(true), 'ajax=1'), mine.signal).then(function (json) {
                data = json;
                state.page = json.pagination.page;
                render();
                var url = urlFor(params(true));
                history[mode === 'replace' ? 'replaceState' : 'pushState']({}, '', url);
            }).catch(function (e) {
                if (e.name === 'AbortError' || e.message === 'handled') return;
                toast('Could not load customers. Please try again.');
            }).then(function () {
                if (mine === ctrl) el.card.classList.remove('is-loading');
            });
        }

        function applyFilters() { state.page = 1; load('push'); }

        /* ---------- Rendering ---------- */
        function render() {
            var k = data.kpis;
            $('#k-customers').textContent = num(k.customers);
            $('#k-paying').textContent = num(k.paying);
            $('#k-spend').textContent = k.spend;

            renderRows();
            renderPager();
            syncControls();

            var p = params(false);
            p.set('export', '1');
            el.exportBtn.setAttribute('href', urlFor(p));
        }

        function renderRows() {
            if (!data.customers.length) {
                el.body.innerHTML = '<tr><td colspan="6"><div class="om-empty"><ion-icon name="people-outline"></ion-icon>' +
                    '<p>No customers match these filters.</p></div></td></tr>';
                return;
            }
            el.body.innerHTML = data.customers.map(function (c) {
                return '<tr data-id="' + c.id + '" tabindex="0">' +
                    '<td><div class="om-who"><span class="om-avatar">' + esc(initials(c.name)) + '</span>' +
                        '<div class="om-who-text"><div class="om-name">' + esc(c.name) + '</div>' +
                        '<div class="om-email">' + esc(c.email) + '</div></div></div></td>' +
                    '<td><span class="om-amount">' + num(c.orders) + '</span></td>' +
                    '<td><span class="om-amount">' + esc(c.spent) + '</span></td>' +
                    '<td class="om-hide-sm">' + esc(c.last_order || 'N/A') + '</td>' +
                    '<td class="om-hide-sm"><span class="om-pill ' + (c.paying ? 'p-paid' : 'p-neutral') + '">' + (c.paying ? 'Paying' : 'No payments') + '</span></td>' +
                    '<td class="om-right"><ion-icon class="om-chev" name="chevron-forward-outline"></ion-icon></td>' +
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
                ? 'Showing <b>' + num(pg.from) + '&ndash;' + num(pg.to) + '</b> of <b>' + num(pg.total) + '</b> customers'
                : 'No customers';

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
                var on = b.dataset.type === state.type;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            el.reset.hidden = !(state.search || state.type !== 'all' || state.range !== 'all');
        }

        /* ---------- Drawer ---------- */
        function findCustomer(id) {
            for (var i = 0; i < data.customers.length; i++) { if (data.customers[i].id === id) return data.customers[i]; }
            return null;
        }

        function historyHtml(list) {
            if (!list.length) return '<div class="om-h-note">No orders yet.</div>';
            return '<div class="om-history">' + list.map(function (o) {
                return '<div class="om-h-item">' +
                    '<div style="min-width:0"><div class="om-h-title">' + esc(o.title) + '</div>' +
                    '<div class="om-mono">' + esc(o.ref) + ' &middot; ' + esc(o.date) + '</div></div>' +
                    '<div class="om-h-side"><span class="om-amount" style="font-size:13px">' + esc(o.net) + '</span>' +
                    '<span><span class="om-pill p-' + slug(o.payment) + '">' + esc(o.payment) + '</span> ' +
                    '<span class="om-pill p-' + slug(o.delivery) + '">' + esc(o.delivery) + '</span></span></div></div>';
            }).join('') + '</div>';
        }

        function drawerHtml(c) {
            return '' +
            '<div class="om-box om-grid2">' +
                '<div><span class="om-k">Email address</span><span class="om-v">' + esc(c.email || 'N/A') + '</span></div>' +
                '<div><span class="om-k">Phone</span><span class="om-v">' + esc(c.phone || 'N/A') + '</span></div>' +
                '<div><span class="om-k">Total orders</span><span class="om-v is-blue">' + num(c.orders) + (c.orders === 1 ? ' order' : ' orders') + '</span></div>' +
                '<div><span class="om-k">Spend</span><span class="om-v is-green">' + esc(c.spent) + '</span></div>' +
                '<div><span class="om-k">Customer since</span><span class="om-v">' + esc(c.registered || 'N/A') + '</span></div>' +
                '<div><span class="om-k">Last order</span><span class="om-v">' + esc(c.last_order || 'N/A') + '</span></div>' +
            '</div>' +
            '<div><h5 class="om-section-title">Purchased digital resources and entitlements</h5>' +
                '<div id="om-history"><div class="om-h-note">Loading orders...</div></div></div>' +
            '<div style="text-align:right"><a class="om-btn om-btn-primary" href="orders?search=' + encodeURIComponent(c.email || c.username) + '">View in orders book</a></div>';
        }

        function loadHistory(id) {
            var slot = function () { return openId === id ? $('#om-history') : null; };
            if (historyCache[id]) { slot().innerHTML = historyHtml(historyCache[id]); return; }

            getJson(ENDPOINT + '?ajax=history&user_id=' + encodeURIComponent(id)).then(function (j) {
                if (!j.ok) throw new Error('load');
                historyCache[id] = j.orders;
                var s = slot();
                if (s) s.innerHTML = historyHtml(j.orders);
            }).catch(function (e) {
                if (e.message === 'handled') return;
                var s = slot();
                if (s) s.innerHTML = '<div class="om-h-note">Could not load order history. Close this panel and try again.</div>';
            });
        }

        function openDrawer(id) {
            var c = findCustomer(id);
            if (!c) return;
            lastFocus = document.activeElement;
            openId = id;
            el.drawerName.textContent = c.name;
            el.drawerBody.innerHTML = drawerHtml(c);
            el.overlay.hidden = false;
            el.drawer.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            requestAnimationFrame(function () {
                el.overlay.classList.add('is-open');
                el.drawer.classList.add('is-open');
                $('#om-drawer-close').focus();
            });
            loadHistory(id);
        }

        function closeDrawer() {
            if (openId === null) return;
            openId = null;
            el.overlay.classList.remove('is-open');
            el.drawer.classList.remove('is-open');
            el.drawer.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = '';
            setTimeout(function () { if (openId === null) el.overlay.hidden = true; }, 220);
            if (lastFocus && lastFocus.focus) lastFocus.focus();
        }

        /* ---------- Events ---------- */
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
            b.addEventListener('click', function () { state.type = b.dataset.type; applyFilters(); });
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

        el.body.addEventListener('click', function (e) {
            var tr = e.target.closest('tr[data-id]');
            if (tr) openDrawer(Number(tr.dataset.id));
        });
        el.body.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' && e.key !== ' ') return;
            var tr = e.target.closest('tr[data-id]');
            if (tr) { e.preventDefault(); openDrawer(Number(tr.dataset.id)); }
        });

        $('#om-drawer-close').addEventListener('click', closeDrawer);
        el.overlay.addEventListener('click', closeDrawer);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeDrawer(); });

        window.addEventListener('popstate', function () {
            var q = new URLSearchParams(location.search);
            state = Object.assign({}, DEFAULTS, {
                search: q.get('search') || '',
                type: q.get('type') || 'all',
                sort: q.get('sort') || 'recent',
                range: q.get('range') || 'all',
                basis: q.get('basis') || 'orders',
                from: q.get('from') || '',
                to: q.get('to') || '',
                per_page: Number(q.get('per_page')) || 20,
                page: Math.max(1, Number(q.get('page')) || 1)
            });
            load('replace');
        });

        /* ---------- First paint (data is embedded, no extra request) ---------- */
        render();
        history.replaceState({}, '', urlFor(params(true)));
    })();
    </script>
</body>
</html>