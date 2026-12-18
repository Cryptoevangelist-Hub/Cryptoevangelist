<?php
/**
 * Payment Architecture Readiness Controller
 * Path: public_html/admin/includes/payment_logic.php
 */

if (!defined('CEH_PAYMENT_LOGIC')) {
    define('CEH_PAYMENT_LOGIC', true);
}

/**
 * Fetch all system settings as key-value array
 */
function get_payment_system_settings($conn) {
    $settings = [];
    $res = $conn->query("SELECT setting_key, setting_value FROM system_settings");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
    }
    return $settings;
}

/**
 * Update or insert single setting
 */
function set_payment_system_setting($conn, $key, $value) {
    $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?");
    $stmt->bind_param("sss", $key, $value, $value);
    return $stmt->execute();
}

/**
 * Map Currency Code to Symbol automatically
 */
function get_currency_symbol_for($code) {
    $map = [
        'NGN' => '₦',
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'GHS' => 'GH₵',
        'KES' => 'KSh',
        'ZAR' => 'R'
    ];
    return $map[strtoupper($code)] ?? '$';
}

/**
 * Determine Gateway & Method Readiness
 * Status returns: 'ready', 'setup_required', or 'disabled'
 */
function evaluate_method_readiness($method, $settings) {
    if ((int)$method['is_enabled'] !== 1) {
        return [
            'status' => 'disabled',
            'badge_text' => 'Disabled',
            'badge_class' => 'bg-gray-100 text-gray-500 border-gray-200 dark:bg-gray-800 dark:text-gray-400',
            'ready_for_checkout' => false
        ];
    }

    $env = $settings['payment_environment'] ?? 'test';
    $provider = $method['provider'];

    // 1. BACHS CHECK
    if ($provider === 'bachs') {
        $key = ($env === 'live') ? ($settings['bachs_live_secret'] ?? '') : ($settings['bachs_sandbox_secret'] ?? '');
        if (!empty(trim($key))) {
            return [
                'status' => 'ready',
                'badge_text' => 'Ready (' . ucfirst($env) . ')',
                'badge_class' => 'bg-green-50 text-green-700 border-green-200 dark:bg-green-900/30 dark:text-green-400',
                'ready_for_checkout' => true
            ];
        } else {
            return [
                'status' => 'setup_required',
                'badge_text' => 'Setup required',
                'badge_class' => 'bg-yellow-50 text-yellow-700 border-yellow-200 dark:bg-yellow-900/30 dark:text-yellow-400',
                'ready_for_checkout' => false
            ];
        }
    }

    // 2. CRYPTO / MANUAL CHECK
    if ($method['method_key'] === 'usdt' || $method['method_key'] === 'btc') {
        $wallet = trim($method['wallet_address'] ?? '');
        if (!empty($wallet)) {
            return [
                'status' => 'ready',
                'badge_text' => 'Manual verification',
                'badge_class' => 'bg-blue-50 text-blue-700 border-blue-200 dark:bg-blue-900/30 dark:text-blue-400',
                'ready_for_checkout' => true
            ];
        } else {
            return [
                'status' => 'setup_required',
                'badge_text' => 'Wallet missing',
                'badge_class' => 'bg-yellow-50 text-yellow-700 border-yellow-200 dark:bg-yellow-900/30 dark:text-yellow-400',
                'ready_for_checkout' => false
            ];
        }
    }

    // 3. PAYPAL CHECK
    if ($provider === 'paypal') {
        $cid = trim($settings['paypal_client_id'] ?? '');
        $sec = trim($settings['paypal_secret'] ?? '');
        if (!empty($cid) && !empty($sec)) {
            return [
                'status' => 'ready',
                'badge_text' => 'Ready',
                'badge_class' => 'bg-green-50 text-green-700 border-green-200 dark:bg-green-900/30 dark:text-green-400',
                'ready_for_checkout' => true
            ];
        } else {
            return [
                'status' => 'setup_required',
                'badge_text' => 'Setup required',
                'badge_class' => 'bg-yellow-50 text-yellow-700 border-yellow-200 dark:bg-yellow-900/30 dark:text-yellow-400',
                'ready_for_checkout' => false
            ];
        }
    }

    return [
        'status' => 'disabled',
        'badge_text' => 'Not configured',
        'badge_class' => 'bg-gray-100 text-gray-500 border-gray-200 dark:bg-gray-800 dark:text-gray-400',
        'ready_for_checkout' => false
    ];
}