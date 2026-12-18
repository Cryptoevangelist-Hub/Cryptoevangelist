<?php
ob_start();
session_start();
require_once '../db.php';
require_once '../includes/send_mail.php';

// Dates are filtered in West Africa Time unless db.php already chose a timezone.
if (date_default_timezone_get() === 'UTC') {
    date_default_timezone_set('Africa/Lagos');
}

// Financial admin page: never cache, never frame.
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, max-age=0');

const OM_STATUSES = ['Paid', 'Pending', 'Failed', 'Refunded'];
const OM_METHODS  = ['bank_transfer', 'card', 'usdt', 'btc'];
const OM_RANGES   = ['all', 'today', 'yesterday', '7d', '30d', 'this_month', 'last_month', 'this_year', 'custom'];
const OM_PER_PAGE = [10, 20, 50, 100];
const OM_ACTIONS  = ['approve_order', 'revoke_delivery', 'refund_order', 'resend_email'];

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

/** Run a prepared write statement. Throws on failure. */
function db_exec(mysqli $conn, string $sql, string $types = '', array $params = []): int
{
    $st = $conn->prepare($sql);
    if (!$st) { throw new RuntimeException($conn->error); }
    if ($types !== '') { $st->bind_param($types, ...$params); }
    if (!$st->execute()) {
        $err = $st->error;
        $st->close();
        throw new RuntimeException($err);
    }
    $n = $st->affected_rows;
    $st->close();
    return (int)$n;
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

function thumb_url(?string $t): string
{
    $t = trim((string)$t);
    if ($t === '') { return ''; }
    if (preg_match('#^https?://#i', $t)) { return $t; }
    if (preg_match('#^[a-z][a-z0-9+.\-]*:|^//#i', $t)) { return ''; } // block javascript:, data:, protocol-relative
    return '../' . ltrim(str_replace('../', '', $t), '/');
}

function site_base_url(): string
{
    if (defined('SITE_URL') && SITE_URL) {
        return rtrim((string)SITE_URL, '/');
    }
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/i', $host)) {
        throw new RuntimeException('Invalid host header.');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** Whitelist and normalise every filter that comes from the URL. */
function read_filters(array $src): array
{
    $status = str_param($src, 'status', 'all');
    if (!in_array($status, OM_STATUSES, true)) { $status = 'all'; }

    $method = str_param($src, 'method', 'all');
    if (!in_array($method, OM_METHODS, true)) { $method = 'all'; }

    $range = str_param($src, 'range', 'all');
    if (!in_array($range, OM_RANGES, true)) { $range = 'all'; }

    $from = $to = '';
    if ($range === 'custom') {
        $from = valid_date(str_param($src, 'from'));
        $to   = valid_date(str_param($src, 'to'));
        if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }
    }

    $per_page = (int)str_param($src, 'per_page', '20');
    if (!in_array($per_page, OM_PER_PAGE, true)) { $per_page = 20; }

    return [
        'search'   => mb_substr(trim(str_param($src, 'search')), 0, 100),
        'status'   => $status,
        'method'   => $method,
        'range'    => $range,
        'from'     => $from,
        'to'       => $to,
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
 * Builds the WHERE clause. $full=false gives only the date part (used by KPI cards).
 * Returns [sql, types, params].
 */
function build_where(array $f, bool $full): array
{
    $w = ['1=1'];
    $params = [];
    $types = '';

    [$start, $end] = resolve_date_range($f);
    if ($start !== null) { $w[] = 'o.created_at >= ?'; $params[] = $start; $types .= 's'; }
    if ($end !== null)   { $w[] = 'o.created_at < ?';  $params[] = $end;   $types .= 's'; }

    if ($full) {
        if ($f['status'] !== 'all') { $w[] = 'o.payment_status = ?'; $params[] = $f['status']; $types .= 's'; }
        if ($f['method'] !== 'all') { $w[] = 'o.payment_method = ?'; $params[] = $f['method']; $types .= 's'; }
        if ($f['search'] !== '') {
            $w[] = '(o.order_ref LIKE ? OR o.customer_name LIKE ? OR o.customer_email LIKE ? OR b.title LIKE ? OR c.title LIKE ?)';
            $like = '%' . addcslashes($f['search'], '%_\\') . '%';
            for ($i = 0; $i < 5; $i++) { $params[] = $like; }
            $types .= 'sssss';
        }
    }

    return [implode(' AND ', $w), $types, $params];
}

function fetch_order(mysqli $conn, int $id, bool $lock): ?array
{
    $rows = db_rows($conn, 'SELECT * FROM orders WHERE id = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''), 'i', [$id]);
    return $rows[0] ?? null;
}

function build_payload(mysqli $conn, array $f): array
{
    // KPI cards follow the selected date range
    [$kw, $kt, $kp] = build_where($f, false);
    $k = db_rows($conn, "
        SELECT COALESCE(SUM(o.payment_status = 'Paid'), 0)     AS paid,
               COALESCE(SUM(o.payment_status = 'Pending'), 0)  AS pending,
               COALESCE(SUM(o.payment_status = 'Failed'), 0)   AS failed,
               COALESCE(SUM(o.payment_status = 'Refunded'), 0) AS refunded,
               COALESCE(SUM(CASE WHEN o.payment_status = 'Paid' THEN o.net_amount ELSE 0 END), 0) AS revenue
        FROM orders o WHERE $kw", $kt, $kp)[0] ?? [];

    $sym_rows = db_rows($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
    $symbol = trim((string)($sym_rows[0]['setting_value'] ?? ''));
    if ($symbol === '') { $symbol = '₦'; }

    [$where, $types, $params] = build_where($f, true);

    $total = (int)(db_rows($conn, "
        SELECT COUNT(o.id) AS total
        FROM orders o
        LEFT JOIN books b ON (o.item_type = 'book' AND o.item_id = b.id)
        LEFT JOIN courses c ON (o.item_type = 'course' AND o.item_id = c.id)
        WHERE $where", $types, $params)[0]['total'] ?? 0);

    $per    = $f['per_page'];
    $pages  = max(1, (int)ceil($total / $per));
    $page   = min($f['page'], $pages);
    $offset = ($page - 1) * $per;

    $rows = db_rows($conn, "
        SELECT o.*,
               COALESCE(b.title, c.title, 'Digital Product') AS item_title,
               COALESCE(b.thumbnail, c.thumbnail, '') AS item_thumb,
               u.username
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.id
        LEFT JOIN books b ON (o.item_type = 'book' AND o.item_id = b.id)
        LEFT JOIN courses c ON (o.item_type = 'course' AND o.item_id = c.id)
        WHERE $where
        ORDER BY o.created_at DESC, o.id DESC
        LIMIT ? OFFSET ?", $types . 'ii', array_merge($params, [$per, $offset]));

    $orders = [];
    foreach ($rows as $r) {
        $ts = strtotime((string)$r['created_at']);
        $orders[] = [
            'id'              => (int)$r['id'],
            'ref'             => (string)$r['order_ref'],
            'name'            => (string)(($r['customer_name'] ?? '') ?: ($r['username'] ?? '')),
            'email'           => (string)($r['customer_email'] ?? ''),
            'type'            => ucfirst((string)$r['item_type']),
            'item_title'      => (string)$r['item_title'],
            'thumb'           => thumb_url($r['item_thumb'] ?? ''),
            'date'            => date('M d, Y', $ts),
            'time'            => date('h:i A', $ts),
            'paid_at'         => !empty($r['paid_at']) ? date('M d, Y · h:i A', strtotime((string)$r['paid_at'])) : '',
            'gross'           => money($symbol, $r['gross_amount'] ?? 0),
            'has_discount'    => (float)($r['discount_amount'] ?? 0) > 0,
            'discount'        => money($symbol, $r['discount_amount'] ?? 0),
            'coupon'          => (string)($r['coupon_code'] ?? ''),
            'fee'             => money($symbol, $r['gateway_fee'] ?? 0),
            'net'             => money($symbol, $r['net_amount'] ?? 0),
            'method'          => ucwords(str_replace('_', ' ', (string)($r['payment_method'] ?? ''))),
            'provider'        => strtoupper((string)($r['payment_provider'] ?? '')),
            'gateway_ref'     => (string)($r['gateway_reference'] ?? ''),
            'payment_status'  => (string)$r['payment_status'],
            'delivery_status' => (string)$r['delivery_status'],
            'settlement'      => (string)($r['settlement_status'] ?? 'Pending'),
        ];
    }

    return [
        'orders'     => $orders,
        'kpis'       => [
            'paid'     => (int)($k['paid'] ?? 0),
            'pending'  => (int)($k['pending'] ?? 0),
            'failed'   => (int)($k['failed'] ?? 0),
            'refunded' => (int)($k['refunded'] ?? 0),
            'revenue'  => money($symbol, $k['revenue'] ?? 0),
        ],
        'pagination' => [
            'page'     => $page,
            'pages'    => $pages,
            'total'    => $total,
            'per_page' => $per,
            'from'     => $total ? $offset + 1 : 0,
            'to'       => $total ? $offset + count($orders) : 0,
        ],
        'filters'    => array_merge($f, ['page' => $page]),
    ];
}

/** Approve / revoke / refund / resend. Returns a response array for the UI. */
function handle_order_action(mysqli $conn, string $action, int $order_id): array
{
    // Resend does not touch the database, so no transaction or row lock.
    if ($action === 'resend_email') {
        $order = fetch_order($conn, $order_id, false);
        if (!$order) { return ['ok' => false, 'type' => 'danger', 'message' => 'Order not found.']; }

        $buyer_mail = trim((string)($order['customer_email'] ?? ''));
        if (!filter_var($buyer_mail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'type' => 'danger', 'message' => 'This order has no valid customer email.'];
        }

        if (send_order_fulfillment_email($conn, $order_id) === false) {
            return ['ok' => false, 'type' => 'danger', 'message' => 'The email could not be sent. Check your mail settings.'];
        }
        return ['ok' => true, 'type' => 'info', 'message' => "Confirmation & access email resent to $buyer_mail."];
    }

    $conn->begin_transaction();
    try {
        $order = fetch_order($conn, $order_id, true);
        if (!$order) {
            $conn->rollback();
            return ['ok' => false, 'type' => 'danger', 'message' => 'Order not found.'];
        }

        $buyer_id  = (int)$order['user_id'];
        $item_type = (string)$order['item_type'];
        $item_id   = (int)$order['item_id'];
        $order_ref = (string)$order['order_ref'];
        $is_book   = ($item_type === 'book');

        if ($action === 'approve_order') {
            $was_done = ($order['payment_status'] === 'Paid' && $order['delivery_status'] === 'Delivered');

            db_exec($conn, "UPDATE orders SET payment_status = 'Paid', delivery_status = 'Delivered', paid_at = IFNULL(paid_at, NOW()), updated_at = NOW() WHERE id = ?", 'i', [$order_id]);

            if ($is_book) {
                db_exec($conn, 'INSERT IGNORE INTO book_sales (user_id, book_id, transaction_id, created_at) VALUES (?, ?, ?, NOW())', 'iis', [$buyer_id, $item_id, $order_ref]);
                $url = 'book-details?id=' . $item_id;
            } else {
                db_exec($conn, 'INSERT IGNORE INTO enrollments (user_id, course_id, enrolled_at) VALUES (?, ?, NOW())', 'ii', [$buyer_id, $item_id]);
                $url = 'course-watch?id=' . $item_id;
            }

            if (!$was_done) { // avoid duplicate notifications on repeat approvals
                db_exec($conn, 'INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())', 'isss',
                    [$buyer_id, 'Payment Approved', "Your order ($order_ref) has been verified and unlocked.", $url]);
            }

            $conn->commit();

            // Send confirmation email outside the DB transaction lock (only on first approval)
            if (!$was_done) {
                $mail_sent = send_order_fulfillment_email($conn, $order_id);
                if (!$mail_sent) {
                    return ['ok' => true, 'type' => 'warning', 'message' => "Order $order_ref approved and unlocked, but the confirmation email could not be sent."];
                }
                return ['ok' => true, 'type' => 'success', 'message' => "Order $order_ref approved, unlocked, and confirmation email sent."];
            }

            return ['ok' => true, 'type' => 'success', 'message' => "Order $order_ref approved and digital access delivered."];
        }

        if ($action === 'revoke_delivery') {
            db_exec($conn, "UPDATE orders SET delivery_status = 'Revoked', updated_at = NOW() WHERE id = ?", 'i', [$order_id]);

            if ($is_book) {
                db_exec($conn, 'DELETE FROM book_sales WHERE user_id = ? AND book_id = ?', 'ii', [$buyer_id, $item_id]);
            } else {
                db_exec($conn, 'DELETE FROM enrollments WHERE user_id = ? AND course_id = ?', 'ii', [$buyer_id, $item_id]);
            }

            $conn->commit();
            return ['ok' => true, 'type' => 'warning', 'message' => "Delivery revoked for order $order_ref. User access removed."];
        }

        if ($action === 'refund_order') {
            $was_refunded = ($order['payment_status'] === 'Refunded');

            db_exec($conn, "UPDATE orders SET payment_status = 'Refunded', delivery_status = 'Revoked', updated_at = NOW() WHERE id = ?", 'i', [$order_id]);

            if ($is_book) {
                db_exec($conn, 'DELETE FROM book_sales WHERE user_id = ? AND book_id = ?', 'ii', [$buyer_id, $item_id]);
            } else {
                db_exec($conn, 'DELETE FROM enrollments WHERE user_id = ? AND course_id = ?', 'ii', [$buyer_id, $item_id]);
            }

            if (!$was_refunded) {
                db_exec($conn, 'INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())', 'isss',
                    [$buyer_id, 'Payment Refunded', "Order $order_ref has been marked as refunded.", 'help']);
            }

            $conn->commit();
            return ['ok' => true, 'type' => 'danger', 'message' => "Order $order_ref marked as refunded and access revoked."];
        }

        $conn->rollback();
        return ['ok' => false, 'type' => 'danger', 'message' => 'Unknown action.'];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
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
// 2. HANDLE OPERATIONAL ACTIONS (AJAX POST, CSRF protected)
// -------------------------------------------------------------
if ($is_post) {
    if (!hash_equals($csrf_token, str_param($_POST, 'csrf_token'))) {
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Security token expired. Please refresh the page and try again.'], 419);
    }

    $action   = str_param($_POST, 'action_type');
    $order_id = (int)str_param($_POST, 'order_id', '0');

    if (!in_array($action, OM_ACTIONS, true) || $order_id < 1) {
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Invalid request.'], 400);
    }

    try {
        json_out(handle_order_action($conn, $action, $order_id));
    } catch (Throwable $e) {
        error_log('[orders admin] ' . $action . ' #' . $order_id . ' failed: ' . $e->getMessage());
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Something went wrong. No changes were saved.'], 500);
    }
}

// -------------------------------------------------------------
// 3. FILTERS
// -------------------------------------------------------------
$filters = read_filters($_GET);

// -------------------------------------------------------------
// 4. CSV EXPORT (all rows matching the filters, ignoring pagination)
// -------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level() > 0) { ob_end_clean(); }

    $merchant_entity = 'Ezyswap Solutions Limited';
    $filename = 'CEH_Orders_Export_' . date('Y-m-d_His') . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

    $put = static function (array $row) use ($output) { fputcsv($output, $row, ',', '"', ''); };

    $put([
        'Order Reference', 'Transaction Date (WAT)', 'Merchant Entity', 'Customer Name', 'Customer Email',
        'Product Type', 'Product Title', 'Currency', 'Gross Payment', 'Discount Deduction', 'Coupon Code',
        'Gateway Processing Fee', 'Net Settlement', 'Payment Method', 'Payment Provider',
        'Payment Reference / TXID', 'Payment Status', 'Delivery Status', 'Settlement Status', 'Paid At',
    ]);

    [$where, $types, $params] = build_where($filters, true);
    $exp_stmt = $conn->prepare("
        SELECT o.*, COALESCE(b.title, c.title, 'Digital Product') AS item_title, u.username
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.id
        LEFT JOIN books b ON (o.item_type = 'book' AND o.item_id = b.id)
        LEFT JOIN courses c ON (o.item_type = 'course' AND o.item_id = c.id)
        WHERE $where
        ORDER BY o.created_at DESC, o.id DESC");
    if ($types !== '') { $exp_stmt->bind_param($types, ...$params); }
    $exp_stmt->execute();
    $exp_res = $exp_stmt->get_result();

    while ($exp_res && ($row = $exp_res->fetch_assoc())) {
        $put([
            csv_safe($row['order_ref']),
            date('Y-m-d H:i:s', strtotime((string)$row['created_at'])),
            $merchant_entity,
            csv_safe(($row['customer_name'] ?? '') ?: ($row['username'] ?? '')),
            csv_safe($row['customer_email'] ?? ''),
            ucfirst((string)$row['item_type']),
            csv_safe($row['item_title']),
            $row['currency'] ?? '',
            number_format((float)$row['gross_amount'], 2, '.', ''),
            number_format((float)$row['discount_amount'], 2, '.', ''),
            csv_safe(($row['coupon_code'] ?? '') ?: 'None'),
            number_format((float)$row['gateway_fee'], 2, '.', ''),
            number_format((float)$row['net_amount'], 2, '.', ''),
            ucwords(str_replace('_', ' ', (string)$row['payment_method'])),
            strtoupper((string)$row['payment_provider']),
            csv_safe(($row['gateway_reference'] ?? '') ?: 'N/A'),
            $row['payment_status'],
            $row['delivery_status'],
            $row['settlement_status'] ?? 'Pending',
            !empty($row['paid_at']) ? date('Y-m-d H:i:s', strtotime((string)$row['paid_at'])) : 'Unpaid',
        ]);
    }
    fclose($output);
    exit;
}

// -------------------------------------------------------------
// 5. DATA (JSON for AJAX, embedded for first paint)
// -------------------------------------------------------------
try {
    $payload = build_payload($conn, $filters);
} catch (Throwable $e) {
    error_log('[orders admin] list failed: ' . $e->getMessage());
    if (is_ajax()) {
        json_out(['ok' => false, 'type' => 'danger', 'message' => 'Could not load orders.'], 500);
    }
    http_response_code(500);
    die('Could not load orders.');
}

if (is_ajax()) {
    json_out($payload);
}

$json_flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Orders Management - CEH Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?php echo h($csrf_token); ?>">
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
        html.night-mode .om-page input,
        html.night-mode .om-page select,
        html.night-mode .om-drawer input { color-scheme: dark; }

        .om-page [hidden], .om-drawer [hidden], .om-confirm[hidden], .om-overlay[hidden] { display: none !important; }
        .om-page, .om-drawer, .om-confirm, .om-toasts { font-feature-settings: "tnum" 1, "cv11" 1; }
        .om-page *, .om-drawer *, .om-confirm * { box-sizing: border-box; }
        .om-page button, .om-drawer button, .om-confirm button { font-family: inherit; cursor: pointer; }
        .om-page button:focus-visible, .om-drawer button:focus-visible, .om-confirm button:focus-visible,
        .om-page a:focus-visible, .om-page input:focus-visible, .om-page select:focus-visible,
        .om-table tr:focus-visible {
            outline: 2px solid var(--om-accent); outline-offset: 2px;
        }

        /* Header */
        .om-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 24px; }
        .om-title { display: flex; align-items: center; gap: 10px; }
        .om-title h1 { margin: 0; font-size: 1.625rem; line-height: 1.2; font-weight: 700; letter-spacing: -.02em; color: var(--om-text); }
        .om-tag { font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 999px; background: var(--om-accent-soft); color: var(--om-accent); }
        .om-sub-head { margin: 6px 0 0; font-size: 14px; color: var(--om-muted); }

        /* Buttons */
        .om-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; height: 40px; padding: 0 16px; border-radius: 10px; font-size: 13px; font-weight: 600; border: 1px solid var(--om-line); background: var(--om-card); color: var(--om-text); transition: background .15s, border-color .15s, opacity .15s; text-decoration: none; white-space: nowrap; }
        .om-btn:hover { background: var(--om-soft); text-decoration: none; color: var(--om-text); }
        .om-btn ion-icon { font-size: 16px; }
        .om-btn-primary { background: var(--om-ink); border-color: var(--om-ink); color: var(--om-ink-text); }
        .om-btn-primary:hover { background: var(--om-ink); color: var(--om-ink-text); opacity: .88; }
        .om-btn-green { background: #15803d; border-color: #15803d; color: #fff; }
        .om-btn-green:hover { background: #166534; color: #fff; }
        .om-btn-danger { background: #dc2626; border-color: #dc2626; color: #fff; }
        .om-btn-danger:hover { background: #b91c1c; color: #fff; }
        .om-btn-amber { background: var(--om-amber-bg); border-color: transparent; color: var(--om-amber); }
        .om-btn-amber:hover { background: var(--om-amber-bg); filter: brightness(.96); color: var(--om-amber); }
        .om-btn-red-soft { background: var(--om-red-bg); border-color: transparent; color: var(--om-red); }
        .om-btn-red-soft:hover { background: var(--om-red-bg); filter: brightness(.96); color: var(--om-red); }
        .om-btn:disabled { opacity: .45; cursor: not-allowed; }
        .om-btn-sm { height: 34px; padding: 0 12px; font-size: 12px; }

        /* KPI cards */
        .om-kpis { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-bottom: 20px; }
        @media (min-width: 900px) { .om-kpis { grid-template-columns: repeat(5, minmax(0, 1fr)); } }
        .om-kpi { background: var(--om-card); border: 1px solid var(--om-line); border-radius: 14px; padding: 16px 18px; box-shadow: var(--om-shadow); min-width: 0; }
        .om-kpi-label { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--om-muted); font-weight: 500; }
        .om-kpi-icon { width: 26px; height: 26px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; font-size: 15px; flex: none; }
        .om-kpi-value { margin-top: 10px; font-size: 1.625rem; line-height: 1.1; font-weight: 700; letter-spacing: -.02em; color: var(--om-text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .om-kpi-revenue { grid-column: span 2; }
        @media (min-width: 900px) { .om-kpi-revenue { grid-column: span 1; } }
        .i-green { background: var(--om-green-bg); color: var(--om-green); }
        .i-amber { background: var(--om-amber-bg); color: var(--om-amber); }
        .i-red   { background: var(--om-red-bg);   color: var(--om-red); }
        .i-slate { background: var(--om-slate-bg); color: var(--om-slate); }
        .i-teal  { background: var(--om-accent-soft); color: var(--om-accent); }

        /* Cards */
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
        .om-ref { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-weight: 700; font-size: 13px; }
        .om-cust { color: var(--om-text); margin-top: 2px; font-weight: 500; }
        .om-prod { color: var(--om-faint); margin-top: 2px; font-size: 12px; max-width: 280px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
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
        .om-drawer-head h3 { margin: 2px 0 0; font-size: 1.125rem; font-weight: 700; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; word-break: break-all; color: var(--om-text); }
        .om-x { width: 34px; height: 34px; border-radius: 9px; border: 0; background: transparent; color: var(--om-muted); font-size: 22px; display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .om-x:hover { background: var(--om-soft); color: var(--om-text); }
        .om-drawer-body { flex: 1; overflow-y: auto; padding: 20px 24px 28px; display: flex; flex-direction: column; gap: 22px; }
        .om-section-title { font-size: 13px; font-weight: 600; color: var(--om-muted); margin: 0 0 8px; }
        .om-box { background: var(--om-soft); border: 1px solid var(--om-line); border-radius: 12px; padding: 14px; }
        .om-product { display: flex; align-items: center; gap: 12px; }
        .om-thumb { width: 48px; height: 56px; border-radius: 8px; object-fit: cover; flex: none; background: var(--om-slate-bg); display: flex; align-items: center; justify-content: center; color: var(--om-faint); font-size: 20px; }
        .om-product-info { min-width: 0; }
        .om-product-info .t { font-size: 12px; font-weight: 600; color: var(--om-accent); }
        .om-product-info h4 { margin: 2px 0; font-size: 14px; font-weight: 600; color: var(--om-text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .om-product-info .d { font-size: 12px; color: var(--om-faint); }
        .om-grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .om-k { display: block; font-size: 12px; color: var(--om-faint); }
        .om-v { font-weight: 600; font-size: 13px; word-break: break-word; color: var(--om-text); }
        .om-line { display: flex; justify-content: space-between; gap: 16px; font-size: 13px; padding: 5px 0; }
        .om-line > span:first-child { color: var(--om-muted); }
        .om-line > :last-child { font-weight: 600; text-align: right; color: var(--om-text); }
        .om-line.is-green > * { color: var(--om-green) !important; }
        .om-line.is-red > * { color: var(--om-red) !important; }
        .om-line.is-total { border-top: 1px dashed var(--om-line); margin-top: 6px; padding-top: 10px; font-size: 14px; }
        .om-line.is-total > :last-child { color: var(--om-accent); font-size: 16px; font-weight: 700; }
        .om-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; user-select: all; word-break: break-all; }
        .om-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .om-status-row { display: flex; gap: 8px; flex-wrap: wrap; }

        /* Confirm dialog */
        .om-confirm { position: fixed; inset: 0; z-index: 10010; background: rgba(15, 23, 42, .5); display: flex; align-items: center; justify-content: center; padding: 20px; }
        .om-confirm-box { width: 100%; max-width: 400px; background: var(--om-card); border: 1px solid var(--om-line); border-radius: 16px; padding: 22px; box-shadow: var(--om-pop); color: var(--om-text); }
        .om-confirm-box h4 { margin: 0 0 6px; font-size: 16px; font-weight: 700; color: var(--om-text); }
        .om-confirm-box p { margin: 0 0 18px; font-size: 14px; color: var(--om-muted); line-height: 1.5; }
        .om-confirm-actions { display: flex; justify-content: flex-end; gap: 8px; }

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
                            <h1>Orders management</h1>
                            <span class="om-tag">Monetization</span>
                        </div>
                        <p class="om-sub-head">Track transactions, verification, digital delivery and accounting reconciliation.</p>
                    </div>
                    <a id="om-export" class="om-btn om-btn-primary" href="orders?export=csv">
                        <ion-icon name="download-outline"></ion-icon> Export CSV
                    </a>
                </div>

                <!-- KPIs -->
                <div class="om-kpis">
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-green"><ion-icon name="checkmark-circle"></ion-icon></span>Paid orders</div>
                        <div class="om-kpi-value" id="k-paid">0</div>
                    </div>
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-amber"><ion-icon name="time"></ion-icon></span>Pending verification</div>
                        <div class="om-kpi-value" id="k-pending">0</div>
                    </div>
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-red"><ion-icon name="close-circle"></ion-icon></span>Failed payments</div>
                        <div class="om-kpi-value" id="k-failed">0</div>
                    </div>
                    <div class="om-kpi">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-slate"><ion-icon name="refresh-circle"></ion-icon></span>Refunded orders</div>
                        <div class="om-kpi-value" id="k-refunded">0</div>
                    </div>
                    <div class="om-kpi om-kpi-revenue">
                        <div class="om-kpi-label"><span class="om-kpi-icon i-teal"><ion-icon name="wallet-outline"></ion-icon></span>Net revenue (paid)</div>
                        <div class="om-kpi-value" id="k-revenue">0</div>
                    </div>
                </div>

                <!-- Filters -->
                <div class="om-card om-toolbar">
                    <div class="om-toolbar-row">
                        <label class="om-search">
                            <ion-icon name="search-outline"></ion-icon>
                            <input id="f-search" class="om-input" type="search" maxlength="100" autocomplete="off" placeholder="Search order, customer, product..." aria-label="Search orders">
                        </label>

                        <select id="f-method" class="om-select" aria-label="Payment method">
                            <option value="all">All methods</option>
                            <option value="bank_transfer">Bank transfer</option>
                            <option value="card">Card</option>
                            <option value="usdt">USDT</option>
                            <option value="btc">Bitcoin</option>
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

                        <div id="f-custom" class="om-custom" hidden>
                            <input id="f-from" class="om-input" type="date" aria-label="From date">
                            <span>to</span>
                            <input id="f-to" class="om-input" type="date" aria-label="To date">
                        </div>

                        <button id="f-reset" type="button" class="om-btn" hidden>
                            <ion-icon name="close-outline"></ion-icon> Clear filters
                        </button>
                    </div>

                    <div class="om-tabs" id="f-status" role="group" aria-label="Payment status">
                        <button type="button" class="om-tab" data-status="all">All</button>
                        <button type="button" class="om-tab" data-status="Paid">Paid</button>
                        <button type="button" class="om-tab" data-status="Pending">Pending</button>
                        <button type="button" class="om-tab" data-status="Failed">Failed</button>
                        <button type="button" class="om-tab" data-status="Refunded">Refunded</button>
                    </div>
                </div>

                <!-- Table -->
                <div class="om-card om-table-card" id="om-table-card">
                    <div class="om-progress"></div>
                    <div class="om-table-wrap">
                        <table class="om-table">
                            <thead>
                                <tr>
                                    <th>Order</th>
                                    <th class="om-hide-sm">Date</th>
                                    <th>Amount</th>
                                    <th>Payment</th>
                                    <th class="om-hide-sm">Delivery</th>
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

    <!-- Order drawer -->
    <div class="om-overlay" id="om-overlay" hidden></div>
    <aside class="om-drawer" id="om-drawer" role="dialog" aria-modal="true" aria-labelledby="om-drawer-ref" aria-hidden="true">
        <div class="om-drawer-head">
            <div>
                <small>Order details</small>
                <h3 id="om-drawer-ref"></h3>
            </div>
            <button type="button" class="om-x" id="om-drawer-close" aria-label="Close"><ion-icon name="close-outline"></ion-icon></button>
        </div>
        <div class="om-drawer-body" id="om-drawer-body"></div>
    </aside>

    <!-- Confirm dialog -->
    <div class="om-confirm" id="om-confirm" role="alertdialog" aria-modal="true" aria-labelledby="om-c-title" hidden>
        <div class="om-confirm-box">
            <h4 id="om-c-title"></h4>
            <p id="om-c-text"></p>
            <div class="om-confirm-actions">
                <button type="button" class="om-btn" id="om-c-cancel">Cancel</button>
                <button type="button" class="om-btn om-btn-primary" id="om-c-ok">Confirm</button>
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

        var DEFAULTS = { search: '', status: 'all', method: 'all', range: 'all', from: '', to: '', per_page: 20, page: 1 };
        var state = Object.assign({}, DEFAULTS, INITIAL.filters);
        var data = INITIAL;
        var ctrl = null;
        var openId = null;
        var lastFocus = null;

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

        var el = {
            card: $('#om-table-card'), body: $('#om-body'), showing: $('#om-showing'), pager: $('#om-pager'),
            search: $('#f-search'), method: $('#f-method'), range: $('#f-range'), custom: $('#f-custom'),
            from: $('#f-from'), to: $('#f-to'), per: $('#f-per'), reset: $('#f-reset'), tabs: $$('#f-status .om-tab'),
            exportBtn: $('#om-export'),
            overlay: $('#om-overlay'), drawer: $('#om-drawer'), drawerBody: $('#om-drawer-body'), drawerRef: $('#om-drawer-ref'),
            toasts: $('#om-toasts'),
            confirm: $('#om-confirm'), cTitle: $('#om-c-title'), cText: $('#om-c-text'), cOk: $('#om-c-ok'), cCancel: $('#om-c-cancel')
        };

        /* ---------- Query string helpers ---------- */
        function params(includePage) {
            var p = new URLSearchParams();
            if (state.search) p.set('search', state.search);
            if (state.status !== 'all') p.set('status', state.status);
            if (state.method !== 'all') p.set('method', state.method);
            if (state.range !== 'all') {
                p.set('range', state.range);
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
                        if (j.redirect) { location.href = j.redirect; }
                        else { toast('danger', j.message || 'Access denied.'); }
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
                    var url = urlFor(params(true));
                    history[mode === 'replace' ? 'replaceState' : 'pushState']({}, '', url);
                }
                if (openId !== null) refreshDrawer();
            }).catch(function (e) {
                if (e.name === 'AbortError' || e.message === 'handled') return;
                toast('danger', 'Could not load orders. Please try again.');
            }).then(function () {
                if (mine === ctrl) el.card.classList.remove('is-loading');
            });
        }

        function applyFilters() { state.page = 1; load('push'); }

        /* ---------- Rendering ---------- */
        function render() {
            var k = data.kpis;
            $('#k-paid').textContent = num(k.paid);
            $('#k-pending').textContent = num(k.pending);
            $('#k-failed').textContent = num(k.failed);
            $('#k-refunded').textContent = num(k.refunded);
            $('#k-revenue').textContent = k.revenue;

            renderRows();
            renderPager();
            syncControls();

            var p = params(false);
            p.set('export', 'csv');
            el.exportBtn.setAttribute('href', urlFor(p));
        }

        function renderRows() {
            if (!data.orders.length) {
                el.body.innerHTML = '<tr><td colspan="6"><div class="om-empty"><ion-icon name="file-tray-outline"></ion-icon>' +
                    '<p>No orders match these filters.</p></div></td></tr>';
                return;
            }
            el.body.innerHTML = data.orders.map(function (o) {
                return '<tr data-id="' + o.id + '" tabindex="0">' +
                    '<td><div class="om-ref">' + esc(o.ref) + '</div>' +
                        '<div class="om-cust">' + esc(o.name) + '</div>' +
                        '<div class="om-prod">' + esc(o.item_title) + '</div></td>' +
                    '<td class="om-hide-sm"><div>' + esc(o.date) + '</div><div class="om-meta">' + esc(o.time) + '</div></td>' +
                    '<td><div class="om-amount">' + esc(o.net) + '</div><div class="om-meta">' + esc(o.method) + '</div></td>' +
                    '<td><span class="om-pill p-' + slug(o.payment_status) + '">' + esc(o.payment_status) + '</span></td>' +
                    '<td class="om-hide-sm"><span class="om-pill p-' + slug(o.delivery_status) + '">' + esc(o.delivery_status) + '</span></td>' +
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
                ? 'Showing <b>' + num(pg.from) + '&ndash;' + num(pg.to) + '</b> of <b>' + num(pg.total) + '</b> orders'
                : 'No orders';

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
            el.method.value = state.method;
            el.range.value = state.range;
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
            el.reset.hidden = !(state.search || state.status !== 'all' || state.method !== 'all' || state.range !== 'all');
        }

        /* ---------- Drawer ---------- */
        function row(label, value, cls, raw) {
            return '<div class="om-line ' + (cls || '') + '"><span>' + label + '</span><span' + (raw ? ' class="' + raw + '"' : '') + '>' + value + '</span></div>';
        }

        function drawerHtml(o) {
            var thumb = o.thumb
                ? '<img class="om-thumb" src="' + esc(o.thumb) + '" alt="" referrerpolicy="no-referrer">'
                : '<div class="om-thumb"><ion-icon name="document-text-outline"></ion-icon></div>';

            var revokeOff = o.delivery_status === 'Revoked';
            var refundOff = o.payment_status === 'Refunded';

            return '' +
            '<div><div class="om-box om-product">' + thumb +
                '<div class="om-product-info"><div class="t">' + esc(o.type) + '</div><h4>' + esc(o.item_title) + '</h4>' +
                '<div class="d">Purchased ' + esc(o.date) + ' &middot; ' + esc(o.time) + '</div></div></div></div>' +

            '<div><div class="om-status-row">' +
                '<span class="om-pill p-' + slug(o.payment_status) + '">Payment: ' + esc(o.payment_status) + '</span>' +
                '<span class="om-pill p-' + slug(o.delivery_status) + '">Delivery: ' + esc(o.delivery_status) + '</span></div></div>' +

            '<div><h5 class="om-section-title">Customer</h5><div class="om-box om-grid2">' +
                '<div><span class="om-k">Full name</span><span class="om-v">' + esc(o.name || 'N/A') + '</span></div>' +
                '<div><span class="om-k">Email address</span><span class="om-v">' + esc(o.email || 'N/A') + '</span></div></div></div>' +

            '<div><h5 class="om-section-title">Accounting and settlement</h5><div class="om-box">' +
                row('Merchant entity', 'Ezyswap Solutions Limited') +
                row('Payment method', esc(o.method || 'N/A') + (o.provider ? ' &middot; ' + esc(o.provider) : '')) +
                row('Gross payment', esc(o.gross)) +
                (o.has_discount ? row('Discount' + (o.coupon ? ' (coupon: ' + esc(o.coupon) + ')' : ''), '-' + esc(o.discount), 'is-green') : '') +
                row('Gateway fee', '-' + esc(o.fee), 'is-red') +
                row('Net settled amount', esc(o.net), 'is-total') +
                row('Settlement status', esc(o.settlement)) +
                row('Paid at', esc(o.paid_at || 'Unpaid')) +
                row('Payment reference', esc(o.gateway_ref || 'Pending'), '', 'om-mono') +
            '</div></div>' +

            '<div><h5 class="om-section-title">Fulfilment and management</h5><div class="om-actions">' +
                '<button type="button" class="om-btn om-btn-green" data-action="approve_order"><ion-icon name="checkmark-circle-outline"></ion-icon> Approve access</button>' +
                '<button type="button" class="om-btn om-btn-amber" data-action="revoke_delivery"' + (revokeOff ? ' disabled' : '') + '><ion-icon name="lock-closed-outline"></ion-icon> Revoke access</button>' +
                '<button type="button" class="om-btn om-btn-red-soft" data-action="refund_order"' + (refundOff ? ' disabled' : '') + '><ion-icon name="arrow-undo-outline"></ion-icon> Mark refunded</button>' +
                '<button type="button" class="om-btn" data-action="resend_email"><ion-icon name="mail-outline"></ion-icon> Resend receipt</button>' +
            '</div></div>';
        }

        function findOrder(id) {
            for (var i = 0; i < data.orders.length; i++) { if (data.orders[i].id === id) return data.orders[i]; }
            return null;
        }

        function openDrawer(id) {
            var o = findOrder(id);
            if (!o) return;
            lastFocus = document.activeElement;
            openId = id;
            el.drawerRef.textContent = o.ref;
            el.drawerBody.innerHTML = drawerHtml(o);
            el.overlay.hidden = false;
            el.drawer.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            requestAnimationFrame(function () {
                el.overlay.classList.add('is-open');
                el.drawer.classList.add('is-open');
                $('#om-drawer-close').focus();
            });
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

        function refreshDrawer() {
            var o = findOrder(openId);
            if (!o) { closeDrawer(); return; }
            el.drawerRef.textContent = o.ref;
            el.drawerBody.innerHTML = drawerHtml(o);
        }

        /* ---------- Confirm + toast ---------- */
        var confirmDone = null;
        function confirmDialog(title, text, okLabel, danger) {
            return new Promise(function (resolve) {
                el.cTitle.textContent = title;
                el.cText.textContent = text;
                el.cOk.textContent = okLabel;
                el.cOk.className = 'om-btn ' + (danger ? 'om-btn-danger' : 'om-btn-primary');
                el.confirm.hidden = false;
                el.cOk.focus();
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

        /* ---------- Actions ---------- */
        var ACTIONS = {
            approve_order:   { text: 'Manually verify and unlock access for this order?', ok: 'Approve access', danger: false },
            revoke_delivery: { text: 'Revoke user access to this resource?', ok: 'Revoke access', danger: true },
            refund_order:    { text: 'Mark this order as refunded? Digital access will be revoked.', ok: 'Mark refunded', danger: true },
            resend_email:    null
        };

        function setBusy(on) {
            $$('[data-action]', el.drawerBody).forEach(function (b) { b.disabled = on || b.hasAttribute('data-keep-disabled'); });
        }

        function runAction(action, id) {
            var cfg = ACTIONS[action];
            var ask = cfg ? confirmDialog('Please confirm', cfg.text, cfg.ok, cfg.danger) : Promise.resolve(true);

            return ask.then(function (yes) {
                if (!yes) return;
                setBusy(true);

                var fd = new FormData();
                fd.append('csrf_token', CSRF);
                fd.append('action_type', action);
                fd.append('order_id', id);

                return fetch(ENDPOINT, {
                    method: 'POST', body: fd, credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                }).then(function (res) {
                    return res.json().catch(function () { return null; });
                }).then(function (j) {
                    if (!j) throw new Error('bad');
                    if (j.redirect) { location.href = j.redirect; return; }
                    toast(j.type || (j.ok ? 'success' : 'danger'), j.message || 'Done.');
                    return load('none');
                }).catch(function () {
                    toast('danger', 'Request failed. Please try again.');
                }).then(function () {
                    if (openId !== null) refreshDrawer();
                });
            });
        }

        /* ---------- Events ---------- */
        var debounceTimer = null;
        el.search.addEventListener('input', function () {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () {
                var v = el.search.value.trim();
                if (v !== state.search) { state.search = v; applyFilters(); }
            }, 350);
        });
        el.search.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                clearTimeout(debounceTimer);
                var v = el.search.value.trim();
                if (v !== state.search) { state.search = v; applyFilters(); }
            }
        });

        el.method.addEventListener('change', function () { state.method = el.method.value; applyFilters(); });
        el.per.addEventListener('change', function () { state.per_page = Number(el.per.value); applyFilters(); });

        el.range.addEventListener('change', function () {
            state.range = el.range.value;
            if (state.range !== 'custom') { state.from = ''; state.to = ''; }
            el.custom.hidden = state.range !== 'custom';
            if (state.range === 'custom' && !state.from && !state.to) { el.from.focus(); return; } // wait for dates
            applyFilters();
        });
        el.from.addEventListener('change', function () { state.from = el.from.value; applyFilters(); });
        el.to.addEventListener('change', function () { state.to = el.to.value; applyFilters(); });

        el.tabs.forEach(function (b) {
            b.addEventListener('click', function () { state.status = b.dataset.status; applyFilters(); });
        });

        el.reset.addEventListener('click', function () {
            var per = state.per_page;
            state = Object.assign({}, DEFAULTS, { per_page: per });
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

        el.drawerBody.addEventListener('click', function (e) {
            var b = e.target.closest('[data-action]');
            if (b && !b.disabled && openId !== null) runAction(b.dataset.action, openId);
        });
        $('#om-drawer-close').addEventListener('click', closeDrawer);
        el.overlay.addEventListener('click', closeDrawer);

        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            if (confirmDone) confirmDone(false);
            else closeDrawer();
        });

        window.addEventListener('popstate', function () {
            var q = new URLSearchParams(location.search);
            state = Object.assign({}, DEFAULTS, {
                search: q.get('search') || '',
                status: q.get('status') || 'all',
                method: q.get('method') || 'all',
                range: q.get('range') || 'all',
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