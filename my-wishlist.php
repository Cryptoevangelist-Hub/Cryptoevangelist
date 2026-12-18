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

// 3. Fetch Wishlist Items
// Join wishlist table with courses table to get course details
$sql = "SELECT c.id, c.title, c.thumbnail, c.price, c.instructor_name, c.category, w.created_at as saved_at 
        FROM wishlist w 
        JOIN courses c ON w.course_id = c.id 
        WHERE w.user_id = ? 
        ORDER BY w.created_at DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>My Wishlist - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <script>
        if (localStorage.getItem('gmtNightMode')) {
            document.documentElement.className += ' night-mode';
        }
    </script>
    <style>
        /* Night Mode Overrides */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .border-b { border-color: #374151 !important; }
    </style>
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
                        <h3 class="text-2xl font-semibold"> My Wishlist </h3>
                        <p class="text-sm text-gray-500 mt-1"> Courses you've saved for later. </p>
                    </div>
                </div>

                <!-- Course Grid -->
                <div class="grid md:grid-cols-3 gap-6">

                    <?php if ($result->num_rows > 0): ?>
                        <?php while($row = $result->fetch_assoc()): 
                             $img = !empty($row['thumbnail']) ? $row['thumbnail'] : "assets/images/courses/img-1.jpg";
                             // Remove path dots if present
                             $img = str_replace("../", "", $img);
                        ?>
                        
                        <!-- Single Wishlist Item -->
                        <div class="bg-white shadow-md rounded-md overflow-hidden group relative">
                            <div class="relative">
                                <a href="course-details.php?id=<?php echo $row['id']; ?>">
                                    <img src="<?php echo htmlspecialchars($img); ?>" alt="" class="w-full h-44 object-cover transform group-hover:scale-105 transition duration-200">
                                </a>
                                <!-- Remove Button -->
                                <a href="wishlist-toggle.php?id=<?php echo $row['id']; ?>" class="absolute top-2 right-2 bg-white p-2 rounded-full text-red-500 shadow-md hover:bg-red-50" title="Remove from Wishlist">
                                    <ion-icon name="heart"></ion-icon>
                                </a>
                            </div>
                            
                            <div class="p-4">
                                <a href="course-details.php?id=<?php echo $row['id']; ?>" class="font-semibold text-lg line-clamp-2 hover:text-blue-600 transition"> 
                                    <?php echo htmlspecialchars($row['title']); ?> 
                                </a>
                                
                                <div class="flex justify-between items-center mt-3 text-sm text-gray-500">
                                    <span> <?php echo htmlspecialchars($row['instructor_name']); ?> </span>
                                    <span class="font-bold text-gray-900"> 
                                        <?php echo ($row['price'] > 0) ? '$' . $row['price'] : 'Free'; ?> 
                                    </span>
                                </div>
                                
                                <div class="mt-4 border-t pt-3 flex justify-between items-center">
                                    <span class="text-xs text-gray-400"> Saved <?php echo date("M d", strtotime($row['saved_at'])); ?> </span>
                                    <a href="course-details.php?id=<?php echo $row['id']; ?>" class="text-blue-600 font-medium text-sm hover:underline"> View Course </a>
                                </div>
                            </div>
                        </div>
                        <!-- End Item -->

                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-3 text-center py-16 bg-white rounded-md shadow">
                            <div class="mb-4 text-5xl text-gray-200"><ion-icon name="heart-dislike-outline"></ion-icon></div>
                            <h3 class="text-xl font-semibold text-gray-600">Your wishlist is empty</h3>
                            <p class="text-gray-500 mb-6">Explore courses and save them here to watch later.</p>
                            <a href="courses.php" class="bg-blue-600 text-white px-6 py-2.5 rounded-md font-medium hover:bg-blue-700 transition">Browse Courses</a>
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
 
</body>
</html>