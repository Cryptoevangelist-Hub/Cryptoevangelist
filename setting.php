<?php
// ENABLE ERROR REPORTING (To debug 500 errors)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
require_once 'db.php';

// 1. SECURITY CHECK
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$message = "";

// 2. HANDLE FORM SUBMISSIONS
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // --- A. UPDATE GENERAL PROFILE ---
    if (isset($_POST['update_profile'])) {
        $first_name = trim($_POST['first_name']);
        $last_name = trim($_POST['last_name']);
        $email = trim($_POST['email']);
        $bio = trim($_POST['bio']);
        $location = trim($_POST['location']);
        $phone = trim($_POST['phone']);
        $title_tag = trim($_POST['title_tag']);
        $is_public = isset($_POST['is_public']) ? 1 : 0;
        
        // Avatar Upload
        if (isset($_FILES['avatar']) && $_FILES['avatar']['error'] == 0) {
            $target_dir = "assets/images/avatars/";
            if (!file_exists($target_dir)) { mkdir($target_dir, 0777, true); }
            
            $filename = time() . "_" . basename($_FILES["avatar"]["name"]);
            $target_file = $target_dir . $filename;
            
            $allowed = ['jpg', 'jpeg', 'png', 'webp'];
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            
            if (in_array($ext, $allowed)) {
                if (move_uploaded_file($_FILES["avatar"]["tmp_name"], $target_file)) {
                    $avatar_path = $target_file;
                    $up_av = $conn->prepare("UPDATE users SET avatar = ? WHERE id = ?");
                    $up_av->bind_param("si", $avatar_path, $user_id);
                    $up_av->execute();
                    $_SESSION['avatar'] = $avatar_path; // Update Session
                }
            }
        }

        // Update Text Fields
        $stmt = $conn->prepare("UPDATE users SET first_name=?, last_name=?, email=?, bio=?, location=?, phone=?, title_tag=?, is_public=? WHERE id=?");
        $stmt->bind_param("sssssssii", $first_name, $last_name, $email, $bio, $location, $phone, $title_tag, $is_public, $user_id);
        
        if ($stmt->execute()) {
            $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Profile Updated Successfully!</div>';
        } else {
            $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Database Error: ' . $conn->error . '</div>';
        }
    }

    // --- B. UPDATE PASSWORD ---
    if (isset($_POST['update_password'])) {
        $current_pass = $_POST['current_password'];
        $new_pass = $_POST['new_password'];
        $confirm_pass = $_POST['confirm_new_password'];

        $sql = "SELECT password FROM users WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();

        if (password_verify($current_pass, $res['password'])) {
            if ($new_pass === $confirm_pass) {
                $new_hashed = password_hash($new_pass, PASSWORD_DEFAULT);
                $up_stmt = $conn->prepare("UPDATE users SET password=? WHERE id=?");
                $up_stmt->bind_param("si", $new_hashed, $user_id);
                if ($up_stmt->execute()) {
                    $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Password Changed Successfully!</div>';
                }
            } else {
                $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">New passwords do not match.</div>';
            }
        } else {
            $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Current password is incorrect.</div>';
        }
    }

    // --- C. UPDATE NOTIFICATIONS ---
    if (isset($_POST['update_notifications'])) {
        $promotions = isset($_POST['notify_promotions']) ? 1 : 0;
        $updates = isset($_POST['notify_updates']) ? 1 : 0;
        
        $stmt = $conn->prepare("UPDATE users SET notify_promotions=?, notify_updates=? WHERE id=?");
        $stmt->bind_param("iii", $promotions, $updates, $user_id);
        
        if ($stmt->execute()) {
             $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Notification Preferences Saved!</div>';
        }
    }

    // --- D. UPDATE SOCIAL LINKS ---
    if (isset($_POST['update_social'])) {
        $facebook = trim($_POST['facebook']);
        $twitter = trim($_POST['twitter']);
        $linkedin = trim($_POST['linkedin']);
        
        $stmt = $conn->prepare("UPDATE users SET facebook=?, twitter=?, linkedin=? WHERE id=?");
        $stmt->bind_param("sssi", $facebook, $twitter, $linkedin, $user_id);
        
        if ($stmt->execute()) {
             $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Social Links Updated!</div>';
        }
    }
}

// 3. FETCH FRESH USER DATA
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$user = $u_stmt->get_result()->fetch_assoc();
$user_avatar = !empty($user['avatar']) ? $user['avatar'] : "assets/images/avatars/placeholder.png";

// 4. FETCH PURCHASE HISTORY (For Tab 5)
$hist_sql = "SELECT t.*, c.title as course_title, c.thumbnail 
             FROM transactions t 
             LEFT JOIN courses c ON t.course_id = c.id 
             WHERE t.user_id = ? 
             ORDER BY t.created_at DESC";
$hist_stmt = $conn->prepare($hist_sql);
$hist_stmt->bind_param("i", $user_id);
$hist_stmt->execute();
$history_result = $hist_stmt->get_result();
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Settings - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <script>
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
    <style>
        /* Night Mode Overrides */
        html.night-mode body, html.night-mode .bg-white, html.night-mode .main_content { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .border-gray-200, html.night-mode .border-b, html.night-mode .border-t { border-color: #374151 !important; }
        html.night-mode input, html.night-mode textarea, html.night-mode select { background-color: #111827 !important; border-color: #374151 !important; color: white !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <h3 class="text-2xl font-medium mb-5"> Account Settings </h3>
                <?php echo $message; ?>

                <div class="uk-switcher" id="setting-tab"></div>

                <!-- Navigation Tabs -->
                <nav class="cd-secondary-nav border-b md:m-0 -mx-4 nav-small">
                    <ul uk-switcher="connect: #settings_tab; animation: uk-animation-fade">
                        <li class="active"><a href="#" class="lg:px-2">General </a></li>
                        <li><a href="#" class="lg:px-2"> Password </a></li>
                        <li><a href="#" class="lg:px-2"> Notification </a></li>
                        <li><a href="#" class="lg:px-2"> Social links </a></li>
                        <li><a href="#" class="lg:px-2"> Purchase History </a></li>
                    </ul>
                </nav>
                
                <!-- Tab Content -->
                <ul class="uk-switcher" id="settings_tab">
                    
                    <!-- Tab 1: General Information -->
                    <li>
                        <div class="grid lg:grid-cols-3 gap-8 md:mt-12">
                            <div>
                                <h3 class="text-lg mb-2 font-semibold"> Basic Info</h3>
                                <p> Update your personal information and privacy settings.</p>
                            </div>
                            <div class="bg-white rounded-md lg:shadow-md shadow col-span-2">
                                
                                <form method="POST" enctype="multipart/form-data">
                                    <div class="grid grid-cols-2 gap-3 lg:p-6 p-4">
                                        <div>
                                            <label for="first-name"> First name</label>
                                            <input type="text" name="first_name" value="<?php echo htmlspecialchars($user['first_name'] ?? ''); ?>" class="shadow-none with-border">
                                        </div>
                                        <div>
                                            <label for="last-name"> Last name</label>
                                            <input type="text" name="last_name" value="<?php echo htmlspecialchars($user['last_name'] ?? ''); ?>" class="shadow-none with-border">
                                        </div>
                                        <div class="col-span-2">
                                            <label for="email"> Email</label>
                                            <input type="text" name="email" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" class="shadow-none with-border">
                                        </div>
                                        <div class="col-span-2">
                                            <label>Bio</label>  
                                            <textarea name="bio" rows="3" class="with-border"><?php echo htmlspecialchars($user['bio'] ?? ''); ?></textarea>
                                        </div> 
                                         
                                        <div class="col-span-2">
                                            <label class="font-medium">Profile Photo </label>
                                            <div class="flex py-2 space-x-5">
                                                <img src="<?php echo htmlspecialchars($user_avatar); ?>" alt="" class="h-12 rounded-full w-12 object-cover border">
                                                <input type="file" name="avatar" class="border font-medium px-3 py-1.5 rounded-md self-center shadow-sm text-center text-sm">
                                            </div>
                                        </div>

                                        <div>
                                            <label> Location</label>
                                            <input type="text" name="location" value="<?php echo htmlspecialchars($user['location'] ?? ''); ?>" class="shadow-none with-border">
                                        </div>
                                        <div>
                                            <label> Phone</label>
                                            <input type="text" name="phone" value="<?php echo htmlspecialchars($user['phone'] ?? ''); ?>" class="shadow-none with-border">
                                        </div> 
                                        
                                        <!-- Privacy Settings -->
                                        <div class="col-span-2 border-t pt-4 mt-2">
                                            <div class="flex justify-between items-center">
                                                <div>
                                                    <label class="font-bold text-gray-700">Public Profile</label>
                                                    <p class="text-xs text-gray-500">Allow others to see your badges?</p>
                                                </div>
                                                <div class="flex items-center">
                                                    <input type="text" name="title_tag" value="<?php echo htmlspecialchars($user['title_tag'] ?? ''); ?>" placeholder="e.g. DeFi Enthusiast" class="border rounded p-1 text-xs mr-4 w-32">
                                                    
                                                    <label class="switch">
                                                        <input type="checkbox" name="is_public" value="1" <?php echo ($user['is_public'] == 1) ? 'checked' : ''; ?>>
                                                        <span class="switch-button"></span>
                                                    </label>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="col-span-2 mt-4">
                                            <button type="submit" name="update_profile" class="bg-blue-600 text-white px-6 py-2 rounded-md font-medium shadow hover:bg-blue-700">Save Changes</button>
                                        </div>
                                    </div> 
                                </form>
                            </div>
                        </div>
                    </li>

                    <!-- Tab 2: Password -->
                    <li>
                        <div class="grid lg:grid-cols-3 gap-8 md:mt-12">
                            <div>
                                <h3 class="text-lg mb-2 font-semibold"> Password</h3>
                                <p> Secure your account.</p>
                            </div>
                            <div class="bg-white rounded-md lg:shadow-md shadow col-span-2">
                                <form method="POST">
                                    <div class="lg:p-6 p-4 space-y-4">
                                        <div>
                                            <label> Current password</label>
                                            <input type="password" name="current_password" class="shadow-none with-border" required>
                                        </div>
                                        <div>
                                            <label> New password</label>
                                            <input type="password" name="new_password" class="shadow-none with-border" required>
                                        </div>
                                        <div>
                                            <label> Confirm new password</label>
                                            <input type="password" name="confirm_new_password" class="shadow-none with-border" required>
                                        </div>
                                        <div class="mt-4">
                                            <button type="submit" name="update_password" class="bg-blue-600 text-white px-6 py-2 rounded-md font-medium">Update Password</button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </li>

                    <!-- Tab 3: Notifications -->
                    <li>
                        <div class="grid lg:grid-cols-3 gap-8 md:mt-12">
                            <div>
                                <h3 class="text-lg mb-2 font-semibold"> Notifications </h3>
                                <p> Manage how we contact you.</p>
                            </div>
                            <div class="bg-white rounded-md lg:shadow-md shadow col-span-2 p-6">
                                <form method="POST">
                                    <div class="space-y-4">
                                        <div class="flex items-start">
                                            <div class="checkbox">
                                                <input type="checkbox" id="notify_promotions" name="notify_promotions" value="1" <?php echo ($user['notify_promotions'] == 1) ? 'checked' : ''; ?>>
                                                <label for="notify_promotions"><span class="checkbox-icon"></span></label>
                                            </div>
                                            <div class="ml-3">
                                                <label for="notify_promotions" class="font-semibold text-base cursor-pointer"> New Courses & Promotions </label>
                                                <p class="text-gray-400 text-sm mt-0.5"> Get emails when new crypto courses or badges are released.</p>
                                            </div>
                                        </div>
                                        <hr>
                                        <div class="flex items-start">
                                            <div class="checkbox">
                                                <input type="checkbox" id="notify_updates" name="notify_updates" value="1" <?php echo ($user['notify_updates'] == 1) ? 'checked' : ''; ?>>
                                                <label for="notify_updates"><span class="checkbox-icon"></span></label>
                                            </div>
                                            <div class="ml-3">
                                                <label for="notify_updates" class="font-semibold text-base cursor-pointer"> Important System Updates </label>
                                                <p class="text-gray-400 text-sm mt-0.5"> Security alerts, password resets, and account notifications.</p>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="mt-6 border-t pt-4 text-right">
                                        <button type="submit" name="update_notifications" class="bg-blue-600 text-white px-6 py-2 rounded-md font-medium">Save Preferences</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </li>

                    <!-- Tab 4: Social Links -->
                    <li>
                         <div class="grid lg:grid-cols-3 gap-8 md:mt-12">
                            <div>
                                <h3 class="text-lg mb-2 font-semibold"> Social Links </h3>
                                <p> Add your social profile links.</p>
                            </div>
                            <div class="bg-white rounded-md lg:shadow-md shadow col-span-2">
                                <form method="POST">
                                    <div class="grid grid-cols-1 gap-3 lg:p-6 p-4">
                                        <div>
                                            <label> Facebook </label>
                                            <input type="text" name="facebook" value="<?php echo htmlspecialchars($user['facebook'] ?? ''); ?>" class="shadow-none with-border" placeholder="https://facebook.com/...">
                                        </div>
                                        <div>
                                            <label> Twitter </label>
                                            <input type="text" name="twitter" value="<?php echo htmlspecialchars($user['twitter'] ?? ''); ?>" class="shadow-none with-border" placeholder="https://twitter.com/...">
                                        </div>
                                        <div>
                                            <label> LinkedIn </label>
                                            <input type="text" name="linkedin" value="<?php echo htmlspecialchars($user['linkedin'] ?? ''); ?>" class="shadow-none with-border" placeholder="https://linkedin.com/in/...">
                                        </div>
                                        <div class="mt-4">
                                            <button type="submit" name="update_social" class="bg-blue-600 text-white px-6 py-2 rounded-md font-medium">Save Socials</button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                         </div>
                    </li>

                    <!-- Tab 5: Purchase History -->
                    <li>
                         <div class="grid lg:grid-cols-3 gap-8 md:mt-12">
                            <div>
                                <h3 class="text-lg mb-2 font-semibold"> Purchase History </h3>
                                <p> View your past transactions and payment status.</p>
                            </div>
                            <div class="bg-white rounded-md lg:shadow-md shadow col-span-2 overflow-hidden">
                                <?php if ($history_result->num_rows > 0): ?>
                                <div class="overflow-x-auto">
                                    <table class="w-full text-left">
                                        <thead class="bg-gray-50 border-b">
                                            <tr>
                                                <th class="p-4 font-semibold text-sm">Course</th>
                                                <th class="p-4 font-semibold text-sm">Date</th>
                                                <th class="p-4 font-semibold text-sm">Method</th>
                                                <th class="p-4 font-semibold text-sm">Amount</th>
                                                <th class="p-4 font-semibold text-sm text-right">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                            <?php while($row = $history_result->fetch_assoc()): 
                                                $status_class = "text-gray-500 bg-gray-100";
                                                if ($row['status'] == 'Completed') $status_class = "text-green-600 bg-green-100";
                                                if ($row['status'] == 'Pending') $status_class = "text-yellow-600 bg-yellow-100";
                                                if ($row['status'] == 'Failed') $status_class = "text-red-600 bg-red-100";
                                            ?>
                                            <tr class="hover:bg-gray-50 transition">
                                                <td class="p-4">
                                                    <div class="font-semibold text-gray-800 line-clamp-1 max-w-[150px]"><?php echo htmlspecialchars($row['course_title']); ?></div>
                                                    <div class="text-xs text-gray-500 font-mono mt-1">
    ID: <?php echo !empty($row['transaction_id']) ? substr($row['transaction_id'], 0, 8) . '...' : 'N/A'; ?>
</div>
                                                </td>
                                                <td class="p-4 text-sm text-gray-500"><?php echo date("M d, Y", strtotime($row['created_at'])); ?></td>
                                                <td class="p-4 text-sm font-medium text-gray-600"><?php echo htmlspecialchars($row['payment_method']); ?></td>
                                                <td class="p-4 font-bold text-gray-800">$<?php echo number_format($row['amount'], 2); ?></td>
                                                <td class="p-4 text-right">
                                                    <span class="px-2.5 py-1 rounded text-xs font-bold <?php echo $status_class; ?>"><?php echo $row['status']; ?></span>
                                                </td>
                                            </tr>
                                            <?php endwhile; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php else: ?>
                                    <div class="p-10 text-center text-gray-500">
                                        <div class="mb-3 text-4xl opacity-30"><ion-icon name="receipt-outline"></ion-icon></div>
                                        <h4 class="text-lg font-semibold">No transactions yet</h4>
                                    </div>
                                <?php endif; ?>
                            </div>
                         </div>
                    </li>

                </ul>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        
        <?php include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>
</body>
</html>