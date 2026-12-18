<?php
session_start();
require_once 'db.php';
require_once 'includes/send_mail.php'; 

// Redirect if already logged in
if (isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

// 1. Fetch Settings
$settings = [];
$res = $conn->query("SELECT * FROM system_settings");
while ($row = $res->fetch_assoc()) $settings[$row['setting_key']] = $row['setting_value'];

$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';
$site_logo = !empty($settings['site_logo']) ? $settings['site_logo'] : 'assets/images/logo.png';

$error = "";

// 2. Handle Registration Logic
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // SAFE INPUT HANDLING: Added '?? ""' to prevent PHP 8 Undefined Array Key errors
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name  = trim($_POST['last_name'] ?? '');
    $username   = trim($_POST['username'] ?? '');
    $email      = trim($_POST['email'] ?? '');
    $password   = $_POST['password'] ?? '';
    $gender     = $_POST['gender'] ?? '';
    $phone      = trim($_POST['phone'] ?? '');
    $role       = 'Student';
    
    // Failsafe: Prevent empty submissions from hitting the database
    if (empty($email) || empty($password) || empty($first_name)) {
        $error = "Please fill in all required fields.";
    } else {
        // Check duplicates
        $check = $conn->prepare("SELECT id FROM users WHERE email = ? OR username = ?");
        $check->bind_param("ss", $email, $username);
        $check->execute();
        
        if ($check->get_result()->num_rows > 0) {
            $error = "Username or Email already exists.";
        } else {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            
            // GENERATE HYBRID TOKENS
            $token = bin2hex(random_bytes(50));       // For Link
            $code = rand(100000, 999999);             // For Manual Entry (6 Digits)
            
            $verification_required = ($settings['verify_email'] ?? '0') == '1';
            $verified_at = $verification_required ? NULL : date("Y-m-d H:i:s");
            
           // Insert with Verification Code
            $sql = "INSERT INTO users (first_name, last_name, username, email, password, gender, phone, role, verification_token, verification_code, email_verified_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
            $stmt = $conn->prepare($sql);
            
            if (!$stmt) {
                // Catch preparation errors (e.g. missing columns in DB)
                die("<div style='background:red; color:white; padding:20px; font-weight:bold;'>Database Prepare Error: " . $conn->error . "</div>");
            }

            $stmt->bind_param("sssssssssss", $first_name, $last_name, $username, $email, $hashed, $gender, $phone, $role, $token, $code, $verified_at);
            
            if ($stmt->execute()) {
                $new_user_id = $stmt->insert_id;
                $stmt->close(); // Explicitly close to prevent the Line 0 error

                if ($verification_required) {
                    // Email Required: Send Link AND Code
                    $verify_link = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://$_SERVER[HTTP_HOST]/verify-email?token=" . $token;
                    
                    $subject = "Verify your account - " . $site_name;
                    $body = "
                        <div style='font-family: Arial, sans-serif; color: #333;'>
                            <h2>Welcome to $site_name!</h2>
                            <p>Hi $first_name,</p>
                            <p>Thank you for starting your journey with us. To complete your registration, please verify your email address.</p>
                            
                            <div style='background: #f4f4f4; padding: 15px; text-align: center; border-radius: 5px; margin: 20px 0;'>
                                <p style='margin: 0; font-size: 14px; color: #666;'>Your Verification Code:</p>
                                <h1 style='margin: 5px 0; letter-spacing: 5px; color: #4f46e5;'>$code</h1>
                            </div>

                            <p style='text-align: center;'>OR</p>

                            <p style='text-align: center;'>
                                <a href='$verify_link' style='background-color: #4f46e5; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; display: inline-block;'>Verify Email Address</a>
                            </p>
                            
                            <p>If you did not request this, please ignore this email.</p>
                        </div>
                    ";
                    
                     send_system_email($email, $subject, $body);
                    
                    // Redirect to Verification Page (Passing email for UX)
                    header("Location: verify-email?email=" . urlencode($email));
                    exit;

                } else {
                    // Auto Login (No Verification)
                    $_SESSION['user_id'] = $new_user_id;
                    $_SESSION['username'] = $username;
                    $_SESSION['role'] = $role;
                    $_SESSION['avatar'] = 'assets/images/avatars/placeholder.png';
                    header("Location: student-dashboard");
                    exit;
                }
            } else {
                $error = "DB Error: " . $stmt->error;
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Register - <?php echo htmlspecialchars($site_name); ?></title>
  <link href="assets/images/favicon.png" rel="icon">
  <link rel="stylesheet" href="assets/css/icons.css">
  <link rel="stylesheet" href="assets/css/uikit.css">
  <link rel="stylesheet" href="assets/css/style.css">
  <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">

  <style>
    /* Custom Background Effect */
    body {
        background-color: #f3f4f6;
        background-image: url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' fill-rule='evenodd'%3E%3Cg fill='%239C92AC' fill-opacity='0.05'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E");
    }
    input, select {
        background-color: #f9fafb !important;
        border-color: #e5e7eb !important;
        height: 48px !important;
        box-shadow: none !important; 
        transition: all 0.3s;
    }
    input:focus, select:focus {
        border-color: #4f46e5 !important;
        background-color: #fff !important;
        box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1) !important;
    }
    .social-btn { transition: all 0.2s; }
    .social-btn:hover { transform: translateY(-2px); box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
    
    /* CTA Gradient Text */
    .cta-gradient {
        background: -webkit-linear-gradient(45deg, #4f46e5, #9333ea);
        -webkit-background-clip: text;
        -webkit-text-fill-color: transparent;
    }
  </style>
</head>

<body>

  <div id="wrapper" class="flex flex-col min-h-screen">

      <!-- Header -->
      <div class="bg-white py-4 shadow-sm sticky top-0 z-50">
          <div class="max-w-6xl mx-auto px-4 flex justify-between items-center">
              <a href="index.php">
                  <img src="<?php echo htmlspecialchars($site_logo); ?>" alt="Logo" class="w-32">
              </a>
              <div class="capitalize flex font-semibold hidden lg:block my-2 space-x-3 text-center text-sm">
                  <a href="login.php" class="py-2.5 px-4 text-gray-600 hover:text-blue-600 transition">Log In</a>
                  <a href="register.php" class="bg-blue-600 px-6 py-2.5 rounded-md shadow-md text-white hover:bg-blue-700 transition">Register</a>
              </div>
          </div>
      </div>

      <!-- Main Content -->
      <div class="flex-grow flex items-center justify-center py-12 px-4">
          <div class="w-full max-w-5xl grid lg:grid-cols-5 gap-12 items-center">
              
              <!-- Left Side: CTA & Design -->
              <div class="lg:col-span-2 text-center lg:text-left hidden lg:block space-y-6">
                  <h1 class="text-5xl font-extrabold text-gray-900 leading-tight">
                      Start Your <br> <span class="cta-gradient">Journey Today</span>
                  </h1>
                  <p class="text-lg text-gray-600 leading-relaxed">
                      Join a growing community of learners building real digital skills. Learn at your own pace, earn badges and certificates. Access jobs, events and community discussions to grow your career.
                  </p>
                  <div class="flex items-center space-x-4 pt-4">
                      <div class="flex -space-x-2">
                          <img class="w-10 h-10 rounded-full border-2 border-white" src="assets/images/avatars/avatar-1.jpg" alt="">
                          <img class="w-10 h-10 rounded-full border-2 border-white" src="assets/images/avatars/avatar-2.jpg" alt="">
                          <img class="w-10 h-10 rounded-full border-2 border-white" src="assets/images/avatars/avatar-3.jpg" alt="">
                      </div>
                      <p class="text-sm font-medium text-gray-500">Join 10,000+ members</p>
                  </div>
              </div>

              <!-- Right Side: Registration Form -->
              <div class="lg:col-span-3">
                 <form method="POST" action="" class="bg-white p-8 md:p-10 rounded-2xl shadow-xl border border-gray-100 relative">
                      
                      <div class="text-center lg:text-left mb-8">
                          <h2 class="text-2xl font-bold text-gray-800">Create an Account</h2>
                          <p class="text-gray-500 text-sm mt-1">It only takes a minute to get started.</p>
                      </div>

                      <?php if($error): ?>
                        <div class="bg-red-50 border-l-4 border-red-500 text-red-700 p-4 mb-6 text-sm rounded">
                            <p class="font-bold">Error</p>
                            <p><?php echo $error; ?></p>
                        </div>
                      <?php endif; ?>

                      <div class="grid md:grid-cols-2 gap-4">
                          <div>
                              <label class="block mb-1 text-sm font-semibold text-gray-700">First Name <span class="text-red-500">*</span></label>
                              <input type="text" name="first_name" placeholder="John" class="rounded-md w-full" required>
                          </div>
                          <div>
                              <label class="block mb-1 text-sm font-semibold text-gray-700">Last Name</label>
                              <input type="text" name="last_name" placeholder="Doe" class="rounded-md w-full">
                          </div>
                      </div>

                      <div class="mt-4">
                          <label class="block mb-1 text-sm font-semibold text-gray-700">Username <span class="text-red-500">*</span></label>
                          <input type="text" name="username" placeholder="johndoe" class="rounded-md w-full" required>
                      </div>

                      <div class="mt-4">
                          <label class="block mb-1 text-sm font-semibold text-gray-700">Email Address <span class="text-red-500">*</span></label>
                          <input type="email" name="email" placeholder="info@example.com" class="rounded-md w-full" required>
                      </div>

                      <div class="mt-4">
                          <label class="block mb-1 text-sm font-semibold text-gray-700">Password <span class="text-red-500">*</span></label>
                          <input type="password" name="password" placeholder="Min 6 characters" class="rounded-md w-full" required>
                      </div>

                      <div class="grid md:grid-cols-2 gap-4 mt-4">
                        <div>
                            <label class="block mb-1 text-sm font-semibold text-gray-700">Gender <span class="text-red-500">*</span></label>
                            <select name="gender" required class="rounded-md w-full">
                                <option value="" disabled selected>Select</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                            </select>
                        </div>
                        <div>
                            <label class="block mb-1 text-sm font-semibold text-gray-700">Phone <span class="text-red-500">*</span></label>
                            <input type="tel" name="phone" required placeholder="+234..." maxlength="50" class="rounded-md w-full">
                        </div>
                      </div>

                      <!-- Terms -->
                      <div class="checkbox mt-6">
                          <input type="checkbox" id="chekcbox1" required>
                          <label for="chekcbox1" class="ml-2 text-sm text-gray-600">
                              <span class="checkbox-icon"></span> 
                              I agree to the <a href="terms.php" target="_blank" class="font-bold text-blue-600 hover:underline">Terms & Conditions</a>
                          </label>
                      </div>

                      <button type="submit" class="bg-blue-600 text-white font-bold py-3 mt-6 rounded-lg w-full hover:bg-blue-700 transition shadow-lg transform hover:-translate-y-0.5">
                          Create Account
                      </button>

                      <!-- SOCIAL LOGIN -->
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

                      <div class="text-center mt-6 text-sm">
                          <span class="text-gray-500">Already have an account?</span>
                          <a href="login.php" class="font-bold text-blue-600 hover:underline ml-1">Log In</a>
                      </div>

                  </form>
              </div>
          </div>
      </div>
      
      <!-- Footer -->
      <?php include 'includes/footer.php'; ?>

  </div>
</body>
</html>