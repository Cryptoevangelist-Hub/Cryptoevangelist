<?php
session_start();
require_once 'db.php';
require_once 'includes/send_mail.php';
require_once 'includes/bachs.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: login");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Fetch System Settings
$settings = [];
$res = $conn->query("SELECT setting_key, setting_value FROM system_settings");
while ($row = $res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';
$default_symbol = $settings['currency_symbol'] ?? '₦';

// =============================================================================
// BRANCH A: LEGACY STRIPE SESSION HANDLER (?session_id=cs_...)
// =============================================================================
if (isset($_GET['session_id']) && !empty($_GET['session_id'])) {
    if (file_exists('assets/libs/stripe/init.php') && !empty($settings['stripe_secret'])) {
        require_once 'assets/libs/stripe/init.php';
        \Stripe\Stripe::setApiKey($settings['stripe_secret']);

        try {
            $session = \Stripe\Checkout\Session::retrieve($_GET['session_id']);

            if ($session && $session->payment_status === 'paid') {
                $stripe_user_id = (int)($session->metadata->user_id ?? $user_id);
                $item_id        = (int)($session->metadata->item_id ?? 0);
                $type           = $session->metadata->type ?? 'book';
                $amount         = $session->amount_total / 100;
                $txn_id         = $session->payment_intent;

                // Check duplicate
                $check = $conn->query("SELECT id FROM transactions WHERE transaction_id = '$txn_id'");
                if ($check->num_rows == 0) {
                    $u_info = $conn->query("SELECT email, first_name FROM users WHERE id = $stripe_user_id")->fetch_assoc();
                    $order_ref = BachsClient::generateOrderRef('CEH-');

                    if ($type === 'book') {
                        $b_info = $conn->query("SELECT title FROM books WHERE id = $item_id")->fetch_assoc();
                        
                        // Grant Book Access
                        $conn->query("INSERT IGNORE INTO book_sales (user_id, book_id, transaction_id, created_at) VALUES ($stripe_user_id, $item_id, '$txn_id', NOW())");
                        
                        // Record Order & Transaction
                        $conn->query("INSERT INTO orders (order_ref, user_id, item_type, item_id, currency, gross_amount, net_amount, payment_method, payment_provider, gateway_reference, payment_status, delivery_status, customer_name, customer_email, paid_at, created_at) VALUES ('$order_ref', $stripe_user_id, 'book', $item_id, 'USD', $amount, $amount, 'card', 'stripe', '$txn_id', 'Paid', 'Delivered', '{$u_info['first_name']}', '{$u_info['email']}', NOW(), NOW())");
                        $conn->query("INSERT INTO transactions (user_id, course_id, book_id, item_type, amount, payment_method, transaction_id, status, created_at) VALUES ($stripe_user_id, 0, $item_id, 'book', $amount, 'Stripe', '$txn_id', 'Completed', NOW())");

                        // Notifications
                        $msg = "Success! You purchased " . $conn->real_escape_string($b_info['title'] ?? 'Book');
                        $conn->query("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES ($stripe_user_id, 'Purchase Successful', '$msg', 'book-details?id=$item_id', NOW())");
                        send_system_email($u_info['email'], "Your Resource: " . ($b_info['title'] ?? ''), "Hi {$u_info['first_name']}, your book access is now active.");

                    } else {
                        $c_info = $conn->query("SELECT title FROM courses WHERE id = $item_id")->fetch_assoc();
                        
                        // Enroll Course
                        $conn->query("INSERT IGNORE INTO enrollments (user_id, course_id, enrolled_at) VALUES ($stripe_user_id, $item_id, NOW())");
                        
                        // Record Order & Transaction
                        $conn->query("INSERT INTO orders (order_ref, user_id, item_type, item_id, currency, gross_amount, net_amount, payment_method, payment_provider, gateway_reference, payment_status, delivery_status, customer_name, customer_email, paid_at, created_at) VALUES ('$order_ref', $stripe_user_id, 'course', $item_id, 'USD', $amount, $amount, 'card', 'stripe', '$txn_id', 'Paid', 'Delivered', '{$u_info['first_name']}', '{$u_info['email']}', NOW(), NOW())");
                        $conn->query("INSERT INTO transactions (user_id, course_id, book_id, item_type, amount, payment_method, transaction_id, status, created_at) VALUES ($stripe_user_id, $item_id, 0, 'course', $amount, 'Stripe', '$txn_id', 'Completed', NOW())");

                        // Notifications
                        $msg = "Success! You are enrolled in " . $conn->real_escape_string($c_info['title'] ?? 'Course');
                        $conn->query("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES ($stripe_user_id, 'Enrollment Successful', '$msg', 'course-watch?id=$item_id', NOW())");
                        send_system_email($u_info['email'], "Welcome to " . ($c_info['title'] ?? 'Course'), "Hi {$u_info['first_name']}, you are now enrolled.");
                    }

                    // Forward to clean order reference view
                    header("Location: payment-success?ref=" . $order_ref);
                    exit;
                }
            }
        } catch (Exception $e) {
            // Log & continue
        }
    }
}

// =============================================================================
// BRANCH B: STANDARD ORDER REFERENCE HANDLER (?ref=CEH-XXXX)
// =============================================================================
$order_ref = trim($_GET['ref'] ?? ($_GET['order_ref'] ?? ''));

if (empty($order_ref)) {
    header("Location: books");
    exit;
}

// Fetch Order Details
$stmt = $conn->prepare("
    SELECT o.*, u.first_name, u.last_name, u.email 
    FROM orders o 
    JOIN users u ON o.user_id = u.id 
    WHERE o.order_ref = ? AND o.user_id = ? 
    LIMIT 1
");
$stmt->bind_param("si", $order_ref, $user_id);
$stmt->execute();
$order = $stmt->get_result()->fetch_assoc();

if (!$order) {
    die("Order reference not found or access denied.");
}

// Self-heal Pending Bachs orders if webhook was delayed
if ($order['payment_status'] === 'Pending' && $order['payment_provider'] === 'bachs' && !empty($order['session_id'])) {
    $bachs = new BachsClient($conn);
    $verify_res = $bachs->verifyPayment($order_ref);

    if ($verify_res['success'] && isset($verify_res['data']['status'])) {
        $p_status = strtolower($verify_res['data']['status']);
        if (in_array($p_status, ['successful', 'paid', 'completed'])) {
            $conn->query("UPDATE orders SET payment_status = 'Paid', delivery_status = 'Delivered', paid_at = NOW() WHERE id = {$order['id']}");
            
            // --- COUPON USAGE LOGGING (SINGLE-USE ENFORCEMENT) ---
            if (!empty($order['coupon_code'])) {
                $cp_res = $conn->prepare("SELECT id FROM coupons WHERE code = ? LIMIT 1");
                $cp_res->bind_param("s", $order['coupon_code']);
                $cp_res->execute();
                $cp_data = $cp_res->get_result()->fetch_assoc();
                if ($cp_data) {
                    $cp_id = (int)$cp_data['id'];
                    $conn->query("UPDATE coupons SET redemptions_count = redemptions_count + 1 WHERE id = $cp_id");
                    $conn->query("INSERT IGNORE INTO coupon_usages (coupon_id, user_id, order_ref, created_at) VALUES ($cp_id, $user_id, '{$order['order_ref']}', NOW())");
                }
            }
            // ----------------------------------------------------

            if ($order['item_type'] === 'book') {
                $conn->query("INSERT IGNORE INTO book_sales (user_id, book_id, transaction_id, created_at) VALUES ($user_id, {$order['item_id']}, '$order_ref', NOW())");
                $acc_url = "book-details?id=" . (int)$order['item_id'];
            } else {
                $conn->query("INSERT IGNORE INTO enrollments (user_id, course_id, enrolled_at) VALUES ($user_id, {$order['item_id']}, NOW())");
                $acc_url = "course-watch?id=" . (int)$order['item_id'];
            }

            $n_stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, 'Payment Confirmed', 'Your payment has been verified and access is unlocked!', ?, NOW())");
            $n_stmt->bind_param("is", $user_id, $acc_url);
            $n_stmt->execute();

            send_order_fulfillment_email($conn, (int)$order['id']);

            $order['payment_status'] = 'Paid';
            $order['delivery_status'] = 'Delivered';
        }
    }
}

// Fetch Item Details
$item_type = $order['item_type'];
$item_id   = (int)$order['item_id'];
$item = null;
$download_path = "";

if ($item_type === 'course') {
    $c_stmt = $conn->prepare("SELECT id, title, thumbnail, description FROM courses WHERE id = ?");
    $c_stmt->bind_param("i", $item_id);
    $c_stmt->execute();
    $item = $c_stmt->get_result()->fetch_assoc();
} else {
    $b_stmt = $conn->prepare("SELECT id, title, thumbnail, category, file_path, description FROM books WHERE id = ?");
    $b_stmt->bind_param("i", $item_id);
    $b_stmt->execute();
    $item = $b_stmt->get_result()->fetch_assoc();
    if ($item && !empty($item['file_path'])) {
        $download_path = str_replace('../', '', $item['file_path']);
    }
}

$currency_symbol = ($order['currency'] === 'USD') ? '$' : '₦';
$is_paid    = ($order['payment_status'] === 'Paid');
$is_pending = ($order['payment_status'] === 'Pending');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title><?php echo $is_paid ? 'Payment Confirmed' : 'Payment Under Review'; ?> - <?php echo htmlspecialchars($site_name); ?></title>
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
        .success-card {
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 1.25rem;
            transition: all 0.2s ease;
        }
        /* Night Mode Overrides */
        html.night-mode body { background-color: #0f172a !important; color: #f1f5f9 !important; }
        html.night-mode .success-card { background-color: #1e293b !important; border-color: #334155 !important; }
        html.night-mode .inner-slate { background-color: #0f172a !important; border-color: #334155 !important; }
        html.night-mode .text-gray-900 { color: #f8fafc !important; }
        html.night-mode .text-gray-800 { color: #f1f5f9 !important; }
        html.night-mode .text-gray-600 { color: #cbd5e1 !important; }
        html.night-mode .text-gray-500 { color: #94a3b8 !important; }
    </style>
</head>

<body class="bg-gray-50 text-gray-800">
    <div id="wrapper" class="is-verticle">

        <?php include 'includes/header.php'; ?>

        <div class="main_content py-12">
            <div class="container max-w-2xl mx-auto px-4 sm:px-6">

                <!-- Main Status Card -->
                <div class="success-card p-6 sm:p-10 shadow-sm text-center">
                    
                    <?php if ($is_paid): ?>
                        <!-- A. SUCCESS STATE -->
                        <div class="w-16 h-16 bg-green-100 dark:bg-green-900/40 text-green-600 dark:text-green-400 rounded-full flex items-center justify-center mx-auto text-3xl mb-4 shadow-inner">
                            <ion-icon name="checkmark-outline"></ion-icon>
                        </div>
                        <span class="text-xs font-bold uppercase tracking-widest text-green-600 bg-green-50 dark:bg-green-900/30 px-3 py-1 rounded-full border border-green-200 dark:border-green-800">
                            Payment Verified
                        </span>
                        <h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 mt-3 tracking-tight">Order Confirmed!</h1>
                        <p class="text-sm text-gray-500 mt-2 max-w-md mx-auto">
                            Thank you! Your payment has been confirmed and your digital content has been unlocked.
                        </p>

                    <?php else: ?>
                        <!-- B. PENDING STATE -->
                        <div class="w-16 h-16 bg-yellow-100 dark:bg-yellow-900/40 text-yellow-600 dark:text-yellow-400 rounded-full flex items-center justify-center mx-auto text-3xl mb-4 shadow-inner">
                            <ion-icon name="time-outline"></ion-icon>
                        </div>
                        <span class="text-xs font-bold uppercase tracking-widest text-yellow-700 bg-yellow-50 dark:bg-yellow-900/30 px-3 py-1 rounded-full border border-yellow-200 dark:border-yellow-800">
                            Verification Pending
                        </span>
                        <h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 mt-3 tracking-tight">Payment Under Review</h1>
                        <p class="text-sm text-gray-500 mt-2 max-w-md mx-auto">
                            We are verifying your transaction with the provider. Once settled, your content unlocks automatically.
                        </p>
                    <?php endif; ?>

                    <!-- Product Card -->
                    <div class="inner-slate bg-gray-50 dark:bg-[#0f172a] rounded-xl border border-gray-100 dark:border-gray-800 p-4 flex items-center gap-4 text-left my-8">
                        <?php 
                            $hasThumb = !empty($item['thumbnail']);
                            $thumbSrc = $hasThumb ? str_replace('../', '', $item['thumbnail']) : '';
                        ?>
                        <?php if ($hasThumb): ?>
                            <img src="<?php echo htmlspecialchars($thumbSrc); ?>" class="w-16 h-20 object-cover rounded-lg flex-shrink-0 shadow-sm">
                        <?php else: ?>
                            <div class="w-16 h-20 bg-gray-200 dark:bg-gray-700 rounded-lg flex items-center justify-center text-gray-400 flex-shrink-0">
                                <ion-icon name="document-text-outline" class="text-2xl"></ion-icon>
                            </div>
                        <?php endif; ?>

                        <div class="flex-1 min-w-0">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-blue-600 dark:text-blue-400">
                                <?php echo htmlspecialchars(ucfirst($item_type)); ?>
                            </span>
                            <h3 class="text-base font-bold text-gray-900 truncate mt-0.5">
                                <?php echo htmlspecialchars($item['title'] ?? 'Digital Product'); ?>
                            </h3>
                            <p class="text-xs text-gray-400 mt-1 font-mono">
                                Order Ref: <strong class="text-gray-700 dark:text-gray-300"><?php echo htmlspecialchars($order['order_ref']); ?></strong>
                            </p>
                        </div>
                    </div>

                    <!-- Action Buttons -->
                    <div class="space-y-3">
                        <?php if ($is_paid): ?>
                            <?php if ($item_type === 'book'): ?>
                                <?php if (!empty($download_path)): ?>
                                    <a href="<?php echo htmlspecialchars($download_path); ?>" download class="w-full bg-blue-600 hover:bg-blue-700 text-white py-3.5 px-6 rounded-xl font-bold text-sm shadow-md transition flex items-center justify-center gap-2">
                                        <ion-icon name="cloud-download-outline" class="text-xl"></ion-icon> Download Resource Now
                                    </a>
                                <?php else: ?>
                                    <a href="book-details?id=<?php echo $item_id; ?>" class="w-full bg-blue-600 hover:bg-blue-700 text-white py-3.5 px-6 rounded-xl font-bold text-sm shadow-md transition flex items-center justify-center gap-2">
                                        <ion-icon name="eye-outline" class="text-xl"></ion-icon> Open in Library
                                    </a>
                                <?php endif; ?>
                            <?php else: ?>
                                <a href="course-watch?id=<?php echo $item_id; ?>" class="w-full bg-blue-600 hover:bg-blue-700 text-white py-3.5 px-6 rounded-xl font-bold text-sm shadow-md transition flex items-center justify-center gap-2">
                                    <ion-icon name="play-circle-outline" class="text-xl"></ion-icon> Start Learning Now
                                </a>
                            <?php endif; ?>
                        <?php else: ?>
                            <a href="payment-success?ref=<?php echo urlencode($order_ref); ?>" class="w-full bg-gray-900 hover:bg-black text-white py-3.5 px-6 rounded-xl font-bold text-sm shadow-md transition flex items-center justify-center gap-2">
                                <ion-icon name="refresh-outline" class="text-lg"></ion-icon> Refresh Payment Status
                            </a>
                        <?php endif; ?>

                        <div class="flex items-center justify-center gap-4 pt-2">
                            <a href="books" class="text-xs font-semibold text-gray-500 hover:text-gray-800 dark:hover:text-white transition flex items-center gap-1">
                                <ion-icon name="arrow-back-outline"></ion-icon> Explore More Resources
                            </a>
                            <span class="text-gray-300 dark:text-gray-700">•</span>
                            <a href="my-purchases" class="text-xs font-semibold text-gray-500 hover:text-gray-800 dark:hover:text-white transition">
							View My Purchases
							</a>
                        </div>
                    </div>

                    <!-- Itemized Receipt Accordion -->
                    <div class="mt-8 pt-6 border-t border-gray-100 dark:border-gray-800 text-xs text-gray-500">
                        <div class="flex justify-between py-1.5">
                            <span>Amount Settled</span>
                            <strong class="text-gray-900 dark:text-gray-200"><?php echo $currency_symbol . number_format($order['net_amount'], 2); ?></strong>
                        </div>
                        <?php if ($order['discount_amount'] > 0): ?>
                        <div class="flex justify-between py-1.5 text-green-600">
                            <span>Discount Applied (<?php echo htmlspecialchars($order['coupon_code']); ?>)</span>
                            <strong>-<?php echo $currency_symbol . number_format($order['discount_amount'], 2); ?></strong>
                        </div>
                        <?php endif; ?>
                        <div class="flex justify-between py-1.5">
                            <span>Payment Method</span>
                            <span class="capitalize text-gray-700 dark:text-gray-300"><?php echo htmlspecialchars(str_replace('_', ' ', $order['payment_method'])); ?></span>
                        </div>
                        <div class="flex justify-between py-1.5">
                            <span>Date & Time</span>
                            <span><?php echo date("M d, Y · h:i A", strtotime($order['created_at'])); ?></span>
                        </div>
                    </div>

                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>
</body>
</html>