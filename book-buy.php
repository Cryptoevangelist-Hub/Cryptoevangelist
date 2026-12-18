<?php
/**
 * Backward Compatibility Route: Book Checkout Forwarder
 * Path: public_html/book-buy.php
 */

// 1. Capture Book ID
$book_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($book_id <= 0) {
    header("Location: books", true, 302);
    exit;
}

// 2. Preserve any existing query parameters (like coupons, referrals, etc.)
$query_params = $_GET;
$query_params['type'] = 'book';
$query_params['id']   = $book_id;

// 3. Build pretty redirect destination
$redirect_url = "checkout?" . http_build_query($query_params);

// 4. Redirect seamlessly to the Unified Checkout
header("Location: " . $redirect_url, true, 302);
exit;