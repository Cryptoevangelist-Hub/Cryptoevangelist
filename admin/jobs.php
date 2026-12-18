<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php'; // Handles Session & DB connection

// 1. DETERMINE CONTEXT & SCOPE
$current_user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$is_admin = ($user_role === 'Admin');

// Scope: Admin sees all, Instructors see only their own
$scope_sql = $is_admin ? "1=1" : "user_id = $current_user_id";

$message = "";

// 2. HANDLE ACTIONS (Quick Toggles)
if (isset($_GET['action']) && isset($_GET['id'])) {
    $job_id = intval($_GET['id']);
    $action = $_GET['action'];

    // Verify Ownership/Permission
    $check = $conn->query("SELECT id, is_featured FROM jobs WHERE id = $job_id AND $scope_sql");
    
    if ($check->num_rows > 0) {
        $row = $check->fetch_assoc();

        if ($action == 'delete') {
            $conn->query("DELETE FROM jobs WHERE id = $job_id");
            $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Job deleted successfully.</div>';
        } 
        elseif ($action == 'close') {
            $conn->query("UPDATE jobs SET status = 'Closed' WHERE id = $job_id");
            $message = '<div class="bg-gray-100 border-l-4 border-gray-500 text-gray-700 p-4 mb-4">Job marked as closed.</div>';
        }
        elseif ($action == 'approve' && $is_admin) {
            $conn->query("UPDATE jobs SET status = 'Active' WHERE id = $job_id");
            $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Job approved and live!</div>';
        }
        elseif ($action == 'renew') {
    // SECURITY FIX: If instructor renews, it goes to Pending. If Admin renews, it stays Active.
    $new_status = ($is_admin) ? 'Active' : 'Pending';
    
    $conn->query("UPDATE jobs SET status = '$new_status', expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE id = $job_id");
    
    $msg_text = ($is_admin) ? "Job renewed and is Live." : "Job renewal submitted for Admin approval.";
    $message = "<div class='bg-blue-100 border-l-4 border-blue-500 text-blue-700 p-4 mb-4'>$msg_text</div>";
}
        // --- NEW: TOGGLE FEATURED STATUS ---
        elseif ($action == 'toggle_featured' && $is_admin) {
            $new_status = ($row['is_featured'] == 1) ? 0 : 1;
            $conn->query("UPDATE jobs SET is_featured = $new_status WHERE id = $job_id");
            
            $status_text = ($new_status == 1) ? "Marked as Featured" : "Removed from Featured";
            $message = "<div class='bg-yellow-100 border-l-4 border-yellow-500 text-yellow-700 p-4 mb-4'>Job $status_text.</div>";
        }
    } else {
        $message = '<div class="bg-red-100 p-4 mb-4 text-red-700">Access Denied or Job Not Found.</div>';
    }
}


// 3. FILTER LOGIC
$where_sql = $scope_sql;
$filter_status = isset($_GET['status']) ? $_GET['status'] : 'all';
$search_q = isset($_GET['q']) ? trim($_GET['q']) : '';

if ($filter_status != 'all') {
    if ($filter_status == 'Expired') {
        $where_sql .= " AND expires_at < NOW()";
    } else {
        $where_sql .= " AND status = '" . $conn->real_escape_string($filter_status) . "'";
    }
}

if (!empty($search_q)) {
    $safe_q = $conn->real_escape_string($search_q);
    $where_sql .= " AND (title LIKE '%$safe_q%' OR company_name LIKE '%$safe_q%')";
}

// 4. STATS ENGINE
$total_jobs = $conn->query("SELECT COUNT(*) FROM jobs WHERE $scope_sql")->fetch_row()[0];
$active_jobs = $conn->query("SELECT COUNT(*) FROM jobs WHERE status = 'Active' AND expires_at > NOW() AND $scope_sql")->fetch_row()[0];
$pending_jobs = $conn->query("SELECT COUNT(*) FROM jobs WHERE status = 'Pending' AND $scope_sql")->fetch_row()[0];
$total_clicks = $conn->query("SELECT SUM(clicks) FROM jobs WHERE $scope_sql")->fetch_row()[0] ?? 0;

// 5. PAGINATION & DATA FETCH
$limit = 10;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $limit;

$count_sql = "SELECT COUNT(*) as total FROM jobs WHERE $where_sql";
$total_rows = $conn->query($count_sql)->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

$sql = "SELECT * FROM jobs WHERE $where_sql ORDER BY is_featured DESC, created_at DESC LIMIT $offset, $limit";
$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage Jobs - <?php echo htmlspecialchars($user_role); ?> Panel</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af !important; }
        html.night-mode .border-gray-100, html.night-mode .border-b { border-color: #374151 !important; }
        html.night-mode .bg-gray-50 { background-color: #111827 !important; }
        html.night-mode select, html.night-mode input { background-color: #111827 !important; border-color: #374151 !important; color: white !important; }
        
        /* Dropdown Z-Index Fix */
        .uk-dropdown { z-index: 9999 !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">
                
                <!-- HEADER & ACTION -->
                <div class="flex justify-between items-center mb-6">
                    <div>
                        <h3 class="text-2xl font-bold"> Job Board Manager </h3>
                        <p class="text-sm text-gray-500"> Manage recruitment and track applicant interest. </p>
                    </div>
                    <a href="add-job.php" class="bg-blue-600 text-white px-5 py-2.5 rounded-md font-bold shadow-md hover:bg-blue-700 transition flex items-center">
                        <ion-icon name="briefcase-outline" class="mr-2 text-xl"></ion-icon> Post New Job
                    </a>
                </div>

                <?php echo $message; ?>

                <!-- ANALYTICS CARDS -->
                <div class="grid md:grid-cols-4 grid-cols-2 gap-5 mb-8">
                    <!-- Active -->
                    <div class="bg-white p-5 rounded-md shadow border-t-4 border-green-500">
                        <div class="text-gray-500 text-sm font-medium">Active Jobs</div>
                        <div class="font-bold text-2xl mt-1"><?php echo $active_jobs; ?></div>
                    </div>
                    <!-- Pending -->
                    <div class="bg-white p-5 rounded-md shadow border-t-4 border-yellow-500">
                        <div class="text-gray-500 text-sm font-medium">Pending Approval</div>
                        <div class="font-bold text-2xl mt-1"><?php echo $pending_jobs; ?></div>
                    </div>
                    <!-- Total Clicks -->
                    <div class="bg-white p-5 rounded-md shadow border-t-4 border-blue-500">
                        <div class="text-gray-500 text-sm font-medium">Total Clicks</div>
                        <div class="font-bold text-2xl mt-1 text-blue-600"><?php echo number_format($total_clicks); ?></div>
                        <div class="text-xs text-gray-400">Student Interest</div>
                    </div>
                    <!-- Total Listings -->
                    <div class="bg-white p-5 rounded-md shadow border-t-4 border-gray-400">
                        <div class="text-gray-500 text-sm font-medium">Total Listings</div>
                        <div class="font-bold text-2xl mt-1"><?php echo $total_jobs; ?></div>
                    </div>
                </div>

                <!-- MAIN TABLE CONTAINER -->
                <div class="bg-white shadow rounded-md">
                    
                    <!-- FILTER BAR -->
                    <div class="p-5 border-b flex flex-wrap gap-4 items-center">
                        <form method="GET" class="flex flex-1 gap-2 flex-wrap">
                            <div class="relative">
                                <ion-icon name="search" class="absolute left-3 top-3 text-gray-400"></ion-icon>
                                <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" class="pl-9 pr-4 py-2 border rounded-md text-sm w-48" placeholder="Search company...">
                            </div>
                            
                            <select name="status" class="border rounded-md px-3 py-2 text-sm bg-white" onchange="this.form.submit()">
                                <option value="all">All Status</option>
                                <option value="Active" <?php echo $filter_status == 'Active' ? 'selected' : ''; ?>>Active</option>
                                <option value="Pending" <?php echo $filter_status == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                                <option value="Closed" <?php echo $filter_status == 'Closed' ? 'selected' : ''; ?>>Closed</option>
                                <option value="Expired" <?php echo $filter_status == 'Expired' ? 'selected' : ''; ?>>Expired</option>
                            </select>
                        </form>
                    </div>

                    <!-- DATA TABLE -->
                    <div class="overflow-x-auto lg:overflow-visible">
                        <table class="w-full text-left">
                            <thead class="bg-gray-50 text-gray-600 border-b">
                                <tr>
                                    <th class="p-4">Company / Role</th>
                                    <th class="p-4">Performance</th>
                                    <th class="p-4">Type</th>
                                    <th class="p-4">Deadline</th>
                                    <th class="p-4 text-right">Status</th>
                                    <th class="p-4 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <?php if ($result->num_rows > 0): ?>
                                    <?php while($row = $result->fetch_assoc()): 
                                        $img = !empty($row['company_logo']) ? $row['company_logo'] : '../assets/images/jobs/default_company.png';
                                        if(strpos($img, 'assets') === 0) $img = "../" . $img;

                                        // Status Logic
                                        $status = $row['status'];
                                        $status_color = "bg-gray-100 text-gray-600";
                                        
                                        if (strtotime($row['expires_at']) < time() && $status != 'Closed') {
                                            $status = 'Expired';
                                            $status_color = "bg-red-100 text-red-600";
                                        } elseif ($status == 'Active') {
                                            $status_color = "bg-green-100 text-green-600";
                                        } elseif ($status == 'Pending') {
                                            $status_color = "bg-yellow-100 text-yellow-600";
                                        }

                                        // Trending Logic (Fixed Emoji Glitch)
                                        $fire_icon = ($row['clicks'] > 50) ? '<span class="ml-1 text-xs" title="Trending">&#128293;</span>' : '';
                                        
                                        // Featured Star Logic
                                        $feat_icon = ($row['is_featured'] == 1) ? '<span class="text-yellow-500 ml-2" title="Featured Job"><ion-icon name="star"></ion-icon></span>' : '';
                                    ?>
                                    <tr class="hover:bg-gray-50 transition">
                                        <td class="p-4">
                                            <div class="flex items-center space-x-3">
                                                <img src="<?php echo htmlspecialchars($img); ?>" class="w-10 h-10 rounded object-contain border bg-white">
                                                <div>
                                                    <div class="font-bold text-sm text-gray-800 line-clamp-1 flex items-center">
                                                        <?php echo htmlspecialchars($row['title']); ?>
                                                        <?php echo $feat_icon; ?>
                                                    </div>
                                                    <div class="text-xs text-gray-500"><?php echo htmlspecialchars($row['company_name']); ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="p-4">
                                            <div class="flex items-center">
                                                <span class="font-bold text-gray-700"><?php echo $row['clicks']; ?></span>
                                                <span class="text-xs text-gray-400 ml-1">clicks</span>
                                                <?php echo $fire_icon; ?>
                                            </div>
                                        </td>
                                        <td class="p-4 text-sm">
                                            <div class="font-medium text-gray-700"><?php echo $row['location_type']; ?></div>
                                            <div class="text-xs text-gray-500"><?php echo $row['job_type']; ?></div>
                                        </td>
                                        <td class="p-4 text-sm text-gray-600">
                                            <?php echo date("M d, Y", strtotime($row['expires_at'])); ?>
                                        </td>
                                        <td class="p-4 text-right">
                                            <span class="px-2.5 py-1 rounded text-xs font-bold uppercase tracking-wider <?php echo $status_color; ?>">
                                                <?php echo $status; ?>
                                            </span>
                                        </td>
                                        <td class="p-4 text-right relative">
                                            <div class="uk-inline">
                                                <button class="p-2 hover:bg-gray-200 rounded-full" type="button"><ion-icon name="ellipsis-horizontal"></ion-icon></button>
                                                <div uk-dropdown="mode: click; pos: bottom-right; boundary: viewport; boundary-align: true" class="min-w-[180px] bg-white rounded-md shadow-lg border border-gray-100 p-2 text-left">
                                                    <ul class="text-sm text-gray-700 space-y-1">
                                                        <!-- Edit -->
                                                        <li><a href="edit-job.php?id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded flex items-center"><ion-icon name="create-outline" class="mr-2"></ion-icon> Edit Job</a></li>
                                                        
                                                        <!-- Renew -->
                                                        <li><a href="?action=renew&id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded flex items-center text-blue-600"><ion-icon name="refresh-outline" class="mr-2"></ion-icon> Renew (+30 Days)</a></li>
                                                        
                                                        <li class="border-t my-1"></li>
                                                        
                                                        <!-- FEATURE TOGGLE (Admin Only) -->
                                                        <?php if($is_admin): 
                                                            $f_text = ($row['is_featured'] == 1) ? "Un-Feature Job" : "Mark Featured";
                                                            $f_icon = ($row['is_featured'] == 1) ? "star-outline" : "star";
                                                            $f_color = ($row['is_featured'] == 1) ? "text-gray-500" : "text-yellow-600";
                                                        ?>
                                                            <li><a href="?action=toggle_featured&id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-yellow-50 rounded flex items-center <?php echo $f_color; ?>"><ion-icon name="<?php echo $f_icon; ?>" class="mr-2"></ion-icon> <?php echo $f_text; ?></a></li>
                                                        <?php endif; ?>

                                                        <!-- Approve (Admin Only) -->
                                                        <?php if($status == 'Pending' && $is_admin): ?>
                                                            <li><a href="?action=approve&id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-green-50 text-green-600 rounded">Approve</a></li>
                                                        <?php endif; ?>
                                                        
                                                        <!-- Close -->
                                                        <?php if($status == 'Active'): ?>
                                                            <li><a href="?action=close&id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-gray-100 rounded text-yellow-600">Mark Closed</a></li>
                                                        <?php endif; ?>
                                                        
                                                        <!-- Delete -->
                                                        <li><a href="?action=delete&id=<?php echo $row['id']; ?>" onclick="return confirm('Permanently delete this job?')" class="block px-3 py-2 hover:bg-red-50 text-red-600 rounded">Delete</a></li>
                                                    </ul>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" class="p-10 text-center text-gray-500">No jobs found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <!-- Pagination -->
                    <?php if ($total_pages > 1): ?>
                    <div class="flex justify-center p-6 space-x-2">
                        <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                            <a href="?page=<?php echo $i; ?>" class="px-3 py-1 rounded text-sm <?php echo ($i == $page) ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600'; ?>"> 
                                <?php echo $i; ?> 
                            </a>
                        <?php endfor; ?>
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