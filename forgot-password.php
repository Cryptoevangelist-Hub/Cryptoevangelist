<?php
session_start();
require_once 'db.php';
require_once 'includes/send_mail.php'; 

$msg = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $email = trim($_POST['email']);
    
    // Check if email exists
    $stmt = $conn->prepare("SELECT id, first_name FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows > 0) {
        $user = $res->fetch_assoc();

        // 1. Generate Hybrid Tokens
        $token = bin2hex(random_bytes(50));
        $code = rand(100000, 999999); // 6-Digit Code
        
        // 2. Save to DB
        $conn->query("DELETE FROM password_resets WHERE email = '$email'"); // Clean old requests
        
        // Ensure you ran the SQL ALTER command to add the 'code' column!
        $stmt = $conn->prepare("INSERT INTO password_resets (email, token, code, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->bind_param("ssi", $email, $token, $code);
        $stmt->execute();

        // 3. Send Email
        // Fetch Settings for Site Name
        $set_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_name'");
        $site_name = $set_res->fetch_row()[0] ?? 'Crypto Evangelist Hub';

        $reset_link = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://$_SERVER[HTTP_HOST]/reset-password.php?token=" . $token;
        $subject = "Reset Your Password - " . $site_name;
        
        $body = "
            <div style='font-family: Arial, sans-serif; color: #333;'>
                <h2>Password Reset Request</h2>
                <p>Hi " . htmlspecialchars($user['first_name']) . ",</p>
                <p>We received a request to reset your password. Use the code below or click the link to proceed.</p>
                
                <div style='background: #f4f4f4; padding: 15px; text-align: center; border-radius: 5px; margin: 20px 0;'>
                    <p style='margin: 0; font-size: 14px; color: #666;'>Reset Code:</p>
                    <h1 style='margin: 5px 0; letter-spacing: 5px; color: #4f46e5;'>$code</h1>
                </div>

                <p style='text-align: center;'>
                    <a href='$reset_link' style='background-color: #4f46e5; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; display: inline-block;'>Reset Password</a>
                </p>
                
                <p>If you did not request this, please ignore this email.</p>
            </div>
        ";

        if (send_system_email($email, $subject, $body)) {
            // Redirect to Reset Page immediately for better UX
            header("Location: reset-password.php?email=" . urlencode($email));
            exit;
        } else {
            $msg = '<div class="bg-red-100 text-red-700 p-4 rounded mb-4">Error sending email. Please contact support.</div>';
        }
    } else {
        // Security: Don't reveal if email exists or not
        $msg = '<div class="bg-green-100 text-green-700 p-4 rounded mb-4">If an account exists with that email, we have sent a reset link.</div>';
    }
}
// 1. Fetch Site Settings (Logo and Favicon)
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
if($set_res) {
    while($row = $set_res->fetch_assoc()) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
}

// 2. Define Variables with Fallbacks
$site_logo = !empty($settings['site_logo']) ? $settings['site_logo'] : 'assets/images/logo.png';
$favicon   = !empty($settings['favicon']) ? $settings['favicon'] : 'assets/images/favicon.png';
$site_name = !empty($settings['site_name']) ? $settings['site_name'] : 'Crypto Evangelist Hub';

// 3. Clean paths (remove ../ if they exist from admin saves)
$site_logo = str_replace("../", "", $site_logo);
$favicon   = str_replace("../", "", $favicon);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Forgot Password - <?php echo htmlspecialchars($site_name); ?></title>
    
    <!-- Dynamic Favicon -->
    <link href="<?php echo htmlspecialchars($favicon); ?>" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        input { background-color: #f3f4f6 !important; height: 48px !important; }
        /* Ensure logo doesn't blow up if it's a large file */
        .auth-logo { max-height: 60px; width: auto; }
    </style>
</head>
<body class="bg-gray-100 flex items-center justify-center min-h-screen p-4">

    <div class="w-full max-w-md">
        
        <!-- Dynamic Header Logo -->
        <div class="text-center mb-8">
            <a href="index.php">
                <img src="<?php echo htmlspecialchars($site_logo); ?>" class="auth-logo mx-auto" alt="<?php echo htmlspecialchars($site_name); ?>">
            </a>
        </div>

        <!-- Content -->
        <div class="bg-white p-8 md:p-10 rounded-2xl shadow-xl border border-gray-100 relative">
            <form method="POST" class="space-y-4">
                
                <div class="text-center mb-6">
                    <h1 class="text-2xl font-bold text-gray-800">Password Recovery</h1>
                    <p class="text-gray-500 text-sm mt-2">Enter your email to receive instructions.</p>
                </div>

                <?php echo $msg; ?>
                
                <div>
                    <label class="block mb-1 font-semibold text-sm text-gray-700">Email Address</label>
                    <input type="email" name="email" placeholder="Info@example.com" class="w-full px-4 rounded-md border-transparent bg-gray-50 focus:border-blue-500 focus:bg-white focus:ring-0 transition" required>
                </div>

                <button type="submit" class="bg-blue-600 text-white w-full py-3 rounded-lg font-bold hover:bg-blue-700 transition shadow-lg transform hover:-translate-y-0.5">
                    Send Reset Link
                </button>
                
                <div class="mt-6 text-center border-t pt-4">
                    <a href="login.php" class="text-sm font-medium text-blue-600 hover:underline">Back to Login</a>
                </div>
            </form>
        </div>
        
        <!-- Footer -->
        <div class="mt-8 text-center text-gray-400 text-xs">
            <p>© <?php echo date('Y'); ?> Crypto Evangelist Hub</p>
        </div>

    </div>

</body>
</html>