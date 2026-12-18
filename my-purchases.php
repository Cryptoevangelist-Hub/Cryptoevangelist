<?php
session_start();
require_once 'db.php';

// -----------------------------------------------------------------------------
// 1. SECURITY & ACCESS CONTROL
// -----------------------------------------------------------------------------
if (!isset($_SESSION['user_id'])) {
    $return_path = base64_encode($_SERVER['REQUEST_URI']);
    header("Location: login?return=" . $return_path);
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// -----------------------------------------------------------------------------
// 2. SECURE ANTI-HOTLINK FILE DOWNLOAD HANDLER
// -----------------------------------------------------------------------------
if (isset($_GET['download']) && !empty($_GET['download'])) {
    $download_ref = trim($_GET['download']);

    // Verify ownership and delivery status
    $dl_stmt = $conn->prepare("
        SELECT o.*, b.file_path, b.title as resource_title 
        FROM orders o
        JOIN books b ON o.item_id = b.id
        WHERE o.order_ref = ? AND o.user_id = ? AND o.delivery_status = 'Delivered' AND o.payment_status = 'Paid'
        LIMIT 1
    ");
    $dl_stmt->bind_param("si", $download_ref, $user_id);
    $dl_stmt->execute();
    $dl_order = $dl_stmt->get_result()->fetch_assoc();

    if ($dl_order && !empty($dl_order['file_path'])) {
        $raw_path = str_replace('../', '', $dl_order['file_path']);
        $full_file_path = __DIR__ . '/' . $raw_path;

        if (file_exists($full_file_path)) {
            // Clean output buffer
            if (ob_get_level()) { ob_end_clean(); }

            $ext = strtolower(pathinfo($full_file_path, PATHINFO_EXTENSION));
            $clean_filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', $dl_order['resource_title']) . '.' . $ext;

            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $clean_filename . '"');
            header('Expires: 0');
            header('Cache-Control: must-revalidate');
            header('Pragma: public');
            header('Content-Length: ' . filesize($full_file_path));
            readfile($full_file_path);
            exit;
        } else {
            die("File not found on storage server. Please contact support.");
        }
    } else {
        die("Unauthorized download request or payment is still pending verification.");
    }
}

// -----------------------------------------------------------------------------
// 3. FETCH STUDENT METRICS (KPIs)
// -----------------------------------------------------------------------------
$kpi_available = (int)$conn->query("SELECT COUNT(*) as c FROM orders WHERE user_id = $user_id AND payment_status = 'Paid' AND delivery_status = 'Delivered'")->fetch_assoc()['c'];
$kpi_pending   = (int)$conn->query("SELECT COUNT(*) as c FROM orders WHERE user_id = $user_id AND payment_status = 'Pending'")->fetch_assoc()['c'];
$kpi_total     = (int)$conn->query("SELECT COUNT(*) as c FROM orders WHERE user_id = $user_id")->fetch_assoc()['c'];

// -----------------------------------------------------------------------------
// 4. FILTER & SEARCH LOGIC
// -----------------------------------------------------------------------------
$active_tab   = strtolower(trim($_GET['tab'] ?? 'all'));
$search_query = trim($_GET['search'] ?? '');

$where_clauses = ["o.user_id = ?"];
$params = [$user_id];
$types  = "i";

// Tab filter
if ($active_tab === 'available') {
    $where_clauses[] = "o.payment_status = 'Paid' AND o.delivery_status = 'Delivered'";
} elseif ($active_tab === 'pending') {
    $where_clauses[] = "o.payment_status = 'Pending'";
}

// Search filter
if (!empty($search_query)) {
    $where_clauses[] = "(o.order_ref LIKE ? OR b.title LIKE ? OR c.title LIKE ? OR b.category LIKE ?)";
    $like = "%" . $search_query . "%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= "ssss";
}

$where_sql = implode(" AND ", $where_clauses);

// Fetch Purchases
$purchases_sql = "
    SELECT o.*, 
           COALESCE(b.title, c.title, 'Digital Resource') as item_title,
           COALESCE(b.thumbnail, c.thumbnail, '') as item_thumb,
           b.category as item_category,
           b.file_path as item_file
    FROM orders o
    LEFT JOIN books b ON (o.item_type = 'book' AND o.item_id = b.id)
    LEFT JOIN courses c ON (o.item_type = 'course' AND o.item_id = c.id)
    WHERE $where_sql
    ORDER BY o.created_at DESC
";

$stmt = $conn->prepare($purchases_sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$purchases_res = $stmt->get_result();

$purchases = [];
while ($row = $purchases_res->fetch_assoc()) {
    $purchases[] = $row;
}

// Fetch settings for formatting
$set_res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('site_name', 'currency_symbol')");
$settings = [];
while ($s = $set_res->fetch_assoc()) {
    $settings[$s['setting_key']] = $s['setting_value'];
}
$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';
$default_symbol = $settings['currency_symbol'] ?? '₦';

// Helper for filter links preserving pretty search
function buildPurchasesUrl($tab = 'all') {
    global $search_query;
    $q = [];
    if ($tab !== 'all') $q['tab'] = $tab;
    if (!empty($search_query)) $q['search'] = $search_query;
    return 'my-purchases' . (!empty($q) ? '?' . http_build_query($q) : '');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>My Purchases - <?php echo htmlspecialchars($site_name); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">

    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">

    <!-- Night Mode -->
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>

    <style>
        .purchase-card {
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 1rem;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .purchase-card:hover {
            border-color: #cbd5e1;
            box-shadow: 0 4px 12px -2px rgba(15, 23, 42, 0.05);
        }
        .tab-pill {
            border-radius: 9999px;
            padding: 0.4rem 1.2rem;
            font-size: 0.82rem;
            font-weight: 600;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
        }
        .tab-pill-active {
            background-color: #0f172a;
            color: #ffffff !important;
        }
        .tab-pill-inactive {
            background-color: #f1f5f9;
            color: #475569;
        }
        .tab-pill-inactive:hover {
            background-color: #e2e8f0;
            color: #0f172a;
        }

        /* Night Mode Overrides */
        html.night-mode body { background-color: #0f172a !important; color: #f1f5f9 !important; }
        html.night-mode .purchase-card { background-color: #1e293b !important; border-color: #334155 !important; }
        html.night-mode .receipt-box { background-color: #0f172a !important; border-color: #334155 !important; }
        html.night-mode .tab-pill-active { background-color: #f8fafc !important; color: #0f172a !important; }
        html.night-mode .tab-pill-inactive { background-color: #1e293b !important; color: #94a3b8 !important; }
        html.night-mode .tab-pill-inactive:hover { background-color: #334155 !important; color: #ffffff !important; }
        html.night-mode .text-gray-900 { color: #f8fafc !important; }
        html.night-mode .text-gray-800 { color: #f1f5f9 !important; }
        html.night-mode .text-gray-600 { color: #cbd5e1 !important; }
        html.night-mode .text-gray-500 { color: #94a3b8 !important; }
        html.night-mode input { background-color: #1e293b !important; border-color: #334155 !important; color: #ffffff !important; }
    </style>
</head>

<body class="bg-gray-50 text-gray-800">
    <div id="wrapper" class="is-verticle">

        <?php include 'includes/header.php'; ?>

        <div class="main_content py-8">
            <div class="container max-w-5xl mx-auto px-4 sm:px-6">

                <!-- Header Banner (Matching Screenshots) -->
                <div class="flex items-start justify-between pb-4">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 tracking-tight">My Purchases</h1>
                        <p class="text-gray-500 text-sm mt-1">Access your paid guides, templates and toolkits.</p>
                    </div>
                    <div class="text-gray-400 p-2 hidden sm:block">
                        <ion-icon name="bag-handle-outline" class="text-3xl"></ion-icon>
                    </div>
                </div>

                <!-- 1. KPI COUNTERS (Screenshot 18) -->
                <div class="grid grid-cols-3 gap-4 my-6">
                    <div>
                        <div class="text-xl sm:text-2xl font-black text-gray-900"><?php echo number_format($kpi_available); ?></div>
                        <div class="text-xs font-semibold text-gray-500 mt-0.5">Available</div>
                    </div>
                    <div>
                        <div class="text-xl sm:text-2xl font-black text-gray-900"><?php echo number_format($kpi_pending); ?></div>
                        <div class="text-xs font-semibold text-gray-500 mt-0.5">Pending</div>
                    </div>
                    <div>
                        <div class="text-xl sm:text-2xl font-black text-gray-900"><?php echo number_format($kpi_total); ?></div>
                        <div class="text-xs font-semibold text-gray-500 mt-0.5">Total orders</div>
                    </div>
                </div>

                <!-- 2. SEARCH BAR -->
                <div class="mb-5">
                    <form method="GET" action="" class="relative">
                        <?php if ($active_tab !== 'all'): ?>
                            <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
                        <?php endif; ?>
                        <ion-icon name="search-outline" class="absolute left-3.5 top-3.5 text-gray-400 text-lg"></ion-icon>
                        <input type="text" 
                               name="search" 
                               value="<?php echo htmlspecialchars($search_query); ?>" 
                               placeholder="Search purchased resources..." 
                               class="w-full bg-white border border-gray-300 dark:border-gray-700 rounded-xl pl-10 pr-4 py-2.5 text-xs outline-none focus:ring-2 focus:ring-blue-500 shadow-sm transition">
                    </form>
                </div>

                <!-- 3. TAB PILLS -->
                <div class="flex items-center gap-2 mb-8 border-b border-gray-200 dark:border-gray-800 pb-4">
                    <a href="<?php echo buildPurchasesUrl('all'); ?>" 
                       class="tab-pill <?php echo ($active_tab === 'all') ? 'tab-pill-active' : 'tab-pill-inactive'; ?>">
                       All
                    </a>
                    <a href="<?php echo buildPurchasesUrl('available'); ?>" 
                       class="tab-pill <?php echo ($active_tab === 'available') ? 'tab-pill-active' : 'tab-pill-inactive'; ?>">
                       Available
                    </a>
                    <a href="<?php echo buildPurchasesUrl('pending'); ?>" 
                       class="tab-pill <?php echo ($active_tab === 'pending') ? 'tab-pill-active' : 'tab-pill-inactive'; ?>">
                       Pending
                    </a>
                </div>

                <!-- 4. PURCHASES LIST (Screenshot 19) -->
                <?php if (!empty($purchases)): ?>
                    <div class="space-y-4">
                        <?php foreach ($purchases as $p): 
                            $isPaid = ($p['payment_status'] === 'Paid' && $p['delivery_status'] === 'Delivered');
                            $isPending = ($p['payment_status'] === 'Pending');
                            $symbol = ($p['currency'] === 'USD') ? '$' : '₦';
                            $thumb = !empty($p['item_thumb']) ? str_replace('../', '', $p['item_thumb']) : '';
                            $hasFile = !empty($p['item_file']);
                        ?>
                        <div class="purchase-card p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                            
                            <!-- Left: Resource Icon & Details -->
                            <div class="flex items-start gap-4 flex-1 min-w-0">
                                <?php if (!empty($thumb)): ?>
                                    <img src="<?php echo htmlspecialchars($thumb); ?>" class="w-12 h-16 rounded-lg object-cover shadow-sm flex-shrink-0">
                                <?php else: ?>
                                    <div class="w-12 h-14 rounded-lg bg-gray-100 dark:bg-gray-800 flex items-center justify-center text-gray-500 dark:text-gray-300 text-2xl flex-shrink-0">
                                        <ion-icon name="<?php echo ($p['item_type'] === 'course') ? 'videocam-outline' : 'book-outline'; ?>"></ion-icon>
                                    </div>
                                <?php endif; ?>

                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2">
                                        <h3 class="font-bold text-gray-900 text-sm leading-snug truncate">
                                            <?php echo htmlspecialchars($p['item_title']); ?>
                                        </h3>
                                        <?php if ($isPaid): ?>
                                            <span class="text-[10px] font-bold text-green-700 bg-green-50 dark:bg-green-900/30 px-2.5 py-0.5 rounded-full border border-green-200 dark:border-green-800 flex-shrink-0">
                                                Available
                                            </span>
                                        <?php else: ?>
                                            <span class="text-[10px] font-bold text-yellow-700 bg-yellow-50 dark:bg-yellow-900/30 px-2.5 py-0.5 rounded-full border border-yellow-200 dark:border-yellow-800 flex-shrink-0">
                                                Pending
                                            </span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="text-xs text-gray-500 mt-1">
                                        <span><?php echo htmlspecialchars($p['item_category'] ?? ucfirst($p['item_type'])); ?> · PDF</span>
                                    </div>

                                    <div class="text-[11px] text-gray-400 mt-1">
                                        Purchased <?php echo date("j M Y", strtotime($p['created_at'])); ?>
                                    </div>
                                </div>
                            </div>

                            <!-- Right: Action Buttons (Screenshot 19) -->
                            <div class="flex items-center gap-2.5 justify-end border-t sm:border-t-0 pt-3 sm:pt-0">
                                
                                <!-- Order Details Modal Button -->
                                <button type="button" uk-toggle="target: #modal-receipt-<?php echo $p['id']; ?>" class="border border-gray-300 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-800 text-gray-700 dark:text-gray-200 font-bold px-4 py-2 rounded-xl text-xs transition">
                                    Order details
                                </button>

                                <!-- Fulfilment Actions -->
                                <?php if ($isPaid): ?>
                                    <?php if ($p['item_type'] === 'book'): ?>
                                        <a href="my-purchases?download=<?php echo urlencode($p['order_ref']); ?>" class="bg-gray-900 hover:bg-black text-white font-bold px-4 py-2 rounded-xl text-xs transition flex items-center gap-1.5 shadow-sm">
                                            <ion-icon name="download-outline"></ion-icon> Download
                                        </a>
                                    <?php else: ?>
                                        <a href="course-watch?id=<?php echo $p['item_id']; ?>" class="bg-gray-900 hover:bg-black text-white font-bold px-4 py-2 rounded-xl text-xs transition flex items-center gap-1.5 shadow-sm">
                                            <ion-icon name="play-outline"></ion-icon> Watch Course
                                        </a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <!-- Resume Payment -->
                                    <a href="payment-success?ref=<?php echo urlencode($p['order_ref']); ?>" class="bg-gray-900 hover:bg-black text-white font-bold px-4 py-2 rounded-xl text-xs transition flex items-center gap-1.5 shadow-sm">
                                        Resume payment
                                    </a>
                                <?php endif; ?>

                            </div>
                        </div>

                        <!-- 5. ORDER DETAILS & RECEIPT MODAL (Screenshot 20) -->
                        <div id="modal-receipt-<?php echo $p['id']; ?>" uk-modal>
                            <div class="uk-modal-dialog uk-modal-body rounded-2xl bg-white dark:bg-[#1e293b] p-6 max-w-lg text-left shadow-2xl">
                                
                                <div class="flex items-center justify-between pb-3 border-b border-gray-100 dark:border-gray-800 mb-4">
                                    <div>
                                        <span class="text-[10px] uppercase font-bold text-gray-400">Official Receipt</span>
                                        <h3 class="text-base font-black text-gray-900 font-mono"><?php echo htmlspecialchars($p['order_ref']); ?></h3>
                                    </div>
                                    <button class="uk-modal-close text-gray-400 hover:text-gray-600" type="button">
                                        <ion-icon name="close-outline" class="text-2xl"></ion-icon>
                                    </button>
                                </div>

                                <div class="space-y-4 text-xs">
                                    
                                    <!-- Resource Summary -->
                                    <div class="receipt-box bg-gray-50 dark:bg-[#0f172a] p-3.5 rounded-xl border border-gray-100 dark:border-gray-800">
                                        <div class="font-bold text-gray-900 text-sm"><?php echo htmlspecialchars($p['item_title']); ?></div>
                                        <div class="text-gray-400 mt-0.5"><?php echo htmlspecialchars(ucfirst($p['item_type'])); ?> · Permanent Access</div>
                                    </div>

                                    <!-- Transaction Metadata -->
                                    <div class="space-y-2">
                                        <div class="flex justify-between py-1 border-b border-gray-100 dark:border-gray-800">
                                            <span class="text-gray-400">Order Reference</span>
                                            <strong class="font-mono text-gray-800 dark:text-gray-200"><?php echo htmlspecialchars($p['order_ref']); ?></strong>
                                        </div>
                                        <div class="flex justify-between py-1 border-b border-gray-100 dark:border-gray-800">
                                            <span class="text-gray-400">Purchase Date</span>
                                            <span><?php echo date("j M Y · h:i A", strtotime($p['created_at'])); ?></span>
                                        </div>
                                        <div class="flex justify-between py-1 border-b border-gray-100 dark:border-gray-800">
                                            <span class="text-gray-400">Payment Method</span>
                                            <span class="capitalize"><?php echo htmlspecialchars(str_replace('_', ' ', $p['payment_method'])); ?></span>
                                        </div>
                                        <div class="flex justify-between py-1 border-b border-gray-100 dark:border-gray-800">
                                            <span class="text-gray-400">Payment Status</span>
                                            <strong><?php echo htmlspecialchars($p['payment_status']); ?></strong>
                                        </div>
                                        <div class="flex justify-between py-1 font-bold text-sm">
                                            <span>Total Paid</span>
                                            <span class="text-gray-900 dark:text-white"><?php echo $symbol . number_format($p['net_amount'], 2); ?></span>
                                        </div>
                                    </div>

                                    <!-- Support & Print Links -->
                                    <div class="pt-4 border-t border-gray-100 dark:border-gray-800 flex items-center justify-between">
                                        <button type="button" onclick="window.print();" class="text-xs text-gray-600 dark:text-gray-300 font-semibold hover:underline flex items-center gap-1">
                                            <ion-icon name="print-outline"></ion-icon> Print Proof of Purchase
                                        </button>
                                        <a href="help" class="text-xs text-blue-600 font-semibold hover:underline">
                                            Need help with this order?
                                        </a>
                                    </div>

                                </div>
                            </div>
                        </div>

                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="bg-white purchase-card p-12 text-center text-gray-400">
                        <ion-icon name="folder-open-outline" class="text-4xl text-gray-300 mb-2"></ion-icon>
                        <p class="font-semibold text-gray-700 dark:text-gray-300">No purchases found.</p>
                        <p class="text-xs text-gray-400 mt-1">Explore our catalogue to discover guides and templates.</p>
                        <a href="books" class="inline-block mt-4 bg-gray-900 hover:bg-black text-white text-xs font-bold px-4 py-2 rounded-xl transition">
                            Browse Resources
                        </a>
                    </div>
                <?php endif; ?>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>
</body>
</html>