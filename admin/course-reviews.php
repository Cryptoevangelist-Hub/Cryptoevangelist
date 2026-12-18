<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$message = "";
$course_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// 2. Verify Course Exists & Fetch Title
if ($course_id > 0) {
    $c_stmt = $conn->prepare("SELECT title FROM courses WHERE id = ?");
    $c_stmt->bind_param("i", $course_id);
    $c_stmt->execute();
    $course_res = $c_stmt->get_result();
    
    if ($course_res->num_rows > 0) {
        $course_title = $course_res->fetch_assoc()['title'];
    } else {
        header("Location: courses.php"); 
        exit;
    }
} else {
    header("Location: courses.php");
    exit;
}

// 3. Handle Delete Review
if (isset($_GET['delete_review'])) {
    $review_id = intval($_GET['delete_review']);
    $stmt = $conn->prepare("DELETE FROM reviews WHERE id = ? AND course_id = ?");
    $stmt->bind_param("ii", $review_id, $course_id);
    
    if ($stmt->execute()) {
        $message = '<div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-4">Review Deleted.</div>';
    } else {
        $message = '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-4">Error deleting review.</div>';
    }
}

// 4. Fetch Reviews & Stats
$reviews_sql = "SELECT r.*, u.username, u.avatar 
                FROM reviews r 
                JOIN users u ON r.user_id = u.id 
                WHERE r.course_id = $course_id 
                ORDER BY r.created_at DESC";
$reviews_result = $conn->query($reviews_sql);

// Calculate Average
$avg_sql = "SELECT AVG(rating) as avg_rating, COUNT(*) as total_reviews FROM reviews WHERE course_id = $course_id";
$stats = $conn->query($avg_sql)->fetch_assoc();
$average = $stats['avg_rating'] ? round($stats['avg_rating'], 1) : 0;
$total = $stats['total_reviews'];
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage Reviews - Courseplus Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- Night Mode CSS -->
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-yellow-500 { color: #f59e0b !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">
                <div class="lg:w-10/12 mx-auto">

                    <!-- Breadcrumb -->
                    <div class="flex items-center mb-10">
                        <a href="courses.php" class="-ml-2 inline-flex p-1.5 text-xl hover:bg-gray-100 rounded-full transition">
                            <ion-icon name="chevron-back-outline"></ion-icon>
                        </a>
                        <h3 class="font-semibold md:text-xl text-lg ml-2"> 
                            Reviews for: <span class="text-blue-600"><?php echo htmlspecialchars($course_title); ?></span> 
                        </h3>
                    </div>

                    <?php echo $message; ?>

                    <!-- Stats Card -->
                    <div class="bg-white rounded-md shadow p-6 mb-8 flex items-center justify-between">
                        <div>
                            <h4 class="text-lg font-semibold">Course Rating</h4>
                            <p class="text-sm text-gray-500">Based on student feedback</p>
                        </div>
                        <div class="text-right">
                            <div class="text-3xl font-bold text-gray-800 flex items-center justify-end">
                                <span class="text-yellow-500 text-2xl mr-2">★</span> <?php echo $average; ?>
                            </div>
                            <div class="text-sm text-gray-500"><?php echo $total; ?> Reviews</div>
                        </div>
                    </div>
                    
                    <!-- Reviews List -->
                    <div>
                        <h4 class="text-lg font-semibold mb-4">Student Reviews</h4>
                        
                        <?php if($reviews_result->num_rows > 0): ?>
                            <div class="space-y-4">
                                <?php while($row = $reviews_result->fetch_assoc()): 
                                    // Avatar Fix
                                    $u_avatar = !empty($row['avatar']) ? $row['avatar'] : '../assets/images/avatars/placeholder.png';
                                    if(strpos($u_avatar, '../') === false) $u_avatar = "../" . $u_avatar;
                                ?>
                                <div class="bg-white rounded-md shadow p-5 hover:shadow-md transition">
                                    <div class="flex justify-between items-start">
                                        <div class="flex space-x-4">
                                            <!-- User Image -->
                                            <img src="<?php echo htmlspecialchars($u_avatar); ?>" class="w-12 h-12 rounded-full object-cover border">
                                            
                                            <div>
                                                <h5 class="text-base font-semibold"> <?php echo htmlspecialchars($row['username']); ?> </h5>
                                                
                                                <!-- Stars -->
                                                <div class="flex text-yellow-500 text-sm my-1">
                                                    <?php for($i=1; $i<=5; $i++): ?>
                                                        <ion-icon name="<?php echo ($i <= $row['rating']) ? 'star' : 'star-outline'; ?>"></ion-icon>
                                                    <?php endfor; ?>
                                                </div>
                                                
                                                <div class="text-xs text-gray-400"> <?php echo date("F j, Y", strtotime($row['created_at'])); ?> </div>
                                            </div>
                                        </div>
                                        
                                        <!-- Delete Action -->
                                        <a href="?id=<?php echo $course_id; ?>&delete_review=<?php echo $row['id']; ?>" onclick="return confirm('Delete this review permanently?');" class="text-gray-400 hover:text-red-500 p-2 rounded-full hover:bg-red-50 transition" title="Delete Review">
                                            <ion-icon name="trash-outline" class="text-xl"></ion-icon>
                                        </a>
                                    </div>
                                    
                                    <div class="mt-3 text-gray-600 border-t pt-3">
                                        <p> <?php echo nl2br(htmlspecialchars($row['comment'])); ?> </p>
                                    </div>
                                </div>
                                <?php endwhile; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-center p-10 bg-gray-50 border border-dashed rounded-md text-gray-500">
                                <div class="text-4xl mb-2"><ion-icon name="star-outline"></ion-icon></div>
                                <p>No reviews yet.</p>
                            </div>
                        <?php endif; ?>
                    </div>

                </div>
            </div>
            
            <!-- Footer Content -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- Sidebar -->
        <?php include 'includes/sidebar.php'; ?>

    </div>

    <!-- Scripts -->
    <?php include 'includes/footer.php'; ?>

</body>
</html>