<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// --- HANDLE QUICK STATUS CHANGE (Admin Only) ---
if (isset($_GET['action']) && $_GET['action'] === 'status' && isset($_GET['id']) && isset($_GET['new_status'])) {
    $action_id = intval($_GET['id']);
    $new_status = $_GET['new_status'];
    $allowed_statuses = ['Active', 'Pending', 'Disabled'];
    
    if (in_array($new_status, $allowed_statuses) && $_SESSION['role'] === 'Admin') {
        $stmt = $conn->prepare("UPDATE books SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $new_status, $action_id);
        if ($stmt->execute()) {
            header("Location: books.php?msg=success"); 
            exit;
        }
    }
}

// 2. Handle Delete
if (isset($_GET['delete_id'])) {
    if ($_SESSION['role'] !== 'Admin') {
        die("Access Denied: Only Admins can delete resources.");
    }
    $del_id = intval($_GET['delete_id']);
    $stmt = $conn->prepare("DELETE FROM books WHERE id = ?");
    $stmt->bind_param("i", $del_id);
    if ($stmt->execute()) {
        $msg_type = "success";
        $msg_content = "Resource deleted successfully.";
    } else {
        $msg_type = "danger";
        $msg_content = "Error deleting resource.";
    }
}

// 3. SEARCH & FILTER LOGIC (The Fix)
$where_sql = "1=1"; // Default true statement to append to

$search_q = isset($_GET['q']) ? trim($_GET['q']) : '';
$cat_q = isset($_GET['category']) ? trim($_GET['category']) : 'all';
$status_q = isset($_GET['status']) ? trim($_GET['status']) : 'all';

// Apply Search
if (!empty($search_q)) {
    $safe_q = $conn->real_escape_string($search_q);
    $where_sql .= " AND (title LIKE '%$safe_q%' OR description LIKE '%$safe_q%')";
}

// Apply Category Filter
if ($cat_q !== 'all' && !empty($cat_q)) {
    $safe_cat = $conn->real_escape_string($cat_q);
    $where_sql .= " AND category = '$safe_cat'";
}

// Apply Status Filter
if ($status_q !== 'all' && !empty($status_q)) {
    $safe_status = $conn->real_escape_string($status_q);
    $where_sql .= " AND status = '$safe_status'";
}

// 4. Pagination & Fetch Logic
$limit = 10;
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $limit;

// Get Total Count with Filters
$total_result = $conn->query("SELECT COUNT(*) as total FROM books WHERE $where_sql");
$total_rows = $total_result->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

// Calculate "Showing X to Y"
$showing_start = ($total_rows > 0) ? $offset + 1 : 0;
$showing_end = min($offset + $limit, $total_rows);

// Fetch Books with Filters
$sql = "SELECT * FROM books WHERE $where_sql ORDER BY created_at DESC LIMIT $offset, $limit";
$result = $conn->query($sql);

// Fetch dynamic categories for the filter dropdown
$db_cats = $conn->query("SELECT DISTINCT category FROM books WHERE category != '' ORDER BY category ASC");

// Fetch dynamic store currency symbol
$sym_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
$currency_symbol = $sym_res ? ($sym_res->fetch_assoc()['setting_value'] ?? '₦') : '₦';
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Library Resources - <?php echo $_SERVER['SERVER_NAME']; ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <!-- Night Mode Custom CSS -->
    <style>
        html.night-mode body, html.night-mode .bg-white, html.night-mode .main_content { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode select, html.night-mode textarea { background-color: #111827 !important; color: #ffffff !important; border-color: #374151 !important; }
        html.night-mode .shadow, html.night-mode .rounded-md { box-shadow: none !important; border: 1px solid #374151 !important; }
        html.night-mode .bg-gray-50, html.night-mode .hover\:bg-gray-50:hover { background-color: #111827 !important; border-color: #374151 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600, html.night-mode label { color: #9ca3af !important; }
        html.night-mode h3, html.night-mode h4 { color: #ffffff !important; }
        
        /* Dropdown Fix: Ensure it stays above everything */
        .uk-dropdown { z-index: 9999 !important; border-radius: 10px; box-shadow: 0 10px 25px rgba(0,0,0,0.1); border: 1px solid #e5e7eb; }
        html.night-mode .uk-dropdown { background-color: #1f2937 !important; border-color: #374151 !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <?php if (isset($msg_content)): ?>
                    <div class="uk-alert-<?php echo $msg_type; ?> mb-5" uk-alert>
                        <a class="uk-alert-close" uk-close></a>
                        <p><?php echo $msg_content; ?></p>
                    </div>
                <?php endif; ?>

                <!--  Breadcrumb & Add Button -->
                <div class="flex justify-between items-center mb-8">
                    <div> 
                        <h3 class="md:text-2xl text-xl font-bold text-gray-900 mb-1"> Library & Resources </h3>
                        <div class="text-sm text-gray-500 flex items-center gap-2">
                            <a href="dashboard.php" class="hover:text-blue-600">Dashboard</a>
                            <span>/</span>
                            <span class="text-gray-800 font-medium">Books List</span>
                        </div>
                    </div>
                    <a href="add-book.php" class="bg-blue-600 text-white px-5 py-2.5 rounded-lg font-bold hover:bg-blue-700 transition shadow-lg flex items-center gap-2"> 
                        <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> <span class="hidden sm:inline">Add Resource</span>
                    </a>
                </div>
                
                <div class="bg-white shadow-sm border border-gray-100 rounded-xl overflow-visible"> <!-- FIX: Changed overflow-auto to overflow-visible -->

                    <h3 class="px-6 pt-6 font-bold text-lg text-gray-900"> Resource Directory </h3>

                    <!-- SEARCH & FILTER FORM -->
                    <form method="GET" action="books.php" class="grid md:grid-cols-12 gap-4 p-6 border-b border-gray-100 bg-gray-50/50 items-end">
                        
                        <!-- Search Box (Perfectly Aligned) -->
                        <div class="md:col-span-5">
                            <label class="block text-xs font-bold text-gray-500 uppercase tracking-wide mb-2">Search</label>
                            <div class="relative">
                                <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                    <ion-icon name="search" class="text-gray-400 text-lg"></ion-icon>
                                </div>
                                <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" class="w-full pl-10 pr-4 py-2.5 border rounded-lg text-sm bg-white focus:ring-2 focus:ring-blue-500 outline-none transition" placeholder="Search by title...">
                            </div>
                        </div>

                        <!-- Category Filter -->
                        <div class="md:col-span-3">
                            <label class="block text-xs font-bold text-gray-500 uppercase tracking-wide mb-2">Category</label>
                            <select name="category" class="w-full border rounded-lg py-2.5 px-3 text-sm bg-white focus:ring-2 focus:ring-blue-500 outline-none">
                                <option value="all">All Categories</option>
                                <?php 
                                if($db_cats->num_rows > 0) {
                                    while($cat = $db_cats->fetch_assoc()) {
                                        $sel = ($cat_q === $cat['category']) ? 'selected' : '';
                                        echo "<option value='".htmlspecialchars($cat['category'])."' $sel>".htmlspecialchars($cat['category'])."</option>";
                                    }
                                }
                                ?>
                            </select>
                        </div>

                        <!-- Status Filter -->
                        <div class="md:col-span-2">
                            <label class="block text-xs font-bold text-gray-500 uppercase tracking-wide mb-2">Status</label>
                            <select name="status" class="w-full border rounded-lg py-2.5 px-3 text-sm bg-white focus:ring-2 focus:ring-blue-500 outline-none"> 
                                <option value="all">All Status</option>
                                <option value="Active" <?php echo ($status_q == 'Active') ? 'selected' : ''; ?>>Active</option>
                                <option value="Pending" <?php echo ($status_q == 'Pending') ? 'selected' : ''; ?>>Pending</option>
                                <option value="Disabled" <?php echo ($status_q == 'Disabled') ? 'selected' : ''; ?>>Disabled</option>
                            </select>
                        </div>

                        <!-- Filter Button -->
                        <div class="md:col-span-2">
                            <button type="submit" class="bg-gray-800 text-white w-full py-2.5 rounded-lg font-bold hover:bg-gray-900 transition shadow flex justify-center items-center gap-2">
                                <ion-icon name="options-outline" class="text-lg"></ion-icon> Filter
                            </button>
                        </div>
                    </form>

                    <!-- Table Container (Fits to Screen Perfectly) -->
                    <div class="overflow-x-auto w-full pb-24">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="bg-gray-50 text-xs uppercase tracking-wider text-gray-500 border-b border-gray-100">
                                    <th class="p-4 font-bold w-12 hidden sm:table-cell">ID</th>
                                    <th class="p-4 font-bold">Resource Name</th>
                                    <th class="p-4 font-bold w-32 hidden md:table-cell">Category</th>
                                    <th class="p-4 font-bold w-24">Price</th>
                                    <th class="p-4 font-bold w-24">Status</th>
                                    <th class="p-4 font-bold w-16 text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                
                                <?php if ($result->num_rows > 0): ?>
                                    <?php while($row = $result->fetch_assoc()): 
                                        $status = $row['status'] ?? 'Active';
                                        $status_bg = 'bg-gray-100 text-gray-600 border-gray-200';
                                        if ($status == 'Active') $status_bg = 'bg-green-50 text-green-700 border-green-200';
                                        if ($status == 'Pending') $status_bg = 'bg-yellow-50 text-yellow-700 border-yellow-200';
                                        if ($status == 'Disabled') $status_bg = 'bg-red-50 text-red-700 border-red-200';
                                    ?>
                                        <tr class="hover:bg-gray-50 transition group">
                                            <td class="p-4 font-semibold text-gray-400 text-sm hidden sm:table-cell whitespace-nowrap"> #<?php echo $row['id']; ?> </td>
                                            
                                            <td class="p-4 flex items-center gap-4"> 
                                                <?php $img = !empty($row['thumbnail']) ? "../" . $row['thumbnail'] : "../assets/images/book/book1.jpg"; ?>
                                                <img src="<?php echo htmlspecialchars($img); ?>" alt="Cover" class="w-10 h-14 rounded object-cover border shadow-sm flex-shrink-0"> 
                                                <div class="flex-1">
                                                    <!-- Line Clamp lets long titles wrap nicely instead of stretching the table -->
                                                    <div class="font-bold text-gray-900 group-hover:text-blue-600 transition line-clamp-2"> 
                                                        <?php echo htmlspecialchars($row['title']); ?> 
                                                    </div>
                                                    <div class="text-xs text-gray-500 mt-1 flex items-center gap-1">
                                                        <ion-icon name="calendar-outline"></ion-icon> <?php echo date("M d, Y", strtotime($row['created_at'])); ?>
                                                    </div>
                                                </div>
                                            </td>
                                            
                                            <td class="p-4 text-sm text-gray-600 font-medium hidden md:table-cell"> 
                                                <span class="line-clamp-2"><?php echo htmlspecialchars($row['category']); ?></span>
                                            </td>
                                            
                                            <td class="p-4 text-sm font-bold text-gray-900 whitespace-nowrap"> 
                                                <?php echo ($row['price'] > 0) ? htmlspecialchars($currency_symbol).number_format($row['price'], 2) : '<span class="text-green-600 bg-green-50 px-2 py-0.5 rounded border border-green-100">Free</span>'; ?> 
                                            </td>
                                            
                                            <td class="p-4 whitespace-nowrap">
                                                <span class="px-2.5 py-1 rounded text-[10px] font-bold uppercase tracking-widest border <?php echo $status_bg; ?>">
                                                    <?php echo htmlspecialchars($status); ?>
                                                </span>
                                            </td>
                                            
                                            <td class="p-4 text-center relative whitespace-nowrap"> 
                                                
                                                <button class="p-2 bg-gray-50 border border-gray-200 hover:bg-gray-200 rounded-lg transition text-gray-600 inline-flex items-center justify-center" type="button">
                                                    <ion-icon name="ellipsis-horizontal" class="text-lg"></ion-icon>
                                                </button>
                                                
                                                <div uk-dropdown="mode: click; pos: bottom-right; boundary: window; animation: uk-animation-slide-bottom-small; duration: 200" 
                                                     class="min-w-[180px] bg-white rounded-xl shadow-xl border border-gray-100 p-2 text-left z-[9999]">
                                                    <ul class="text-sm text-gray-700 space-y-1">
                                                        
                                                        <?php if(!empty($row['file_path'])): ?>
                                                        <li>
                                                            <a href="../<?php echo $row['file_path']; ?>" target="_blank" class="block px-3 py-2 hover:bg-blue-50 hover:text-blue-600 rounded-lg font-medium transition flex items-center">
                                                                <ion-icon name="eye-outline" class="mr-2 text-lg"></ion-icon> View File
                                                            </a>
                                                        </li>
                                                        <?php endif; ?>
                                                        
                                                        <li>
                                                            <a href="edit-book.php?id=<?php echo $row['id']; ?>" class="block px-3 py-2 hover:bg-blue-50 hover:text-blue-600 rounded-lg font-medium transition flex items-center">
                                                                <ion-icon name="create-outline" class="mr-2 text-lg"></ion-icon> Edit Details
                                                            </a>
                                                        </li>
                                                        
                                                        <li><hr class="border-gray-100 my-1"></li> 
                                                        
                                                        <?php if($_SESSION['role'] === 'Admin'): ?>
                                                            <?php if($status != 'Active'): ?>
                                                                <li><a href="?action=status&id=<?php echo $row['id']; ?>&new_status=Active" class="block px-3 py-2 hover:bg-green-50 text-green-600 font-medium rounded-lg transition flex items-center">
                                                                    <ion-icon name="checkmark-circle-outline" class="mr-2 text-lg"></ion-icon> Approve
                                                                </a></li>
                                                            <?php endif; ?>
                                                            
                                                            <?php if($status != 'Disabled'): ?>
                                                                <li><a href="?action=status&id=<?php echo $row['id']; ?>&new_status=Disabled" class="block px-3 py-2 hover:bg-yellow-50 text-yellow-600 font-medium rounded-lg transition flex items-center">
                                                                    <ion-icon name="ban-outline" class="mr-2 text-lg"></ion-icon> Disable
                                                                </a></li>
                                                            <?php endif; ?>
                                                            
                                                            <li><hr class="border-gray-100 my-1"></li> 
                                                            
                                                            <li>
                                                                <a href="?delete_id=<?php echo $row['id']; ?>" onclick="return confirm('Delete this book permanently?');" class="block px-3 py-2 hover:bg-red-50 text-red-600 font-bold rounded-lg transition flex items-center">
                                                                    <ion-icon name="trash-outline" class="mr-2 text-lg"></ion-icon> Delete
                                                                </a>
                                                            </li> 
                                                        <?php endif; ?>
                                                    </ul>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="p-16 text-center">
                                            <div class="w-16 h-16 bg-gray-50 rounded-full flex items-center justify-center mx-auto mb-4 border border-gray-100">
                                                <ion-icon name="search-outline" class="text-2xl text-gray-400"></ion-icon>
                                            </div>
                                            <h3 class="text-lg font-bold text-gray-900 mb-1">No resources found</h3>
                                            <p class="text-gray-500 text-sm mb-4">Try adjusting your filters or search query.</p>
                                            <a href="books.php" class="text-blue-600 font-bold hover:underline">Clear Filters</a>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody> 
                        </table>
                    </div>

                    <!-- Pagination -->
                    <div class="flex items-center justify-between sm:flex-row flex-col p-6 border-t border-gray-100 bg-gray-50/30">
                        <p class="text-sm text-gray-500 font-medium mb-4 sm:mb-0"> 
                            Showing <span class="font-bold text-gray-900"><?php echo $showing_start; ?></span> to <span class="font-bold text-gray-900"><?php echo $showing_end; ?></span> of <span class="font-bold text-gray-900"><?php echo $total_rows; ?></span> entries 
                        </p>
                        
                        <?php if ($total_pages > 1): ?>
                        <div class="border flex font-bold text-sm items-center rounded-lg text-gray-600 bg-white overflow-hidden shadow-sm">
                            <?php if ($page > 1): ?>
                                <a href="?page=<?php echo $page - 1; ?>&q=<?php echo urlencode($search_q); ?>&category=<?php echo urlencode($cat_q); ?>&status=<?php echo urlencode($status_q); ?>" class="py-2 px-4 hover:bg-gray-50 border-r transition"> Prev </a>
                            <?php endif; ?>

                            <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                <a href="?page=<?php echo $i; ?>&q=<?php echo urlencode($search_q); ?>&category=<?php echo urlencode($cat_q); ?>&status=<?php echo urlencode($status_q); ?>" class="py-2 px-4 border-r last:border-r-0 transition <?php echo ($i == $page) ? 'bg-blue-600 text-white' : 'hover:bg-gray-50'; ?>"> <?php echo $i; ?> </a> 
                            <?php endfor; ?>

                            <?php if ($page < $total_pages): ?>
                                <a href="?page=<?php echo $page + 1; ?>&q=<?php echo urlencode($search_q); ?>&category=<?php echo urlencode($cat_q); ?>&status=<?php echo urlencode($status_q); ?>" class="py-2 px-4 hover:bg-gray-50 transition"> Next </a>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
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