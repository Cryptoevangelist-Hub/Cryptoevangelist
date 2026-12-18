<?php
session_start();
require_once 'db.php';
require_once 'includes/send_mail.php';

$msg = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $email = trim($_POST['email']);
    
    // 1. Check if user exists and is NOT verified
    $stmt = $conn->prepare("SELECT id, first_name, email_verified_at FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows > 0) {
        $row = $res->fetch_assoc();
        
        if ($row['email_verified_at'] !== NULL) {
            $msg = '<div class="bg-blue-100 text-blue-700 p-4 rounded mb-4">This account is already verified. <a href="login.php" class="font-bold underline">Login here</a>.</div>';
        } else {
            // 2. Generate New HYBRID Tokens
            $token = bin2hex(random_bytes(50));
            $code = rand(100000, 999999); // New 6-digit code
            
            // 3. Update DB
            $up = $conn->prepare("UPDATE users SET verification_token = ?, verification_code = ? WHERE id = ?");
            $up->bind_param("sii", $token, $code, $row['id']);
            $up->execute();

            // 4. Send Email (Hybrid Template)
            // Fetch Settings for Site Name
            $set_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_name'");
            $site_name = $set_res->fetch_row()[0] ?? 'Crypto Hub';

            $verify_link = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://$_SERVER[HTTP_HOST]/verify-email.php?token=" . $token;
            $subject = "Resend: Verification Code - " . $site_name;
            
            $body = "
                <div style='font-family: Arial, sans-serif; color: #333;'>
                    <h2>Verification Required</h2>
                    <p>Hi " . htmlspecialchars($row['first_name']) . ",</p>
                    <p>You requested a new verification code. Please use the code below or click the link to verify your account.</p>
                    
                    <div style='background: #f4f4f4; padding: 15px; text-align: center; border-radius: 5px; margin: 20px 0;'>
                        <p style='margin: 0; font-size: 14px; color: #666;'>Verification Code:</p>
                        <h1 style='margin: 5px 0; letter-spacing: 5px; color: #4f46e5;'>$code</h1>
                    </div>

                    <p style='text-align: center;'>
                        <a href='$verify_link' style='background-color: #4f46e5; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; display: inline-block;'>Verify Email Address</a>
                    </p>
                </div>
            ";
            
            if (send_system_email($email, $subject, $body)) {
                // Redirect to Verify Page for UX
                header("Location: verify-email.php?email=" . urlencode($email));
                exit;
            } else {
                $msg = '<div class="bg-red-100 text-red-700 p-4 rounded mb-4">Error sending email. Please try again later.</div>';
            }
        }
    } else {
        // Security: Don't reveal if email doesn't exist
        $msg = '<div class="bg-green-100 text-green-700 p-4 rounded mb-4">If an account exists with this email, a code has been sent.</div>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Resend Verification - Crypto Evangelist Hub</title>
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>input { background-color: #f3f4f6 !important; height: 48px !important; }</style>
</head>
<body class="bg-gray-100 flex items-center justify-center min-h-screen p-4">

    <div class="w-full max-w-md">
        
        <!-- Header -->
        <div class="text-center mb-8">
            <a href="index.php"><img src="assets/images/logo.png" class="w-40 mx-auto"></a>
        </div>

        <!-- Content -->
        <form method="POST" class="bg-white p-8 md:p-10 rounded-2xl shadow-xl border border-gray-100 relative">
            
            <div class="text-center mb-6">
                <h1 class="text-2xl font-bold text-gray-800">Resend Code</h1>
                <p class="text-gray-500 text-sm mt-2">Enter your email to receive a new activation code.</p>
            </div>
            
            <?php echo $msg; ?>
            
            <div class="mb-4">
                <label class="block mb-1 font-semibold text-sm text-gray-700">Email Address</label>
                <input type="email" name="email" placeholder="Info@example.com" class="w-full px-4 rounded-md border-transparent bg-gray-50 focus:border-blue-500 focus:bg-white focus:ring-0 transition" required>
            </div>

            <button type="submit" class="bg-blue-600 text-white w-full py-3 rounded-lg font-bold hover:bg-blue-700 transition shadow-lg transform hover:-translate-y-0.5">
                Send New Code
            </button>
            
            <div class="mt-6 text-center border-t pt-4">
                <a href="login.php" class="text-sm font-medium text-blue-600 hover:underline">Back to Login</a>
            </div>
        </form>

        <!-- Footer -->
        <div class="mt-8 text-center text-gray-400 text-xs">
            <p>© <?php echo date('Y'); ?> Crypto Evangelist Hub</p>
        </div>

    </div>

</body>
</html>