<?php
/**
 * Backward Compatibility Route: Course Checkout Forwarder
 * Path: public_html/enroll-gate.php
 */

// 1. Capture Course ID
$course_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($course_id <= 0) {
    header("Location: courses", true, 302);
    exit;
}

// 2. Preserve any existing query parameters
$query_params = $_GET;
$query_params['type'] = 'course';
$query_params['id']   = $course_id;

// 3. Build pretty redirect destination
$redirect_url = "checkout?" . http_build_query($query_params);

// 4. Redirect seamlessly to the Unified Checkout
header("Location: " . $redirect_url, true, 302);
exit;