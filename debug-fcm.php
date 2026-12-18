<?php
// debug-fcm.php
ini_set('display_errors', 1);
error_reporting(E_ALL);
require_once 'db.php';

echo "<h2>Firebase HTTP v1 Debugger</h2>";

// 1. CHECK JSON KEY
echo "<strong>1. Checking Service Account JSON...</strong><br>";
$res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'firebase_service_json'");
$json_raw = $res->fetch_row()[0] ?? '';

if (empty($json_raw)) {
    die("<span style='color:red'>FAIL: No JSON found in database. Go to Admin > Settings.</span>");
}

$data = json_decode($json_raw, true);
if (!$data) {
    die("<span style='color:red'>FAIL: JSON is invalid. It might be truncated or have bad quotes. Copy it again carefully.</span>");
}

echo "<span style='color:green'>PASS: JSON is valid.</span><br>";
echo "Project ID: " . ($data['project_id'] ?? 'MISSING') . "<br>";
echo "Client Email: " . ($data['client_email'] ?? 'MISSING') . "<br>";
echo "Private Key found: " . (isset($data['private_key']) ? "YES (Length: " . strlen($data['private_key']) . ")" : "NO") . "<br><hr>";

// 2. TEST OPENSSL
echo "<strong>2. Testing OpenSSL Signing...</strong><br>";
if (!function_exists('openssl_sign')) {
    die("<span style='color:red'>FAIL: PHP OpenSSL extension is missing on this VPS. Enable it in cPanel PHP Extensions.</span>");
}

$test_data = "test_string";
$signature = "";
$key = $data['private_key'] ?? '';

// Fix common copy-paste issue with newlines in keys
if (!str_contains($key, "-----BEGIN PRIVATE KEY-----")) {
    die("<span style='color:red'>FAIL: Private Key format is wrong. It must start with -----BEGIN PRIVATE KEY-----.</span>");
}

$signed = openssl_sign($test_data, $signature, $key, "SHA256");

if ($signed) {
    echo "<span style='color:green'>PASS: OpenSSL successfully signed data.</span><br><hr>";
} else {
    echo "<span style='color:red'>FAIL: OpenSSL signing error.</span><br>";
    while ($msg = openssl_error_string()) echo "OpenSSL Error: $msg<br>";
    die();
}

// 3. ATTEMPT GOOGLE AUTH (The Real Test)
echo "<strong>3. Requesting Google Access Token...</strong><br>";

function get_test_token($data) {
    $header = json_encode(['alg' => 'RS256', 'typ' => 'JWT']);
    $now = time();
    $claim = json_encode([
        'iss' => $data['client_email'],
        'sub' => $data['client_email'],
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging'
    ]);

    $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
    $base64UrlClaim = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($claim));

    $signature = '';
    openssl_sign($base64UrlHeader . "." . $base64UrlClaim, $signature, $data['private_key'], "SHA256");
    $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
    
    $jwt = $base64UrlHeader . "." . $base64UrlClaim . "." . $base64UrlSignature;

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, 'https://oauth2.googleapis.com/token');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $jwt
    ]));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_VERBOSE, true); // Debug Curl
    
    $response = curl_exec($ch);
    $info = curl_getinfo($ch);
    curl_close($ch);
    
    return ['response' => $response, 'info' => $info];
}

$result = get_test_token($data);

if ($result['info']['http_code'] == 200) {
    $json = json_decode($result['response'], true);
    if (isset($json['access_token'])) {
        echo "<h3 style='color:green'>SUCCESS! Got Access Token.</h3>";
        echo "Token starts with: " . substr($json['access_token'], 0, 20) . "...<br>";
        echo "<strong>The Notification Engine should work. If not, the Device Tokens in DB are invalid.</strong>";
    } else {
        echo "<span style='color:red'>FAIL: Google replied but no token.</span><br>";
        print_r($json);
    }
} else {
    echo "<h3 style='color:red'>FAILURE: Google Rejected Auth</h3>";
    echo "HTTP Code: " . $result['info']['http_code'] . "<br>";
    echo "Response: " . $result['response'] . "<br>";
}
?>