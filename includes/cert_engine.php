<?php
// includes/cert_engine.php

// 1. Define the Function (Safely)
if (!function_exists('check_certificates')) {
    
    function check_certificates($conn, $user_id) {
        if (!$conn || !$user_id) return;

        $uid = intval($user_id);

        // A. Find courses where user is enrolled
        $sql = "SELECT c.id, c.title 
                FROM enrollments e 
                JOIN courses c ON e.course_id = c.id 
                WHERE e.user_id = $uid";
        $res = $conn->query($sql);

        if ($res) {
            while ($course = $res->fetch_assoc()) {
                $cid = $course['id'];
                
                // B. Check Progress (100%?)
                $total_res = $conn->query("SELECT COUNT(*) FROM lessons WHERE course_id = $cid");
                $done_res = $conn->query("SELECT COUNT(*) FROM course_progress WHERE course_id = $cid AND user_id = $uid");
                
                $total = $total_res ? $total_res->fetch_row()[0] : 0;
                $done = $done_res ? $done_res->fetch_row()[0] : 0;
                
                if ($total > 0 && $done >= $total) {
                    
                    // C. Check if Certificate ALREADY Exists
                    $has_cert = $conn->query("SELECT id FROM certificates WHERE user_id = $uid AND course_id = $cid");
                    
                    if ($has_cert->num_rows == 0) {
                        // D. Check for existing notification
                        $notif_title = "Action Required: Claim Certificate";
                        $check_notif = $conn->query("SELECT id FROM notifications WHERE user_id = $uid AND title = '$notif_title' AND url LIKE '%id=$cid%'");
                        
                        if ($check_notif->num_rows == 0) {
                            $msg = "You have completed " . $conn->real_escape_string($course['title']) . ". Click here to claim your certificate!";
                            $url = "course-watch.php?id=" . $cid;
                            
                            $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())");
                            $stmt->bind_param("isss", $uid, $notif_title, $msg, $url);
                            $stmt->execute();
                        }
                    }
                }
            }
        }
    }
}

// 2. Auto-Run for Legacy Support
// If this file is included in a script that expects it to run immediately (like your old code),
// and we have a session + connection, run it automatically.
if (isset($_SESSION['user_id']) && isset($conn)) {
    // Only run if NOT inside a function scope (simplified check)
    // This ensures old files like login.php still trigger the check without needing update
    check_certificates($conn, $_SESSION['user_id']);
}
?>