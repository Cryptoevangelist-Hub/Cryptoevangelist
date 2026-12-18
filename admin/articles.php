<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$message = "";

// 2. HANDLE BULK DELETE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete'])) {
    if (!empty($_POST['selected_ids'])) {
        $ids = array_map('intval', $_POST['selected_ids']); // Sanitize IDs
        $id_list = implode(',', $ids);
        
        $sql = "DELETE FROM articles WHERE id IN ($id_list)";
        if ($conn->query($sql)) {
            $message = "<div class='bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4'>Selected articles deleted successfully.</div>";
        } else {
            $message = "<div class='bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4'>Error deleting articles: " . $conn->error . "</div>";
        }
    } else {
        $message = "<div class='bg-yellow-100 border-l-4 border-yellow-500 text-yellow-700 p-4 mb-4'>No articles selected.</div>";
    }
}

// 3. Pagination Logic (Increased to 20)
$limit = 20; 
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $limit;

$count_sql = "SELECT COUNT(*) as total FROM articles";
$total_rows = $conn->query($count_sql)->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

$showing_start = ($total_rows > 0) ? $offset + 1 : 0;
$showing_end = min($offset + $limit, $total_rows);

// 4. Fetch Articles
$sql = "SELECT * FROM articles ORDER BY created_at DESC LIMIT $offset, $limit";
$result = $conn->query($sql);

// 5. User Data (For Header)
$user_id = $_SESSION['user_id'];
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();
$user_avatar = !empty($current_user['avatar']) ? "../" . $current_user['avatar'] : "../assets/images/avatars/placeholder.png";
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage Articles </title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Base Backgrounds and Text */
        html.night-mode body, html.night-mode .bg-white, html.night-mode .main_content { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode select, html.night-mode textarea { background-color: #111827 !important; color: #ffffff !important; border-color: #374151 !important; }
        html.night-mode .shadow, html.night-mode .rounded-md { box-shadow: none !important; border: 1px solid #374151 !important; }
        html.night-mode .bg-gray-50, html.night-mode .hover\:bg-gray-50:hover { background-color: #111827 !important; border-color: #374151 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600, html.night-mode label { color: #9ca3af !important; }
        html.night-mode h3, html.night-mode h4 { color: #ffffff !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <div class="breadcrumb-area justify-between py-0 sm:flex mb-8">
                    <div> 
                        <h3 class="md:text-2xl text-lg font-semibold mb-2"> News & Articles </h3>
                        <div class="breadcrumb">
                            <ul class="m-0">
                                <li><a href="dashboard.php">Dashboard</a></li> 
                                <li class="active"><a href="#">Articles</a></li>
                            </ul> 
                        </div>
                    </div>
                    <div class="self-center">
                        <a href="add-article.php" class="bg-blue-600 text-white px-4 py-2 rounded-md font-semibold hover:text-white"> 
                            Write New Article
                        </a>
                    </div>
                </div>

                <?php echo $message; ?>

                <form action="" method="POST" onsubmit="return confirm('Are you sure you want to delete the selected articles?');">
                    <div class="bg-white shadow rounded-md overflow-auto">
                        
                        <div class="flex justify-between items-center px-5 pt-5 mb-5">
                            <h3 class="font-semibold text-lg capitalize"> Articles List </h3>
                            <!-- Bulk Delete Button -->
                            <button type="submit" name="bulk_delete" class="bg-red-500 text-white px-4 py-2 rounded-md text-sm font-semibold hover:bg-red-600 transition flex items-center">
                                <ion-icon name="trash-outline" class="mr-2"></ion-icon> Delete Selected
                            </button>
                        </div>
                        
                        <table class="sm:table-fixed w-full border-b">
                            <thead>
                                <tr class="bg-gray-50 sm:text-base text-sm text-black border-b">
                                    <th class="w-12 p-3 text-center"><input type="checkbox" id="selectAll" class="h-4 w-4"></th>
                                    <th class="w-1/12 p-3 font-medium">ID</th>
                                    <th class="w-5/12 p-3 font-medium">Title</th>
                                    <th class="w-2/12 p-3 font-medium text-right">Category</th>
                                    <th class="w-2/12 p-3 font-medium text-right">Source</th>
                                    <th class="w-2/12 p-3 font-medium text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($result->num_rows > 0): ?>
                                    <?php while($row = $result->fetch_assoc()): 
                                         $img_src = $row['image'];
                                         if (filter_var($img_src, FILTER_VALIDATE_URL)) {
                                             $display_img = $img_src;
                                         } else {
                                             $display_img = "../" . ltrim(str_replace("../", "", $img_src), '/');
                                         }
                                         if (empty($img_src)) $display_img = "../assets/images/blog/blog-1.jpg";

                                         $source_badge = ($row['is_automated'] == 1) ? '<span class="bg-gray-100 text-gray-600 px-2 py-1 rounded text-xs">Auto</span>' : '<span class="bg-blue-100 text-blue-600 px-2 py-1 rounded text-xs">Manual</span>';
                                    ?>
                                        <tr class="hover:bg-gray-50 transition border-b">
                                            <td class="p-3 text-center">
                                                <input type="checkbox" name="selected_ids[]" value="<?php echo $row['id']; ?>" class="article-checkbox h-4 w-4">
                                            </td>
                                            <td class="p-3"> <?php echo $row['id']; ?> </td>
                                            <td class="flex items-center space-x-3 p-3"> 
                                                <img src="<?php echo htmlspecialchars($display_img); ?>" alt="Img" class="w-14 h-10 rounded object-cover border hidden md:block"> 
                                                <div class="flex-1 min-w-0">
                                                    <div class="font-semibold line-clamp-2"> <?php echo htmlspecialchars($row['title']); ?> </div>
                                                    <div class="text-xs text-gray-500"><?php echo date("M d, Y", strtotime($row['created_at'])); ?></div>
                                                </div>
                                            </td>
                                            <td class="p-3 text-right"> <?php echo htmlspecialchars($row['category']); ?> </td>
                                            <td class="p-3 text-right"> <?php echo $source_badge; ?> </td>
                                            <td class="p-3 text-right space-x-1"> 
                                                <a href="edit-article.php?id=<?php echo $row['id']; ?>" class="bg-gray-100 text-gray-500 hover:bg-gray-200 p-2 rounded-full inline-block" title="Edit">
                                                    <ion-icon name="create-outline"></ion-icon>
                                                </a>
                                                <a href="delete-article.php?id=<?php echo $row['id']; ?>" class="bg-red-100 text-red-500 hover:bg-red-200 p-2 rounded-full inline-block" onclick="return confirm('Delete this article?');" title="Delete">
                                                    <ion-icon name="trash-outline"></ion-icon>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" class="p-10 text-center text-gray-500">No articles found.</td></tr>
                                <?php endif; ?>
                            </tbody> 
                        </table>
                        
                        <!-- Pagination -->
                        <div class="flex items-center justify-between sm:flex-row flex-col mt-2 p-6">
                            <p class="mb-3"> Showing <?php echo $showing_start; ?> to <?php echo $showing_end; ?> of <?php echo $total_rows; ?> entries </p>
                            <?php if ($total_pages > 1): ?>
                            <div class="border divide-x flex font-medium items-center rounded-md text-gray-600 bg-white">
                                <?php if($page > 1): ?><a href="?page=<?php echo $page-1; ?>" class="py-2 px-3 hover:bg-gray-100"><ion-icon name="chevron-back-outline"></ion-icon></a><?php endif; ?>
                                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                    <a href="?page=<?php echo $i; ?>" class="py-2 px-3 <?php echo ($i == $page) ? 'bg-blue-600 text-white' : 'hover:bg-gray-100'; ?>"> <?php echo $i; ?> </a> 
                                <?php endfor; ?>
                                <?php if($page < $total_pages): ?><a href="?page=<?php echo $page+1; ?>" class="py-2 px-3 hover:bg-gray-100"><ion-icon name="chevron-forward-outline"></ion-icon></a><?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>
            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>

    <script>
        // JavaScript to handle "Select All" functionality
        document.getElementById('selectAll').onclick = function() {
            var checkboxes = document.getElementsByClassName('article-checkbox');
            for (var checkbox of checkboxes) {
                checkbox.checked = this.checked;
            }
        }
    </script>
</body>
</html>