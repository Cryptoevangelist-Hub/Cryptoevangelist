<?php
session_start();
require_once 'db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// 2. Fetch Instructors Logic
// We fetch users who have role 'Admin' or 'Instructor'
$sql = "SELECT id, username, email, avatar, role, 
        (SELECT COUNT(*) FROM courses WHERE instructor_name = users.username) as course_count
        FROM users 
        WHERE role IN ('Admin', 'Instructor')
        ORDER BY created_at DESC";
$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Instructors - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Night Mode Overrides */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af !important; }
        html.night-mode .bg-gray-50 { background-color: #111827 !important; border-color: #374151 !important; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="is-verticle">

        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <!-- Breadcrumb -->
                <div class="breadcrumb-area py-0 md:mb-10 mb-6 justify-between sm:flex">
                    <div> 
                        <h3 class="md:text-2xl text-lg font-semibold mb-2"> Expert Instructors </h3>
                        <div class="breadcrumb">
                            <ul class="m-0">
                                <li><a href="student-dashboard.php">Dashboard</a></li> 
                                <li class="active"><a href="#">Instructors</a></li>
                            </ul> 
                        </div>
                    </div>
                </div>

                <!-- Instructors Grid -->
                <div class="grid lg:grid-cols-3 md:grid-cols-2 gap-6">

                    <?php if ($result->num_rows > 0): ?>
                        <?php while($inst = $result->fetch_assoc()): 
                            $img = !empty($inst['avatar']) ? $inst['avatar'] : "assets/images/avatars/placeholder.png";
                            
                            // Smart Avatar Logic (Fix Google/Facebook links)
                            if (!filter_var($img, FILTER_VALIDATE_URL) && strpos($img, '../') === false) {
                                $img = str_replace("../", "", $img); // Clean relative path
                            }

                            $courses_count = $inst['course_count']; 
                            
                            // Role Badge Color
                            $role_badge = ($inst['role'] == 'Admin') ? 'bg-red-100 text-red-600' : 'bg-blue-100 text-blue-600';
                        ?>
                        <!-- Single Instructor Card -->
                        <div class="bg-white rounded-lg shadow-sm border border-gray-100 p-6 hover:shadow-md transition group">
                            
                            <div class="flex items-center space-x-4 mb-4">
                                <a href="profile-public.php?username=<?php echo urlencode($inst['username']); ?>">
                                    <img src="<?php echo htmlspecialchars($img); ?>" alt="" class="w-16 h-16 rounded-full object-cover border-2 border-gray-100 group-hover:border-blue-200 transition">
                                </a>
                                <div class="flex-1 min-w-0">  
                                    <h5 class="text-lg font-bold text-gray-900 truncate">
                                        <a href="profile-public.php?username=<?php echo urlencode($inst['username']); ?>" class="hover:text-blue-600 transition">
                                            <?php echo htmlspecialchars($inst['username']); ?>
                                        </a>
                                    </h5>
                                    <span class="inline-block mt-1 px-2 py-0.5 rounded text-xs font-bold uppercase tracking-wider <?php echo $role_badge; ?>">
                                        <?php echo htmlspecialchars($inst['role']); ?>
                                    </span>
                                </div>
                            </div>
                            
                            <div class="grid grid-cols-2 gap-4 border-t border-gray-100 pt-4 mb-4">
                                <div class="text-center">
                                    <span class="block font-bold text-lg text-gray-800"><?php echo $courses_count; ?></span>
                                    <span class="text-xs text-gray-500 uppercase font-semibold">Courses</span>
                                </div>
                                <div class="text-center border-l border-gray-100">
                                    <!-- Placeholder for Rating (Can be dynamic later) -->
                                    <span class="block font-bold text-lg text-yellow-500 flex justify-center items-center gap-1">
                                        4.9 <ion-icon name="star" class="text-sm"></ion-icon>
                                    </span>
                                    <span class="text-xs text-gray-500 uppercase font-semibold">Rating</span>
                                </div>
                            </div>

                            <div class="flex space-x-3">
                                <a href="profile-public.php?username=<?php echo urlencode($inst['username']); ?>" class="flex-1 bg-gray-50 text-gray-700 py-2 rounded-md font-bold text-sm text-center hover:bg-gray-100 transition"> 
                                    View Profile
                                </a>
                                
                                <?php if($user_id != $inst['id']): ?>
                                <a href="messages.php?chat_id=<?php echo $inst['id']; ?>" class="flex-1 bg-blue-600 text-white py-2 rounded-md font-bold text-sm text-center hover:bg-blue-700 transition flex items-center justify-center gap-2"> 
                                    <ion-icon name="chatbubble-ellipses-outline" class="text-lg"></ion-icon> Message
                                </a>
                                <?php endif; ?>
                            </div>

                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-3 text-center p-10 bg-white rounded shadow text-gray-500">
                            No instructors found.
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