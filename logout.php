<?php
// 1. Initialize Session
session_start();
require_once 'db.php'; // Needed to connect to DB to wipe the token

// 2. Erase Persistent Token from Database & Browser
if (isset($_SESSION['user_id'])) {
    $uid = intval($_SESSION['user_id']);
    $conn->query("UPDATE users SET remember_token = NULL WHERE id = $uid");
}
setcookie('ceh_remember_token', '', time() - 3600, '/', '', isset($_SERVER['HTTPS']), true);

// 3. Unset all session variables
$_SESSION = array();

// 4. Destroy the Session Cookie
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

// 5. Destroy the Session
session_destroy();

// 6. Redirect to Login Page
header("Location: login.php");
exit;
?>