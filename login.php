<?php
session_start();
require_once 'db.php';

// 1. Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    // If there is a return URL, go there
    if (isset($_GET['return']) && !empty($_GET['return'])) {
        $return_url = base64_decode($_GET['return']);
        header("Location: " . $return_url);
    } else {
        // Default Role-Based Redirection
        if ($_SESSION['role'] === 'Admin' || $_SESSION['role'] === 'Instructor') {
            header("Location: admin/dashboard.php");
        } else {
            header("Location: student-dashboard.php");
        }
    }
    exit;
}

// 2. Fetch System Settings (For Logo & Social Keys check)
$settings = [];
$res = $conn->query("SELECT * FROM system_settings");
while ($row = $res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$site_logo = !empty($settings['site_logo']) ? $settings['site_logo'] : 'assets/images/logo.png';

// 3. Handle Login Logic
$error = "";
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    $input = trim($_POST['username']); // Can be Username or Email
    $password = $_POST['password'];

    if (empty($input) || empty($password)) {
        $error = "Please enter your username/email and password.";
    } else {
        // Prepare SQL to find user by Username OR Email
        $stmt = $conn->prepare("SELECT id, username, password, role, avatar, email_verified_at FROM users WHERE email = ? OR username = ?");
        $stmt->bind_param("ss", $input, $input);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 1) {
            $user = $result->fetch_assoc();
            
            // Verify Password
            if (password_verify($password, $user['password'])) {
                // --- UPDATE LAST LOGIN TIME ---
                $conn->query("UPDATE users SET last_login = NOW() WHERE id = " . $user['id']);
                // ------------------------------
                
                // --- NEW VERIFICATION CHECK ---
                $verification_required = ($settings['verify_email'] ?? '0') == '1';
                
                if ($verification_required && $user['email_verified_at'] === NULL) {
                    // Added link to resend verification
                    $error = "Please verify your email address. <br> <a href='resend-verification.php' class='underline font-bold hover:text-red-900'>Resend Activation Link</a>";
                }
                else {
                    // Login Success
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['role'] = $user['role'];
                    $_SESSION['avatar'] = $user['avatar'];

                    // --- GENERATE PERSISTENT LOGIN TOKEN (Remember Me) ---
                    $remember_token = bin2hex(random_bytes(32)); 
                    $update_token = $conn->prepare("UPDATE users SET remember_token = ? WHERE id = ?");
                    $update_token->bind_param("si", $remember_token, $user['id']);
                    $update_token->execute();
                    
                    // Save to Browser Cookie for 1 Year
                    setcookie('ceh_remember_token', $remember_token, time() + 31536000, '/', '', isset($_SERVER['HTTPS']), true);
                    // -----------------------------------------------------

                    // Handle Return URL
                    if (isset($_GET['return']) && !empty($_GET['return'])) {
                        $return_url = base64_decode($_GET['return']);
                        header("Location: " . $return_url);
                    } else {
                        if ($user['role'] === 'Admin' || $user['role'] === 'Instructor') {
                            header("Location: admin/dashboard.php");
                        } else {
                            header("Location: student-dashboard.php");
                        }
                    }
                    exit;
                }
                // ------------------------------
                
            } else {
                $error = "Invalid password.";
            }
        } else {
            $error = "User not found.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login - <?php echo htmlspecialchars($settings['site_name'] ?? 'Crypto Evangelist Hub'); ?></title>
    <link href="assets/images/favicon.png" rel="icon">
    
    <!-- CSS -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">

    <style>
        /* Consistent Background Pattern */
        body {
            background-color: #f3f4f6;
            background-image: url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' fill-rule='evenodd'%3E%3Cg fill='%239C92AC' fill-opacity='0.05'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E");
        }
        
        /* Input Styling */
        input {
            background-color: #f9fafb !important;
            border-color: #e5e7eb !important;
            height: 48px !important;
            box-shadow: none !important; 
            transition: all 0.3s;
        }
        input:focus {
            border-color: #4f46e5 !important;
            background-color: #fff !important;
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1) !important;
        }

        /* Gradient Text */
        .cta-gradient {
            background: -webkit-linear-gradient(45deg, #4f46e5, #9333ea);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .social-btn { transition: all 0.2s; }
        .social-btn:hover { transform: translateY(-2px); box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
    </style>
</head>

<body class="flex flex-col min-h-screen">

    <div id="wrapper" class="flex flex-col min-h-screen">

        <!-- Header -->
        <div class="bg-white py-4 shadow-sm sticky top-0 z-50">
            <div class="max-w-6xl mx-auto px-4 flex justify-between items-center">
                
                <!-- Logo -->
                <a href="index.php">
                    <img src="<?php echo htmlspecialchars($site_logo); ?>" alt="Logo" class="w-32">
                </a>

                <!-- Right Side Actions -->
                <div class="flex items-center space-x-3">
                    
                    <!-- 📱 PWA INSTALL BUTTON (Hidden by default) -->
                    <div id="pwa-install-container-auth" style="display: none;">
                        <button id="pwa-install-btn-auth" class="flex items-center gap-2 border border-gray-300 text-gray-700 px-3 py-2 md:px-4 md:py-2.5 rounded-md font-bold text-xs md:text-sm hover:bg-gray-50 transition whitespace-nowrap shadow-sm">
                            <ion-icon name="download-outline" class="text-lg"></ion-icon>
                            <span class="hidden sm:inline">Install App</span>
                            <span class="sm:hidden">Install</span>
                        </button>
                    </div>

                    <!-- Existing "New Here" / "Create Account" -->
                    <div class="capitalize flex font-semibold space-x-3 text-center text-sm items-center">
                        <span class="text-gray-500 py-2.5 hidden lg:block">New here?</span>
                        <a href="register.php" class="bg-blue-600 px-4 md:px-6 py-2 md:py-2.5 rounded-md shadow-md text-white hover:bg-blue-700 transition whitespace-nowrap">
                            Create Account
                        </a>
                    </div>

                </div>
            </div>
        </div>

<!-- 🍏 iOS INSTALL INSTRUCTIONS (Hidden Modal) -->
<div id="ios-install-instructions" style="display: none;" class="fixed inset-0 z-[10000] flex items-end justify-center p-4 bg-black bg-opacity-60 backdrop-blur-sm" onclick="this.style.display='none'">
    <div class="bg-white rounded-t-3xl md:rounded-2xl w-full max-w-sm p-6 pb-10 shadow-2xl transform animate-slide-up" onclick="event.stopPropagation()">
        <div class="text-center">
            <div class="w-14 h-14 bg-gray-50 text-gray-900 rounded-2xl flex items-center justify-center mx-auto mb-4 border border-gray-100">
                <ion-icon name="logo-apple" class="text-3xl"></ion-icon>
            </div>
            <h3 class="text-xl font-bold text-gray-900">Install App</h3>
            <p class="text-sm text-gray-500 mt-2 mb-8">Add to your home screen for quick access.</p>
            <div class="space-y-3 text-left">
                <div class="flex items-center gap-4 bg-gray-50 p-4 rounded-2xl">
                    <ion-icon name="share-outline" class="text-xl text-blue-600"></ion-icon>
                    <p class="text-sm">1. Tap the <strong class="text-gray-900">'Share'</strong> button in Safari.</p>
                </div>
                <div class="flex items-center gap-4 bg-gray-50 p-4 rounded-2xl">
                    <ion-icon name="add-outline" class="text-xl text-blue-600"></ion-icon>
                    <p class="text-sm">2. Select <strong class="text-gray-900">'Add to Home Screen'</strong>.</p>
                </div>
            </div>
            <button onclick="document.getElementById('ios-install-instructions').style.display='none'" class="mt-8 w-full py-4 bg-gray-900 text-white rounded-2xl font-bold transition active:scale-95">Got it</button>
        </div>
    </div>
</div>

<style>
    @keyframes slide-up { from { transform: translateY(100%); } to { transform: translateY(0); } }
    .animate-slide-up { animation: slide-up 0.4s cubic-bezier(0.16, 1, 0.3, 1); }
</style>

        <!-- Main Content -->
        <div class="flex-grow flex items-center justify-center py-12 px-4">
            <div class="w-full max-w-5xl grid lg:grid-cols-5 gap-12 items-center">
                
                <!-- LEFT COLUMN: CTA -->
                <div class="lg:col-span-2 text-center lg:text-left hidden lg:block space-y-6">
                    <h1 class="text-5xl font-extrabold text-gray-900 leading-tight">
                        Welcome <br> <span class="cta-gradient">Back</span>
                    </h1>
                    <p class="text-lg text-gray-600 leading-relaxed">
                        Pick up where you left off. Access your courses, track your progress and engage with the community.
                    </p>
                    <div class="pt-4">
                        <img src="assets/images/login-illustration.svg" alt="" class="w-3/4 mx-auto lg:mx-0 opacity-80" onerror="this.style.display='none'">
                        <!-- Fallback visual if you don't have an SVG -->
                        <div class="flex items-center space-x-2 text-sm font-medium text-gray-500">
                            <ion-icon name="shield-checkmark-outline" class="text-xl text-green-500"></ion-icon>
                            <span>Secure Login</span>
                        </div>
                    </div>
                </div>

                <!-- RIGHT COLUMN: LOGIN FORM -->
                <div class="lg:col-span-3">
                    
                    <form method="POST" action="" class="bg-white p-8 md:p-10 rounded-2xl shadow-xl border border-gray-100 relative">
                        
                        <div class="text-center lg:text-left mb-8">
                            <h1 class="text-2xl font-bold text-gray-800">Login to your account</h1>
                            <p class="text-gray-500 text-sm mt-1">Please enter your credentials to continue.</p>
                        </div>

                        <!-- Error Message -->
                        <?php if($error): ?>
                            <div class="bg-red-50 border-l-4 border-red-500 text-red-700 p-4 mb-6 text-sm rounded">
                                <p class="font-bold">Error</p>
                                <p><?php echo $error; ?></p>
                            </div>
                        <?php endif; ?>

                        <div class="space-y-5">
                            <div>
                                <label class="block mb-1 text-sm font-semibold text-gray-700"> Username or Email </label>
                                <input type="text" name="username" placeholder="name@example.com" class="rounded-md w-full" required>
                            </div>
                            
                            <div>
                                <div class="flex justify-between mb-1">
                                    <label class="block text-sm font-semibold text-gray-700"> Password </label>
                                    <a href="forgot-password.php" class="text-blue-600 text-sm font-semibold hover:underline">Forgot password?</a>
                                </div>
                                <input type="password" name="password" placeholder="******" class="rounded-md w-full" required>
                            </div>

                            <div>
                                <button type="submit" class="bg-blue-600 text-white w-full py-3 rounded-lg font-bold hover:bg-blue-700 transition shadow-lg transform hover:-translate-y-0.5">
                                    Log In
                                </button>
                            </div>
                        </div>

                        <!-- Social Login Section -->
                        <?php if (!empty($settings['google_client_id']) || !empty($settings['fb_app_id'])): ?>
                            <div class="text-center mt-8">
                                <div class="relative">
                                    <div class="absolute inset-0 flex items-center"><div class="w-full border-t border-gray-200"></div></div>
                                    <div class="relative flex justify-center text-sm">
                                        <span class="px-3 bg-white text-gray-500">Or continue with</span>
                                    </div>
                                </div>

                                <div class="flex gap-4 mt-6 justify-center">
                                    <?php if(!empty($settings['google_client_id'])): ?>
                                        <a href="social-login.php?provider=google" class="social-btn flex items-center justify-center w-full px-4 py-2.5 border border-gray-300 rounded-lg bg-white text-sm font-medium text-gray-700 hover:bg-gray-50">
                                            <ion-icon name="logo-google" class="text-red-500 text-lg mr-2"></ion-icon> Google
                                        </a>
                                    <?php endif; ?>

                                    <?php if(!empty($settings['fb_app_id'])): ?>
                                        <a href="social-login.php?provider=facebook" class="social-btn flex items-center justify-center w-full px-4 py-2.5 border border-gray-300 rounded-lg bg-white text-sm font-medium text-gray-700 hover:bg-gray-50">
                                            <ion-icon name="logo-facebook" class="text-blue-600 text-lg mr-2"></ion-icon> Facebook
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Mobile Register Link -->
                        <div class="text-center mt-6 text-sm lg:hidden">
                            <span class="text-gray-500">Don't have an account?</span>
                            <a href="register.php" class="font-bold text-blue-600 hover:underline ml-1">Create Account</a>
                        </div>

                    </form>

                </div>
            </div>
        </div>
        
        <!-- Footer -->
        <?php include 'includes/footer.php'; ?>

    </div>

    <script src="https://unpkg.com/ionicons@5.2.3/dist/ionicons.js"></script>
	<script>
    let deferredPrompt;
    const installBtnAuth = document.getElementById('pwa-install-btn-auth');
    const installContainerAuth = document.getElementById('pwa-install-container-auth');
    const iosModal = document.getElementById('ios-install-instructions');

    const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
    const isStandalone = window.matchMedia('(display-mode: standalone)').matches;

    // Detect browser install ability (Android/Chrome/Windows)
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferredPrompt = e;
        if (!isStandalone) installContainerAuth.style.display = 'block';
    });

    // Detect iOS visibility
    if (isIos && !isStandalone) {
        installContainerAuth.style.display = 'block';
    }

    // Interaction logic
    if (installBtnAuth) {
        installBtnAuth.addEventListener('click', () => {
            if (isIos) {
                iosModal.style.display = 'flex';
            } else if (deferredPrompt) {
                deferredPrompt.prompt();
                deferredPrompt.userChoice.then((result) => {
                    if (result.outcome === 'accepted') installContainerAuth.style.display = 'none';
                    deferredPrompt = null;
                });
            }
        });
    }
</script>

</body>
</html>