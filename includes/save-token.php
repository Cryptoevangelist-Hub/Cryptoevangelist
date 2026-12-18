<?php
session_start();
require_once '../db.php';

if (isset($_POST['token'])) {
    
    $user_id = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0;
    $token = trim($_POST['token']);
    
    // 1. Check if token exists
    $check = $conn->prepare("SELECT id FROM user_fcm_tokens WHERE token = ?");
    $check->bind_param("s", $token);
    $check->execute();
    $result = $check->get_result();
    
    if ($result->num_rows > 0) {
        // SMARTER LOGIC: Token exists, so just update the User ID and Timestamp
        // This handles cases where a Guest registers -> becomes a User
        $stmt = $conn->prepare("UPDATE user_fcm_tokens SET user_id = ?, created_at = NOW() WHERE token = ?");
        $stmt->bind_param("is", $user_id, $token);
        $stmt->execute();
        echo "Updated";
    } else {
        // Token doesn't exist (or was deleted by cleaner), so Re-Insert it
        $stmt = $conn->prepare("INSERT INTO user_fcm_tokens (user_id, token, device_type) VALUES (?, ?, 'browser')");
        $stmt->bind_param("is", $user_id, $token);
        if($stmt->execute()) {
            echo "Saved";
        } else {
            echo "DB Error";
        }
    }
}
?>