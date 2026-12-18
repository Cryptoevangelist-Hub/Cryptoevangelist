<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// 1. SECURITY: Admin Only
if ($_SESSION['role'] !== 'Admin') {
    die("Unauthorized access.");
}

$log = "";

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['send_test'])) {
    $test_email = $conn->real_escape_string($_POST['test_email']);
    
    // Fetch SMTP Settings
    $settings = [];
    $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'smtp_%' OR setting_key LIKE 'email_from_%'");
    while ($row = $res->fetch_assoc()) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }

    $log .= "<b>1. Database Credentials Loaded:</b><br>";
    $log .= "Host: " . ($settings['smtp_host'] ?: 'NOT SET') . "<br>";
    $log .= "Port: " . ($settings['smtp_port'] ?: 'NOT SET') . "<br>";
    $log .= "User: " . ($settings['smtp_user'] ?: 'NOT SET') . "<br>";
    $log .= "Encryption: " . ($settings['smtp_encryption'] ?: 'NOT SET') . "<br><br>";

    // Attempt to use the platform's native mail function first
    require_once '../includes/send_mail.php';
    
    $log .= "<b>2. Attempting to send via send_system_email()...</b><br>";
    
    // Catch any hidden PHP errors
    error_reporting(E_ALL);
    ini_set('display_errors', 1);

    try {
        $subject = "CEH Diagnostic Test - " . date("H:i:s");
        $body = "<h2>Hello!</h2><p>If you are reading this, your Crypto Evangelist Hub SMTP settings are working perfectly.</p>";
        
        $result = send_system_email($test_email, $subject, $body);
        
        if ($result) {
            $log .= "<span style='color:green;'>SUCCESS: The function returned TRUE. The email was handed to the server.</span><br><br>";
            $log .= "<b>Next Steps:</b><br>If you STILL do not see this email in your inbox or spam folder, your server (e.g., Cloudways/Namecheap) is actively blocking outbound port 587/465, OR your domain is missing SPF/DKIM records so Gmail is silently deleting it.";
        } else {
            $log .= "<span style='color:red;'>FAILED: The function returned FALSE. Your SMTP credentials are likely incorrect or the connection timed out.</span><br>";
        }
    } catch (Exception $e) {
        $log .= "<span style='color:red;'>CRITICAL EXCEPTION: " . $e->getMessage() . "</span><br>";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>SMTP Diagnostic - Admin</title>
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
</head>
<body class="bg-gray-100 p-10">

    <div class="max-w-2xl mx-auto bg-white p-8 rounded-2xl shadow-lg border border-gray-200">
        <h1 class="text-2xl font-black text-gray-900 mb-2">SMTP Diagnostic Tool</h1>
        <p class="text-gray-500 mb-8">Force a test email to see the raw server response and fix "Ghost Emails".</p>

        <form method="POST" class="flex gap-4 mb-8">
            <input type="email" name="test_email" class="flex-1 border border-gray-300 rounded-xl p-3" placeholder="Enter your personal Gmail address..." required>
            <button type="submit" name="send_test" class="bg-blue-600 text-white font-bold px-8 py-3 rounded-xl hover:bg-blue-700 transition shadow-md">Run Test</button>
        </form>

        <?php if(!empty($log)): ?>
            <div class="bg-gray-900 text-gray-100 p-6 rounded-xl font-mono text-sm shadow-inner leading-relaxed">
                <?php echo $log; ?>
            </div>
        <?php endif; ?>
        
        <div class="mt-8 text-sm text-gray-500">
            <a href="setting.php#4" class="text-blue-600 font-bold hover:underline">&larr; Go back to SMTP Settings</a>
        </div>
    </div>

</body>
</html>