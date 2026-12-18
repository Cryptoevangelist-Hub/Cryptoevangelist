<?php
session_start();
require_once 'db.php';

// 1. SECURITY CHECK
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'Student'; // Default to Student if not set

// 2. FETCH USER DATA (For Avatar/Name)
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();
// Note: In root folder, assets are "assets/..."
$user_avatar = !empty($current_user['avatar']) ? $current_user['avatar'] : "assets/images/avatars/placeholder.png";

// 3. HANDLE ACTIONS
// Mark all as read on page load
$conn->query("UPDATE notifications SET is_read = 1 WHERE user_id = $user_id AND is_read = 0");

// Delete specific notification
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    $del_stmt = $conn->prepare("DELETE FROM notifications WHERE id = ? AND user_id = ?");
    $del_stmt->bind_param("ii", $del_id, $user_id);
    $del_stmt->execute();
    header("Location: notifications.php"); // Refresh to clear URL
    exit;
}

// Delete All
if (isset($_GET['action']) && $_GET['action'] == 'clear_all') {
    $conn->query("DELETE FROM notifications WHERE user_id = $user_id");
    header("Location: notifications.php");
    exit;
}

// 4. FETCH NOTIFICATIONS
$sql = "SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Notifications - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- Night Mode & Sidebar Fixes -->
    <style>
        /* Base Dark Mode */
        html.night-mode body, 
        html.night-mode .bg-white, 
        html.night-mode .main_content {
            background-color: #1f2937 !important; /* Dark Blue-Grey */
            color: #f3f4f6 !important;
        }
        /* Sidebar Fixes */
        html.night-mode .sidebar,
        html.night-mode .sidebar_inner {
            background-color: #1f2937 !important;
            border-right: 1px solid #374151 !important;
        }
        html.night-mode .sidebar a { color: #9ca3af !important; }
        html.night-mode .sidebar a:hover, html.night-mode .sidebar li.active a {
            background-color: #374151 !important; color: #fff !important;
        }
        /* Notification Items */
        html.night-mode .hover\:bg-gray-50:hover {
            background-color: #111827 !important;
        }
        html.night-mode .text-gray-500, html.night-mode .text-gray-800 {
            color: #d1d5db !important;
        }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle">

        <!-- ============================================================== -->
        <!-- HEADER LOGIC: Display correct header based on Role -->
        <!-- ============================================================== -->
        <?php if($user_role == 'Admin' || $user_role == 'Instructor'): ?>
            
            <!-- ADMIN HEADER (Hardcoded here to ensure links point to admin/ folder) -->
            <header uk-sticky> 
                <div class="header_inner">
                    <div class="left-side">
                        <div id="logo">
                            <a href="admin/dashboard.php"><img src="assets/images/logo.png" alt=""></a>
                        </div>
                        <div class="triger" uk-toggle="target: #wrapper ; cls: is-active"> </div>
                    </div>
                    <div class="right-side">
                        <!-- Messages -->
                        <a href="admin/messages.php" class="header_widgets"><ion-icon name="mail-outline" class="is-icon"></ion-icon></a>
                        <!-- Profile -->
                        <a href="#" class="flex items-center space-x-2">
                            <img src="<?php echo htmlspecialchars($user_avatar); ?>" class="header_widgets_avatar mr-3" alt=""> 
                            <span class="sm:inline hidden"> Admin </span>
                        </a>
                        <div uk-drop="mode: click;offset:5" class="header_dropdown profile_dropdown">
                            <ul>   
                                <li><a href="admin/dashboard.php"> Dashboard </a></li>
                                <li><a href="admin/setting.php"> Settings </a></li>
                                <li><a href="#" id="night-mode" class="btn-night-mode"> Night mode <span class="btn-night-mode-switch"><span class="uk-switch-button"></span></span></a></li>
                                <li><a href="logout.php"> Log Out </a></li>
                            </ul>
                        </div> 
                    </div>
                </div>
            </header>

        <?php else: ?>
            <!-- STUDENT HEADER (Include standard file) -->
            <?php include 'includes/header.php'; ?>
        <?php endif; ?>


        <!-- ============================================================== -->
        <!-- MAIN CONTENT -->
        <!-- ============================================================== -->
        <div class="main_content">
            <div class="container">

                <!-- Page Header -->
                <div class="flex justify-between items-center mb-6">
                    <div>
                        <h3 class="text-2xl font-semibold"> Notifications </h3>
                        <p class="text-sm text-gray-500 mt-1"> 
                            Viewing as <?php echo htmlspecialchars($user_role); ?> 
                        </p>
                    </div>
                    
                    <div class="flex space-x-4">
                        <span class="text-blue-600 text-sm font-medium self-center bg-blue-50 px-3 py-1 rounded-full"> All marked as read </span>
                        
                        <?php if($result->num_rows > 0): ?>
                        <a href="?action=clear_all" onclick="return confirm('Clear all notifications?');" class="text-red-500 text-sm hover:bg-red-50 px-3 py-1 rounded-md transition flex items-center">
                            <ion-icon name="trash-outline" class="mr-1"></ion-icon> Clear All
                        </a>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Notifications List -->
                <div class="bg-white rounded-md shadow divide-y">
                    
                    <?php if ($result->num_rows > 0): ?>
                        <?php while($row = $result->fetch_assoc()): 
                            // Determine Icon based on context (simple logic)
                            $icon = 'notifications';
                            $color = 'text-blue-600 bg-blue-100';
                            
                            if (stripos($row['message'], 'welcome') !== false) { $icon = 'hand-left'; $color = 'text-green-600 bg-green-100'; }
                            if (stripos($row['message'], 'warning') !== false) { $icon = 'alert'; $color = 'text-red-600 bg-red-100'; }
                            if (stripos($row['message'], 'course') !== false) { $icon = 'book'; $color = 'text-purple-600 bg-purple-100'; }
                        ?>
                        <div class="flex items-start space-x-4 p-5 hover:bg-gray-50 transition relative group">
                            
                            <!-- Icon -->
                            <div class="w-10 h-10 rounded-full flex-shrink-0 flex items-center justify-center <?php echo $color; ?> text-xl">
                                <ion-icon name="<?php echo $icon; ?>"></ion-icon>
                            </div>
                            
                            <!-- Content -->
                            <div class="flex-1 min-w-0">
                                <a href="<?php echo htmlspecialchars($row['url']); ?>" class="font-semibold text-base block text-gray-800 hover:text-blue-600 transition"> 
                                    <?php echo htmlspecialchars($row['title']); ?> 
                                </a>
                                <p class="text-sm text-gray-500 mt-1 leading-6"> 
                                    <?php echo htmlspecialchars($row['message']); ?> 
                                </p>
                                <span class="text-xs text-gray-400 mt-2 block flex items-center"> 
                                    <ion-icon name="time-outline" class="mr-1"></ion-icon>
                                    <?php echo date("F j, Y, g:i a", strtotime($row['created_at'])); ?> 
                                </span>
                            </div>

                            <!-- Actions (Hover to show) -->
                            <div class="opacity-0 group-hover:opacity-100 transition absolute right-4 top-4">
                                <a href="?delete_id=<?php echo $row['id']; ?>" class="p-2 text-gray-400 hover:text-red-500 rounded-full hover:bg-red-50" title="Delete">
                                    <ion-icon name="close-outline" class="text-xl"></ion-icon>
                                </a>
                            </div>

                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <!-- Empty State -->
                        <div class="p-16 text-center text-gray-500">
                            <div class="mb-4 text-5xl opacity-20">
                                <ion-icon name="notifications-off-outline"></ion-icon>
                            </div>
                            <h4 class="text-lg font-semibold text-gray-700">No notifications yet</h4>
                            <p class="mt-2">We'll let you know when something important happens.</p>
                        </div>
                    <?php endif; ?>

                </div>

            </div>
            
            <!-- Footer -->
            <?php include 'includes/footer_content.php'; ?>

        </div>


        <!-- ============================================================== -->
        <!-- SIDEBAR LOGIC: Display correct sidebar based on Role -->
        <!-- ============================================================== -->
        <?php if($user_role == 'Admin' || $user_role == 'Instructor'): ?>
            
            <!-- ADMIN SIDEBAR (Custom Links for Root Access) -->
            <div class="sidebar">
                <div class="sidebar_inner" data-simplebar>
                    <ul>
                        <li><a href="admin/dashboard.php"><ion-icon name="home-outline" class="side-icon"></ion-icon><span> Dashboard </span></a></li>
                        <li><a href="admin/courses.php"><ion-icon name="play-circle-outline" class="side-icon"></ion-icon><span> Courses </span></a></li>
                        <li><a href="admin/books.php"><ion-icon name="book-outline" class="side-icon"></ion-icon><span> Books </span></a></li>
                        <li><a href="admin/messages.php"><ion-icon name="chatbox-ellipses-outline" class="side-icon"></ion-icon><span> Message</span></a></li>
                        <li><a href="admin/students.php"><ion-icon name="people-outline" class="side-icon"></ion-icon><span> Users </span></a></li>
                        <li><a href="admin/articles.php"><ion-icon name="newspaper-outline" class="side-icon"></ion-icon><span> News/Articles </span></a></li>
                        <li><a href="admin/setting.php"><ion-icon name="settings-outline" class="side-icon"></ion-icon><span> Setting</span></a></li>
                    </ul>
                    <ul class="side_links" data-sub-title="">
                        <li><a href="logout.php"><ion-icon name="log-out-outline" class="side-icon"></ion-icon><span> Logout </span></a></li>
                    </ul>
                </div>
                <div class="side_overly" uk-toggle="target: #wrapper ; cls: is-collapse is-active"></div>
            </div>

        <?php else: ?>
            <!-- STUDENT SIDEBAR (Standard Include) -->
            <?php include 'includes/sidebar.php'; ?>
        <?php endif; ?>

    </div>

    <!-- Scripts Footer -->
    <?php include 'includes/footer.php'; ?>
 
</body>
</html>