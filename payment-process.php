<?php
session_start();
require_once 'db.php';

// 1. Load Stripe Library
if (!file_exists('assets/libs/stripe/init.php')) {
    die("Stripe Library not found in assets/libs/stripe/");
}
require_once 'assets/libs/stripe/init.php';

// 2. Security Check
if (!isset($_SESSION['user_id']) || !isset($_POST['item_id'])) {
    header("Location: index.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$item_id = intval($_POST['item_id']);
$type = isset($_POST['type']) ? $_POST['type'] : 'course'; // Default to course

// 3. Fetch Settings (Keys)
$settings = [];
$res = $conn->query("SELECT * FROM system_settings");
while ($row = $res->fetch_assoc()) $settings[$row['setting_key']] = $row['setting_value'];

if (empty($settings['stripe_secret'])) {
    die("Stripe Secret Key not configured in Admin Settings.");
}

// 4. Fetch Item Details (Dynamic Logic)
$title = "";
$price = 0;
$image = "";

if ($type == 'book') {
    // Fetch Book
    $stmt = $conn->prepare("SELECT title, price, thumbnail FROM books WHERE id = ?");
    $stmt->bind_param("i", $item_id);
    $stmt->execute();
    $item = $stmt->get_result()->fetch_assoc();
    if(!$item) die("Book not found");
    
    $title = $item['title'];
    $price = $item['price'];
    $image = $item['thumbnail'];
} else {
    // Fetch Course (Default)
    $stmt = $conn->prepare("SELECT title, price, thumbnail FROM courses WHERE id = ?");
    $stmt->bind_param("i", $item_id);
    $stmt->execute();
    $item = $stmt->get_result()->fetch_assoc();
    if(!$item) die("Course not found");
    
    $title = $item['title'];
    $price = $item['price'];
    $image = $item['thumbnail'];
}

// 5. Initialize Stripe
\Stripe\Stripe::setApiKey($settings['stripe_secret']);

// Base URL for redirects
$protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http");
$domain = $protocol . "://" . $_SERVER['HTTP_HOST'];

try {
    // 6. Create Checkout Session
    $checkout_session = \Stripe\Checkout\Session::create([
        'payment_method_types' => ['card'],
        'line_items' => [[
            'price_data' => [
                'currency' => strtolower($settings['currency'] ?? 'usd'),
                'product_data' => [
                    'name' => $title,
                    'images' => [$domain . '/' . $image], // Must be absolute URL
                    'description' => ucfirst($type) . " Purchase",
                ],
                'unit_amount' => $price * 100, // Amount in cents
            ],
            'quantity' => 1,
        ]],
        'mode' => 'payment',
        // Pass User ID, Item ID AND TYPE to the success page via Metadata
        'client_reference_id' => $user_id . '_' . $item_id,
        'metadata' => [
            'user_id' => $user_id,
            'item_id' => $item_id,
            'type'    => $type
        ],
        'success_url' => $domain . '/payment-success.php?session_id={CHECKOUT_SESSION_ID}',
        'cancel_url' => $domain . '/' . ($type == 'book' ? 'book-buy.php' : 'enroll-gate.php') . '?id=' . $item_id . '&error=cancelled',
    ]);

    // 7. Redirect to Stripe
    header("HTTP/1.1 303 See Other");
    header("Location: " . $checkout_session->url);
} catch (Error $e) {
    echo "Stripe Error: " . $e->getMessage();
}
?>