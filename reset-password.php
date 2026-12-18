<?php
session_start();
require_once 'db.php';
$email_input = isset($_GET['email']) ? $_GET['email'] : '';

$msg = "";
$step = 1; // 1 = Verify Code/Token, 2 = Set Password
$email_verified = "";

// --------------------------------------------------
// SCENARIO A: User Clicked Link (Token)
// --------------------------------------------------
if (isset($_GET['token'])) {
    $token = $_GET['token'];
    // Validate Token
    $stmt = $conn->prepare("SELECT email FROM password_resets WHERE token = ? AND created_at > (NOW() - INTERVAL 24 HOUR)");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows > 0) {
        $email_verified = $res->fetch_assoc()['email'];
        $step = 2; 
    } else {
        $msg = '<div class="bg-red-50 text-red-600 p-3 rounded text-sm mb-4 border border-red-200">Invalid or expired link. Please try entering the code manually.</div>';
    }
}

// --------------------------------------------------
// SCENARIO B: Form Submission
// --------------------------------------------------
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // 1. Verify Code
    if (isset($_POST['verify_code'])) {
        $email = trim($_POST['email']);
        $code = trim($_POST['code']);

        $stmt = $conn->prepare("SELECT email FROM password_resets WHERE email = ? AND code = ? AND created_at > (NOW() - INTERVAL 24 HOUR)");
        $stmt->bind_param("ss", $email, $code);
        $stmt->execute();
        
        if ($stmt->get_result()->num_rows > 0) {
            $email_verified = $email;
            $step = 2; 
        } else {
            $msg = '<div class="bg-red-50 text-red-600 p-3 rounded text-sm mb-4 border border-red-200">Invalid code or expired request.</div>';
        }
    }

    // 2. Set New Password
    if (isset($_POST['reset_password'])) {
        $pass = $_POST['password'];
        $confirm = $_POST['confirm_password'];
        $final_email = $_POST['email_final'];

        if ($pass === $confirm) {
            $hashed = password_hash($pass, PASSWORD_DEFAULT);
            $up = $conn->prepare("UPDATE users SET password = ? WHERE email = ?");
            $up->bind_param("ss", $hashed, $final_email);
            
            if ($up->execute()) {
                $conn->query("DELETE FROM password_resets WHERE email = '$final_email'");
                $msg = '<div class="bg-green-50 text-green-600 p-4 rounded mb-4 border border-green-200 text-center">
                            <h3 class="font-bold text-lg mb-2">Success!</h3>
                            Password updated. <a href="login.php" class="font-bold underline">Login now</a>.
                        </div>';
                $step = 3; 
            }
        } else {
            $msg = '<div class="bg-red-50 text-red-600 p-3 rounded text-sm mb-4 border border-red-200">Passwords do not match.</div>';
            $email_verified = $final_email; 
            $step = 2;
        }
    }
}
// 1. Fetch Site Settings
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
if($set_res) {
    while($row = $set_res->fetch_assoc()) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
}

// 2. Define Variables with Fallbacks & Path Cleaning
$site_logo = !empty($settings['site_logo']) ? str_replace("../", "", $settings['site_logo']) : 'assets/images/logo.png';
$favicon   = !empty($settings['favicon']) ? str_replace("../", "", $settings['favicon']) : 'assets/images/favicon.png';
$site_name = !empty($settings['site_name']) ? $settings['site_name'] : 'Crypto Evangelist Hub';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset Password - <?php echo htmlspecialchars($site_name); ?></title>
    
    <!-- Dynamic Favicon -->
    <link href="<?php echo htmlspecialchars($favicon); ?>" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        body { background-color: #f3f4f6; }
        input { background-color: #f9fafb !important; height: 48px !important; }
        .input-otp { letter-spacing: 5px; font-size: 1.5rem; text-align: center; font-weight: bold; }
        /* Prevent logo distortion */
        .auth-logo { max-height: 50px; width: auto; object-fit: contain; }
    </style>
</head>
<body class="flex items-center justify-center min-h-screen p-4">

    <div class="bg-white p-8 md:p-10 rounded-2xl shadow-xl w-full max-w-md">
        
        <div class="text-center mb-6">
            <!-- Dynamic Header Logo -->
            <a href="index.php">
                <img src="<?php echo htmlspecialchars($site_logo); ?>" class="auth-logo mx-auto mb-4" alt="<?php echo htmlspecialchars($site_name); ?>">
            </a>
            <h1 class="text-2xl font-bold text-gray-800">Reset Password</h1>
        </div>

        <?php echo $msg; ?>

        <!-- STEP 1: VERIFY CODE -->
        <?php if ($step == 1): ?>
        <form method="POST" class="space-y-4">
            <div>
                <label class="block mb-1 text-sm font-bold text-gray-500 uppercase">Email Address</label>
                <input type="email" name="email" value="<?php echo htmlspecialchars($email_input); ?>" class="..." placeholder="Enter your email" required>
            </div>
            <div>
                <label class="block mb-1 text-sm font-bold text-gray-500 uppercase">Reset Code</label>
                <input type="text" name="code" class="input-otp w-full px-4 rounded-md border border-gray-300 focus:border-blue-500 focus:bg-white transition" placeholder="123456" maxlength="6" required>
            </div>
            <button type="submit" name="verify_code" class="w-full bg-blue-600 text-white py-3 rounded-lg font-bold hover:bg-blue-700 transition shadow-lg transform hover:-translate-y-0.5">
                Verify Code
            </button>
            
            <!-- RESEND LINK ADDED HERE -->
            <div class="text-center text-sm text-gray-500 mt-2">
                Didn't receive the code? <a href="forgot-password.php" class="text-blue-600 font-bold hover:underline">Resend</a>
            </div>
        </form>
        <?php endif; ?>

        <!-- STEP 2: SET PASSWORD -->
        <?php if ($step == 2): ?>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="email_final" value="<?php echo htmlspecialchars($email_verified); ?>">
            <p class="text-sm text-gray-500 text-center mb-4">Set a new password for <strong><?php echo htmlspecialchars($email_verified); ?></strong></p>

            <div>
                <label class="block mb-1 text-sm font-bold text-gray-500 uppercase">New Password</label>
                <input type="password" name="password" class="w-full px-4 rounded-md border border-gray-300 focus:border-blue-500" placeholder="******" required>
            </div>
            <div>
                <label class="block mb-1 text-sm font-bold text-gray-500 uppercase">Confirm Password</label>
                <input type="password" name="confirm_password" class="w-full px-4 rounded-md border border-gray-300 focus:border-blue-500" placeholder="******" required>
            </div>
            <button type="submit" name="reset_password" class="w-full bg-green-600 text-white py-3 rounded-lg font-bold hover:bg-green-700 transition shadow-lg">
                Update Password
            </button>
        </form>
        <?php endif; ?>

        <div class="mt-6 text-center border-t pt-4">
            <a href="login.php" class="text-sm font-medium text-blue-600 hover:underline">Back to Login</a>
        </div>

    </div>

</body>
</html>