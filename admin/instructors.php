<?php
session_start();
require_once '../db.php';

// 1. SECURITY CHECK
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// 2. HANDLE ACTIONS
$message = "";

// Demote to Student
if (isset($_GET['demote_id'])) {
    $uid = intval($_GET['demote_id']);
    // Protect Super Admin (ID 1) from being demoted
    if ($uid != 1 && $uid != $_SESSION['user_id']) {
        $conn->query("UPDATE users SET role = 'Student' WHERE id = $uid");
        $message = '<div class="bg-yellow-100 border-l-4 border-yellow-500 text-yellow-700 p-4 mb-4">User demoted to Student.</div>';
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">You cannot demote yourself or the Super Admin.</div>';
    }
}

// Delete User
if (isset($_GET['delete_id'])) {
    $uid = intval($_GET['delete_id']);
    if ($uid != 1 && $uid != $_SESSION['user_id']) {
        $conn->query("DELETE FROM users WHERE id = $uid");
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">User deleted successfully.</div>';
    }
}

// 3. SEARCH & FILTER
$search_q = isset($_GET['q']) ? $conn->real_escape_string($_GET['q']) : '';
$where_sql = "role IN ('Admin', 'Instructor')";

if (!empty($search_q)) {
    $where_sql .= " AND (username LIKE '%$search_q%' OR email LIKE '%$search_q%')";
}

// 4. FETCH INSTRUCTORS
// We use a subquery to count courses created by this instructor
$sql = "SELECT u.*, 
        (SELECT COUNT(*) FROM courses WHERE instructor_name = u.username) as course_count,
        (SELECT SUM((SELECT COUNT(*) FROM enrollments WHERE course_id = courses.id)) FROM courses WHERE instructor_name = u.username) as total_students
        FROM users u 
        WHERE $where_sql 
        ORDER BY u.created_at DESC";

$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Instructors - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-600 { color: #9ca3af !important; }
        html.night-mode .border-gray-100 { border-color: #374151 !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <!-- Header -->
                <div class="breadcrumb-area py-0 mb-10">
                    <h3 class="md:text-2xl text-lg font-semibold mb-2"> Instructors Management </h3>
                    <div class="breadcrumb">
                        <ul class="m-0">
                            <li><a href="dashboard.php">Dashboard</a></li> 
                            <li class="active"><a href="#">Instructors</a></li>
                        </ul> 
                    </div>
                </div>

                <?php echo $message; ?>

                <div class="bg-white shadow rounded-md overflow-hidden">
                    
                    <!-- Search Bar -->
                    <div class="p-5 border-b flex justify-between items-center">
                        <h3 class="font-semibold text-xl">Instructor List</h3>
                        <form action="" method="GET" class="relative">
                            <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" class="pl-10 pr-4 py-2 border rounded-md" placeholder="Search...">
                            <ion-icon name="search" class="absolute left-3 top-3 text-gray-400"></ion-icon>
                        </form>
                    </div>

                    <!-- Table -->
                    <div class="overflow-x-auto">
                        <table class="w-full text-left">
                            <thead class="bg-gray-50 border-b">
                                <tr>
                                    <th class="p-4 font-medium">User</th>
                                    <th class="p-4 font-medium text-right">Role</th>
                                    <th class="p-4 font-medium text-right">Courses Created</th>
                                    <th class="p-4 font-medium text-right">Total Students</th>
                                    <th class="p-4 font-medium text-right">Joined</th>
                                    <th class="p-4 font-medium text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <?php if ($result->num_rows > 0): ?>
                                    <?php while($row = $result->fetch_assoc()): 
                                        $avatar = !empty($row['avatar']) ? $row['avatar'] : '../assets/images/avatars/placeholder.png';
                                        if(strpos($avatar, '../') === false) $avatar = "../" . $avatar;
                                        
                                        $role_badge = ($row['role'] == 'Admin') ? 'bg-red-100 text-red-600' : 'bg-blue-100 text-blue-600';
                                    ?>
                                    <tr class="hover:bg-gray-50 transition">
                                        <td class="p-4 flex items-center space-x-3">
                                            <img src="<?php echo htmlspecialchars($avatar); ?>" class="w-10 h-10 rounded-full object-cover">
                                            <div>
                                                <div class="font-semibold text-gray-800"><?php echo htmlspecialchars($row['username']); ?></div>
                                                <div class="text-xs text-gray-500"><?php echo htmlspecialchars($row['email']); ?></div>
                                            </div>
                                        </td>
                                        <td class="p-4 text-right">
                                            <span class="px-2 py-1 rounded text-xs font-bold <?php echo $role_badge; ?>">
                                                <?php echo htmlspecialchars($row['role']); ?>
                                            </span>
                                        </td>
                                        <td class="p-4 text-right font-semibold text-gray-700">
                                            <?php echo $row['course_count']; ?>
                                        </td>
                                        <td class="p-4 text-right font-semibold text-gray-700">
                                            <?php echo intval($row['total_students']); ?>
                                        </td>
                                        <td class="p-4 text-right text-sm text-gray-500">
                                            <?php echo date("M Y", strtotime($row['created_at'])); ?>
                                        </td>
                                        <td class="p-4 text-right relative">
                                            <!-- Action Dropdown -->
                                            <div class="uk-inline">
                                                <button class="p-2 hover:bg-gray-200 rounded-full transition" type="button">
                                                    <ion-icon name="ellipsis-horizontal"></ion-icon>
                                                </button>
                                                <div uk-dropdown="mode: click; pos: bottom-right; boundary: viewport" class="min-w-[150px] bg-white rounded-md shadow-lg border p-2 text-left">
                                                    <ul class="text-sm space-y-1">
                                                        <li><a href="messages.php?chat_id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded text-blue-600">Message</a></li>
                                                        
                                                        <?php if($row['id'] != 1 && $row['id'] != $_SESSION['user_id']): ?>
                                                            <li><hr class="my-1"></li>
                                                            <?php if($row['role'] == 'Instructor'): ?>
                                                                <li><a href="?demote_id=<?php echo $row['id']; ?>" onclick="return confirm('Demote this user to Student?');" class="block px-3 py-2 hover:bg-yellow-50 text-yellow-600 rounded">Demote to Student</a></li>
                                                            <?php endif; ?>
                                                            <li><a href="?delete_id=<?php echo $row['id']; ?>" onclick="return confirm('Delete this user permanently?');" class="block px-3 py-2 hover:bg-red-50 text-red-600 rounded">Delete User</a></li>
                                                        <?php endif; ?>
                                                    </ul>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" class="p-6 text-center text-gray-500">No instructors found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>
</body>
</html>