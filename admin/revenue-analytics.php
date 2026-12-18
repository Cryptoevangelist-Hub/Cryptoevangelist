<?php
ob_start();
session_start();
require_once '../db.php';

// -------------------------------------------------------------
// 1. SECURITY CHECK (Admin Only)
// -------------------------------------------------------------
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login");
    exit;
}

$admin_id = (int)$_SESSION['user_id'];
$u_stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
$u_stmt->bind_param("i", $admin_id);
$u_stmt->execute();
$role_data = $u_stmt->get_result()->fetch_assoc();

if (!$role_data || $role_data['role'] !== 'Admin') {
    die("Access Denied: Revenue analytics requires administrator permissions.");
}

// -------------------------------------------------------------
// 2. TIME RANGE & CUSTOM DATE FILTER LOGIC
// -------------------------------------------------------------
$range = strtolower(trim($_GET['range'] ?? '30'));
$start_date = trim($_GET['start_date'] ?? '');
$end_date   = trim($_GET['end_date'] ?? '');

$date_condition = "";
$date_label = "Last 30 Days";

if (!empty($start_date) && !empty($end_date)) {
    $range = 'custom';
    $safe_start = $conn->real_escape_string($start_date);
    $safe_end   = $conn->real_escape_string($end_date);
    $date_condition = " AND DATE(o.created_at) >= '$safe_start' AND DATE(o.created_at) <= '$safe_end'";
    $date_label = date("M d, Y", strtotime($start_date)) . " - " . date("M d, Y", strtotime($end_date));
} elseif ($range === '7') {
    $date_condition = " AND o.created_at >= NOW() - INTERVAL 7 DAY";
    $date_label = "Last 7 Days";
} elseif ($range === '90') {
    $date_condition = " AND o.created_at >= NOW() - INTERVAL 90 DAY";
    $date_label = "Last 90 Days";
} elseif ($range === 'all') {
    $date_condition = "";
    $date_label = "All Time";
} else {
    $range = '30';
    $date_condition = " AND o.created_at >= NOW() - INTERVAL 30 DAY";
    $date_label = "Last 30 Days";
}

// -------------------------------------------------------------
// 3. BUILT-IN PRETTY CSV EXPORT ENGINE (Zero Rewrite Issues)
// -------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (ob_get_level()) { ob_end_clean(); }

    $export_sql = "
        SELECT o.*, 
               COALESCE(b.title, c.title, 'Digital Resource') as item_title,
               u.username
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.id
        LEFT JOIN books b ON (o.item_type = 'book' AND o.item_id = b.id)
        LEFT JOIN courses c ON (o.item_type = 'course' AND o.item_id = c.id)
        WHERE o.payment_status = 'Paid' $date_condition
        ORDER BY o.created_at DESC
    ";
    $exp_res = $conn->query($export_sql);

    $merchant_entity = "Ezyswap Solutions Limited";
    $filename = "EzySwap_Reconciliation_" . ($range === 'custom' ? "{$start_date}_to_{$end_date}" : $range . "days") . "_" . date('Ymd_His') . ".csv";

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM for Excel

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
        'Paid At'
    ]);

    if ($exp_res && $exp_res->num_rows > 0) {
        while ($row = $exp_res->fetch_assoc()) {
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
                $row['paid_at'] ? date('Y-m-d H:i:s', strtotime($row['paid_at'])) : 'Unpaid'
            ]);
        }
    }
    fclose($output);
    exit;
}

// Fetch currency symbol
$sym_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
$currency_symbol = $sym_res ? ($sym_res->fetch_assoc()['setting_value'] ?? '₦') : '₦';

// -------------------------------------------------------------
// -------------------------------------------------------------
// 4. CORE FINANCIAL KPIS (Uses actual post-discount amounts)
// -------------------------------------------------------------
$paid_metrics_sql = "
    SELECT 
        COALESCE(SUM(o.gross_amount), 0.00) as catalog_gross,
        COALESCE(SUM(o.discount_amount), 0.00) as total_discounts,
        COALESCE(SUM(o.net_amount + o.gateway_fee), 0.00) as total_gross,
        COALESCE(SUM(o.gateway_fee), 0.00) as total_fees,
        COALESCE(SUM(o.net_amount), 0.00) as total_net,
        COUNT(o.id) as paid_orders_count
    FROM orders o 
    WHERE o.payment_status = 'Paid' $date_condition
";
$paid_metrics = $conn->query($paid_metrics_sql)->fetch_assoc();

$catalog_gross   = floatval($paid_metrics['catalog_gross']);
$discounts_total = floatval($paid_metrics['total_discounts']);
$gross_sales     = floatval($paid_metrics['total_gross']); // Actual amount paid after coupons, before gateway fees
$gateway_fees    = floatval($paid_metrics['total_fees']);
$net_settled     = max(0.00, floatval($paid_metrics['total_net'])); // Already net of discounts & gateway fees
$paid_orders     = intval($paid_metrics['paid_orders_count']);

// Calculate Actual Refunded Amount (excluding already-excluded Paid orders)
$refund_metrics_sql = "
    SELECT COALESCE(SUM(GREATEST(0, o.gross_amount - o.discount_amount)), 0.00) as total_refunds
    FROM orders o 
    WHERE o.payment_status = 'Refunded' $date_condition
";
$refunds_total = floatval($conn->query($refund_metrics_sql)->fetch_assoc()['total_refunds']);

$aov = ($paid_orders > 0) ? ($gross_sales / $paid_orders) : 0.00;

// -------------------------------------------------------------
// 5. CHART TIME SERIES (GROSS VS NET)
// -------------------------------------------------------------
$series_sql = "
    SELECT 
        DATE(o.created_at) as order_date,
        SUM(o.net_amount + o.gateway_fee) as daily_gross,
        SUM(o.net_amount) as daily_net
    FROM orders o 
    WHERE o.payment_status = 'Paid' $date_condition
    GROUP BY DATE(o.created_at)
    ORDER BY order_date ASC
";
$series_res = $conn->query($series_sql);

$chart_labels = [];
$chart_gross  = [];
$chart_net    = [];

if ($series_res) {
    while ($sr = $series_res->fetch_assoc()) {
        $chart_labels[] = date("M d", strtotime($sr['order_date']));
        $chart_gross[]  = floatval($sr['daily_gross']);
        $chart_net[]    = floatval($sr['daily_net']);
    }
}

// -------------------------------------------------------------
// 6. BEST-SELLING PRODUCTS LEADERBOARD
// -------------------------------------------------------------
$best_sellers_sql = "
    SELECT 
        MAX(COALESCE(b.title, c.title, 'Digital Resource')) as title,
        COUNT(o.id) as sales_count,
        SUM(o.net_amount) as total_rev
    FROM orders o
    LEFT JOIN books b ON (o.item_type = 'book' AND o.item_id = b.id)
    LEFT JOIN courses c ON (o.item_type = 'course' AND o.item_id = c.id)
    WHERE o.payment_status = 'Paid' $date_condition
    GROUP BY o.item_type, o.item_id
    ORDER BY total_rev DESC
    LIMIT 4
";
$best_sellers_res = $conn->query($best_sellers_sql);
$best_sellers = [];
if ($best_sellers_res) {
    while ($bs = $best_sellers_res->fetch_assoc()) {
        $best_sellers[] = $bs;
    }
}

// -------------------------------------------------------------
// 7. PAYMENT METHOD BREAKDOWN
// -------------------------------------------------------------
$methods_sql = "
    SELECT 
        o.payment_method,
        COUNT(o.id) as count_used,
        SUM(o.net_amount) as method_total
    FROM orders o
    WHERE o.payment_status = 'Paid' $date_condition
    GROUP BY o.payment_method
    ORDER BY method_total DESC
";
$methods_res = $conn->query($methods_sql);
$method_breakdown = [];
if ($methods_res) {
    while ($mb = $methods_res->fetch_assoc()) {
        $method_breakdown[] = $mb;
    }
}

// Helper to build URLs preserving pretty format
function buildRangeUrl($r) {
    return "revenue-analytics?range=" . urlencode($r);
}

function buildExportUrl() {
    global $range, $start_date, $end_date;
    $params = ['export' => 'csv'];
    if ($range === 'custom') {
        $params['start_date'] = $start_date;
        $params['end_date']   = $end_date;
    } else {
        $params['range'] = $range;
    }
    return "revenue-analytics?" . http_build_query($params);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Revenue Analytics - CEH Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">

    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- Chart.js CDN -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <!-- Night Mode -->
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>

    <style>
        .kpi-card {
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 1rem;
            padding: 1.25rem 1.5rem;
            transition: all 0.2s ease;
        }
        .pill-range {
            border-radius: 9999px;
            padding: 0.35rem 1.15rem;
            font-size: 0.8rem;
            font-weight: 600;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
        }
        .pill-range-active {
            background-color: #0f172a;
            color: #ffffff !important;
        }
        .pill-range-inactive {
            background-color: #f1f5f9;
            color: #475569;
        }
        .pill-range-inactive:hover {
            background-color: #e2e8f0;
            color: #0f172a;
        }
        /* Night Mode Overrides */
        html.night-mode body { background-color: #0f172a !important; color: #f1f5f9 !important; }
        html.night-mode .kpi-card, html.night-mode .admin-box { background-color: #1e293b !important; border-color: #334155 !important; }
        html.night-mode .inner-sheet { background-color: #0f172a !important; border-color: #334155 !important; }
        html.night-mode .pill-range-active { background-color: #f8fafc !important; color: #0f172a !important; }
        html.night-mode .pill-range-inactive { background-color: #1e293b !important; color: #94a3b8 !important; }
        html.night-mode .pill-range-inactive:hover { background-color: #334155 !important; color: #ffffff !important; }
        html.night-mode .text-gray-900 { color: #f8fafc !important; }
        html.night-mode .text-gray-800 { color: #f1f5f9 !important; }
        html.night-mode .text-gray-600 { color: #cbd5e1 !important; }
        html.night-mode .text-gray-500 { color: #94a3b8 !important; }
        html.night-mode input { background-color: #0f172a !important; border-color: #334155 !important; color: #ffffff !important; }
    </style>
</head>

<body class="bg-gray-50 text-gray-800">
    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content py-8">
            <div class="container max-w-6xl mx-auto px-4 sm:px-6">

                <!-- Header Banner -->
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between pb-6 border-b border-gray-200 dark:border-gray-800 mb-8 gap-4">
                    <div>
                        <div class="flex items-center gap-2">
                            <h1 class="text-2xl font-extrabold text-gray-900 tracking-tight">Revenue Analytics</h1>
                            <span class="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-green-50 text-green-700 border border-green-200 dark:bg-green-900/30 dark:text-green-400">
                                Live Monetization Data
                            </span>
                        </div>
                        <p class="text-sm text-gray-500 mt-1">Period: <strong class="text-gray-700 dark:text-gray-300"><?php echo htmlspecialchars($date_label); ?></strong></p>
                    </div>

                    <!-- Range Selector Pills -->
                    <div class="flex flex-wrap items-center gap-2 bg-white dark:bg-[#1e293b] p-1.5 rounded-2xl sm:rounded-full border border-gray-200 dark:border-gray-700 shadow-sm">
                        <a href="<?php echo buildRangeUrl('7'); ?>" class="pill-range <?php echo ($range === '7') ? 'pill-range-active' : 'pill-range-inactive'; ?>">7 days</a>
                        <a href="<?php echo buildRangeUrl('30'); ?>" class="pill-range <?php echo ($range === '30') ? 'pill-range-active' : 'pill-range-inactive'; ?>">30 days</a>
                        <a href="<?php echo buildRangeUrl('90'); ?>" class="pill-range <?php echo ($range === '90') ? 'pill-range-active' : 'pill-range-inactive'; ?>">90 days</a>
                        <a href="<?php echo buildRangeUrl('all'); ?>" class="pill-range <?php echo ($range === 'all') ? 'pill-range-active' : 'pill-range-inactive'; ?>">All time</a>
                        <button type="button" onclick="toggleCustomDate()" class="pill-range <?php echo ($range === 'custom') ? 'pill-range-active' : 'pill-range-inactive'; ?>">
                            <ion-icon name="calendar-outline" class="mr-1"></ion-icon> Custom Date
                        </button>
                    </div>
                </div>

                <!-- CUSTOM DATE RANGE INPUT CONTAINER -->
                <div id="custom-date-box" style="<?php echo ($range === 'custom') ? 'display: block;' : 'display: none;'; ?>" class="admin-box bg-white rounded-2xl border border-blue-200 dark:border-blue-900/40 p-4 mb-8 shadow-sm">
                    <form method="GET" action="revenue-analytics" class="flex flex-wrap items-center gap-4">
                        <span class="text-xs font-bold uppercase text-gray-600 dark:text-gray-300">Select Custom Range:</span>
                        <div class="flex items-center gap-2">
                            <label class="text-xs text-gray-400">Start:</label>
                            <input type="date" name="start_date" value="<?php echo htmlspecialchars($start_date); ?>" class="border border-gray-300 dark:border-gray-700 rounded-lg p-2 text-xs" required>
                        </div>
                        <div class="flex items-center gap-2">
                            <label class="text-xs text-gray-400">End:</label>
                            <input type="date" name="end_date" value="<?php echo htmlspecialchars($end_date); ?>" class="border border-gray-300 dark:border-gray-700 rounded-lg p-2 text-xs" required>
                        </div>
                        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold px-4 py-2 rounded-lg transition">
                            Apply Range
                        </button>
                        <?php if ($range === 'custom'): ?>
                            <a href="revenue-analytics" class="text-xs text-red-500 font-semibold hover:underline">Reset</a>
                        <?php endif; ?>
                    </form>
                </div>

                <!-- 1. METRICS KPI GRID -->
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-8">
                    <!-- Gross Sales -->
                    <div class="kpi-card">
                        <div class="flex items-center gap-1.5 text-gray-500 text-xs font-semibold uppercase tracking-wider mb-1">
                            <ion-icon name="receipt-outline" class="text-base text-blue-500"></ion-icon> Gross sales
                        </div>
                        <div class="text-2xl font-black text-gray-900"><?php echo $currency_symbol . number_format($gross_sales, 2); ?></div>
                        <span class="text-[11px] text-gray-400 block mt-1">
                            <?php echo ($discounts_total > 0) ? 'After ' . $currency_symbol . number_format($discounts_total, 0) . ' discounts' : 'Before gateway fees'; ?>
                        </span>
                    </div>

                    <!-- Net Cash Settled -->
                    <div class="kpi-card">
                        <div class="flex items-center gap-1.5 text-gray-500 text-xs font-semibold uppercase tracking-wider mb-1">
                            <ion-icon name="wallet-outline" class="text-base text-green-500"></ion-icon> Net settlement
                        </div>
                        <div class="text-2xl font-black text-gray-900"><?php echo $currency_symbol . number_format($net_settled, 2); ?></div>
                        <span class="text-[11px] text-green-600 block mt-1 font-semibold">Net after fees & refunds</span>
                    </div>

                    <!-- Paid Orders -->
                    <div class="kpi-card">
                        <div class="flex items-center gap-1.5 text-gray-500 text-xs font-semibold uppercase tracking-wider mb-1">
                            <ion-icon name="bag-check-outline" class="text-base text-purple-500"></ion-icon> Paid orders
                        </div>
                        <div class="text-2xl font-black text-gray-900"><?php echo number_format($paid_orders); ?></div>
                        <span class="text-[11px] text-gray-400 block mt-1">Verified checkouts</span>
                    </div>

                    <!-- Average Order Value (AOV) -->
                    <div class="kpi-card">
                        <div class="flex items-center gap-1.5 text-gray-500 text-xs font-semibold uppercase tracking-wider mb-1">
                            <ion-icon name="trending-up-outline" class="text-base text-indigo-500"></ion-icon> Average order value
                        </div>
                        <div class="text-2xl font-black text-gray-900"><?php echo $currency_symbol . number_format($aov, 2); ?></div>
                        <span class="text-[11px] text-gray-400 block mt-1">Spend per checkout</span>
                    </div>
                </div>

                <!-- 2. REVENUE TREND CHART -->
                <div class="admin-box bg-white rounded-2xl border border-gray-200 p-6 mb-8 shadow-sm">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between pb-4 border-b border-gray-100 dark:border-gray-800 mb-6 gap-2">
                        <div>
                            <h2 class="text-base font-bold text-gray-900">Revenue trend</h2>
                            <p class="text-xs text-gray-400">Chronological sales series in <?php echo htmlspecialchars($currency_symbol); ?> (WAT Timezone)</p>
                        </div>
                        <div class="flex items-center gap-4 text-xs font-bold">
                            <span class="flex items-center gap-1.5 text-blue-600">
                                <span class="w-2.5 h-2.5 rounded-full bg-blue-600 inline-block"></span> Gross sales
                            </span>
                            <span class="flex items-center gap-1.5 text-green-600">
                                <span class="w-2.5 h-2.5 rounded-full bg-green-500 inline-block"></span> Net settled
                            </span>
                        </div>
                    </div>

                    <div class="h-64 sm:h-72 w-full">
                        <canvas id="revenueTrendChart"></canvas>
                    </div>
                </div>

                <!-- 3. BEST-SELLERS & PAYMENT METHOD BREAKDOWN -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-8">
                    
                    <!-- Best-Selling Products -->
                    <div class="admin-box bg-white rounded-2xl border border-gray-200 p-6 shadow-sm">
                        <h3 class="text-base font-bold text-gray-900 mb-1">Best-selling resources</h3>
                        <p class="text-xs text-gray-400 mb-5">Ranked by attributed net volume.</p>

                        <?php if (!empty($best_sellers)): ?>
                            <div class="space-y-4">
                                <?php foreach ($best_sellers as $bs): 
                                    $share = ($net_settled > 0) ? round(($bs['total_rev'] / $net_settled) * 100) : 0; 0;
                                ?>
                                <div>
                                    <div class="flex justify-between items-center text-xs mb-1.5">
                                        <span class="font-bold text-gray-900 truncate max-w-xs"><?php echo htmlspecialchars($bs['title']); ?></span>
                                        <span class="font-extrabold text-blue-600"><?php echo $share; ?>%</span>
                                    </div>
                                    <div class="w-full bg-gray-100 dark:bg-gray-800 h-2 rounded-full overflow-hidden">
                                        <div class="bg-blue-600 h-full rounded-full transition-all duration-500" style="width: <?php echo $share; ?>%;"></div>
                                    </div>
                                    <div class="flex justify-between text-[11px] text-gray-400 mt-1">
                                        <span><?php echo $bs['sales_count']; ?> sales</span>
                                        <span><?php echo $currency_symbol . number_format($bs['total_rev'], 2); ?></span>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-xs text-gray-400 py-6 text-center">No sales data recorded in this period.</p>
                        <?php endif; ?>
                    </div>

                    <!-- Payment Method Breakdown -->
                    <div class="admin-box bg-white rounded-2xl border border-gray-200 p-6 shadow-sm">
                        <h3 class="text-base font-bold text-gray-900 mb-1">Payment method breakdown</h3>
                        <p class="text-xs text-gray-400 mb-5">Distribution of verified checkouts.</p>

                        <?php if (!empty($method_breakdown)): ?>
                            <div class="space-y-4">
                                <?php foreach ($method_breakdown as $mb): 
                                    $m_share = ($net_settled > 0) ? round(($mb['method_total'] / $net_settled) * 100) : 0;
                                ?>
                                <div>
                                    <div class="flex justify-between items-center text-xs mb-1.5">
                                        <span class="font-bold text-gray-900 capitalize"><?php echo htmlspecialchars(str_replace('_', ' ', $mb['payment_method'])); ?></span>
                                        <span class="font-extrabold text-gray-700 dark:text-gray-300"><?php echo $m_share; ?>%</span>
                                    </div>
                                    <div class="w-full bg-gray-100 dark:bg-gray-800 h-2 rounded-full overflow-hidden">
                                        <div class="bg-gray-700 dark:bg-gray-300 h-full rounded-full transition-all duration-500" style="width: <?php echo $m_share; ?>%;"></div>
                                    </div>
                                    <div class="flex justify-between text-[11px] text-gray-400 mt-1">
                                        <span><?php echo $mb['count_used']; ?> transactions</span>
                                        <span><?php echo $currency_symbol . number_format($mb['method_total'], 2); ?></span>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-xs text-gray-400 py-6 text-center">No payment method records in this period.</p>
                        <?php endif; ?>
                    </div>

                </div>

                <!-- 4. EZYSWAP FINANCIAL RECONCILIATION CARD -->
                <div class="admin-box bg-white rounded-2xl border border-gray-200 p-6 shadow-sm mb-12">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between pb-4 border-b border-gray-100 dark:border-gray-800 mb-5 gap-2">
                        <div>
                            <h2 class="text-base font-bold text-gray-900">Financial reconciliation</h2>
                            <p class="text-xs text-gray-400">Audit ledger prepared for Ezyswap Solutions Limited.</p>
                        </div>
                        <span class="text-xs font-mono font-bold text-gray-500">
                            Merchant Entity: <strong>Ezyswap Solutions Limited</strong>
                        </span>
                    </div>

                    <div class="inner-sheet bg-gray-50 dark:bg-[#0f172a] rounded-xl p-5 border border-gray-100 dark:border-gray-800 space-y-3 text-xs mb-5">
                        <div class="flex justify-between">
                            <span class="text-gray-500">Original list value (before discounts)</span>
                            <strong class="text-gray-900 dark:text-white"><?php echo $currency_symbol . number_format($catalog_gross, 2); ?></strong>
                        </div>
                        <?php if ($discounts_total > 0): ?>
                        <div class="flex justify-between text-amber-600">
                            <span>Coupon discounts applied</span>
                            <strong>-<?php echo $currency_symbol . number_format($discounts_total, 2); ?></strong>
                        </div>
                        <?php endif; ?>
                        <div class="flex justify-between pt-2 border-t border-gray-200 dark:border-gray-700">
                            <span class="text-gray-700 dark:text-gray-300 font-semibold">Final gross verified sales</span>
                            <strong class="text-gray-900 dark:text-white"><?php echo $currency_symbol . number_format($gross_sales, 2); ?></strong>
                        </div>
                        <div class="flex justify-between text-red-500">
                            <span>Gateway processing fees (Bachs/Stripe)</span>
                            <strong>-<?php echo $currency_symbol . number_format($gateway_fees, 2); ?></strong>
                        </div>
                        <div class="flex justify-between pt-3 border-t border-gray-200 dark:border-gray-700 text-sm font-black">
                            <span class="text-gray-900 dark:text-white">Net settled to bank / cash</span>
                            <span class="text-green-600"><?php echo $currency_symbol . number_format($net_settled, 2); ?></span>
                        </div>
                        <?php if ($refunds_total > 0): ?>
                        <div class="flex justify-between pt-2 border-t border-gray-200 dark:border-gray-700 text-gray-500">
                            <span>Excluded refunded orders (for reference)</span>
                            <strong class="text-red-500"><?php echo $currency_symbol . number_format($refunds_total, 2); ?></strong>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Direct Pretty CSV Download Link -->
                    <div class="text-right">
                        <a href="<?php echo buildExportUrl(); ?>" class="bg-gray-900 hover:bg-black text-white text-xs font-bold px-5 py-2.5 rounded-xl shadow-md transition inline-flex items-center gap-2">
                            <ion-icon name="document-text-outline" class="text-base"></ion-icon> Download Accounting CSV Export
                        </a>
                    </div>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>

    <!-- Chart.js Curve Implementation -->
    <script>
        const ctx = document.getElementById('revenueTrendChart').getContext('2d');
        const labels = <?php echo json_encode($chart_labels); ?>;
        const grossData = <?php echo json_encode($chart_gross); ?>;
        const netData = <?php echo json_encode($chart_net); ?>;

        const isDark = document.documentElement.classList.contains('night-mode');
        const gridColor = isDark ? '#334155' : '#f1f5f9';
        const textColor = isDark ? '#94a3b8' : '#64748b';

        new Chart(ctx, {
            type: 'line',
            data: {
                labels: labels.length > 0 ? labels : ['No Data'],
                datasets: [
                    {
                        label: 'Gross Sales',
                        data: grossData.length > 0 ? grossData : [0],
                        borderColor: '#2563eb',
                        backgroundColor: 'rgba(37, 99, 235, 0.04)',
                        borderWidth: 2.5,
                        tension: 0.35,
                        fill: true,
                        pointRadius: 3,
                        pointBackgroundColor: '#2563eb'
                    },
                    {
                        label: 'Net Settled',
                        data: netData.length > 0 ? netData : [0],
                        borderColor: '#10b981',
                        backgroundColor: 'transparent',
                        borderWidth: 2.5,
                        tension: 0.35,
                        borderDash: [4, 4],
                        pointRadius: 3,
                        pointBackgroundColor: '#10b981'
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false }
                },
                scales: {
                    x: {
                        grid: { color: gridColor },
                        ticks: { color: textColor, font: { size: 10 } }
                    },
                    y: {
                        grid: { color: gridColor },
                        ticks: { 
                            color: textColor, 
                            font: { size: 10 },
                            callback: function(value) { return '<?php echo $currency_symbol; ?>' + Number(value).toLocaleString(); }
                        }
                    }
                }
            }
        });
		
		function toggleCustomDate() {
    var box = document.getElementById('custom-date-box');
    if (box.style.display === 'none' || box.style.display === '') {
        box.style.display = 'block';
    } else {
        box.style.display = 'none';
    }
}
    </script>
</body>
</html>