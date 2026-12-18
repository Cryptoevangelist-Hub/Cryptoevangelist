<?php
session_start();
require_once 'db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// 2. Fetch User Data (For Header)
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();
$user_avatar = !empty($current_user['avatar']) ? $current_user['avatar'] : "assets/images/avatars/placeholder.png";

// 3. Fetch Bookmarked Articles
$sql = "SELECT a.* 
        FROM article_bookmarks ab 
        JOIN articles a ON ab.article_id = a.id 
        WHERE ab.user_id = ? 
        ORDER BY ab.id DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>My Bookmarks - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Night Mode Overrides */
        html.night-mode body, html.night-mode .bg-white, html.night-mode .sidebar {
            background-color: #1f2937 !important; color: #f3f4f6 !important;
        }
        html.night-mode .text-gray-500, html.night-mode .text-gray-900, html.night-mode h1, html.night-mode h2, html.night-mode h3, html.night-mode h4, html.night-mode p {
            color: #e5e7eb !important;
        }
        html.night-mode .shadow-md { box-shadow: none !important; border: 1px solid #374151; }
    </style>
    <script>
        if (localStorage.getItem('gmtNightMode')) {
            document.documentElement.className += ' night-mode';
        }
    </script>
</head>

<body>

    <div id="wrapper" class="is-verticle">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <div class="flex justify-between items-center mb-6">
                    <div>
                        <h3 class="text-2xl font-semibold"> My Bookmarks </h3>
                        <p class="text-sm text-gray-500 mt-1"> Articles you have saved for later reading. </p>
                    </div>
                </div>

                <!-- Articles Grid -->
                <div class="grid md:grid-cols-3 gap-6">

                    <?php if ($result->num_rows > 0): ?>
                        <?php while($row = $result->fetch_assoc()): 
                             $aid = $row['id'];
                             $img = !empty($row['image']) ? $row['image'] : "assets/images/blog/blog-1.jpg";
                             $img = str_replace("../", "", $img);
                             $read_link = !empty($row['slug']) ? "news/" . $row['slug'] : "article-read.php?id=" . $aid;
                        ?>
                        
                        <!-- Single Article Card -->
                        <div class="bg-white shadow-md rounded-md overflow-hidden group hover:shadow-lg transition flex flex-col h-full">
                            <div class="relative h-48 overflow-hidden">
                                <a href="<?php echo $read_link; ?>">
                                    <img src="<?php echo htmlspecialchars($img); ?>" alt="" class="w-full h-full object-cover transform group-hover:scale-110 transition duration-200">
                                </a>
                                <div class="absolute top-3 left-3 bg-blue-600 text-white text-xs px-2 py-1 rounded shadow-sm">
                                    <?php echo htmlspecialchars($row['category']); ?>
                                </div>
                            </div>
                            
                            <div class="p-4 flex flex-col flex-1">
                                <a href="<?php echo $read_link; ?>" class="font-bold text-lg leading-snug line-clamp-2 hover:text-blue-600 transition mb-2"> 
                                    <?php echo htmlspecialchars($row['title']); ?> 
                                </a>
                                
                                <div class="mt-auto pt-3 border-t flex justify-between items-center text-sm text-gray-500">
                                    <span> <?php echo date("M d, Y", strtotime($row['created_at'])); ?> </span>
                                    
                                    <!-- Remove Button (Toggle Bookmark) -->
                                    <button onclick="toggleBookmark(<?php echo $aid; ?>, this)" class="text-yellow-500 hover:text-gray-400 transition" title="Remove Bookmark">
                                        <ion-icon name="bookmark" class="text-xl"></ion-icon>
                                    </button>
                                </div>
                            </div>
                        </div>
                        <!-- End Item -->

                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-3 text-center py-16 bg-white rounded-md shadow">
                            <div class="mb-4 text-5xl text-gray-200"><ion-icon name="bookmark-outline"></ion-icon></div>
                            <h3 class="text-xl font-semibold text-gray-600">No bookmarks yet</h3>
                            <p class="text-gray-500 mb-6">Save articles to read them later.</p>
                            <a href="articles.php" class="bg-blue-600 text-white px-6 py-2.5 rounded-md font-medium hover:bg-blue-700 transition">Browse News</a>
                        </div>
                    <?php endif; ?>

                </div>
                
            </div>
           
            <!-- Footer -->
            <?php include 'includes/footer_content.php'; ?>

        </div>
 
        <!-- Sidebar -->
        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- Scripts -->
    <?php include 'includes/footer.php'; ?>

    <!-- Toggle Logic (Same as articles.php) -->
    <script>
        function toggleBookmark(articleId, btn) {
            let formData = new FormData();
            formData.append('action', 'toggle_bookmark');
            formData.append('article_id', articleId);

            fetch('includes/ajax_actions', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if(data.status === 'success') {
                    const icon = btn.querySelector('ion-icon');
                    // Visually toggle state (User can refresh to remove item completely)
                    if(data.bookmarked) {
                        icon.setAttribute('name', 'bookmark');
                        btn.classList.add('text-yellow-500');
                        btn.classList.remove('text-gray-400');
                    } else {
                        icon.setAttribute('name', 'bookmark-outline');
                        btn.classList.remove('text-yellow-500');
                        btn.classList.add('text-gray-400');
                    }
                }
            });
        }
    </script>
 
</body>
</html>