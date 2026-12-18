<?php
session_start();
require_once 'db.php';

// 1. ERROR HANDLING & VALIDATION
if (isset($_GET['error'])) {
    die("Login Error: " . htmlspecialchars($_GET['error_description'] ?? $_GET['error']));
}

if (!isset($_GET['code'])) {
    header("Location: login.php");
    exit;
}

// Check CSRF State (Security against cross-site attacks)
if (!isset($_GET['state']) || !isset($_SESSION['oauth_state']) || $_GET['state'] !== $_SESSION['oauth_state']) {
    die("Security Error: Invalid State. Please try again.");
}

// 2. FETCH SETTINGS
$settings = [];
$res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'google_%' OR setting_key LIKE 'fb_%'");
while ($row = $res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

$redirect_uri = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'] . "/social-callback.php";
$provider = $_SESSION['oauth_provider'] ?? '';
$user_profile = null;

// =================================================================
// 3. GOOGLE HANDLER
// =================================================================
if ($provider === 'google') {
    
    // A. Exchange Code for Access Token
    $token_url = "https://oauth2.googleapis.com/token";
    $post_data = [
        'code'          => $_GET['code'],
        'client_id'     => $settings['google_client_id'],
        'client_secret' => $settings['google_client_secret'],
        'redirect_uri'  => $redirect_uri,
        'grant_type'    => 'authorization_code'
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $token_url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post_data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $token_data = json_decode($response, true);
    if (!isset($token_data['access_token'])) {
        die("Error fetching Google Token.");
    }

    // B. Get User Info
    $info_url = "https://www.googleapis.com/oauth2/v2/userinfo";
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $info_url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $token_data['access_token']]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $raw_user = json_decode($response, true);

    // C. Normalize Data
    $user_profile = [
        'email'      => $raw_user['email'],
        'first_name' => $raw_user['given_name'] ?? '',
        'last_name'  => $raw_user['family_name'] ?? '',
        'avatar'     => $raw_user['picture'] ?? ''
    ];
}

// =================================================================
// 4. FACEBOOK HANDLER
// =================================================================
elseif ($provider === 'facebook') {
    
    // A. Exchange Code for Access Token
    $token_url = "https://graph.facebook.com/v18.0/oauth/access_token?" . http_build_query([
        'client_id'     => $settings['fb_app_id'],
        'redirect_uri'  => $redirect_uri,
        'client_secret' => $settings['fb_app_secret'] ?? '', // You need to add this to settings DB if missing
        'code'          => $_GET['code']
    ]);

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $token_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $token_data = json_decode($response, true);
    if (!isset($token_data['access_token'])) {
        die("Error fetching Facebook Token. Check App ID/Secret.");
    }

    // B. Get User Info
    $info_url = "https://graph.facebook.com/me?fields=first_name,last_name,email,picture.type(large)&access_token=" . $token_data['access_token'];
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $info_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $raw_user = json_decode($response, true);

    if (!isset($raw_user['email'])) {
        die("Error: Email permission denied. We need your email to create an account.");
    }

    // C. Normalize Data
    $user_profile = [
        'email'      => $raw_user['email'],
        'first_name' => $raw_user['first_name'] ?? '',
        'last_name'  => $raw_user['last_name'] ?? '',
        'avatar'     => $raw_user['picture']['data']['url'] ?? ''
    ];
} else {
    die("Unknown Provider");
}

// =================================================================
// 5. REGISTRATION & LOGIN LOGIC (Unified)
// =================================================================

if ($user_profile && !empty($user_profile['email'])) {
    
    $email = $user_profile['email'];
    
    // Check if user exists
    $stmt = $conn->prepare("SELECT id, username, role, avatar FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        // --- LOGIN ---
        $user = $result->fetch_assoc();
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        
        // Update Avatar if it's the placeholder
        if (strpos($user['avatar'], 'placeholder') !== false && !empty($user_profile['avatar'])) {
             $up = $conn->prepare("UPDATE users SET avatar = ? WHERE id = ?");
             $up->bind_param("si", $user_profile['avatar'], $user['id']);
             $up->execute();
             $_SESSION['avatar'] = $user_profile['avatar'];
        } else {
             $_SESSION['avatar'] = $user['avatar'];
        }

    } else {
        // --- REGISTER ---
        $first_name = $user_profile['first_name'];
        $last_name = $user_profile['last_name'];
        // Generate unique username: "JohnDoe123"
        $username = strtolower(preg_replace("/[^a-zA-Z0-9]+/", "", $first_name . $last_name)) . rand(100,999);
        
        // Generate secure random password (they can reset it later via email)
        $random_pass = bin2hex(random_bytes(10));
        $hashed_pass = password_hash($random_pass, PASSWORD_DEFAULT);
        
        $role = 'Student';
        $verified_now = date("Y-m-d H:i:s"); // Social logins are trusted, auto-verify
        $avatar = $user_profile['avatar'];

        $stmt = $conn->prepare("INSERT INTO users (first_name, last_name, username, email, password, role, avatar, email_verified_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param("ssssssss", $first_name, $last_name, $username, $email, $hashed_pass, $role, $avatar, $verified_now);
        
        if ($stmt->execute()) {
            $_SESSION['user_id'] = $stmt->insert_id;
            $_SESSION['username'] = $username;
            $_SESSION['role'] = $role;
            $_SESSION['avatar'] = $avatar;
        } else {
            die("Registration Failed: " . $conn->error);
        }
    }

    // --- GENERATE PERSISTENT LOGIN TOKEN (Remember Me) ---
    $remember_token = bin2hex(random_bytes(32)); 
    $update_token = $conn->prepare("UPDATE users SET remember_token = ? WHERE id = ?");
    $update_token->bind_param("si", $remember_token, $_SESSION['user_id']);
    $update_token->execute();
    
    // Save to Browser Cookie for 1 Year
    setcookie('ceh_remember_token', $remember_token, time() + 31536000, '/', '', isset($_SERVER['HTTPS']), true);
    // -----------------------------------------------------

    // 6. REDIRECT
    if ($_SESSION['role'] === 'Admin' || $_SESSION['role'] === 'Instructor') {
        header("Location: admin/dashboard.php");
    } else {
        header("Location: student-dashboard.php");
    }
    exit;

} else {
    die("Failed to retrieve user profile data.");
}
?>