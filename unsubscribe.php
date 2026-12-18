<?php
// unsubscribe.php - Root Directory
// Secure public preference center for users to opt-out of marketing.

session_start();
require_once 'db.php';

// Fetch Site Logo for the UI
$settings = [];
$set_res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key = 'site_logo'");
if ($set_res && $set_res->num_rows > 0) {
    $settings['site_logo'] = $set_res->fetch_assoc()['setting_value'];
}
$site_logo = !empty($settings['site_logo']) ? str_replace("../", "", $settings['site_logo']) : 'assets/images/logo.png';

$message = "";
$valid_request = false;
$user = null;

// 1. SECURITY VALIDATION
// We expect a URL like: unsubscribe.php?e=user@email.com&t=SECURE_HASH
if (isset($_GET['e']) && isset($_GET['t'])) {
    $email = $conn->real_escape_string($_GET['e']);
    $token = $_GET['t'];

    $u_res = $conn->query("SELECT id, email, first_name, username, marketing_email_opt_in, whatsapp_opt_in FROM users WHERE email = '$email' LIMIT 1");
    
    if ($u_res && $u_res->num_rows > 0) {
        $user = $u_res->fetch_assoc();
        
        // Generate the expected security token (MD5 of Email + ID + Secret Salt)
        // Note: We will use this exact same formula when generating the emails in Phase 7!
        $expected_token = md5($user['email'] . $user['id'] . "CE_UNSUB_SECURE_2026");

        if ($token === $expected_token) {
            $valid_request = true;
        } else {
            $message = "Invalid security token. Please use the link directly from your email.";
        }
    } else {
        $message = "User not found.";
    }
} else {
    $message = "Invalid request parameters.";
}

// 2. HANDLE PREFERENCE UPDATE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $valid_request) {
    $email_opt = isset($_POST['email_opt_in']) ? 1 : 0;
    $wa_opt = isset($_POST['whatsapp_opt_in']) ? 1 : 0;

    $stmt = $conn->prepare("UPDATE users SET marketing_email_opt_in = ?, whatsapp_opt_in = ? WHERE id = ?");
    $stmt->bind_param("iii", $email_opt, $wa_opt, $user['id']);
    
    if ($stmt->execute()) {
        // Update the active array so UI reflects the change
        $user['marketing_email_opt_in'] = $email_opt;
        $user['whatsapp_opt_in'] = $wa_opt;
        
        $message_success = "Your communication preferences have been successfully updated!";
    }
}

$display_name = $user ? ($user['first_name'] ?: $user['username']) : 'Student';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Communication Preferences - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="assets/css/icons.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; color: #0f172a; }
        .glass-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 1.5rem; box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.05); }
        
        /* Night Mode Override */
        html.night-mode body { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .glass-card { background-color: #111318 !important; border-color: #1f2937 !important; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .bg-gray-50 { background-color: #1a222c !important; }
        html.night-mode .border-gray-200 { border-color: #374151 !important; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }</script>
</head>
<body class="min-h-screen flex flex-col items-center justify-center p-4">

    <div class="w-full max-w-md">
        <!-- Logo -->
        <div class="text-center mb-8">
            <img src="<?php echo htmlspecialchars($site_logo); ?>" alt="Crypto Evangelist Hub" class="h-10 mx-auto">
        </div>

        <div class="glass-card p-8">
            
            <?php if (!$valid_request): ?>
                <!-- Invalid Link State -->
                <div class="text-center py-6">
                    <div class="w-16 h-16 bg-red-100 text-red-500 rounded-full flex items-center justify-center text-3xl mx-auto mb-4">
                        <ion-icon name="close-circle"></ion-icon>
                    </div>
                    <h2 class="text-xl font-black text-gray-900 mb-2">Link Expired or Invalid</h2>
                    <p class="text-sm text-gray-500"><?php echo htmlspecialchars($message); ?></p>
                </div>
            <?php else: ?>

                <!-- Success / Form State -->
                <?php if (!empty($message_success)): ?>
                    <div class="bg-green-50 border border-green-200 text-green-700 p-4 rounded-xl mb-6 text-sm font-bold flex items-start gap-2">
                        <ion-icon name="checkmark-circle" class="text-xl shrink-0"></ion-icon>
                        <span><?php echo $message_success; ?></span>
                    </div>
                <?php endif; ?>

                <div class="text-center mb-6">
                    <h2 class="text-2xl font-black text-gray-900 tracking-tight">Manage Preferences</h2>
                    <p class="text-sm text-gray-500 mt-2">Hi <?php echo htmlspecialchars($display_name); ?>, choose what you want to hear about from us at <strong class="text-gray-700 dark:text-gray-300"><?php echo htmlspecialchars($user['email']); ?></strong>.</p>
                </div>

                <form method="POST" class="space-y-4">
                    <!-- Email Toggle -->
                    <label class="flex items-start gap-4 p-4 rounded-xl border <?php echo ($user['marketing_email_opt_in'] == 1) ? 'border-blue-500 bg-blue-50 dark:bg-blue-900/10' : 'border-gray-200 bg-gray-50 dark:bg-[#0f1115] dark:border-gray-800'; ?> cursor-pointer transition hover:border-blue-300">
                        <input type="checkbox" name="email_opt_in" value="1" class="mt-1 w-5 h-5 text-blue-600 rounded border-gray-300 focus:ring-blue-500" <?php echo ($user['marketing_email_opt_in'] == 1) ? 'checked' : ''; ?>>
                        <div class="flex-1">
                            <h4 class="font-bold text-gray-900 text-sm flex items-center gap-1">
                                <ion-icon name="mail-outline" class="text-blue-500"></ion-icon> Email Announcements
                            </h4>
                            <p class="text-xs text-gray-500 mt-1">Receive course updates, newsletters, and promotional offers.</p>
                        </div>
                    </label>

                    <!-- WhatsApp Toggle -->
                    <label class="flex items-start gap-4 p-4 rounded-xl border <?php echo ($user['whatsapp_opt_in'] == 1) ? 'border-green-500 bg-green-50 dark:bg-green-900/10' : 'border-gray-200 bg-gray-50 dark:bg-[#0f1115] dark:border-gray-800'; ?> cursor-pointer transition hover:border-green-300">
                        <input type="checkbox" name="whatsapp_opt_in" value="1" class="mt-1 w-5 h-5 text-green-600 rounded border-gray-300 focus:ring-green-500" <?php echo ($user['whatsapp_opt_in'] == 1) ? 'checked' : ''; ?>>
                        <div class="flex-1">
                            <h4 class="font-bold text-gray-900 text-sm flex items-center gap-1">
                                <ion-icon name="logo-whatsapp" class="text-green-500"></ion-icon> WhatsApp Updates
                            </h4>
                            <p class="text-xs text-gray-500 mt-1">Receive automated sequence reminders and critical alerts via WhatsApp.</p>
                        </div>
                    </label>

                    <p class="text-[10px] text-gray-400 mt-2 text-center">
                        <ion-icon name="information-circle-outline"></ion-icon> Note: You cannot opt-out of critical transactional emails (like password resets or purchase receipts).
                    </p>

                    <button type="submit" class="w-full bg-blue-600 text-white py-3.5 rounded-xl font-bold shadow-lg shadow-blue-500/20 hover:bg-blue-700 transition mt-6">
                        Update Preferences
                    </button>
                </form>

            <?php endif; ?>
        </div>

        <div class="text-center mt-6">
            <a href="login.php" class="text-xs font-bold text-gray-500 hover:text-blue-600 transition">Return to Platform</a>
        </div>
    </div>

    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>