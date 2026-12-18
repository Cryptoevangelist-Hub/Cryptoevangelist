<?php
// admin/includes/security.php

// 1. Start Session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 2. Connect to Database (Auto-include)
if (!isset($conn)) {
    // Navigate up two levels to find db.php (admin/includes/ -> admin/ -> root/)
    $db_path = __DIR__ . '/../../db.php';
    if (file_exists($db_path)) {
        require_once $db_path;
    }
}

// 3. CHECK LOGIN
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// 4. CHECK ROLE (The Firewall)
// If the role is NOT Admin AND NOT Instructor, kick them out.
if (!isset($_SESSION['role']) || ($_SESSION['role'] !== 'Admin' && $_SESSION['role'] !== 'Instructor')) {
    header("Location: ../student-dashboard.php");
    exit;
}

// 5. ONBOARDING ENFORCER (New)
// Admins/Instructors must also complete onboarding to ensure data consistency
if (isset($conn)) {
    $uid = $_SESSION['user_id'];
    // We check the DB directly to be sure (Session might be stale)
    $chk_stmt = $conn->prepare("SELECT onboarding_completed FROM users WHERE id = ?");
    $chk_stmt->bind_param("i", $uid);
    $chk_stmt->execute();
    $u_data = $chk_stmt->get_result()->fetch_assoc();

    if ($u_data && $u_data['onboarding_completed'] == 0) {
        // Redirect to onboarding (Parent directory)
        header("Location: ../onboarding.php");
        exit;
    }
}
?>