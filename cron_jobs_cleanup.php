<?php
// cron_jobs_cleanup.php
// This script automates Job Board maintenance.
// Run this via cPanel Cron Job once per day.

// 1. SECURITY: Secret Key Protection
$secret_key = "AutoJobCleanup2025"; 

if (!isset($_GET['key']) || $_GET['key'] !== $secret_key) {
    if (php_sapi_name() !== 'cli') { // Allow Command Line access
        die("Access Denied.");
    }
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/fcm_engine.php'; // For notifications

echo "<h3>Job Board Automation Running...</h3>";

// =========================================================
// TASK 1: CLOSE EXPIRED JOBS
// =========================================================
$time_now = date("Y-m-d H:i:s");

// Find jobs that are Active but past their deadline
$sql_expire = "SELECT id, title, user_id FROM jobs WHERE status = 'Active' AND expires_at < '$time_now'";
$res_expire = $conn->query($sql_expire);

$expired_count = 0;

if ($res_expire->num_rows > 0) {
    while ($job = $res_expire->fetch_assoc()) {
        $job_id = $job['id'];
        $user_id = $job['user_id'];
        
        // A. Update Status to Closed
        $conn->query("UPDATE jobs SET status = 'Closed' WHERE id = $job_id");
        
        // B. Notify the Instructor/Admin who posted it
        // We use the Notification system so they see it in the bell icon
        $n_title = "Job Listing Closed";
        $n_msg = "Your listing '{$job['title']}' has expired and is now closed.";
        $n_url = "admin/jobs.php?status=Closed";
        
        $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())");
        $stmt->bind_param("isss", $user_id, $n_title, $n_msg, $n_url);
        $stmt->execute();

        // C. Optional: Send Push Notification (If you want to be aggressive)
        // send_push_notification($user_id, $n_title, $n_msg, $n_url);
        
        $expired_count++;
    }
}

echo "<li><strong>Expired Jobs Processed:</strong> $expired_count</li>";


// =========================================================
// TASK 2: EXPIRING SOON ALERTS (2 Days Left)
// =========================================================
$date_soon = date("Y-m-d", strtotime("+2 days"));

// Find jobs expiring exactly 2 days from now
$sql_soon = "SELECT id, title, user_id FROM jobs WHERE status = 'Active' AND DATE(expires_at) = '$date_soon'";
$res_soon = $conn->query($sql_soon);

$soon_count = 0;

if ($res_soon->num_rows > 0) {
    while ($job = $res_soon->fetch_assoc()) {
        $user_id = $job['user_id'];
        
        // Check if we already notified them (Prevent duplicate alerts)
        $chk = $conn->query("SELECT id FROM notifications WHERE user_id=$user_id AND title LIKE '%Expiring Soon%' AND url LIKE '%id={$job['id']}'");
        
        if ($chk->num_rows == 0) {
            $n_title = "Job Expiring Soon";
            $n_msg = "Your listing '{$job['title']}' closes in 48 hours. Renew it now?";
            // Direct link to the 'Renew' action we built in admin/jobs.php
            $n_url = "admin/jobs.php?action=renew&id={$job['id']}"; 
            
            $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())");
            $stmt->bind_param("isss", $user_id, $n_title, $n_msg, $n_url);
            $stmt->execute();
            
            $soon_count++;
        }
    }
}

echo "<li><strong>'Expiring Soon' Alerts Sent:</strong> $soon_count</li>";

// =========================================================
// FINISH
// =========================================================
echo "<hr><strong>Automation Complete.</strong>";
?>