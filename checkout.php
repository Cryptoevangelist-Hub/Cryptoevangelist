<?php
session_start();
require_once 'db.php';
require_once 'includes/bachs.php';
require_once 'includes/send_mail.php';

// -------------------------------------------------------------
// Fetch Global Settings
// -------------------------------------------------------------
$settings = [];
$s_res = $conn->query("SELECT setting_key, setting_value FROM system_settings");
while ($row = $s_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

$currency_code   = $settings['currency'] ?? 'NGN';
$currency_symbol = $settings['currency_symbol'] ?? '₦';
$merchant_entity = $settings['merchant_entity_name'] ?? 'Ezyswap Solutions Limited';

$vat_enabled = ($settings['vat_enabled'] ?? '0') === '1';
$vat_rate    = floatval($settings['vat_rate'] ?? 7.5);
$vat_mode    = $settings['vat_mode'] ?? 'exclusive';
$pass_fees   = ($settings['pass_processing_fees'] ?? '1') === '1';

// -------------------------------------------------------------
// HELPER: CALCULATE TAX & FEES SECURELY (Server-side)
// -------------------------------------------------------------
function calculateCheckoutTotals($base_price, $discount, $tax_status, $method_key, $conn, $settings) {
    $vat_enabled = ($settings['vat_enabled'] ?? '0') === '1';
    $vat_rate    = floatval($settings['vat_rate'] ?? 7.5);
    $vat_mode    = $settings['vat_mode'] ?? 'exclusive';
    $pass_fees   = ($settings['pass_processing_fees'] ?? '1') === '1';

    $discounted_subtotal = max(0.00, $base_price - $discount);

    // 1. VAT Calculation
    $vat_amount = 0.00;
    $taxable = ($vat_enabled && $tax_status === 'standard');

    if ($taxable && $discounted_subtotal > 0) {
        if ($vat_mode === 'exclusive') {
            $vat_amount = round($discounted_subtotal * ($vat_rate / 100), 2);
            $taxed_subtotal = $discounted_subtotal + $vat_amount;
        } else {
            // Inclusive VAT is embedded within the subtotal
            $vat_amount = round($discounted_subtotal - ($discounted_subtotal / (1 + ($vat_rate / 100))), 2);
            $taxed_subtotal = $discounted_subtotal;
        }
    } else {
        $taxed_subtotal = $discounted_subtotal;
    }

    // 2. Gateway Processing Fee Calculation
    $customer_fee = 0.00;
    if ($pass_fees && $taxed_subtotal > 0 && !empty($method_key)) {
        $m_stmt = $conn->prepare("SELECT fee_percent, fee_fixed, fee_cap, fee_vat_percent FROM payment_methods WHERE method_key = ? LIMIT 1");
        $m_stmt->bind_param("s", $method_key);
        $m_stmt->execute();
        $m_fee = $m_stmt->get_result()->fetch_assoc();

        if ($m_fee) {
            $pct_fee = floatval($m_fee['fee_percent']);
            $fix_fee = floatval($m_fee['fee_fixed']);
            $fee_cap = floatval($m_fee['fee_cap']);
            $fee_vat = floatval($m_fee['fee_vat_percent']);

            $raw_fee = ($taxed_subtotal * ($pct_fee / 100)) + $fix_fee;
            if ($fee_cap > 0 && $raw_fee > $fee_cap) {
                $raw_fee = $fee_cap;
            }
            if ($fee_vat > 0) {
                $raw_fee += ($raw_fee * ($fee_vat / 100));
            }
            $customer_fee = round($raw_fee, 2);
        }
    }

    $total_payable = $taxed_subtotal + $customer_fee;

    return [
        'base_price'          => $base_price,
        'discount_amount'     => $discount,
        'discounted_subtotal' => $discounted_subtotal,
        'tax_status'          => $tax_status,
        'vat_amount'          => $vat_amount,
        'vat_mode'            => $vat_mode,
        'customer_fee'        => $customer_fee,
        'total_payable'       => $total_payable
    ];
}

// -------------------------------------------------------------
// HELPER: SHARED COUPON VALIDATION (used by AJAX preview AND final submit,
// so the rules can never drift apart)
// -------------------------------------------------------------
function validateCoupon($conn, $code, $type, $item_id, $price, $user_id) {
    $r = ['valid' => false, 'message' => '', 'discount' => 0.00, 'coupon' => null];
    if ($code === '') {
        return $r;
    }

    $st = $conn->prepare("SELECT * FROM coupons WHERE code = ? AND is_active = 1 LIMIT 1");
    $st->bind_param("s", $code);
    $st->execute();
    $c = $st->get_result()->fetch_assoc();

    if (!$c) {
        $r['message'] = "Invalid coupon code.";
    } elseif (!empty($c['expires_at']) && strtotime($c['expires_at']) < time()) {
        $r['message'] = "This coupon has expired.";
    } elseif ($c['max_redemptions'] > 0 && $c['redemptions_count'] >= $c['max_redemptions']) {
        $r['message'] = "Coupon usage limit reached.";
    } elseif ($c['applicable_to'] !== 'all' && $c['applicable_to'] !== $type) {
        $r['message'] = "Not applicable to this product type.";
    } elseif (!empty($c['item_id']) && (int)$c['item_id'] !== (int)$item_id) {
        $r['message'] = "This coupon is only valid for a different " . $c['applicable_to'] . ".";
    } elseif ((int)($c['once_per_user'] ?? 0) === 1 && $user_id > 0) {
        $coupon_id = (int)$c['id'];
        $u = $conn->prepare("SELECT id FROM coupon_usages WHERE coupon_id = ? AND user_id = ? LIMIT 1");
        $u->bind_param("ii", $coupon_id, $user_id);
        $u->execute();
        if ($u->get_result()->num_rows > 0) {
            $r['message'] = "You have already used this coupon.";
        }
    }

    if ($r['message'] === '') {
        if ($c['discount_type'] === 'percentage') {
            $d = round($price * (floatval($c['discount_value']) / 100), 2);
        } else {
            $d = floatval($c['discount_value']);
        }
        $r = [
            'valid'    => true,
            'message'  => 'Coupon applied!',
            'discount' => min($d, $price),
            'coupon'   => $c
        ];
    }
    return $r;
}

// -------------------------------------------------------------
// HELPER: INSERT ORDER (placeholders, columns and bind types are generated
// from ONE array, so the "number of elements in type definition string
// doesn't match number of bind variables" error cannot happen again)
//   $data     = bound values   (column => value)
//   $literals = raw SQL values (column => 'NOW()')
// Returns the new order id, or false on failure.
// -------------------------------------------------------------
function insertOrder($conn, array $data, array $literals = []) {
    $cols  = array_merge(array_keys($data), array_keys($literals));
    $marks = array_merge(array_fill(0, count($data), '?'), array_values($literals));

    $types = '';
    foreach ($data as $v) {
        $types .= is_int($v) ? 'i' : (is_float($v) ? 'd' : 's');
    }

    $sql = "INSERT INTO orders (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $marks) . ")";

    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log("Order prepare failed: " . $conn->error);
            return false;
        }
        $vals = array_values($data);
        $stmt->bind_param($types, ...$vals);
        if (!$stmt->execute()) {
            error_log("Order insert failed: " . $stmt->error);
            return false;
        }
        return (int)$stmt->insert_id;
    } catch (Throwable $e) {
        error_log("Order insert exception: " . $e->getMessage());
        return false;
    }
}

// -------------------------------------------------------------
// 1. AJAX HANDLER: DYNAMIC TOTALS RECALCULATION & COUPON VALIDATION
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');

    $item_type   = (($_POST['item_type'] ?? 'book') === 'course') ? 'course' : 'book';
    $item_id     = intval($_POST['item_id'] ?? 0);
    $method_key  = trim($_POST['payment_method'] ?? 'bank_transfer');
    $coupon_code = strtoupper(trim($_POST['coupon_code'] ?? ''));

    // Price and tax status are read from the database, never trusted from the browser
    $table = ($item_type === 'course') ? 'courses' : 'books';
    $st = $conn->prepare("SELECT price, tax_status FROM $table WHERE id = ?");
    $st->bind_param("i", $item_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();

    if (!$row) {
        echo json_encode(['success' => false]);
        exit;
    }

    $item_price = floatval($row['price']);
    $tax_status = $row['tax_status'] ?? 'exempt';

    $cp = validateCoupon($conn, $coupon_code, $item_type, $item_id, $item_price, (int)($_SESSION['user_id'] ?? 0));
    $totals = calculateCheckoutTotals($item_price, $cp['discount'], $tax_status, $method_key, $conn, $settings);

    echo json_encode([
        'success'         => true,
        'coupon_valid'    => $cp['valid'],
        'coupon_message'  => $cp['message'],
        'discount_amount' => $totals['discount_amount'],
        'vat_amount'      => $totals['vat_amount'],
        'vat_mode'        => $totals['vat_mode'],
        'customer_fee'    => $totals['customer_fee'],
        'total_payable'   => $totals['total_payable'],
        'currency_symbol' => $currency_symbol
    ]);
    exit;
}

// -------------------------------------------------------------
// 2. SECURITY CHECK & ITEM RESOLUTION
// -------------------------------------------------------------
if (!isset($_SESSION['user_id'])) {
    $current_uri = $_SERVER['REQUEST_URI'];
    header("Location: login?return=" . base64_encode($current_uri));
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$type    = isset($_GET['type']) ? strtolower(trim($_GET['type'])) : 'book';
$item_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($item_id <= 0) {
    header("Location: books");
    exit;
}

$item = null;
if ($type === 'course') {
    $stmt = $conn->prepare("SELECT id, title, price, original_price, tax_status, thumbnail, description FROM courses WHERE id = ?");
    $stmt->bind_param("i", $item_id);
    $stmt->execute();
    $item = $stmt->get_result()->fetch_assoc();
} else {
    $type = 'book';
    $stmt = $conn->prepare("SELECT id, title, price, original_price, tax_status, thumbnail, category, description FROM books WHERE id = ?");
    $stmt->bind_param("i", $item_id);
    $stmt->execute();
    $item = $stmt->get_result()->fetch_assoc();
}

if (!$item) {
    die("Selected resource not found.");
}

$item_price      = floatval($item['price'] ?? 0.00);
$item_orig_price = floatval($item['original_price'] ?? 0.00);
$tax_status      = $item['tax_status'] ?? 'exempt';

// Fetch User Profile
$u_stmt = $conn->prepare("SELECT id, first_name, last_name, username, email, phone FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();
$buyer_name = trim(($current_user['first_name'] ?? '') . ' ' . ($current_user['last_name'] ?? ''));
if (empty($buyer_name)) { $buyer_name = $current_user['username']; }
$buyer_email = $current_user['email'];
$buyer_phone = $current_user['phone'] ?? '';

// Free Product Auto-Unlock (with anti-duplicate email check)
if ($item_price <= 0.00) {
    if ($type === 'book') {
        $chk_b = $conn->query("SELECT id FROM book_sales WHERE user_id = $user_id AND book_id = $item_id LIMIT 1");
        if (!$chk_b || $chk_b->num_rows === 0) {
            $conn->query("INSERT IGNORE INTO book_sales (user_id, book_id, transaction_id, created_at) VALUES ($user_id, $item_id, 'FREE_GRANT', NOW())");
            send_book_access_email($conn, $user_id, $item_id, null);
        }
        header("Location: book-details?id=" . $item_id . "&status=free_unlocked");
        exit;
    } else {
        $chk_c = $conn->query("SELECT id FROM enrollments WHERE user_id = $user_id AND course_id = $item_id LIMIT 1");
        if (!$chk_c || $chk_c->num_rows === 0) {
            $conn->query("INSERT IGNORE INTO enrollments (user_id, course_id, enrolled_at) VALUES ($user_id, $item_id, NOW())");
            send_course_enrollment_email($conn, $user_id, $item_id, null);
        }
        header("Location: course-watch?id=" . $item_id);
        exit;
    }
}

// Fetch Enabled Payment Methods
$methods_res = $conn->query("SELECT * FROM payment_methods WHERE is_enabled = 1 ORDER BY display_order ASC");
$active_methods = [];
while ($m = $methods_res->fetch_assoc()) {
    $active_methods[] = $m;
}

$bachsClient   = new BachsClient($conn);
$error_message = "";

if (!empty($_GET['cancelled'])) {
    $error_message = "Payment was cancelled. You can choose a method and try again.";
}

// -------------------------------------------------------------
// 3. SECURE ORDER SUBMISSION
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_checkout'])) {
    $selected_method = trim($_POST['payment_method'] ?? 'bank_transfer');
    $coupon_code     = strtoupper(trim($_POST['applied_coupon_code'] ?? ''));
    $tx_hash         = trim($_POST['tx_hash'] ?? '');

    // The chosen method must be one of the enabled methods (also prevents
    // bypassing the processing fee by posting a made-up method key)
    $provider     = null;
    foreach ($active_methods as $am) {
        if ($am['method_key'] === $selected_method) {
            $provider = $am['provider'];
            break;
        }
    }

    if ($provider === null) {
        $error_message = "Please select a valid payment method.";
    } else {
        // Re-verify coupon securely on the server
        $cp = validateCoupon($conn, $coupon_code, $type, $item_id, $item_price, $user_id);
        $discount_amount = $cp['discount'];
        if (!$cp['valid']) {
            $coupon_code = '';
        }

        // Run Server-side Financial Engine
        $calc         = calculateCheckoutTotals($item_price, $discount_amount, $tax_status, $selected_method, $conn, $settings);
        $final_amount = (float)$calc['total_payable'];
        $vat_amount   = (float)$calc['vat_amount'];
        $customer_fee = (float)$calc['customer_fee'];
        $order_ref    = BachsClient::generateOrderRef('CEH-');

        // Fields shared by every order type
        $base = [
            'order_ref'           => $order_ref,
            'user_id'             => $user_id,
            'item_type'           => $type,
            'item_id'             => $item_id,
            'currency'            => $currency_code,
            'gross_amount'        => (float)$item_price,
            'discount_amount'     => (float)$discount_amount,
            'tax_status'          => $tax_status,
            'vat_rate'            => (float)$vat_rate,
            'vat_amount'          => $vat_amount,
            'customer_fee_amount' => $customer_fee,
            'coupon_code'         => $coupon_code,
            'customer_name'       => $buyer_name,
            'customer_email'      => $buyer_email,
        ];

        // ---------------------------------------------------------
        // 100% Free Order Bypass
        // ---------------------------------------------------------
        if ($final_amount <= 0.00) {
            $free_order_id = insertOrder(
                $conn,
                $base + [
                    'gateway_fee'         => 0.0,
                    'net_amount'          => 0.0,
                    'total_customer_paid' => 0.0,
                    'payment_method'      => 'coupon',
                    'payment_provider'    => 'system',
                    'payment_status'      => 'Paid',
                    'delivery_status'     => 'Delivered',
                ],
                ['paid_at' => 'NOW()', 'created_at' => 'NOW()']
            );

            if ($free_order_id) {
                if ($cp['valid']) {
                    $cp_id = (int)$cp['coupon']['id'];
                    $conn->query("UPDATE coupons SET redemptions_count = redemptions_count + 1 WHERE id = $cp_id");
                    $cu = $conn->prepare("INSERT IGNORE INTO coupon_usages (coupon_id, user_id, order_ref, created_at) VALUES (?, ?, ?, NOW())");
                    $cu->bind_param("iis", $cp_id, $user_id, $order_ref);
                    $cu->execute();
                }

                if ($type === 'book') {
                    $g = $conn->prepare("INSERT IGNORE INTO book_sales (user_id, book_id, transaction_id, created_at) VALUES (?, ?, ?, NOW())");
                    $g->bind_param("iis", $user_id, $item_id, $order_ref);
                } else {
                    $g = $conn->prepare("INSERT IGNORE INTO enrollments (user_id, course_id, enrolled_at) VALUES (?, ?, NOW())");
                    $g->bind_param("ii", $user_id, $item_id);
                }
                $g->execute();

                send_order_fulfillment_email($conn, $free_order_id);

                header("Location: payment-success?ref=" . $order_ref);
                exit;
            }
            $error_message = "We couldn't complete your order. Please try again.";
        }
        // ---------------------------------------------------------
        // Paid orders
        // ---------------------------------------------------------
        else {
            $paid_fields = $base + [
                'net_amount'          => $final_amount,
                'total_customer_paid' => $final_amount,
                'payment_method'      => $selected_method,
                'customer_phone'      => $buyer_phone,
            ];

            $isManual = ($provider === 'manual' || $selected_method === 'btc');

            // ----- Manual Crypto Submission -----
            if ($isManual) {
                if ($tx_hash === '') {
                    $error_message = "Please provide your transaction hash (TXID).";
                } else {
                    $manual_id = insertOrder(
                        $conn,
                        $paid_fields + [
                            'payment_provider'  => 'manual',
                            'gateway_reference' => $tx_hash,
                            'payment_status'    => 'Pending',
                            'delivery_status'   => 'Locked',
                        ],
                        ['created_at' => 'NOW()']
                    );

                    if ($manual_id) {
                        header("Location: payment-success?ref=" . $order_ref . "&status=pending");
                        exit;
                    }
                    $error_message = "We couldn't save your order. Please try again.";
                }
            }
            // ----- Automated Bachs Gateway Dispatch -----
            else {
                $order_db_id = insertOrder(
                    $conn,
                    $paid_fields + [
                        'payment_provider' => 'bachs',
                        'payment_status'   => 'Pending',
                        'delivery_status'  => 'Locked',
                    ],
                    ['created_at' => 'NOW()']
                );

                if (!$order_db_id) {
                    $error_message = "We couldn't save your order. Please try again.";
                } else {
                    // Respect reverse proxies (Cloudways/Varnish/Nginx) when detecting HTTPS
                    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
                    $protocol    = $is_https ? "https" : "http";
                    $base_url    = $protocol . "://" . $_SERVER['HTTP_HOST'];
                    $success_url = $base_url . "/payment-success?ref=" . $order_ref;
                    $cancel_url  = $base_url . "/checkout?type=" . $type . "&id=" . $item_id . "&cancelled=1";

                    $bachs_methods = [];
                    if ($selected_method === 'bank_transfer') {
                        $bachs_methods = ['bank_transfer'];
                    } elseif ($selected_method === 'card') {
                        $bachs_methods = ['card'];
                    }

                    $session_res = $bachsClient->createCheckoutSession([
                        'email'           => $buyer_email,
                        'name'            => $buyer_name,
                        'amount'          => $final_amount,
                        'currency'        => $currency_code,
                        'reference'       => $order_ref,
                        'success_url'     => $success_url,
                        'cancel_url'      => $cancel_url,
                        'payment_methods' => $bachs_methods,
                        'metadata'        => [
                            'order_id'   => $order_db_id,
                            'user_id'    => $user_id,
                            'item_type'  => $type,
                            'item_id'    => $item_id,
                            'item_title' => $item['title']
                        ]
                    ]);

                    if (!empty($session_res['success']) && !empty($session_res['data']['checkout_url'])) {
                        $checkout_url = $session_res['data']['checkout_url'];
                        $session_id   = $session_res['data']['id'] ?? '';

                        $up = $conn->prepare("UPDATE orders SET session_id = ? WHERE id = ?");
                        $up->bind_param("si", $session_id, $order_db_id);
                        $up->execute();

                        header("Location: " . $checkout_url);
                        exit;
                    }

                    // Gateway failed: don't leave a dangling "Pending" order
                    $fail = $conn->prepare("UPDATE orders SET payment_status = 'Failed' WHERE id = ?");
                    $fail->bind_param("i", $order_db_id);
                    $fail->execute();

                    $error_message = $session_res['message'] ?? 'Unable to initialize Bachs checkout session.';
                }
            }
        }
    }
}

// Initial calculation for display
$initial_method = $active_methods[0]['method_key'] ?? 'bank_transfer';
$init_calc = calculateCheckoutTotals($item_price, 0.00, $tax_status, $initial_method, $conn, $settings);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Secure Checkout - <?php echo htmlspecialchars($item['title']); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">

    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>

    <style>
        .checkout-box { background: #ffffff; border: 1px solid #e5e7eb; border-radius: 1rem; }
        .method-card { border: 2px solid #e5e7eb; border-radius: 0.85rem; cursor: pointer; transition: all 0.2s ease; }
        .method-card:hover { border-color: #93c5fd; }
        .method-card.active { border-color: #2563eb; background-color: #eff6ff; }
        html.night-mode body { background-color: #0f172a !important; color: #f1f5f9 !important; }
        html.night-mode .checkout-box { background-color: #1e293b !important; border-color: #334155 !important; }
        html.night-mode .method-card { border-color: #334155 !important; background-color: #1e293b !important; }
        html.night-mode .method-card.active { border-color: #3b82f6 !important; background-color: #1e3a8a !important; }
        html.night-mode .text-gray-900 { color: #f8fafc !important; }
        html.night-mode .text-gray-800 { color: #f1f5f9 !important; }
        html.night-mode .text-gray-700 { color: #cbd5e1 !important; }
        html.night-mode .text-gray-500 { color: #94a3b8 !important; }
        html.night-mode input { background-color: #0f172a !important; border-color: #334155 !important; color: #ffffff !important; }
        #submit_btn:disabled { opacity: 0.6; cursor: not-allowed; }
    </style>
</head>

<body class="bg-gray-50 text-gray-800">
    <div id="wrapper" class="is-verticle">

        <?php include 'includes/header.php'; ?>

        <div class="main_content py-10">
            <div class="container max-w-5xl mx-auto px-4 sm:px-6">

                <div class="flex items-center gap-2 mb-1">
                    <ion-icon name="lock-closed" class="text-green-600 text-xl"></ion-icon>
                    <h1 class="text-2xl font-extrabold text-gray-900 tracking-tight">Secure Checkout</h1>
                </div>
                <p class="text-xs text-gray-500 mb-8 font-medium">Crypto Evangelist Hub · Digital resources</p>

                <?php if (!empty($error_message)): ?>
                    <div class="bg-red-50 border-l-4 border-red-500 text-red-800 p-4 rounded-md mb-6 text-sm">
                        <?php echo htmlspecialchars($error_message); ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="" id="checkout-form">
                    <input type="hidden" name="submit_checkout" value="1">
                    <input type="hidden" name="applied_coupon_code" id="applied_coupon_code" value="">

                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">

                        <!-- LEFT COLUMN: PAYMENT METHODS (7 Cols) -->
                        <div class="lg:col-span-7 space-y-6">

                            <div class="checkout-box p-6">
                                <h2 class="text-base font-bold text-gray-900 mb-1">Payment method</h2>
                                <p class="text-xs text-gray-500 mb-5">Select how you'd like to pay.</p>

                                <div class="space-y-3" id="methods-container">
                                    <?php
                                    $first = true;
                                    foreach ($active_methods as $m):
                                        $isSelected = $first;
                                        $first = false;
                                        $isManual = ($m['provider'] === 'manual' || $m['method_key'] === 'btc');
                                    ?>
                                    <div class="method-card p-4 flex items-center justify-between <?php echo $isSelected ? 'active' : ''; ?>"
                                         onclick="selectPaymentMethod(<?php echo htmlspecialchars(json_encode($m['method_key']), ENT_QUOTES); ?>, <?php echo $isManual ? 'true' : 'false'; ?>)"
                                         id="card-<?php echo htmlspecialchars($m['method_key']); ?>">

                                        <div class="flex items-center gap-3.5">
                                            <div class="w-9 h-9 rounded-lg bg-gray-100 dark:bg-gray-800 flex items-center justify-center text-gray-700 dark:text-gray-200 text-lg flex-shrink-0">
                                                <ion-icon name="<?php echo htmlspecialchars($m['icon_name']); ?>"></ion-icon>
                                            </div>
                                            <div>
                                                <h3 class="text-sm font-bold text-gray-900"><?php echo htmlspecialchars($m['title']); ?></h3>
                                                <p class="text-xs text-gray-500"><?php echo htmlspecialchars($m['subtitle']); ?></p>
                                            </div>
                                        </div>

                                        <input type="radio"
                                               name="payment_method"
                                               value="<?php echo htmlspecialchars($m['method_key']); ?>"
                                               class="h-4 w-4 text-blue-600 focus:ring-blue-500 pointer-events-none"
                                               <?php echo $isSelected ? 'checked' : ''; ?>>
                                    </div>
                                    <?php endforeach; ?>
                                </div>

                                <!-- Dynamic Instructions Area -->
                                <div class="mt-6 pt-5 border-t border-gray-100 dark:border-gray-800 text-xs text-gray-500">
                                    <div id="instruction-bachs">
                                        <div class="font-bold text-gray-800 dark:text-gray-200 mb-1 text-sm">Automated Instant Verification</div>
                                        <p>Continue to generate transaction-specific payment instructions. Your resource is unlocked automatically once payment is verified.</p>
                                    </div>

                                    <div id="instruction-crypto" class="hidden space-y-4">
                                        <div class="bg-yellow-50 dark:bg-yellow-900/20 p-4 rounded-xl border border-yellow-200 dark:border-yellow-900/30 text-yellow-800 dark:text-yellow-300">
                                            <div class="font-bold text-sm mb-1">Manual Crypto Instructions:</div>
                                            <p class="text-xs mb-2">Send the exact amount to our verified wallet, then paste your TXID hash below.</p>

                                            <?php foreach ($active_methods as $am):
                                                if (!empty($am['wallet_address'])):
                                            ?>
                                            <div class="wallet-spec hidden text-xs font-mono bg-white dark:bg-[#0f172a] p-2.5 rounded border border-yellow-200 break-all select-all mt-2" id="wallet-box-<?php echo htmlspecialchars($am['method_key']); ?>">
                                                <span class="text-[10px] text-gray-400 block uppercase font-sans font-bold"><?php echo htmlspecialchars($am['wallet_network'] ?? 'Network'); ?> Address:</span>
                                                <strong class="text-gray-900 dark:text-white"><?php echo htmlspecialchars($am['wallet_address']); ?></strong>
                                            </div>
                                            <?php endif; endforeach; ?>
                                        </div>

                                        <div>
                                            <label class="block font-bold text-gray-700 dark:text-gray-300 mb-1">Transaction Hash / Proof (TXID)</label>
                                            <input type="text" name="tx_hash" id="tx_hash" class="w-full border rounded-lg p-2.5 font-mono text-xs" placeholder="Paste transaction hash here...">
                                        </div>
                                    </div>
                                </div>
                            </div>

                        </div>

                        <!-- RIGHT COLUMN: ORDER SUMMARY (5 Cols) -->
                        <div class="lg:col-span-5 space-y-6">

                            <div class="checkout-box p-6 sticky top-24">
                                <h2 class="text-sm font-bold text-gray-500 uppercase tracking-wider mb-4">Order Summary</h2>

                                <!-- Product Preview Card -->
                                <div class="rounded-xl overflow-hidden bg-gray-50 dark:bg-[#0f172a] border border-gray-100 dark:border-gray-800 p-3 flex gap-3.5 mb-6">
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

                                    <div class="min-w-0 flex-1 flex flex-col justify-center">
                                        <h3 class="font-bold text-gray-900 text-sm leading-snug line-clamp-2"><?php echo htmlspecialchars($item['title']); ?></h3>
                                        <span class="text-[11px] text-gray-500 mt-1 capitalize"><?php echo ($type === 'book') ? 'Digital resource · Instant access' : 'Online course · Lifetime access'; ?></span>
                                    </div>
                                </div>

                                <!-- Coupon Input -->
                                <div class="mb-6">
                                    <label class="block text-xs font-bold text-gray-600 uppercase mb-1.5">Discount code</label>
                                    <div class="flex gap-2">
                                        <input type="text" id="coupon_input" placeholder="Enter code" class="w-full border rounded-lg px-3 py-2 text-xs uppercase font-mono tracking-wider outline-none">
                                        <button type="button" onclick="recalculateTotals()" id="coupon_btn" class="bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 text-gray-700 dark:text-gray-200 px-4 py-2 rounded-lg text-xs font-bold transition">
                                            Apply
                                        </button>
                                    </div>
                                    <div id="coupon-feedback" class="text-xs mt-1.5 hidden font-medium"></div>
                                </div>

                                <!-- ITEMIZED PRICE & TAX BREAKDOWN -->
                                <div class="space-y-2.5 text-xs pb-4 border-b border-gray-100 dark:border-gray-800">
                                    <!-- 1. Resource Price -->
                                    <div class="flex justify-between text-gray-500">
                                        <span>Product price</span>
                                        <span class="font-bold text-gray-800 dark:text-gray-200" id="base_price_display">
                                            <?php if ($item_orig_price > $item_price && $item_orig_price > 0): ?>
                                                <del class="text-gray-400 font-normal mr-1.5"><?php echo $currency_symbol . number_format($item_orig_price, 2); ?></del>
                                            <?php endif; ?>
                                            <?php echo $currency_symbol . number_format($item_price, 2); ?>
                                        </span>
                                    </div>

                                    <!-- 2. Discount -->
                                    <div class="flex justify-between text-green-600 hidden" id="discount_row">
                                        <span>Discount (<span id="coupon_code_applied"></span>)</span>
                                        <span class="font-bold" id="discount_val_display">-<?php echo $currency_symbol; ?>0.00</span>
                                    </div>

                                    <!-- 3. Product VAT Row -->
                                    <div class="flex justify-between text-gray-500 <?php echo ($init_calc['vat_amount'] > 0 || ($vat_enabled && $tax_status === 'standard' && $init_calc['vat_mode'] === 'inclusive')) ? '' : 'hidden'; ?>" id="vat_row">
                                        <span>Product VAT (<?php echo $vat_rate; ?>% <?php echo $vat_mode === 'inclusive' ? 'Included' : ''; ?>)</span>
                                        <span class="font-bold text-gray-800 dark:text-gray-200" id="vat_val_display">
                                            <?php echo $currency_symbol . number_format($init_calc['vat_amount'], 2); ?>
                                        </span>
                                    </div>

                                    <!-- 4. Payment Processing Charge Row -->
                                    <div class="flex justify-between text-gray-500 <?php echo ($init_calc['customer_fee'] > 0) ? '' : 'hidden'; ?>" id="fee_row">
                                        <span>Payment processing fee</span>
                                        <span class="font-bold text-gray-800 dark:text-gray-200" id="fee_val_display">
                                            <?php echo $currency_symbol . number_format($init_calc['customer_fee'], 2); ?>
                                        </span>
                                    </div>
                                </div>

                                <!-- Total Payable -->
                                <div class="pt-4 mb-6">
                                    <div class="flex items-baseline justify-between">
                                        <span class="text-xs font-semibold text-gray-500">Customer pays</span>
                                        <span class="text-2xl font-black text-gray-900 tracking-tight" id="total_price_display">
                                            <?php echo $currency_symbol . number_format($init_calc['total_payable'], 2); ?>
                                        </span>
                                    </div>
                                    <span class="text-[11px] text-gray-400 block text-right mt-0.5">Confirmed before payment</span>
                                </div>

                                <button type="submit" id="submit_btn" class="w-full bg-gray-900 hover:bg-black text-white py-3.5 px-4 rounded-xl font-bold text-sm shadow-md transition flex items-center justify-center gap-2">
                                    <ion-icon name="shield-checkmark-outline" class="text-lg"></ion-icon> Continue to payment
                                </button>

                                <p class="text-[11px] text-gray-400 text-center mt-3">
                                    Secured via <?php echo htmlspecialchars($merchant_entity); ?> gateway.
                                </p>
                            </div>

                        </div>

                    </div>
                </form>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>

    <!-- Interactive Selection & Dynamic Fee Recalculator -->
    <script>
        const itemPrice = <?php echo json_encode($item_price); ?>;
        const itemType  = <?php echo json_encode($type); ?>;
        const itemId    = <?php echo json_encode($item_id); ?>;
        let selectedMethod = <?php echo json_encode($initial_method); ?>;

        function fmt(n) {
            return Number(n).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        }

        function selectPaymentMethod(key, isManual) {
            selectedMethod = key;

            document.querySelectorAll('.method-card').forEach(el => {
                el.classList.remove('active');
                const radio = el.querySelector('input[type="radio"]');
                if (radio) radio.checked = false;
            });

            const activeCard = document.getElementById('card-' + key);
            if (activeCard) {
                activeCard.classList.add('active');
                const activeRadio = activeCard.querySelector('input[type="radio"]');
                if (activeRadio) activeRadio.checked = true;
            }

            const bachsBox = document.getElementById('instruction-bachs');
            const cryptoBox = document.getElementById('instruction-crypto');
            document.querySelectorAll('.wallet-spec').forEach(w => w.classList.add('hidden'));

            if (isManual) {
                bachsBox.classList.add('hidden');
                cryptoBox.classList.remove('hidden');
                const specificWallet = document.getElementById('wallet-box-' + key);
                if (specificWallet) specificWallet.classList.remove('hidden');
            } else {
                bachsBox.classList.remove('hidden');
                cryptoBox.classList.add('hidden');
            }

            // Recalculate fee dynamically when switching methods
            recalculateTotals();
        }

        function recalculateTotals() {
            const codeInput = document.getElementById('coupon_input');
            const code = codeInput ? codeInput.value.trim() : '';
            const feedback = document.getElementById('coupon-feedback');
            const couponBtn = document.getElementById('coupon_btn');

            const formData = new FormData();
            formData.append('action', 'recalculate_totals');
            formData.append('coupon_code', code);
            formData.append('item_price', itemPrice);
            formData.append('item_type', itemType);
            formData.append('item_id', itemId);
            formData.append('payment_method', selectedMethod);

            if (couponBtn) couponBtn.disabled = true;

            fetch(window.location.href, { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (!data.success) return;
                const sym = data.currency_symbol;

                // 1. Coupon Discount Display
                if (data.discount_amount > 0 && data.coupon_valid) {
                    feedback.className = 'text-xs mt-1.5 text-green-600 font-medium block';
                    feedback.innerText = data.coupon_message;
                    document.getElementById('applied_coupon_code').value = code;
                    document.getElementById('coupon_code_applied').innerText = code;
                    document.getElementById('discount_val_display').innerText = '-' + sym + fmt(data.discount_amount);
                    document.getElementById('discount_row').classList.remove('hidden');
                } else if (code) {
                    feedback.className = 'text-xs mt-1.5 text-red-500 font-medium block';
                    feedback.innerText = data.coupon_message || 'Invalid coupon';
                    document.getElementById('discount_row').classList.add('hidden');
                    document.getElementById('applied_coupon_code').value = '';
                } else {
                    // Coupon box was cleared: remove any previously applied discount
                    feedback.className = 'text-xs mt-1.5 hidden font-medium';
                    feedback.innerText = '';
                    document.getElementById('discount_row').classList.add('hidden');
                    document.getElementById('applied_coupon_code').value = '';
                }

                // 2. Product VAT Display
                const vatRow = document.getElementById('vat_row');
                if (data.vat_amount > 0) {
                    vatRow.classList.remove('hidden');
                    document.getElementById('vat_val_display').innerText = sym + fmt(data.vat_amount);
                } else {
                    vatRow.classList.add('hidden');
                }

                // 3. Payment Processing Fee Display
                const feeRow = document.getElementById('fee_row');
                if (data.customer_fee > 0) {
                    feeRow.classList.remove('hidden');
                    document.getElementById('fee_val_display').innerText = sym + fmt(data.customer_fee);
                } else {
                    feeRow.classList.add('hidden');
                }

                // 4. Total Payable Display
                document.getElementById('total_price_display').innerText = sym + fmt(data.total_payable);
            })
            .catch(err => console.error("Recalculate totals error", err))
            .finally(() => { if (couponBtn) couponBtn.disabled = false; });
        }

        // Prevent double-submits (which would create duplicate pending orders)
        document.getElementById('checkout-form').addEventListener('submit', function () {
            const btn = document.getElementById('submit_btn');
            if (btn) {
                btn.disabled = true;
                btn.style.opacity = '0.6';
            }
        });

        // Allow pressing Enter in the coupon box to apply it instead of submitting the form
        const couponInputEl = document.getElementById('coupon_input');
        if (couponInputEl) {
            couponInputEl.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    recalculateTotals();
                }
            });
        }
    </script>
</body>
</html>