<?php
session_start();
require_once 'db.php';

$message = "";
$message_type = ""; // success or error
$email_input = isset($_GET['email']) ? $_GET['email'] : '';

// ----------------------------------------------------
// 1. AUTO-VERIFY (IF LINK CLICKED)
// ----------------------------------------------------
if (isset($_GET['token'])) {
    $token = $_GET['token'];
    
    // Find User
    $stmt = $conn->prepare("SELECT id, role, username, avatar FROM users WHERE verification_token = ?");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows > 0) {
        $user = $res->fetch_assoc();
        complete_verification($conn, $user);
    } else {
        $message = "Invalid or expired verification link.";
        $message_type = "error";
    }
}

// ----------------------------------------------------
// 2. MANUAL VERIFY (IF CODE SUBMITTED)
// ----------------------------------------------------
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $email = trim($_POST['email']);
    $code = trim($_POST['code']);

    $stmt = $conn->prepare("SELECT id, role, username, avatar FROM users WHERE email = ? AND verification_code = ?");
    $stmt->bind_param("ss", $email, $code);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows > 0) {
        $user = $res->fetch_assoc();
        complete_verification($conn, $user);
    } else {
        $message = "Invalid code or email. Please try again.";
        $message_type = "error";
        $email_input = $email; // Keep email filled
    }
}

// ----------------------------------------------------
// HELPER: SUCCESS ACTION
// ----------------------------------------------------
function complete_verification($conn, $user) {
    $uid = $user['id'];
    
    // Clear tokens and set verified time
    $update = $conn->prepare("UPDATE users SET email_verified_at = NOW(), verification_token = NULL, verification_code = NULL WHERE id = ?");
    $update->bind_param("i", $uid);
    
    if ($update->execute()) {
        // Auto Login
        $_SESSION['user_id'] = $uid;
        $_SESSION['role'] = $user['role'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['avatar'] = !empty($user['avatar']) ? $user['avatar'] : 'assets/images/avatars/placeholder.png';

        $redirect = ($user['role'] == 'Student') ? 'student-dashboard.php' : 'admin/dashboard.php';
        
        echo "
        <script>
            alert('Email Verified Successfully! Logging you in...');
            window.location.href = '$redirect';
        </script>";
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verify Email - Crypto Evangelist Hub</title>
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        body { background-color: #f3f4f6; }
        .input-otp { letter-spacing: 5px; font-size: 1.5rem; text-align: center; font-weight: bold; }
    </style>
</head>
<body class="flex items-center justify-center min-h-screen p-4">

    <div class="bg-white p-8 md:p-10 rounded-2xl shadow-xl w-full max-w-md text-center">
        
        <div class="mb-6 flex justify-center">
            <div class="bg-blue-50 p-4 rounded-full">
                <svg class="w-12 h-12 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
            </div>
        </div>

        <h1 class="text-2xl font-bold text-gray-800 mb-2">Verify your Email</h1>
        <p class="text-gray-500 text-sm mb-6">
            We sent a verification code to <br> 
            <span class="font-bold text-gray-700"><?php echo htmlspecialchars($email_input); ?></span>
        </p>

        <?php if($message): ?>
            <div class="<?php echo $message_type == 'error' ? 'bg-red-50 text-red-600' : 'bg-green-50 text-green-600'; ?> p-3 rounded mb-4 text-sm font-medium border <?php echo $message_type == 'error' ? 'border-red-200' : 'border-green-200'; ?>">
                <?php echo $message; ?>
            </div>
        <?php endif; ?>

        <form method="POST" class="space-y-4">
            
            <input type="hidden" name="email" value="<?php echo htmlspecialchars($email_input); ?>">
            
            <!-- If email wasn't passed in URL, allow user to type it -->
            <?php if(empty($email_input)): ?>
            <div class="text-left">
                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Email Address</label>
                <input type="email" name="email" required class="w-full border-gray-300 rounded-md p-3 bg-gray-50 focus:bg-white focus:border-blue-500 transition" placeholder="Enter your email">
            </div>
            <?php endif; ?>

            <div class="text-left">
                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Verification Code</label>
                <input type="text" name="code" required class="input-otp w-full border-gray-300 rounded-md p-3 bg-gray-50 focus:bg-white focus:border-blue-500 transition border-2" placeholder="123456" maxlength="6">
            </div>

            <button type="submit" class="w-full bg-blue-600 text-white font-bold py-3 rounded-lg hover:bg-blue-700 transition shadow-lg transform hover:-translate-y-0.5">
                Verify Account
            </button>
        </form>

        <div class="mt-6 text-sm text-gray-400">
            Didn't receive the email? Check your spam folder.
        </div>
        
        <div class="mt-4 pt-4 border-t">
            <a href="login.php" class="text-sm font-medium text-blue-600 hover:underline">Back to Login</a>
        </div>

    </div>

</body>
</html>