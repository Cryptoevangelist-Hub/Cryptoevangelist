<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$message = "";

// 2. Handle Form Submissions
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // A. Update Basic Profile
    if (isset($_POST['update_profile'])) {
        $first_name = trim($_POST['first_name']);
        $last_name = trim($_POST['last_name']);
        $email = trim($_POST['email']);
        $bio = trim($_POST['bio']);
        $location = trim($_POST['location']);
        
        // Handle Avatar Upload
        if (isset($_FILES['avatar']) && $_FILES['avatar']['error'] == 0) {
            $target_dir = "../assets/images/avatars/";
            // Ensure dir exists
            if (!file_exists($target_dir)) { mkdir($target_dir, 0777, true); }
            
            $filename = time() . "_" . basename($_FILES["avatar"]["name"]);
            if (move_uploaded_file($_FILES["avatar"]["tmp_name"], $target_dir . $filename)) {
                $avatar_path = "assets/images/avatars/" . $filename; // Store relative path for DB
                $conn->query("UPDATE users SET avatar = '$avatar_path' WHERE id = $user_id");
            }
        }

        $stmt = $conn->prepare("UPDATE users SET first_name=?, last_name=?, email=?, bio=?, location=? WHERE id=?");
        $stmt->bind_param("sssssi", $first_name, $last_name, $email, $bio, $location, $user_id);
        
        if ($stmt->execute()) {
            $message = '<div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-4">Profile Updated!</div>';
        } else {
            $message = '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-4">Error Updating Profile.</div>';
        }
    }

    // B. Update Password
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
                    $message = '<div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-4">Password Changed Successfully!</div>';
                }
            } else {
                $message = '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-4">New passwords do not match.</div>';
            }
        } else {
            $message = '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-4">Current password is incorrect.</div>';
        }
    }

    // C. Update Social Links
    if (isset($_POST['update_social'])) {
        $facebook = $_POST['facebook'];
        $twitter = $_POST['twitter'];
        $linkedin = $_POST['linkedin'];
        
        $stmt = $conn->prepare("UPDATE users SET facebook=?, twitter=?, linkedin=? WHERE id=?");
        $stmt->bind_param("sssi", $facebook, $twitter, $linkedin, $user_id);
        
        if ($stmt->execute()) {
             $message = '<div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-4">Social Links Updated!</div>';
        }
    }
}

// 3. Fetch User Data
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();

// Fix avatar path for Admin view (needs ../)
$user_avatar = !empty($current_user['avatar']) ? "../" . $current_user['avatar'] : "../assets/images/avatars/placeholder.png";

// Determine Display Name
$full_name = trim($current_user['first_name'] . ' ' . $current_user['last_name']);
if(empty($full_name)) $full_name = $current_user['username'];

// Count Created Courses (Since this is Admin)
$course_count = $conn->query("SELECT COUNT(*) FROM courses WHERE 1")->fetch_row()[0];
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Manage Profile - Courseplus Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <!-- Night Mode Custom CSS -->
    <style>
        /* Base Backgrounds and Text */
        html.night-mode body, 
        html.night-mode .bg-white, 
        html.night-mode .main_content {
            background-color: #1f2937 !important; /* Dark Blue-Grey */
            color: #f3f4f6 !important; /* Light Text */
        }

        /* Form Inputs (Text, Select, Textarea) */
        html.night-mode input, 
        html.night-mode select, 
        html.night-mode textarea {
            background-color: #111827 !important; /* Very Dark Blue */
            color: #ffffff !important;
            border-color: #374151 !important; /* Dark Grey Border */
        }

        /* Cards and Containers */
        html.night-mode .shadow, 
        html.night-mode .rounded-md {
            box-shadow: none !important;
            border: 1px solid #374151 !important; /* Add border to replace shadow in dark mode */
        }

        /* Section Backgrounds (like SEO box) */
        html.night-mode .bg-gray-50, 
        html.night-mode .hover\:bg-gray-50:hover {
            background-color: #111827 !important;
            border-color: #374151 !important;
        }

        /* Text Colors */
        html.night-mode .text-gray-500, 
        html.night-mode .text-gray-600, 
        html.night-mode label {
            color: #9ca3af !important; /* Light Grey for labels */
        }
        
        /* Heading Colors */
        html.night-mode h3, 
        html.night-mode h4 {
            color: #ffffff !important;
        }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <!-- 1. Header Include -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
 
            <div class="absolute bg-gradient-to-l from-blue-400 h-52 left-0 to-blue-500 top-0 via-blue-400 w-full"> </div>
            
            <div class="py-6 z-10 relative">

                <div class="container mx-auto mt-10">

                    <div class="xl:flex xl:space-x-10">

                        <!-- Left Column: User Card -->
                        <div class="xl:w-1/3">

                            <div class="bg-white shadow-md rounded-xl p-4">
                                <div class="h-28 w-28 mt-3 mx-auto relative rounded-full overflow-hidden border-4 border-white shadow-lg">
                                    <img src="<?php echo htmlspecialchars($user_avatar); ?>" alt="" class="h-full w-full inset-0 object-cover rounded-full">
                                </div>
                                <div class="text-center p-4"> 
                                    <h2 class="text-xl font-semibold"> <?php echo htmlspecialchars($full_name); ?></h2>
                                    <h6 class="text-sm font-medium text-gray-600"> <?php echo htmlspecialchars($current_user['email']); ?></h6>
                                </div>
                                
                                <div class="font-medium mt-2 border-t pt-4"> 
                                    <div class="flex items-center py-2 space-x-3">
                                        <div class="flex flex-1">   
                                            <ion-icon name="map-outline" class="text-xl mr-3"></ion-icon>
                                            Location
                                        </div> 
                                        <div class="text-black"> <?php echo !empty($current_user['location']) ? htmlspecialchars($current_user['location']) : 'Not set'; ?>  </div> 
                                    </div>
                                    <div class="flex items-center py-2 space-x-3">
                                        <div class="flex flex-1">   
                                            <ion-icon name="play-circle-outline" class="text-xl mr-3"></ion-icon>
                                            Courses Created
                                        </div> 
                                        <div class="text-black">  <?php echo $course_count; ?>  </div> 
                                    </div>
                                    <div class="flex items-center py-2 space-x-3">
                                        <div class="flex flex-1">   
                                            <ion-icon name="calendar-outline" class="text-xl mr-3"></ion-icon>
                                            Joined
                                        </div> 
                                        <div class="text-black">  <?php echo date("M Y", strtotime($current_user['created_at'])); ?> </div> 
                                    </div>
                                </div>
                            </div>

                            <div class="bg-white shadow-md rounded-xl py-2 divide-y divide-gray-100 mt-6">
                                <a href="setting.php" class="flex space-x-2 px-4 py-3 hover:bg-gray-50 "> 
                                    <div class="flex justify-center items-center bg-blue-500 rounded-full w-10 h-10 text-white text-xl"> <i class="icon-feather-settings"></i></div>
                                    <div class="flex-1 pl-1">
                                        <div class="text-black">Setting</div>
                                        <div class="text-sm mt-1.5 leading-5 text-gray-500"> Manage your account</div>
                                    </div>
                                    <i class="icon-feather-chevron-right text-2xl transform translate-x-0.5 text-gray-400"></i>
                                </a> 
                            </div>

                        </div>

                        <!-- Right Column: Edit Forms -->
                        <div class="flex-1 bg-white shadow-md rounded-xl xl:mt-0 mt-10">

                            <div class="border-b items-end justify-between mb-6 sm:flex">
                                <div class="flex-1 mb-3 md:mb-0 p-5 pb-0">
                                    <div class="font-semibold text-lg"> General Setting </div>
                                    <nav class="cd-secondary-nav md:m-0 nav-small">
                                        <ul uk-switcher="connect: #settings_tab; animation: uk-animation-fade">
                                            <li><a href="#" class="lg:px-2">General </a></li>
                                            <li><a href="#" class="lg:px-2"> Password </a></li>
                                            <li><a href="#" class="lg:px-2"> Social links </a></li>
                                        </ul>
                                    </nav> 
                                </div>
                            </div>

                            <!-- Tabs Content -->
                            <div class="p-6 pt-0">
                                <?php echo $message; ?>
                                
                                <ul class="uk-switcher" id="settings_tab">
                                    
                                    <!-- Tab 1: General -->
                                    <li>
                                        <form method="POST" enctype="multipart/form-data">
                                            <div class="grid grid-cols-2 gap-3">
                                                <div>
                                                    <label for="first-name"> First name</label>
                                                    <input type="text" name="first_name" value="<?php echo htmlspecialchars($current_user['first_name']); ?>" class="shadow-none with-border">
                                                </div>
                                                <div>
                                                    <label for="last-name"> Last name</label>
                                                    <input type="text" name="last_name" value="<?php echo htmlspecialchars($current_user['last_name']); ?>" class="shadow-none with-border">
                                                </div>
                                                <div class="col-span-2">
                                                    <label for="email"> Email <span class="text-red-600">*</span></label>
                                                    <input type="text" name="email" value="<?php echo htmlspecialchars($current_user['email']); ?>" class="shadow-none with-border">
                                                </div>
                                                <div class="col-span-2">
                                                    <label for="about">Bio / About me</label>  
                                                    <textarea name="bio" rows="3" class="with-border"><?php echo htmlspecialchars($current_user['bio']); ?></textarea>
                                                </div> 
                                                <div class="col-span-2">
                                                    <label> Location</label>
                                                    <input type="text" name="location" value="<?php echo htmlspecialchars($current_user['location']); ?>" class="shadow-none with-border">
                                                </div>
                                                
                                                <div class="col-span-2">
                                                    <label class="font-medium">Profile Photo </label>
                                                    <input type="file" name="avatar" class="border font-medium px-3 py-1.5 rounded-md w-full">
                                                </div>

                                                <div class="col-span-2 mt-4">
                                                    <button type="submit" name="update_profile" class="bg-blue-600 text-white px-6 py-2 rounded-md font-medium">Save Changes</button>
                                                </div>
                                            </div>
                                        </form>
                                    </li>

                                    <!-- Tab 2: Password -->
                                    <li>
                                        <form method="POST">
                                            <div class="space-y-4">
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
                                    </li>

                                    <!-- Tab 3: Social Links -->
                                    <li>
                                        <form method="POST">
                                            <div class="grid grid-cols-1 gap-3">
                                                <div>
                                                    <label> Facebook </label>
                                                    <input type="text" name="facebook" value="<?php echo htmlspecialchars($current_user['facebook'] ?? ''); ?>" class="shadow-none with-border">
                                                </div>
                                                <div>
                                                    <label> Twitter </label>
                                                    <input type="text" name="twitter" value="<?php echo htmlspecialchars($current_user['twitter'] ?? ''); ?>" class="shadow-none with-border">
                                                </div>
                                                <div>
                                                    <label> LinkedIn </label>
                                                    <input type="text" name="linkedin" value="<?php echo htmlspecialchars($current_user['linkedin'] ?? ''); ?>" class="shadow-none with-border">
                                                </div>
                                                <div class="mt-4">
                                                    <button type="submit" name="update_social" class="bg-blue-600 text-white px-6 py-2 rounded-md font-medium">Save Socials</button>
                                                </div>
                                            </div>
                                        </form>
                                    </li>

                                </ul>
                            </div>

                        </div>
                    </div>

                </div>
            </div>
           
           
            <!-- 2. Footer Content Include -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- 3. Sidebar Include -->
        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- 4. Footer Scripts Include -->
    <?php include 'includes/footer.php'; ?>
</body>
</html>