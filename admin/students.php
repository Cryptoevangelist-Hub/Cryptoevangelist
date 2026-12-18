<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';
require_once '../includes/send_mail.php';

// HELPER: Time Ago 
function time_elapsed_string($datetime, $full = false) {
    if (empty($datetime) || $datetime == '0000-00-00 00:00:00') return 'Never';
    
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);

    // If more than 7 days, return actual date
    if ($diff->days > 7) {
        return date("M d, Y", strtotime($datetime));
    }

    $weeks = (int) floor($diff->d / 7);
    $parts = array(
        'y' => $diff->y,
        'm' => $diff->m,
        'w' => $weeks,
        'd' => $diff->d - ($weeks * 7),
        'h' => $diff->h,
        'i' => $diff->i,
        's' => $diff->s,
    );

    $labels = array(
        'y' => 'year', 'm' => 'month', 'w' => 'week',
        'd' => 'day', 'h' => 'hour', 'i' => 'minute', 's' => 'second',
    );

    $string = array();
    foreach ($labels as $k => $v) {
        if ($parts[$k] > 0) {
            $string[$k] = $parts[$k] . ' ' . $v . ($parts[$k] > 1 ? 's' : '');
        }
    }

    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'Just now';
}

$current_admin_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$is_admin = ($user_role === 'Admin');
$message = "";

// ---------------------------------------------------------
// 0. SMART EXPORT HANDLER (Enhanced for Newsletter Sync)
// ---------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] == 'csv' && $is_admin) {
    
    $ex_where = "role = 'Student' AND status = 'Active'"; // Only export active students
    $filename_suffix = "all_active";

    // 1. Filter by Date Range
    if (isset($_GET['range'])) {
        if ($_GET['range'] == 'weekly') {
            $seven_days_ago = date('Y-m-d 00:00:00', strtotime('-7 days'));
            $ex_where .= " AND created_at >= '$seven_days_ago'";
            $filename_suffix = "weekly_batch";
        } elseif ($_GET['range'] == 'custom' && !empty($_GET['start']) && !empty($_GET['end'])) {
            $start = $conn->real_escape_string($_GET['start']);
            $end = $conn->real_escape_string($_GET['end']);
            $ex_where .= " AND created_at BETWEEN '$start 00:00:00' AND '$end 23:59:59'";
            $filename_suffix = "custom_range_" . $start . "_to_" . $end;
        }
    }

    // Set Headers for CSV Download
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="newsletter_sync_' . $filename_suffix . '_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    
    // SMART HEADERS (Formatted for easy import into Beehiiv/Mailchimp/WhatsApp tools)
    fputcsv($output, array('Email', 'WhatsApp Number', 'First Name', 'Last Name', 'Signup Date', 'Acquisition Source', 'Location Detail'));
    
    $ex_sql = "SELECT email, phone_number, first_name, last_name, created_at, acquisition_source, acquisition_detail 
               FROM users WHERE $ex_where ORDER BY created_at DESC";
    $ex_res = $conn->query($ex_sql);
    
    while ($row = $ex_res->fetch_assoc()) {
        fputcsv($output, array(
            $row['email'], 
            $row['phone_number'], // <-- Added WhatsApp Number
            $row['first_name'], 
            $row['last_name'], 
            date("Y-m-d", strtotime($row['created_at'])), 
            $row['acquisition_source'] ?: 'Direct', 
            $row['acquisition_detail'] ?: 'General'
        ));
    }
    fclose($output);
    exit;
}

// 1. HANDLE ACTIONS (POST)
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // A. BULK ACTIONS
    if (isset($_POST['bulk_action']) && !empty($_POST['selected_users'])) {
        $action = $_POST['bulk_action'];
        $ids = array_map('intval', $_POST['selected_users']);
        $id_list = implode(',', $ids);

        // SECURITY: Only Admin can suspend or delete
        if ($action == 'suspend' && $is_admin) {
            $conn->query("UPDATE users SET status = 'Suspended' WHERE id IN ($id_list) AND role = 'Student'");
            $message = "<div class='bg-yellow-100 text-yellow-700 p-4 mb-4 rounded'>Selected users suspended.</div>";
        } elseif ($action == 'activate' && $is_admin) {
            $conn->query("UPDATE users SET status = 'Active' WHERE id IN ($id_list)");
            $message = "<div class='bg-green-100 text-green-700 p-4 mb-4 rounded'>Selected users activated.</div>";
        } elseif ($action == 'delete' && $is_admin) {
            $conn->query("DELETE FROM users WHERE id IN ($id_list) AND role = 'Student'");
            $message = "<div class='bg-red-100 text-red-700 p-4 mb-4 rounded'>Selected users deleted.</div>";
        } else {
            $message = "<div class='bg-red-100 text-red-700 p-4 mb-4 rounded'>Access Denied: You do not have permission for this action.</div>";
        }
    }
    
    // B1. MANUAL COURSE ENROLLMENT (Works for both Free & Paid Courses)
    if (isset($_POST['manual_enroll'])) {
        if (!$is_admin) {
            $message = "<div class='bg-red-100 text-red-700 p-4 mb-4 rounded'>Access Denied: Only Admins can grant course access.</div>";
        } else {
            $uid = intval($_POST['user_id'] ?? 0);
            $cid = intval($_POST['course_id'] ?? 0);

            if ($uid > 0 && $cid > 0) {
                $c_st = $conn->prepare("SELECT title FROM courses WHERE id = ? LIMIT 1");
                $c_st->bind_param("i", $cid);
                $c_st->execute();
                $c_row = $c_st->get_result()->fetch_assoc();
                $c_st->close();

                if ($c_row) {
                    $chk = $conn->prepare("SELECT id FROM enrollments WHERE user_id = ? AND course_id = ? LIMIT 1");
                    $chk->bind_param("ii", $uid, $cid);
                    $chk->execute();
                    $already = $chk->get_result()->num_rows > 0;
                    $chk->close();

                    if (!$already) {
                        $ins = $conn->prepare("INSERT INTO enrollments (user_id, course_id, enrolled_at) VALUES (?, ?, NOW())");
                        $ins->bind_param("ii", $uid, $cid);
                        $ins->execute();
                        $ins->close();

                        // In-app notification
                        $n_msg = "You have been granted access to: " . $c_row['title'];
                        $n_url = "course-watch?id=" . $cid;
                        $n_st = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, 'Course Access Granted', ?, ?, NOW())");
                        $n_st->bind_param("iss", $uid, $n_msg, $n_url);
                        $n_st->execute();
                        $n_st->close();

                        // Send Enrollment Email
                        if (function_exists('send_course_enrollment_email')) {
                            send_course_enrollment_email($conn, $uid, $cid, null);
                        }

                        $message = "<div class='bg-green-100 text-green-700 p-4 mb-4 rounded'>Course access granted for <strong>" . htmlspecialchars($c_row['title']) . "</strong>!</div>";
                    } else {
                        $message = "<div class='bg-yellow-100 text-yellow-700 p-4 mb-4 rounded'>User is already enrolled in this course.</div>";
                    }
                }
            }
        }
    }

    // B2. REVOKE COURSE ACCESS (Removes Enrollment & Syncs Paid Orders)
    if (isset($_POST['revoke_course_access'])) {
        if (!$is_admin) {
            $message = "<div class='bg-red-100 text-red-700 p-4 mb-4 rounded'>Access Denied: Only Admins can revoke course access.</div>";
        } else {
            $uid = intval($_POST['user_id'] ?? 0);
            $cid = intval($_POST['course_id'] ?? 0);

            if ($uid > 0 && $cid > 0) {
                $del = $conn->prepare("DELETE FROM enrollments WHERE user_id = ? AND course_id = ?");
                $del->bind_param("ii", $uid, $cid);
                $del->execute();
                $del->close();

                // Sync orders table if the access came from a paid order
                $up_ord = $conn->prepare("UPDATE orders SET delivery_status = 'Revoked', updated_at = NOW() WHERE user_id = ? AND item_type = 'course' AND item_id = ? AND delivery_status = 'Delivered'");
                $up_ord->bind_param("ii", $uid, $cid);
                $up_ord->execute();
                $up_ord->close();

                $message = "<div class='bg-yellow-100 text-yellow-800 p-4 mb-4 rounded'>Course access revoked successfully.</div>";
            }
        }
    }

    // C. UPDATE ROLE / STATUS
    if (isset($_POST['update_user_settings'])) {
        // SECURITY: Block non-admins from changing roles or status
        if (!$is_admin) {
            $message = "<div class='bg-red-100 text-red-700 p-4 mb-4 rounded'>Access Denied: Instructors cannot modify account settings.</div>";
        } else {
            $uid = intval($_POST['user_id']);
            $new_role = $_POST['role'];
            $new_status = $_POST['status'];
            $verified = isset($_POST['verify_email']) ? date("Y-m-d H:i:s") : NULL;

            if ($uid != $current_admin_id) {
                $stmt = $conn->prepare("UPDATE users SET role=?, status=?, email_verified_at=? WHERE id=?");
                $stmt->bind_param("sssi", $new_role, $new_status, $verified, $uid);
                $stmt->execute();
                $message = "<div class='bg-green-100 text-green-700 p-4 mb-4 rounded'>User settings updated.</div>";
            }
        }
    }
    
    // D. MANUAL GAMIFICATION (Reputation / Badge)
    if (isset($_POST['update_gamification'])) {
        $uid = intval($_POST['user_id']);
        
        // 1. Update Reputation
        if (!empty($_POST['add_rep'])) {
            $points = intval($_POST['add_rep']);
            $conn->query("UPDATE users SET reputation = reputation + $points WHERE id = $uid");
            $message = "<div class='bg-green-100 text-green-700 p-4 mb-4 rounded'>Added $points reputation points.</div>";
        }

        // 2. Grant Badge
        if (!empty($_POST['grant_badge_id'])) {
            $bid = intval($_POST['grant_badge_id']);
            $conn->query("INSERT IGNORE INTO user_badges (user_id, badge_id, awarded_at) VALUES ($uid, $bid, NOW())");
            
            // Notify User
            $b_name = $conn->query("SELECT name FROM badges WHERE id=$bid")->fetch_row()[0];
            $n_msg = "You have been awarded the '$b_name' badge by an admin!";
            $conn->query("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES ($uid, 'Badge Awarded', \"$n_msg\", 'profile.php', NOW())");
            
            $message = "<div class='bg-blue-100 text-blue-700 p-4 mb-4 rounded'>Badge granted successfully.</div>";
        }
    }
	// E. MANUAL PATH ENROLLMENT (Phase 4)
    if (isset($_POST['manual_path_enroll'])) {
        $uid = intval($_POST['user_id']);
        $pid = intval($_POST['path_id']);

        if ($pid > 0 && $uid > 0) {
            // Check global setting
            $setting_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'allow_multiple_paths'");
            $allow_multi = ($setting_res && $setting_res->num_rows > 0) ? $setting_res->fetch_assoc()['setting_value'] : '0';

            // If Strict Mode is ON, pause other paths first
            if ($allow_multi == '0') {
                $conn->query("UPDATE user_learning_paths SET status = 'Paused' WHERE user_id = $uid");
            }
            
            // Assign the path
            $conn->query("INSERT INTO user_learning_paths (user_id, path_id, status, enrolled_at, last_accessed) 
                          VALUES ($uid, $pid, 'Active', NOW(), NOW()) 
                          ON DUPLICATE KEY UPDATE status = 'Active', last_accessed = NOW()");
                          
            // Update legacy column
            $conn->query("UPDATE users SET assigned_learning_path_id = $pid WHERE id = $uid");

            $message = "<div class='bg-blue-100 text-blue-700 p-4 mb-4 rounded'>User manually assigned to learning path successfully!</div>";
        }
    }
	
	// --- ASSIGN COURSE TO INSTRUCTOR ---
    if (isset($_POST['assign_instructor'])) {
        $uid = intval($_POST['user_id']);
        $cid = intval($_POST['course_id']);
        
        // Fetch the exact username of this instructor
        $inst_res = $conn->query("SELECT username FROM users WHERE id = $uid AND role IN ('Instructor', 'Admin')");
        
        if ($inst_res && $inst_res->num_rows > 0) {
            $inst_username = $conn->real_escape_string($inst_res->fetch_assoc()['username']);
            
            // Assign them as the owner of the course
            $conn->query("UPDATE courses SET instructor_name = '$inst_username' WHERE id = $cid");
            
            $message = "<div class='bg-purple-100 text-purple-700 p-4 mb-4 rounded-xl font-bold border border-purple-200 flex items-center gap-2'><ion-icon name='briefcase' class='text-xl'></ion-icon> Instructor successfully assigned to teach the course!</div>";
        } else {
            $message = "<div class='bg-red-100 text-red-700 p-4 mb-4 rounded-xl font-bold'>Error: User is not an Instructor.</div>";
        }
    }
    // -----------------------------------
}

// ---------------------------------------------------------
// 2. HANDLE ACTIONS (GET) - IMPERSONATION & DELETE
// ---------------------------------------------------------
if (isset($_GET['impersonate']) && $is_admin) {
    $target_id = intval($_GET['impersonate']);
    
    // Fetch Target
    $t_res = $conn->query("SELECT * FROM users WHERE id = $target_id");
    if ($t_res->num_rows > 0) {
        $target = $t_res->fetch_assoc();
        
        // Save Admin Session for later restoration (Optional advanced feature)
        // For now, simple switch:
        session_regenerate_id(true);
        $_SESSION['user_id'] = $target['id'];
        $_SESSION['username'] = $target['username'];
        $_SESSION['role'] = $target['role'];
        $_SESSION['avatar'] = $target['avatar'];
        
        header("Location: ../student-dashboard.php");
        exit;
    }
}

if (isset($_GET['delete_id']) && $is_admin) {
    $did = intval($_GET['delete_id']);
    if ($did != $current_admin_id) {
        $conn->query("DELETE FROM users WHERE id = $did");
        $message = "<div class='bg-red-100 text-red-700 p-4 mb-4 rounded'>User deleted permanently.</div>";
    }
}

// ---------------------------------------------------------
// 3. FILTER & SEARCH LOGIC
// ---------------------------------------------------------
$where_sql = "1=1";
$search_q = isset($_GET['q']) ? trim($_GET['q']) : '';
$filter_role = isset($_GET['role']) ? $_GET['role'] : 'all';

if (!empty($search_q)) {
    $safe_q = $conn->real_escape_string($search_q);
    $where_sql .= " AND (username LIKE '%$safe_q%' OR email LIKE '%$safe_q%')";
}
if ($filter_role != 'all') {
    $safe_role = $conn->real_escape_string($filter_role);
    $where_sql .= " AND role = '$safe_role'";
}

// ---------------------------------------------------------
// 4. PAGINATION (Clamped & Ellipsis-ready)
// ---------------------------------------------------------
$limit = 12;
$page  = max(1, isset($_GET['page']) ? (int)$_GET['page'] : 1);

$total_rows  = (int)$conn->query("SELECT COUNT(*) FROM users WHERE $where_sql")->fetch_row()[0];
$total_pages = max(1, (int)ceil($total_rows / $limit));
if ($page > $total_pages) { $page = $total_pages; }

$offset    = ($page - 1) * $limit;
$show_from = $total_rows > 0 ? $offset + 1 : 0;
$show_to   = $total_rows > 0 ? min($offset + $limit, $total_rows) : 0;

$result = $conn->query("SELECT * FROM users WHERE $where_sql ORDER BY created_at DESC LIMIT $offset, $limit");

// Fetch Courses (with price) & Dynamic Currency for Manual Enrollment Dropdown
$all_courses = $conn->query("SELECT id, title, price FROM courses ORDER BY title ASC");
$sym_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
$currency_symbol = $sym_res ? ($sym_res->fetch_assoc()['setting_value'] ?? '₦') : '₦';

// Fetch Paths for Manual Enrollment Dropdown
$all_paths = $conn->query("SELECT id, title FROM learning_paths WHERE is_active = 1 ORDER BY title ASC");

// Fetch Badges for Dropdown
$all_badges = $conn->query("SELECT id, name FROM badges ORDER BY name ASC");
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>User Manager - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        .user-card-cover {
    height: 80px;
    background: linear-gradient(135deg, #2563eb, #7c3aed); /* Vibrant Blue-Purple */
    width: 100%;
    position: relative;
    border-radius: 6px 6px 0 0; /* Smooth top corners */
}
        .user-avatar-large {
    width: 70px; 
    height: 70px; 
    border: 4px solid white; 
    margin-top: -35px; /* Pulls it up halfway into the cover */
    object-fit: cover;
    background-color: white; /* Ensures transparent PNGs look good */
    position: relative; /* Keeps it above the cover */
    z-index: 10;
}
        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode .user-avatar-large { border-color: #1f2937; }
        html.night-mode input, html.night-mode select { background-color: #111827 !important; border-color: #374151; color: white; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <!-- Header & Actions -->
                <div class="flex flex-col md:flex-row justify-between items-center mb-6 gap-4">
                    <div>
                        <h3 class="text-2xl font-bold"> User Manager </h3>
                        <p class="text-sm text-gray-500"> Total Users: <?php echo $total_rows; ?> </p>
                    </div>
                    
                    <form action="" method="GET" class="flex flex-wrap items-center gap-2">
                        <!-- Role Dropdown -->
                        <select name="role" class="border rounded-md px-3 py-2 text-sm bg-white" onchange="this.form.submit()">
                            <option value="all">All Roles</option>
                            <option value="Student" <?php if($filter_role=='Student') echo 'selected'; ?>>Students</option>
                            <option value="Instructor" <?php if($filter_role=='Instructor') echo 'selected'; ?>>Instructors</option>
                            <option value="Admin" <?php if($filter_role=='Admin') echo 'selected'; ?>>Admins</option>
                        </select>
                        
                        <!-- Search Box -->
                        <div class="relative">
                            <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" class="border rounded-md px-4 py-2 pl-9 text-sm w-48" placeholder="Search...">
                            <ion-icon name="search-outline" class="absolute left-3 top-3 text-gray-400"></ion-icon>
                        </div>

                        <!-- EXPORT BUTTON -->
                        <?php if($is_admin): ?>
						<button type="button" uk-toggle="target: #modal-export-options" class="bg-green-600 text-white px-4 py-2 rounded-md text-sm font-bold hover:bg-green-700 flex items-center gap-2 shadow-sm transition">
    <ion-icon name="cloud-download-outline" class="text-lg"></ion-icon> Export for Newsletter
</button>
						<?php endif; ?>
                    </form>
                    </div>

                <?php echo $message; ?>

                <?php $modals_html = ''; ?>
                <form method="POST" id="bulkForm">
                    
                    <!-- Bulk Actions Toolbar -->
                    <div class="flex items-center gap-3 mb-4 bg-gray-50 p-3 rounded border border-gray-200">
                        <input type="checkbox" id="selectAll" class="h-5 w-5 text-blue-600 rounded">
                        <select name="bulk_action" class="border rounded px-3 py-1 text-sm bg-white">
    <option value="">Bulk Actions...</option>
    <?php if($is_admin): ?>
        <option value="suspend">Suspend Selected</option>
        <option value="activate">Activate Selected</option>
        <option value="delete">Delete Selected</option>
    <?php endif; ?>
</select>
                        <button type="submit" class="bg-blue-600 text-white px-4 py-1 rounded text-sm hover:bg-blue-700">Apply</button>
                    </div>

                    <!-- User Grid -->
                    <div class="grid lg:grid-cols-4 md:grid-cols-3 sm:grid-cols-2 gap-5">
                        <?php if ($result->num_rows > 0): 
                            while($row = $result->fetch_assoc()): 
                                $uid = $row['id'];
                                
                                // Smart Avatar
                                $avatar = !empty($row['avatar']) ? $row['avatar'] : '../assets/images/avatars/placeholder.png';
                                if (!filter_var($avatar, FILTER_VALIDATE_URL) && strpos($avatar, '../') === false) {
                                    $avatar = "../" . $avatar;
                                }

                                $status_color = ($row['status'] == 'Suspended') ? 'bg-red-100 text-red-600' : 'bg-green-100 text-green-600';
                                $role_badge = ($row['role'] == 'Admin') ? 'text-red-500' : 'text-gray-500';
                        ?>
                        <div class="bg-white rounded-md shadow hover:shadow-lg transition overflow-hidden relative group">
                            <!-- Checkbox overlay -->
                            <div class="absolute top-2 left-2 z-10">
                                <input type="checkbox" name="selected_users[]" value="<?php echo $uid; ?>" class="user-checkbox h-5 w-5 rounded border-gray-300">
                            </div>

                            <div class="user-card-cover"></div>
                            <div class="px-4 pb-4 text-center">
                                <img src="<?php echo htmlspecialchars($avatar); ?>" class="rounded-full user-avatar-large shadow-sm mx-auto bg-white">
                                
                                <h4 class="font-bold mt-2 text-gray-800 truncate"><?php echo htmlspecialchars($row['username']); ?></h4>
                                <div class="flex justify-center items-center gap-2 mt-1">
                                    <span class="text-xs uppercase font-bold <?php echo $role_badge; ?>"><?php echo $row['role']; ?></span>
                                    <span class="text-[10px] px-2 py-0.5 rounded-full font-bold <?php echo $status_color; ?>"><?php echo $row['status']; ?></span>
                                </div>

                                <div class="mt-3 text-xs text-gray-500">
                                    Last Login: <?php echo time_elapsed_string($row['last_login']); ?>
                                </div>

                               <div class="mt-4 flex gap-2">
                                    <!-- 1. Manage Button -->
                                    <button type="button" class="flex-1 bg-gray-100 hover:bg-gray-200 text-gray-700 py-1.5 rounded text-xs font-bold" uk-toggle="target: #modal-user-<?php echo $uid; ?>">
                                        Manage
                                    </button>
                                    
                                    <!-- 2. Message Button (NEW) -->
                                    <a href="messages.php?chat_id=<?php echo $uid; ?>" class="bg-blue-50 hover:bg-blue-100 text-blue-600 px-3 py-1.5 rounded text-xs font-bold transition flex items-center gap-1">
                                        <ion-icon name="chatbubble-ellipses-outline"></ion-icon> Chat
                                    </a>

                                    <!-- 3. Login As User Button -->
                                    <?php if($is_admin && $uid != $current_admin_id): ?>
                                    <a href="?impersonate=<?php echo $uid; ?>" onclick="return confirm('Log in as this user?')" class="bg-purple-50 hover:bg-purple-100 text-purple-600 px-3 py-1.5 rounded text-xs font-bold transition flex items-center gap-1" title="Login As User">
                                        <ion-icon name="key-outline"></ion-icon> Login
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- MANAGEMENT MODAL (UPGRADED) -->
                        <?php ob_start(); ?>
                        <div id="modal-user-<?php echo $uid; ?>" uk-modal>
                            <div class="uk-modal-dialog rounded-lg shadow-2xl overflow-hidden">
                                <button class="uk-modal-close-default m-3 p-2 bg-gray-100 rounded-full hover:bg-gray-200 transition" type="button" uk-close></button>
                                
                                <!-- 1. HEADER: USER IDENTITY -->
                                <div class="bg-gray-50 border-b p-6 flex items-center gap-4">
                                    <img src="<?php echo htmlspecialchars($avatar); ?>" class="w-16 h-16 rounded-full object-cover border-2 border-white shadow-sm">
                                    <div>
                                        <h3 class="text-xl font-bold text-gray-900"><?php echo htmlspecialchars($row['username']); ?></h3>
                                        <p class="text-sm text-gray-500"><?php echo htmlspecialchars($row['email']); ?></p>
                                        
                                        <!-- Social Icons -->
                                        <div class="flex gap-2 mt-2 text-gray-400">
                                            <?php if(!empty($row['facebook'])): ?><a href="<?php echo htmlspecialchars($row['facebook']); ?>" target="_blank" class="hover:text-blue-600"><ion-icon name="logo-facebook"></ion-icon></a><?php endif; ?>
                                            <?php if(!empty($row['twitter'])): ?><a href="<?php echo htmlspecialchars($row['twitter']); ?>" target="_blank" class="hover:text-blue-400"><ion-icon name="logo-twitter"></ion-icon></a><?php endif; ?>
                                            <?php if(!empty($row['linkedin'])): ?><a href="<?php echo htmlspecialchars($row['linkedin']); ?>" target="_blank" class="hover:text-blue-700"><ion-icon name="logo-linkedin"></ion-icon></a><?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="uk-modal-body p-0">
                                    
                                    <!-- TAB NAVIGATION -->
                                    <ul class="flex items-center gap-6 px-6 pt-4 border-b border-gray-100 dark:border-gray-800 bg-white dark:bg-[#111318] sticky top-0 z-10" uk-switcher="connect: #user-tabs-<?php echo $uid; ?>; animation: uk-animation-fade">
                                        <li><a href="#" class="text-sm font-bold pb-3 border-b-2 border-transparent hover:text-blue-600 transition text-gray-700 dark:text-gray-300">Profile & Settings</a></li>
                                        <li><a href="#" class="text-sm font-bold pb-3 border-b-2 border-transparent hover:text-blue-600 transition flex items-center gap-1 text-gray-700 dark:text-gray-300"><ion-icon name="analytics"></ion-icon> CRM & History</a></li>
                                    </ul>

                                    <ul id="user-tabs-<?php echo $uid; ?>" class="uk-switcher">
                                        
                                        <!-- ======================================= -->
                                        <!-- TAB 1: EXISTING PROFILE & SETTINGS      -->
                                        <!-- ======================================= -->
                                        <li class="p-6 space-y-6 bg-white dark:bg-[#111318]">
                                            
                                            <!-- 2. QUICK STATS (Detailed Date) -->
                                            <div class="grid grid-cols-2 gap-4">
                                                <div class="bg-blue-50 dark:bg-blue-900/10 p-3 rounded-md text-center border border-blue-100 dark:border-blue-900/30">
                                                    <div class="text-2xl font-bold text-blue-700 dark:text-blue-400"><?php echo $row['reputation']; ?></div>
                                                    <div class="text-xs text-blue-600 dark:text-blue-500 font-bold uppercase tracking-wide">Reputation Score</div>
                                                </div>
                                                <div class="bg-gray-50 dark:bg-gray-800 p-3 rounded-md text-center border border-gray-100 dark:border-gray-700">
                                                    <div class="text-sm font-bold text-gray-800 dark:text-gray-200 mt-1"><?php echo date("d F, Y", strtotime($row['created_at'])); ?></div>
                                                    <div class="text-xs text-gray-500 font-bold uppercase tracking-wide">Date Joined</div>
                                                </div>
                                            </div>

                                            <!-- 3. ACCOUNT CONTROL FORM -->
                                            <?php if($is_admin): ?>
                                            <form method="POST" class="border-t border-gray-100 dark:border-gray-800 pt-6">
                                                <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                                                <h4 class="text-sm font-bold text-gray-900 dark:text-white uppercase mb-4 flex items-center">
                                                    <ion-icon name="settings-outline" class="mr-2"></ion-icon> Account Settings
                                                </h4>
                                                
                                                <div class="grid grid-cols-2 gap-5 mb-5">
                                                    <div>
                                                        <label class="text-xs font-bold text-gray-500 block mb-1">User Role</label>
                                                        <select name="role" class="border border-gray-300 dark:border-gray-700 bg-white dark:bg-[#0f1115] rounded p-2.5 w-full text-sm dark:text-white">
                                                            <option value="Student" <?php if($row['role']=='Student') echo 'selected'; ?>>Student</option>
                                                            <option value="Instructor" <?php if($row['role']=='Instructor') echo 'selected'; ?>>Instructor</option>
                                                            <option value="Admin" <?php if($row['role']=='Admin') echo 'selected'; ?>>Admin</option>
                                                        </select>
                                                    </div>
                                                    <div>
                                                        <label class="text-xs font-bold text-gray-500 block mb-1">Account Status</label>
                                                        <select name="status" class="border border-gray-300 dark:border-gray-700 bg-white dark:bg-[#0f1115] rounded p-2.5 w-full text-sm dark:text-white">
                                                            <option value="Active" <?php if($row['status']=='Active') echo 'selected'; ?>>Active</option>
                                                            <option value="Suspended" <?php if($row['status']=='Suspended') echo 'selected'; ?>>Suspended</option>
                                                        </select>
                                                    </div>
                                                </div>

                                                <button type="submit" name="update_user_settings" class="bg-blue-600 text-white w-full py-2.5 rounded-md text-sm font-bold hover:bg-blue-700 transition">
                                                    Save Changes
                                                </button>
                                            </form>
                                            <?php else: ?>
                                                <div class="border-t border-gray-100 dark:border-gray-800 pt-4">
                                                    <p class="text-xs text-gray-400 italic">Account status and roles can only be modified by a Super Admin.</p>
                                                </div>
                                            <?php endif; ?>

                                            <!-- 4. MANUAL ENROLLMENT & REVOKE ACCESS -->
                                            <?php if($is_admin): ?>
                                            <div class="border-t border-gray-100 dark:border-gray-800 pt-6">
                                                <h4 class="text-sm font-bold text-gray-900 dark:text-white uppercase mb-3 flex items-center">
                                                    <ion-icon name="gift-outline" class="mr-2 text-green-500"></ion-icon> Grant Course Access (Free &amp; Paid)
                                                </h4>
                                                <form method="POST" class="flex gap-2">
                                                    <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                                                    <select name="course_id" class="border border-gray-300 dark:border-gray-700 p-2.5 rounded w-full text-sm bg-white dark:bg-[#0f1115] dark:text-white" required>
                                                        <option value="">Select Course to Enroll...</option>
                                                        <?php 
                                                        $all_courses->data_seek(0);
                                                        while($c = $all_courses->fetch_assoc()): 
                                                            $c_price_lbl = ((float)($c['price'] ?? 0) > 0) ? $currency_symbol . number_format((float)$c['price'], 2) : 'Free';
                                                        ?>
                                                            <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['title']) . ' (' . htmlspecialchars($c_price_lbl) . ')'; ?></option>
                                                        <?php endwhile; ?>
                                                    </select>
                                                    <button type="submit" name="manual_enroll" class="bg-green-600 hover:bg-green-700 text-white px-4 rounded-md text-sm font-bold transition">Add</button>
                                                </form>

                                                <!-- Active Enrolled Courses List with Revoke Button -->
                                                <?php 
                                                $enrolled_q = $conn->query("SELECT e.course_id, e.enrolled_at, c.title, c.price FROM enrollments e JOIN courses c ON e.course_id = c.id WHERE e.user_id = $uid ORDER BY e.enrolled_at DESC");
                                                ?>
                                                <div class="mt-4">
                                                    <span class="text-[11px] font-bold uppercase text-gray-400 tracking-wider block mb-2">Enrolled Courses</span>
                                                    <?php if ($enrolled_q && $enrolled_q->num_rows > 0): ?>
                                                        <div class="space-y-2 max-h-44 overflow-y-auto pr-1">
                                                            <?php while($ec = $enrolled_q->fetch_assoc()): ?>
                                                            <div class="flex items-center justify-between gap-2 p-2.5 rounded-lg bg-gray-50 dark:bg-[#0f1115] border border-gray-200 dark:border-gray-800 text-xs">
                                                                <div class="min-w-0 flex-1">
                                                                    <div class="font-bold text-gray-800 dark:text-gray-200 truncate"><?php echo htmlspecialchars($ec['title']); ?></div>
                                                                    <div class="text-[10px] text-gray-400">
                                                                        <?php echo ((float)($ec['price'] ?? 0) > 0) ? htmlspecialchars($currency_symbol) . number_format((float)$ec['price'], 2) : 'Free'; ?> &middot; Enrolled <?php echo date("M d, Y", strtotime($ec['enrolled_at'])); ?>
                                                                    </div>
                                                                </div>
                                                                <form method="POST" class="m-0 flex-shrink-0" onsubmit="return confirm('Revoke access to this course?');">
                                                                    <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                                                                    <input type="hidden" name="course_id" value="<?php echo (int)$ec['course_id']; ?>">
                                                                    <button type="submit" name="revoke_course_access" class="bg-red-50 hover:bg-red-100 text-red-600 px-2.5 py-1 rounded font-bold text-[11px] transition">
                                                                        Revoke
                                                                    </button>
                                                                </form>
                                                            </div>
                                                            <?php endwhile; ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <p class="text-xs text-gray-400 italic">Not enrolled in any courses yet.</p>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <?php endif; ?>
											
											<!-- 4.5 INSTRUCTOR COURSE ASSIGNMENT (Only visible to Instructors/Admins) -->
                                            <?php if($row['role'] == 'Instructor' || $row['role'] == 'Admin'): ?>
                                            <div class="border-t border-gray-100 dark:border-gray-800 pt-6 mt-6">
                                                <h4 class="text-sm font-bold text-gray-900 dark:text-white uppercase mb-3 flex items-center">
                                                    <ion-icon name="briefcase" class="mr-2 text-purple-500"></ion-icon> Assign to Teach Course
                                                </h4>
                                                <p class="text-[10px] text-gray-500 mb-3 -mt-2">This will make this user the official instructor for the selected course.</p>
                                                <form method="POST" class="flex gap-2">
                                                    <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                                                    <select name="course_id" class="border border-gray-300 dark:border-gray-700 p-2.5 rounded w-full text-sm bg-white dark:bg-[#0f1115] dark:text-white" required>
                                                        <option value="">Select Course to Assign...</option>
                                                        <?php $all_courses->data_seek(0); while($c = $all_courses->fetch_assoc()): ?>
                                                            <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['title']); ?></option>
                                                        <?php endwhile; ?>
                                                    </select>
                                                    <button type="submit" name="assign_instructor" class="bg-purple-600 hover:bg-purple-700 text-white px-4 rounded-md text-sm font-bold shadow-sm transition">Assign</button>
                                                </form>
                                            </div>
                                            <?php endif; ?>
                                            
                                            <!-- 4B. MANUAL PATH ASSIGNMENT (Phase 4) -->
                                            <div class="border-t border-gray-100 dark:border-gray-800 pt-6 mt-6">
                                                <h4 class="text-sm font-bold text-gray-900 dark:text-white uppercase mb-3 flex items-center">
                                                    <ion-icon name="map-outline" class="mr-2 text-blue-600"></ion-icon> Assign Roadmap
                                                </h4>
                                                <form method="POST" class="flex gap-2">
                                                    <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                                                    <select name="path_id" class="border border-gray-300 dark:border-gray-700 p-2.5 rounded w-full text-sm bg-white dark:bg-[#0f1115] dark:text-white" required>
                                                        <option value="">Select Learning Path...</option>
                                                        <?php 
                                                        $all_paths->data_seek(0);
                                                        while($p = $all_paths->fetch_assoc()): ?>
                                                            <option value="<?php echo $p['id']; ?>"><?php echo htmlspecialchars($p['title']); ?></option>
                                                        <?php endwhile; ?>
                                                    </select>
                                                    <button type="submit" name="manual_path_enroll" class="bg-blue-600 hover:bg-blue-700 text-white px-4 rounded-md text-sm font-bold transition shadow-sm">Assign</button>
                                                </form>
                                            </div>

                                            <!-- 5. GAMIFICATION (Reputation & Badges) -->
                                            <div class="border-t border-gray-100 dark:border-gray-800 pt-6">
                                                <h4 class="text-sm font-bold text-gray-900 dark:text-white uppercase mb-3 flex items-center">
                                                    <ion-icon name="trophy-outline" class="mr-2 text-yellow-500"></ion-icon> Gamification
                                                </h4>
                                                <form method="POST" class="grid gap-4">
                                                    <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                                                    
                                                    <!-- Add Reputation -->
                                                    <div class="flex gap-2">
                                                        <input type="number" name="add_rep" class="border border-gray-300 dark:border-gray-700 p-2.5 rounded w-full text-sm bg-white dark:bg-[#0f1115] dark:text-white" placeholder="Add Points (e.g. 50)">
                                                        <button type="submit" name="update_gamification" class="bg-yellow-500 hover:bg-yellow-600 text-white px-4 rounded-md text-sm font-bold transition">Give</button>
                                                    </div>

                                                    <!-- Grant Badge -->
                                                    <div class="flex gap-2">
                                                        <select name="grant_badge_id" class="border border-gray-300 dark:border-gray-700 p-2.5 rounded w-full text-sm bg-white dark:bg-[#0f1115] dark:text-white">
                                                            <option value="">Select Badge to Award...</option>
                                                            <?php 
                                                            $all_badges->data_seek(0);
                                                            while($b = $all_badges->fetch_assoc()): ?>
                                                                <option value="<?php echo $b['id']; ?>"><?php echo htmlspecialchars($b['name']); ?></option>
                                                            <?php endwhile; ?>
                                                        </select>
                                                        <button type="submit" name="update_gamification" class="bg-purple-600 hover:bg-purple-700 text-white px-4 rounded-md text-sm font-bold transition">Award</button>
                                                    </div>
                                                </form>
                                            </div>

                                            <!-- 5. DANGER ZONE -->
                                            <?php if($is_admin): ?>
                                            <div class="border-t border-gray-100 dark:border-gray-800 pt-4 text-center">
                                                <a href="?delete_id=<?php echo $uid; ?>" onclick="return confirm('PERMANENTLY DELETE USER? This removes all their data.')" class="text-red-500 text-xs font-bold hover:text-red-700 transition flex items-center justify-center gap-1">
                                                    <ion-icon name="trash-outline"></ion-icon> Delete User Permanently
                                                </a>
                                            </div>
                                            <?php endif; ?>

                                        </li>

                                        <!-- ======================================= -->
                                        <!-- TAB 2: CRM & COMMUNICATION HISTORY      -->
                                        <!-- ======================================= -->
                                        <li class="p-6 bg-gray-50/50 dark:bg-[#0b0f1a]/50 space-y-8">
                                            
                                            <?php 
                                            // CRM DATA FETCHING (Only executes for the modal being viewed)
                                            $active_wfs = $conn->query("SELECT w.name, uws.next_action_time, ws.step_order 
                                                                        FROM user_workflow_states uws 
                                                                        JOIN workflows w ON uws.workflow_id = w.id 
                                                                        JOIN workflow_steps ws ON uws.current_step_id = ws.id 
                                                                        WHERE uws.user_id = $uid AND uws.status = 'active'");
                                                                        
                                            $logs_res = $conn->query("SELECT cl.*, 
                                                                      COALESCE(c.name, w.name, 'Manual Email') as source_name,
                                                                      t.name as template_name
                                                                      FROM communication_logs cl
                                                                      LEFT JOIN campaigns c ON cl.campaign_id = c.id
                                                                      LEFT JOIN workflow_steps ws ON cl.workflow_step_id = ws.id
                                                                      LEFT JOIN workflows w ON ws.workflow_id = w.id
                                                                      LEFT JOIN email_templates t ON (c.template_id = t.id OR ws.template_id = t.id)
                                                                      WHERE cl.user_id = $uid 
                                                                      ORDER BY cl.created_at DESC LIMIT 15");
                                            ?>

                                            <!-- A. ACTIVE AUTOMATIONS -->
                                            <div>
                                                <h4 class="text-[10px] font-black uppercase tracking-widest text-gray-400 mb-3 flex items-center gap-1">
                                                    <ion-icon name="git-merge"></ion-icon> Active Workflows
                                                </h4>
                                                <?php if($active_wfs && $active_wfs->num_rows > 0): ?>
                                                    <div class="space-y-2">
                                                        <?php while($wf = $active_wfs->fetch_assoc()): ?>
                                                        <div class="bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 p-3 rounded-xl flex justify-between items-center shadow-sm">
                                                            <div class="text-xs font-bold text-gray-900 dark:text-white">
                                                                <span class="bg-blue-100 text-blue-600 dark:bg-blue-900/30 dark:text-blue-400 px-1.5 py-0.5 rounded text-[9px] mr-1">Step <?php echo $wf['step_order']; ?></span>
                                                                <?php echo htmlspecialchars($wf['name']); ?>
                                                            </div>
                                                            <div class="text-[9px] text-gray-500 font-medium">Next: <?php echo date("M d, H:i", strtotime($wf['next_action_time'])); ?></div>
                                                        </div>
                                                        <?php endwhile; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="text-xs text-gray-500 italic">User is not active in any automated sequences.</div>
                                                <?php endif; ?>
                                            </div>

                                            <!-- B. COMMUNICATION TIMELINE -->
                                            <div>
                                                <h4 class="text-[10px] font-black uppercase tracking-widest text-gray-400 mb-4 flex items-center gap-1">
                                                    <ion-icon name="time"></ion-icon> Communication History
                                                </h4>
                                                
                                                <div class="relative pl-3 border-l-2 border-gray-200 dark:border-gray-700 space-y-6">
                                                    <?php if($logs_res && $logs_res->num_rows > 0): ?>
                                                        <?php while($log = $logs_res->fetch_assoc()): 
                                                            // Visual Formatting
                                                            $is_wa = ($log['channel'] == 'whatsapp');
                                                            $icon = $is_wa ? 'logo-whatsapp' : 'mail';
                                                            $icon_bg = $is_wa ? 'bg-green-100 text-green-600 dark:bg-green-900/30 dark:text-green-400' : 'bg-blue-100 text-blue-600 dark:bg-blue-900/30 dark:text-blue-400';
                                                            
                                                            // Status Badge
                                                            $stat = $log['status'];
                                                            if($log['clicked_at']) $stat = 'clicked';
                                                            elseif($log['opened_at']) $stat = 'opened';
                                                            
                                                            $s_cls = 'bg-gray-100 text-gray-500 border-gray-200 dark:border-gray-700';
                                                            if($stat == 'sent' || $stat == 'delivered') $s_cls = 'bg-blue-50 text-blue-500 border-blue-100 dark:border-blue-900/30 dark:bg-blue-900/10';
                                                            if($stat == 'opened' || $stat == 'read') $s_cls = 'bg-green-50 text-green-600 border-green-200 dark:border-green-900/30 dark:bg-green-900/10';
                                                            if($stat == 'clicked') $s_cls = 'bg-purple-50 text-purple-600 border-purple-200 dark:border-purple-900/30 dark:bg-purple-900/10';
                                                            if($stat == 'failed') $s_cls = 'bg-red-50 text-red-500 border-red-100 dark:border-red-900/30 dark:bg-red-900/10';
                                                        ?>
                                                        <div class="relative">
                                                            <!-- Timeline Dot -->
                                                            <div class="absolute -left-[27px] w-6 h-6 rounded-full flex items-center justify-center text-xs shadow-sm ring-4 ring-gray-50/50 dark:ring-[#0b0f1a] <?php echo $icon_bg; ?>">
                                                                <ion-icon name="<?php echo $icon; ?>"></ion-icon>
                                                            </div>
                                                            <!-- Content -->
                                                            <div class="bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 p-3.5 rounded-xl shadow-sm hover:shadow-md transition ml-3">
                                                                <div class="flex justify-between items-start mb-1.5">
                                                                    <div class="text-xs font-bold text-gray-900 dark:text-white line-clamp-1 pr-2">
                                                                        <?php echo htmlspecialchars($log['template_name'] ?? 'Message'); ?>
                                                                    </div>
                                                                    <div class="text-[9px] font-black uppercase tracking-widest px-2 py-0.5 rounded border <?php echo $s_cls; ?>">
                                                                        <?php echo $stat; ?>
                                                                    </div>
                                                                </div>
                                                                <div class="text-[10px] text-gray-500 font-medium mb-2">
                                                                    Via <?php echo htmlspecialchars($log['source_name']); ?>
                                                                </div>
                                                                <div class="flex items-center gap-3 text-[9px] text-gray-400 font-bold">
                                                                    <span class="flex items-center gap-0.5" title="Sent"><ion-icon name="send"></ion-icon> <?php echo date("M d, H:i", strtotime($log['created_at'])); ?></span>
                                                                    <?php if($log['opened_at']): ?><span class="flex items-center gap-0.5 text-green-500"><ion-icon name="eye"></ion-icon> <?php echo date("H:i", strtotime($log['opened_at'])); ?></span><?php endif; ?>
                                                                    <?php if($log['clicked_at']): ?><span class="flex items-center gap-0.5 text-purple-500"><ion-icon name="finger-print"></ion-icon> <?php echo date("H:i", strtotime($log['clicked_at'])); ?></span><?php endif; ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <?php endwhile; ?>
                                                    <?php else: ?>
                                                        <div class="text-xs text-gray-500 italic ml-3">No communications sent to this user yet.</div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>

                                        </li>
                                    </ul>

                                </div>
                            </div>
                        </div>
                        <?php $modals_html .= ob_get_clean(); ?>
                        <?php endwhile; ?>
                        <?php else: ?>
                            <div class="col-span-full text-center py-10 text-gray-500">No users found.</div>
                        <?php endif; ?>
                    </div>
                </form>
                <?php echo $modals_html; ?>

                <!-- Standard Ellipsis Pagination -->
                <?php if ($total_pages > 1): 
                    $q_base = '&q=' . urlencode($search_q) . '&role=' . urlencode($filter_role);
                    $pages_to_show = array_unique(array_filter(
                        [1, $total_pages, $page - 2, $page - 1, $page, $page + 1, $page + 2],
                        function ($p) use ($total_pages) { return $p >= 1 && $p <= $total_pages; }
                    ));
                    sort($pages_to_show);
                ?>
                <div class="mt-8 bg-white rounded-xl border border-gray-200 px-4 py-3 flex flex-col sm:flex-row items-center justify-between gap-3 shadow-sm">
                    <div class="text-xs text-gray-500">
                        Showing <strong class="text-gray-800"><?php echo number_format($show_from); ?>–<?php echo number_format($show_to); ?></strong> of <strong class="text-gray-800"><?php echo number_format($total_rows); ?></strong> users
                        <span class="text-gray-400 ml-1">(Page <?php echo $page; ?> of <?php echo $total_pages; ?>)</span>
                    </div>

                    <nav class="flex flex-wrap items-center justify-center gap-1" aria-label="Pagination">
                        <?php if ($page > 1): ?>
                            <a href="?page=<?php echo ($page - 1) . $q_base; ?>" class="px-3 py-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50 text-xs font-semibold text-gray-700 transition inline-flex items-center gap-1">
                                &larr; Prev
                            </a>
                        <?php else: ?>
                            <span class="px-3 py-1.5 rounded-lg border border-gray-100 text-xs font-semibold text-gray-300 cursor-not-allowed">&larr; Prev</span>
                        <?php endif; ?>

                        <?php 
                        $prev_p = 0;
                        foreach ($pages_to_show as $p): 
                            if ($prev_p && ($p - $prev_p) > 1): ?>
                                <span class="px-2 text-xs text-gray-400 select-none">&hellip;</span>
                            <?php endif; ?>
                            <a href="?page=<?php echo $p . $q_base; ?>" class="min-w-[32px] text-center px-2.5 py-1.5 rounded-lg text-xs font-bold transition <?php echo ($p === $page) ? 'bg-blue-600 text-white shadow-sm' : 'border border-gray-200 bg-white hover:bg-gray-50 text-gray-700'; ?>" <?php echo ($p === $page) ? 'aria-current="page"' : ''; ?>>
                                <?php echo $p; ?>
                            </a>
                        <?php 
                            $prev_p = $p;
                        endforeach; 
                        ?>

                        <?php if ($page < $total_pages): ?>
                            <a href="?page=<?php echo ($page + 1) . $q_base; ?>" class="px-3 py-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50 text-xs font-semibold text-gray-700 transition inline-flex items-center gap-1">
                                Next &rarr;
                            </a>
                        <?php else: ?>
                            <span class="px-3 py-1.5 rounded-lg border border-gray-100 text-xs font-semibold text-gray-300 cursor-not-allowed">Next &rarr;</span>
                        <?php endif; ?>
                    </nav>
                </div>
                <?php endif; ?>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>
	<!-- SMART EXPORT MODAL -->
<div id="modal-export-options" uk-modal>
    <div class="uk-modal-dialog rounded-xl shadow-2xl overflow-hidden">
        <button class="uk-modal-close-default p-2 bg-gray-100 rounded-full m-3" type="button" uk-close></button>
        
        <div class="p-8">
            <div class="text-center mb-8">
                <div class="w-16 h-16 bg-green-100 text-green-600 rounded-full flex items-center justify-center mx-auto mb-4 text-3xl">
                    <ion-icon name="mail-unread-outline"></ion-icon>
                </div>
                <h2 class="text-2xl font-bold text-gray-900">Newsletter Export</h2>
                <p class="text-sm text-gray-500 mt-2">Only <span class="font-bold text-green-600">Active Students</span> will be exported to prevent duplicates and spam complaints.</p>
            </div>

            <div class="space-y-4">
                <!-- Option 1: Weekly Batch -->
                <a href="?export=csv&range=weekly" class="flex items-center p-4 border-2 border-gray-100 rounded-xl hover:border-green-500 hover:bg-green-50 transition group">
                    <div class="w-10 h-10 bg-gray-100 group-hover:bg-green-200 rounded-lg flex items-center justify-center text-xl text-gray-600 group-hover:text-green-700 mr-4">
                        <ion-icon name="calendar-outline"></ion-icon>
                    </div>
                    <div class="flex-1">
                        <h4 class="font-bold text-gray-900 leading-none">Weekly New Batch</h4>
                        <p class="text-xs text-gray-500 mt-1">Users who joined in the last 7 days.</p>
                    </div>
                    <ion-icon name="chevron-forward-outline" class="text-gray-300 group-hover:text-green-500"></ion-icon>
                </a>

                <!-- Option 2: Full Backup -->
                <a href="?export=csv&range=all" class="flex items-center p-4 border-2 border-gray-100 rounded-xl hover:border-blue-500 hover:bg-blue-50 transition group">
                    <div class="w-10 h-10 bg-gray-100 group-hover:bg-blue-200 rounded-lg flex items-center justify-center text-xl text-gray-600 group-hover:text-blue-700 mr-4">
                        <ion-icon name="people-outline"></ion-icon>
                    </div>
                    <div class="flex-1">
                        <h4 class="font-bold text-gray-900 leading-none">All Active Students</h4>
                        <p class="text-xs text-gray-500 mt-1">Full list export for major platform updates.</p>
                    </div>
                    <ion-icon name="chevron-forward-outline" class="text-gray-300 group-hover:text-blue-500"></ion-icon>
                </a>

                <div class="py-2"><hr></div>

                <!-- Option 3: Custom Range -->
                <div class="bg-gray-50 p-5 rounded-xl border border-gray-200">
                    <h4 class="font-bold text-sm text-gray-700 mb-3 flex items-center">
                        <ion-icon name="options-outline" class="mr-2"></ion-icon> Custom Date Range
                    </h4>
                    <form action="" method="GET" class="grid grid-cols-2 gap-3">
                        <input type="hidden" name="export" value="csv">
                        <input type="hidden" name="range" value="custom">
                        <div>
                            <label class="text-[10px] font-bold text-gray-400 uppercase">Start Date</label>
                            <input type="date" name="start" class="w-full border rounded p-2 text-xs" required>
                        </div>
                        <div>
                            <label class="text-[10px] font-bold text-gray-400 uppercase">End Date</label>
                            <input type="date" name="end" value="<?php echo date('Y-m-d'); ?>" class="w-full border rounded p-2 text-xs" required>
                        </div>
                        <button type="submit" class="col-span-2 mt-2 bg-gray-800 text-white py-2 rounded font-bold text-xs hover:bg-black transition">
                            Download Custom Range
                        </button>
                    </form>
                </div>
            </div>
            
            <p class="text-center text-[10px] text-gray-400 mt-6 uppercase tracking-widest">
                Data sanitized for Beehiiv, Mailchimp & Brevo
            </p>
        </div>
    </div>
</div>

    <script>
        // Check All Script
        document.getElementById('selectAll').addEventListener('change', function(e) {
            const checkboxes = document.querySelectorAll('.user-checkbox');
            checkboxes.forEach(cb => cb.checked = e.target.checked);
        });

        // Open Modal from URL (For "View Profile" links)
        const urlParams = new URLSearchParams(window.location.search);
        const editId = urlParams.get('edit');
        if (editId) {
            const modalEl = document.getElementById('modal-user-' + editId);
            if (modalEl) UIkit.modal(modalEl).show();
        }
    </script>

</body>
</html>