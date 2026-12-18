<?php
/**
 * EzySwap Financial Reconciliation & Order Exporter
 * Crypto Evangelist Hub / Ezyswap Solutions Limited
 * Path: public_html/admin/export-orders.php
 */

session_start();
require_once '../db.php';

// -------------------------------------------------------------
// 1. SECURITY & ACCESS CONTROL
// -------------------------------------------------------------
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$admin_id = (int)$_SESSION['user_id'];
$u_stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
$u_stmt->bind_param("i", $admin_id);
$u_stmt->execute();
$role_data = $u_stmt->get_result()->fetch_assoc();

if (!$role_data || $role_data['role'] !== 'Admin') {
    die("Access Denied: Financial reporting requires administrator permissions.");
}

// -------------------------------------------------------------
// 2. FETCH APPLIED FILTERS FROM QUERY STRING
// -------------------------------------------------------------
$filter_status = trim($_GET['status'] ?? 'all');
$filter_method = trim($_GET['method'] ?? 'all');
$search_query  = trim($_GET['search'] ?? '');
$start_date    = trim($_GET['start_date'] ?? '');
$end_date      = trim($_GET['end_date'] ?? '');

$where_clauses = ["1=1"];
$params = [];
$types  = "";

// Filter by Status
if ($filter_status !== 'all' && !empty($filter_status)) {
    $where_clauses[] = "o.payment_status = ?";
    $params[] = $filter_status;
    $types .= "s";
}

// Filter by Payment Method
if ($filter_method !== 'all' && !empty($filter_method)) {
    $where_clauses[] = "o.payment_method = ?";
    $params[] = $filter_method;
    $types .= "s";
}

// Date Range Filter (if provided)
if (!empty($start_date)) {
    $where_clauses[] = "DATE(o.created_at) >= ?";
    $params[] = $start_date;
    $types .= "s";
}
if (!empty($end_date)) {
    $where_clauses[] = "DATE(o.created_at) <= ?";
    $params[] = $end_date;
    $types .= "s";
}

// Search Query
if (!empty($search_query)) {
    $where_clauses[] = "(o.order_ref LIKE ? OR o.customer_name LIKE ? OR o.customer_email LIKE ? OR b.title LIKE ? OR c.title LIKE ?)";
    $like = "%" . $search_query . "%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= "sssss";
}

$where_sql = implode(" AND ", $where_clauses);

// -------------------------------------------------------------
// 3. EXECUTE RECONCILIATION QUERY
// -------------------------------------------------------------
$orders_sql = "
    SELECT o.*, 
           COALESCE(b.title, c.title, 'Digital Resource') as item_title,
           u.username
    FROM orders o
    LEFT JOIN users u ON o.user_id = u.id
    LEFT JOIN books b ON (o.item_type = 'book' AND o.item_id = b.id)
    LEFT JOIN courses c ON (o.item_type = 'course' AND o.item_id = c.id)
    WHERE $where_sql
    ORDER BY o.created_at DESC
";

$stmt = $conn->prepare($orders_sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$orders_res = $stmt->get_result();

// Fetch Default Merchant Entity
$ent_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'merchant_entity_name' LIMIT 1");
$merchant_entity = $ent_res ? ($ent_res->fetch_assoc()['setting_value'] ?? 'Ezyswap Solutions Limited') : 'Ezyswap Solutions Limited';

// -------------------------------------------------------------
// 4. PREPARE HTTP DOWNLOAD HEADERS
// -------------------------------------------------------------
$filename = "EzySwap_CEH_Reconciliation_" . date('Y-m-d_His') . ".csv";

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');

// Insert UTF-8 BOM to ensure Excel properly handles currency symbols and special characters
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

// -------------------------------------------------------------
// 5. WRITE ACCOUNTING CSV HEADERS
// -------------------------------------------------------------
fputcsv($output, [
    'Order Reference',
    'Transaction Date (WAT)',
    'Merchant Entity',
    'Customer Name',
    'Customer Email',
    'Product Type',
    'Product Title',
    'Currency',
    'Gross Payment',
    'Discount Deduction',
    'Coupon Code',
    'Gateway Processing Fee',
    'Net Settlement',
    'Payment Method',
    'Payment Provider',
    'Payment Reference / TXID',
    'Payment Status',
    'Delivery Status',
    'Settlement Status',
    'Paid At'
]);

// -------------------------------------------------------------
// 6. STREAM ROWS
// -------------------------------------------------------------
if ($orders_res && $orders_res->num_rows > 0) {
    while ($row = $orders_res->fetch_assoc()) {
        fputcsv($output, [
            $row['order_ref'],
            date('Y-m-d H:i:s', strtotime($row['created_at'])),
            $merchant_entity,
            $row['customer_name'] ?: $row['username'],
            $row['customer_email'],
            ucfirst($row['item_type']),
            $row['item_title'],
            $row['currency'],
            number_format((float)$row['gross_amount'], 2, '.', ''),
            number_format((float)$row['discount_amount'], 2, '.', ''),
            $row['coupon_code'] ?: 'None',
            number_format((float)$row['gateway_fee'], 2, '.', ''),
            number_format((float)$row['net_amount'], 2, '.', ''),
            ucwords(str_replace('_', ' ', $row['payment_method'])),
            strtoupper($row['payment_provider']),
            $row['gateway_reference'] ?: 'N/A',
            $row['payment_status'],
            $row['delivery_status'],
            $row['settlement_status'] ?? 'Pending',
            $row['paid_at'] ? date('Y-m-d H:i:s', strtotime($row['paid_at'])) : 'Unpaid'
        ]);
    }
}

fclose($output);
exit;