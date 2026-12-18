<?php
session_start();
require_once 'db.php';

/**
 * SOCIAL LOGIN INITIATOR
 * Handles redirection to Google or Facebook OAuth consent screens.
 */

// 1. Validate Request
$provider = isset($_GET['provider']) ? strtolower(trim($_GET['provider'])) : '';

if (empty($provider)) {
    header("Location: login.php");
    exit;
}

// 2. Fetch System Settings (API Keys)
$settings = [];
$res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('google_client_id', 'fb_app_id')");
while ($row = $res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

// 3. Define Callback URL (Must match exactly what is in Google/FB Console)
$protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? "https" : "http";
$base_url = $protocol . "://" . $_SERVER['HTTP_HOST'];
$redirect_uri = $base_url . "/social-callback.php";

// 4. Generate CSRF State Token (Security Best Practice)
// We verify this in social-callback.php to prevent Cross-Site Request Forgery
if (empty($_SESSION['oauth_state'])) {
    $_SESSION['oauth_state'] = bin2hex(random_bytes(16));
}
$state = $_SESSION['oauth_state'];

// ==========================================
// OPTION A: GOOGLE LOGIN
// ==========================================
if ($provider === 'google') {
    
    if (empty($settings['google_client_id'])) {
        die("Error: Google Client ID is missing in Admin Settings.");
    }

    $params = [
        'response_type' => 'code',
        'client_id'     => $settings['google_client_id'],
        'redirect_uri'  => $redirect_uri,
        'scope'         => 'email profile',
        'state'         => $state,
        'access_type'   => 'online',
        'prompt'        => 'select_account' // Forces account selection screen
    ];

    $auth_url = "https://accounts.google.com/o/oauth2/v2/auth?" . http_build_query($params);
    $_SESSION['oauth_provider'] = 'google'; 
    
    header("Location: $auth_url");
    exit;
}

// ==========================================
// OPTION B: FACEBOOK LOGIN
// ==========================================
elseif ($provider === 'facebook') {
    
    if (empty($settings['fb_app_id'])) {
        die("Error: Facebook App ID is missing in Admin Settings.");
    }

    $params = [
        'client_id'     => $settings['fb_app_id'],
        'redirect_uri'  => $redirect_uri,
        'state'         => $state,
        'scope'         => 'email,public_profile', // Permissions requested
        'response_type' => 'code'
    ];

    // Using latest Graph API version (v18.0+)
    $auth_url = "https://www.facebook.com/v18.0/dialog/oauth?" . http_build_query($params);
    $_SESSION['oauth_provider'] = 'facebook';
    
    header("Location: $auth_url");
    exit;
}

// ==========================================
// FALLBACK
// ==========================================
else {
    // Invalid provider
    header("Location: login.php");
    exit;
}
?>