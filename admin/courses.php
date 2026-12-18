<?php
// 1. SECURITY & CONTEXT
require_once 'includes/security.php'; 
require_once '../db.php'; 

$current_username = $_SESSION['username'];
$user_role = $_SESSION['role'];
$is_admin = ($user_role === 'Admin');

// 2. DEFINE SCOPE (The Access Control Logic)
$scope_sql = $is_admin ? "1=1" : "instructor_name = '$current_username'";

$message = ""; // Initialize message variable

// Fetch Dynamic Store Currency Symbol
$sym_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
$currency_symbol = $sym_res ? ($sym_res->fetch_assoc()['setting_value'] ?? '₦') : '₦';

// ---------------------------------------------------------
// 3. HANDLE ACTIONS (MOVED TO TOP FOR IMMEDIATE UPDATE)
// ---------------------------------------------------------

// A. HANDLE QUICK STATUS CHANGE
if (isset($_GET['action']) && isset($_GET['id']) && isset($_GET['new_status'])) {
    $action_id = intval($_GET['id']);
    $new_status = $_GET['new_status'];
    $allowed_statuses = ['Active', 'Pending', 'Draft', 'Disabled'];
    
    if (in_array($new_status, $allowed_statuses)) {
        // SECURITY: Verify ownership before update
        $check_sql = "SELECT id FROM courses WHERE id = ? AND $scope_sql";
        $check_stmt = $conn->prepare($check_sql);
        $check_stmt->bind_param("i", $action_id);
        $check_stmt->execute();
        
        if ($check_stmt->get_result()->num_rows > 0) {
            $stmt = $conn->prepare("UPDATE courses SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $new_status, $action_id);
            if ($stmt->execute()) {
                // Redirect to strip parameters and prevent re-execution on refresh
                header("Location: courses.php?msg=updated");
                exit;
            }
        } else {
            header("Location: courses.php?error=access_denied");
            exit;
        }
    }
}

// B. HANDLE DELETE ACTION
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    
    // Security: Ensure user owns this course (or is admin)
    // We use Prepared Statement here for extra security
    $check_sql = "SELECT id FROM courses WHERE id = ? AND $scope_sql";
    $check_stmt = $conn->prepare($check_sql);
    $check_stmt->bind_param("i", $del_id);
    $check_stmt->execute();
    
    if ($check_stmt->get_result()->num_rows > 0) {
        // Delete related data first (Clean Up)
        $conn->query("DELETE FROM lessons WHERE course_id = $del_id");
        $conn->query("DELETE FROM enrollments WHERE course_id = $del_id");
        $conn->query("DELETE FROM reviews WHERE course_id = $del_id");
        
        // Delete Course
        $conn->query("DELETE FROM courses WHERE id = $del_id");
        
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Course Deleted Successfully.</div>';
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Error: Access Denied or Course Not Found.</div>';
    }
}

// ---------------------------------------------------------
// 4. FILTERING & FETCHING (RUNS AFTER ACTIONS)
// ---------------------------------------------------------

$where_sql = $scope_sql; // Start with scope

// Status Filter
$filter_status = isset($_GET['status']) ? $_GET['status'] : 'all';
if ($filter_status != 'all' && !empty($filter_status)) {
    $where_sql .= " AND status = '" . $conn->real_escape_string($filter_status) . "'";
}

// Category Filter
$filter_cat = isset($_GET['category']) ? $_GET['category'] : 'all';
if ($filter_cat != 'all' && !empty($filter_cat)) {
    $where_sql .= " AND category = '" . $conn->real_escape_string($filter_cat) . "'";
}

// Search Filter
$search_q = isset($_GET['q']) ? $_GET['q'] : '';
if (!empty($search_q)) {
    $safe_q = $conn->real_escape_string($search_q);
    $where_sql .= " AND title LIKE '%$safe_q%'";
}

// Pagination
$limit = 10;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $limit;

// Count Total
$count_sql = "SELECT COUNT(*) as total FROM courses WHERE $where_sql";
$total_rows = $conn->query($count_sql)->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

// Fetch Courses
$sql = "SELECT * FROM courses WHERE $where_sql ORDER BY created_at DESC LIMIT $offset, $limit";
$result = $conn->query($sql);

// Summary Counts (Scope Aware)
$active_count = $conn->query("SELECT COUNT(*) FROM courses WHERE status = 'Active' AND $scope_sql")->fetch_row()[0];
$pending_count = $conn->query("SELECT COUNT(*) FROM courses WHERE status = 'Pending' AND $scope_sql")->fetch_row()[0];
$draft_count = $conn->query("SELECT COUNT(*) FROM courses WHERE status = 'Draft' AND $scope_sql")->fetch_row()[0];
$disabled_count = $conn->query("SELECT COUNT(*) FROM courses WHERE status = 'Disabled' AND $scope_sql")->fetch_row()[0];
?>
<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Manage Courses - <?php echo htmlspecialchars($user_role); ?> Panel</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af !important; }
        html.night-mode .border-gray-100, html.night-mode .border-b { border-color: #374151 !important; }
        html.night-mode select, html.night-mode input { background-color: #111827 !important; color: white !important; border-color: #374151 !important; }
        .uk-dropdown { z-index: 9999 !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container md:space-y-10 space-y-6">

                <!-- Header -->
                <div class="flex justify-between items-center">
                    <div> 
                        <h3 class="md:text-2xl text-lg font-semibold mb-2"> Course Manager </h3>
                        <nav class="flex text-gray-500 text-sm" aria-label="Breadcrumb">
                            <ol class="inline-flex items-center space-x-1 md:space-x-3">
                                <li class="inline-flex items-center"><a href="dashboard.php" class="hover:text-blue-600">Dashboard</a></li>
                                <li><span class="mx-2">/</span></li>
                                <li class="text-gray-800 font-medium"><?php echo ($is_admin) ? 'All Courses' : 'My Courses'; ?></li>
                            </ol>
                        </nav>
                    </div>
                    <div>
                        <a href="create-new-course.php" class="bg-blue-600 text-white px-4 py-2 rounded-md hover:bg-blue-700 transition flex items-center shadow-md">
                            <ion-icon name="add-circle" class="mr-2 text-xl"></ion-icon> Add New Course
                        </a>
                    </div>
                </div> 

                <?php if(!empty($message)) echo $message; ?>
                
                <!-- SUMMARY CARDS -->
                <div class="grid md:grid-cols-4 grid-cols-2 gap-5">
                    <a href="?status=Active" class="bg-white flex p-4 rounded-md shadow sm:p-5 border-t-4 border-green-500 hover:shadow-lg transition">
                        <div class="flex-1">
                            <div class="text-sm text-gray-500"> Active </div>
                            <div class="font-semibold md:text-2xl text-xl mt-3"> <?php echo $active_count; ?> </div> 
                        </div>
                        <ion-icon name="checkmark-circle" class="text-3xl text-green-500"></ion-icon>
                    </a>
                    <a href="?status=Pending" class="bg-white flex p-4 rounded-md shadow sm:p-5 border-t-4 border-yellow-500 hover:shadow-lg transition">
                        <div class="flex-1">
                            <div class="text-sm text-gray-500"> Pending </div>
                            <div class="font-semibold md:text-2xl text-xl mt-3"> <?php echo $pending_count; ?> </div> 
                        </div>
                        <ion-icon name="bookmark" class="text-3xl text-yellow-500"></ion-icon>
                    </a>
                    <a href="?status=Draft" class="bg-white flex p-4 rounded-md shadow sm:p-5 border-t-4 border-blue-500 hover:shadow-lg transition">
                        <div class="flex-1">
                            <div class="text-sm text-gray-500"> Drafts </div>
                            <div class="font-semibold md:text-2xl text-xl mt-3"> <?php echo $draft_count; ?> </div> 
                        </div>
                        <ion-icon name="save" class="text-3xl text-blue-500"></ion-icon>
                    </a>
                    <a href="?status=Disabled" class="bg-white flex p-4 rounded-md shadow sm:p-5 border-t-4 border-red-500 hover:shadow-lg transition">
                        <div class="flex-1">
                            <div class="text-sm text-gray-500"> Disabled </div>
                            <div class="font-semibold md:text-2xl text-xl mt-3"> <?php echo $disabled_count; ?> </div> 
                        </div>
                        <ion-icon name="ban" class="text-3xl text-red-500"></ion-icon>
                    </a>
                </div>
        
                <div class="bg-white shadow rounded-md mt-8">

                    <!-- FILTER BAR -->
                    <div class="p-5 border-b">
                        <form method="GET" class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
                            
                            <!-- Search -->
                            <div class="relative">
                                <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" class="w-full pl-10 pr-3 py-2 border rounded-md text-sm" placeholder="Search title...">
                                <ion-icon name="search" class="absolute left-3 top-2.5 text-gray-400"></ion-icon>
                            </div>

                            <!-- Category Filter -->
                            <div>
                                <select name="category" class="w-full border rounded-md py-2 px-3 text-sm">
                                    <option value="all">All Categories</option>
                                    <?php 
                                    $cat_filter = $conn->query("SELECT title FROM categories ORDER BY title ASC");
                                    while($cf = $cat_filter->fetch_assoc()): 
                                        $selected = ($filter_cat == $cf['title']) ? 'selected' : '';
                                    ?>
                                        <option value="<?php echo htmlspecialchars($cf['title']); ?>" <?php echo $selected; ?>>
                                            <?php echo htmlspecialchars($cf['title']); ?>
                                        </option>
                                    <?php endwhile; ?>
                                </select>
                            </div>

                            <!-- Status Filter -->
                            <div>
                                <select name="status" class="w-full border rounded-md py-2 px-3 text-sm"> 
                                    <option value="all">All Status</option>
                                    <option value="Active" <?php echo ($filter_status == 'Active') ? 'selected' : ''; ?>>Active</option>
                                    <option value="Pending" <?php echo ($filter_status == 'Pending') ? 'selected' : ''; ?>>Pending</option>
                                    <option value="Draft" <?php echo ($filter_status == 'Draft') ? 'selected' : ''; ?>>Draft</option>
                                    <option value="Disabled" <?php echo ($filter_status == 'Disabled') ? 'selected' : ''; ?>>Disabled</option>
                                </select>
                            </div>

                            <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded-md text-sm font-medium hover:bg-blue-700">Apply Filter</button>
                        </form>
                    </div>
                
                    <!-- TABLE -->
                    <div class="overflow-x-auto lg:overflow-visible">
                        <table class="w-full text-left border-collapse">
                            <thead class="bg-gray-50 text-gray-600 border-b">
                                <tr>
                                    <th class="p-4 font-semibold">ID</th>
                                    <th class="p-4 font-semibold">Course</th>
                                    <th class="p-4 font-semibold">Instructor</th>
                                    <th class="p-4 font-semibold">Category</th>
                                    <th class="p-4 font-semibold">Price</th>
                                    <th class="p-4 font-semibold">Status</th>
                                    <th class="p-4 font-semibold text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                
                                <?php if ($result->num_rows > 0): ?>
                                    <?php while($row = $result->fetch_assoc()): 
                                        // Dynamic Status Color
                                        $status_bg = 'bg-gray-100 text-gray-500';
                                        if($row['status'] == 'Active') $status_bg = 'bg-green-100 text-green-600';
                                        if($row['status'] == 'Pending') $status_bg = 'bg-yellow-100 text-yellow-600';
                                        if($row['status'] == 'Disabled') $status_bg = 'bg-red-100 text-red-600';
                                        
                                        $img = !empty($row['thumbnail']) ? $row['thumbnail'] : "../assets/images/courses/img-1.jpg";
                                        if(strpos($img, 'assets') === 0) $img = "../" . $img;
                                    ?>
                                    <tr class="hover:bg-gray-50 transition">
                                        <td class="p-4 text-gray-500"> #<?php echo $row['id']; ?> </td>
                                        <td class="p-4 flex items-center space-x-3"> 
                                            <img src="<?php echo htmlspecialchars($img); ?>" alt="Img" class="h-10 w-14 object-cover rounded shadow-sm">
                                            <div class="font-semibold text-sm line-clamp-2 w-48"> <?php echo htmlspecialchars($row['title']); ?> </div>
                                        </td>
                                        <td class="p-4 text-sm text-gray-600"> 
                                            <?php echo htmlspecialchars($row['instructor_name']); ?>
                                            <?php if($row['instructor_name'] == $current_username) echo ' <span class="text-xs bg-blue-100 text-blue-600 px-1 rounded">You</span>'; ?>
                                        </td>
                                        <td class="p-4 text-sm text-gray-600"> <?php echo htmlspecialchars($row['category']); ?> </td>
                                        <td class="p-4 font-medium whitespace-nowrap">
                                            <?php 
                                                $c_price = floatval($row['price'] ?? 0);
                                                $c_orig  = floatval($row['original_price'] ?? 0);
                                                if ($c_price > 0) {
                                                    echo htmlspecialchars($currency_symbol) . number_format($c_price, 2);
                                                } else {
                                                    echo '<span class="text-green-600 bg-green-50 px-2 py-0.5 rounded text-xs font-bold border border-green-100">Free</span>';
                                                }
                                                if ($c_orig > $c_price && $c_orig > 0) {
                                                    echo ' <del class="text-xs text-gray-400 font-normal ml-1">' . htmlspecialchars($currency_symbol) . number_format($c_orig, 2) . '</del>';
                                                }
                                            ?>
                                        </td>
                                        <td class="p-4"> 
                                            <span class="px-2.5 py-1 rounded text-xs font-bold <?php echo $status_bg; ?>"> 
                                                <?php echo htmlspecialchars($row['status']); ?> 
                                            </span> 
                                        </td>
                                        <td class="p-4 text-right relative"> 
                                            
                                            <!-- Parent/Child Dropdown -->
                                            <div class="uk-inline">
                                                <button class="p-2 hover:bg-gray-200 rounded-full transition" type="button">
                                                    <ion-icon name="ellipsis-horizontal" class="text-xl"></ion-icon>
                                                </button>
                                                
                                                <div uk-dropdown="mode: click; pos: bottom-right; boundary: viewport; boundary-align: true" 
                                                     class="min-w-[160px] bg-white rounded-md shadow-lg border border-gray-100 p-2 text-left z-50">
                                                    
                                                    <ul class="text-sm text-gray-700 space-y-1">
                                                        <li>
                                                            <a href="edit-course.php?id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded flex items-center">
                                                                <ion-icon name="create-outline" class="mr-2"></ion-icon> Edit
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <a href="add-lesson.php?course_id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded text-blue-600 flex items-center">
                                                                <ion-icon name="play-circle-outline" class="mr-2"></ion-icon> Lessons
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <a href="course-faqs.php?id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded flex items-center">
                                                                <ion-icon name="help-circle-outline" class="mr-2"></ion-icon> FAQs
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <a href="course-announcements.php?id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded flex items-center">
                                                                <ion-icon name="megaphone-outline" class="mr-2"></ion-icon> Updates
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <a href="course-reviews.php?id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded flex items-center text-yellow-600"> 
                                                                <ion-icon name="star-outline" class="mr-2"></ion-icon> Reviews 
                                                            </a>
                                                        </li>
                                                        <li> <hr class="m-0"> </li>
                                                        <li> 
                                                            <a href="?delete_id=<?php echo $row['id']; ?>" onclick="return confirm('Are you sure? This will delete the course and all its lessons.')" class="dropdown-item text-red-500 hover:bg-red-50 flex items-center px-3 py-2">
                                                                <ion-icon name="trash-outline" class="mr-2"></ion-icon> Delete 
                                                            </a> 
                                                        </li>
                                                        <li><hr class="border-gray-200 my-1"></li>
                                                        
                                                        <!-- QUICK STATUS ACTIONS -->
                                                        <?php if($row['status'] != 'Active'): ?>
                                                            <li><a href="?action=status&id=<?php echo $row['id']; ?>&new_status=Active" class="block px-3 py-2 hover:bg-green-50 text-green-600 rounded">Mark Active</a></li>
                                                        <?php endif; ?>
                                                        
                                                        <?php if($row['status'] != 'Pending'): ?>
                                                            <li><a href="?action=status&id=<?php echo $row['id']; ?>&new_status=Pending" class="block px-3 py-2 hover:bg-yellow-50 text-yellow-600 rounded">Mark Pending</a></li>
                                                        <?php endif; ?>
                                                        
                                                        <?php if($row['status'] != 'Disabled'): ?>
                                                            <li><a href="?action=status&id=<?php echo $row['id']; ?>&new_status=Disabled" class="block px-3 py-2 hover:bg-red-50 text-red-600 rounded">Disable</a></li>
                                                        <?php endif; ?>
                                                    </ul>
                                                </div>
                                            </div>

                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="p-10 text-center text-gray-500">
                                            <div class="mb-2 text-4xl opacity-30"><ion-icon name="folder-open-outline"></ion-icon></div>
                                            No courses found based on your filters or access level.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <?php if ($total_pages > 1): ?>
                    <div class="flex items-center justify-center p-6 space-x-2">
                        <?php if ($page > 1): ?>
                            <a href="?page=<?php echo $page - 1; ?>&status=<?php echo $filter_status; ?>&q=<?php echo $search_q; ?>" class="px-3 py-1 bg-gray-100 rounded hover:bg-gray-200 text-gray-600">Prev</a>
                        <?php endif; ?>

                        <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                            <a href="?page=<?php echo $i; ?>&status=<?php echo $filter_status; ?>&q=<?php echo $search_q; ?>" class="px-3 py-1 rounded <?php echo ($i == $page) ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'; ?>"> 
                                <?php echo $i; ?> 
                            </a>
                        <?php endfor; ?>

                        <?php if ($page < $total_pages): ?>
                            <a href="?page=<?php echo $page + 1; ?>&status=<?php echo $filter_status; ?>&q=<?php echo $search_q; ?>" class="px-3 py-1 bg-gray-100 rounded hover:bg-gray-200 text-gray-600">Next</a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                </div>
            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>

    </div>

    <?php include 'includes/footer.php'; ?>

</body>
</html>