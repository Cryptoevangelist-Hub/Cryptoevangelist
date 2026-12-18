<?php
session_start();
require_once 'db.php';

// 1. SECURITY & AUTHENTICATION
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// 2. RUN BADGE ENGINE (Auto-award badges based on latest stats)
if (file_exists('includes/badge_engine.php')) {
    include 'includes/badge_engine.php';
}

// 3. FETCH USER DETAILS
$stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();

// Data Sanitization & Defaults
$full_name = trim($user['first_name'] . ' ' . $user['last_name']);
if (empty($full_name)) $full_name = $user['username'];
$avatar = !empty($user['avatar']) ? $user['avatar'] : 'assets/images/avatars/placeholder.png';
$bio = !empty($user['bio']) ? $user['bio'] : 'No biography added yet.';
$location = !empty($user['location']) ? $user['location'] : 'Unknown Location';
$phone = !empty($user['phone']) ? $user['phone'] : 'Not set';
$join_date = date("F Y", strtotime($user['created_at']));

// 4. FETCH COURSES & CALCULATE PROGRESS
$in_progress_courses = [];
$completed_courses = [];
$total_certificates = 0;

$c_sql = "SELECT c.id, c.title, c.thumbnail, c.instructor_name, 
          (SELECT COUNT(*) FROM lessons WHERE course_id = c.id) as total_lessons,
          (SELECT COUNT(*) FROM course_progress WHERE course_id = c.id AND user_id = ?) as completed_lessons
          FROM enrollments e 
          JOIN courses c ON e.course_id = c.id 
          WHERE e.user_id = ? 
          ORDER BY e.enrolled_at DESC";

$c_stmt = $conn->prepare($c_sql);
$c_stmt->bind_param("ii", $user_id, $user_id);
$c_stmt->execute();
$c_result = $c_stmt->get_result();

while ($row = $c_result->fetch_assoc()) {
    $percent = ($row['total_lessons'] > 0) ? round(($row['completed_lessons'] / $row['total_lessons']) * 100) : 0;
    $row['percent'] = $percent;
    
    if ($percent >= 100) {
        $completed_courses[] = $row;
        // Check for certificate existence
        $cert_check = $conn->query("SELECT id FROM certificates WHERE user_id = $user_id AND course_id = " . $row['id']);
        if ($cert_check->num_rows > 0) $total_certificates++;
    } else {
        $in_progress_courses[] = $row;
    }
}

// 5. FETCH BADGES
$badges = [];
$b_sql = "SELECT b.*, ub.earned_at FROM user_badges ub JOIN badges b ON ub.badge_id = b.id WHERE ub.user_id = ? ORDER BY ub.earned_at DESC";
$b_stmt = $conn->prepare($b_sql);
$b_stmt->bind_param("i", $user_id);
$b_stmt->execute();
$b_result = $b_stmt->get_result();
while($row = $b_result->fetch_assoc()) {
    $badges[] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>My Profile - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- Night Mode & Custom Styles -->
    <style>
        /* Badge Styles */
        .badge-card { transition: all 0.3s ease; }
        .badge-card:hover { transform: translateY(-5px); box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); }
        .bg-gold { background-color: #fbbf24; color: white; }
        
        /* Progress Bar Animation */
        .progress-bar { transition: width 1s ease-in-out; }
        
        /* Night Mode Overrides */
        html.night-mode body, html.night-mode .bg-white, html.night-mode .main_content {
            background-color: #1f2937 !important; color: #f3f4f6 !important;
        }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af !important; }
        html.night-mode .border-gray-200, html.night-mode .border-b, html.night-mode .border-t {
            border-color: #374151 !important;
        }
        html.night-mode .bg-gray-50, html.night-mode .bg-gray-100 { background-color: #111827 !important; }
        html.night-mode .shadow-md, html.night-mode .shadow { box-shadow: none !important; border: 1px solid #374151; }
        html.night-mode h1, html.night-mode h2, html.night-mode h3, html.night-mode h4 { color: white !important; }
    </style>
    <script>
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
</head>

<body>

    <div id="wrapper" class="is-verticle">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <!-- 1. PROFILE HEADER CARD -->
                <div class="bg-white rounded-md shadow-md mb-6 relative overflow-hidden group">
                    <!-- Cover Photo (Gradient) -->
                    <div class="h-36 bg-gradient-to-r from-blue-700 to-indigo-600 relative">
                        <div class="absolute right-4 top-4">
                            <a href="setting.php" class="bg-white bg-opacity-20 text-white px-3 py-1.5 rounded-md text-sm hover:bg-opacity-30 transition flex items-center backdrop-blur-sm">
                                <ion-icon name="settings-outline" class="mr-1"></ion-icon> Edit Profile
                            </a>
                        </div>
                    </div>
                    
                    <div class="px-8 pb-6">
                        <div class="flex flex-col md:flex-row items-center md:items-end -mt-14 mb-4">
                            <!-- Avatar -->
                            <div class="relative h-28 w-28 rounded-full border-4 border-white shadow-lg bg-white overflow-hidden">
                                <img src="<?php echo htmlspecialchars($avatar); ?>" class="w-full h-full object-cover">
                            </div>
                            
                            <!-- Name & Role -->
                            <div class="md:ml-6 text-center md:text-left mt-4 md:mt-0 flex-1">
                                <h2 class="text-2xl font-bold text-gray-800"> <?php echo htmlspecialchars($full_name); ?> </h2>
                                <div class="text-gray-500 text-sm mt-1 flex flex-col md:flex-row md:items-center gap-2 md:gap-4">
                                    <span class="flex items-center justify-center md:justify-start">
                                        <ion-icon name="person-circle-outline" class="mr-1"></ion-icon> <?php echo htmlspecialchars($user['role']); ?>
                                    </span>
                                    <span class="flex items-center justify-center md:justify-start">
                                        <ion-icon name="location-outline" class="mr-1"></ion-icon> <?php echo htmlspecialchars($location); ?>
                                    </span>
                                    <span class="flex items-center justify-center md:justify-start">
                                        <ion-icon name="calendar-outline" class="mr-1"></ion-icon> Joined <?php echo $join_date; ?>
                                    </span>
                                </div>
                            </div>
                            
                            <!-- Quick Socials (Auto-Fix Links) -->
                            <div class="mt-4 md:mt-0 flex space-x-3 text-xl text-gray-400">
                                <?php 
                                    // Helper: Force HTTPS if missing
                                    if (!function_exists('fix_social_link')) {
                                        function fix_social_link($url) {
                                            $url = trim($url);
                                            if (empty($url)) return '';
                                            // Check if it starts with http:// or https://
                                            if (!preg_match("~^(?:f|ht)tps?://~i", $url)) {
                                                $url = "https://" . $url;
                                            }
                                            return htmlspecialchars($url);
                                        }
                                    }
                                ?>

                                <?php if(!empty($user['facebook'])): ?>
                                    <a href="<?php echo fix_social_link($user['facebook']); ?>" target="_blank" class="hover:text-blue-600 transition"><ion-icon name="logo-facebook"></ion-icon></a>
                                <?php endif; ?>

                                <?php if(!empty($user['twitter'])): ?>
                                    <a href="<?php echo fix_social_link($user['twitter']); ?>" target="_blank" class="hover:text-blue-400 transition"><ion-icon name="logo-twitter"></ion-icon></a>
                                <?php endif; ?>

                                <?php if(!empty($user['linkedin'])): ?>
                                    <a href="<?php echo fix_social_link($user['linkedin']); ?>" target="_blank" class="hover:text-blue-700 transition"><ion-icon name="logo-linkedin"></ion-icon></a>
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <!-- Mini Bio -->
                        <div class="border-t pt-4 mt-4">
                            <h4 class="font-semibold text-sm mb-2 text-gray-700 uppercase tracking-wide">About Me</h4>
                            <p class="text-gray-600 text-sm leading-relaxed">
                                <?php echo nl2br(htmlspecialchars($bio)); ?>
                            </p>
                            <?php if($phone != 'Not set'): ?>
                                <div class="mt-3 text-sm text-gray-500 flex items-center">
                                    <ion-icon name="call-outline" class="mr-2"></ion-icon> <?php echo htmlspecialchars($phone); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- 2. NAVIGATION TABS -->
                <div class="flex items-center justify-between mb-4">
                    <nav class="cd-secondary-nav nav-small">
                        <ul uk-switcher="connect: #profile-content; animation: uk-animation-fade">
                            <li><a href="#" class="lg:px-2"> Overview </a></li>
                            <li><a href="#" class="lg:px-2"> Courses (<?php echo count($in_progress_courses) + count($completed_courses); ?>) </a></li>
                            <li><a href="#" class="lg:px-2"> Badges (<?php echo count($badges); ?>) </a></li>
                        </ul>
                    </nav>
                </div>

                <!-- 3. TAB CONTENT -->
                <div class="uk-switcher" id="profile-content">
                    
                    <!-- TAB A: OVERVIEW -->
                    <div>
                        <!-- Stats Row -->
                        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
                            <div class="bg-white p-4 rounded-md shadow border border-gray-100 flex items-center">
                                <div class="bg-blue-100 text-blue-600 p-2 rounded-full mr-3 text-xl"><ion-icon name="play-circle"></ion-icon></div>
                                <div>
                                    <div class="text-xl font-bold"><?php echo count($in_progress_courses); ?></div>
                                    <div class="text-xs text-gray-500">In Progress</div>
                                </div>
                            </div>
                            <div class="bg-white p-4 rounded-md shadow border border-gray-100 flex items-center">
                                <div class="bg-green-100 text-green-600 p-2 rounded-full mr-3 text-xl"><ion-icon name="checkmark-circle"></ion-icon></div>
                                <div>
                                    <div class="text-xl font-bold"><?php echo count($completed_courses); ?></div>
                                    <div class="text-xs text-gray-500">Completed</div>
                                </div>
                            </div>
                            <div class="bg-white p-4 rounded-md shadow border border-gray-100 flex items-center">
                                <div class="bg-yellow-100 text-yellow-600 p-2 rounded-full mr-3 text-xl"><ion-icon name="medal"></ion-icon></div>
                                <div>
                                    <div class="text-xl font-bold"><?php echo $total_certificates; ?></div>
                                    <div class="text-xs text-gray-500">Certificates</div>
                                </div>
                            </div>
                            <div class="bg-white p-4 rounded-md shadow border border-gray-100 flex items-center">
                                <div class="bg-purple-100 text-purple-600 p-2 rounded-full mr-3 text-xl"><ion-icon name="trophy"></ion-icon></div>
                                <div>
                                    <div class="text-xl font-bold"><?php echo count($badges); ?></div>
                                    <div class="text-xs text-gray-500">Badges</div>
                                </div>
                            </div>
                        </div>

                        <!-- Recent Activity / Continue Learning -->
                        <?php if (!empty($in_progress_courses)): 
                            $last_course = $in_progress_courses[0];
                            $img = !empty($last_course['thumbnail']) ? str_replace("../", "", $last_course['thumbnail']) : "assets/images/courses/img-1.jpg";
                        ?>
                        <div class="bg-white p-6 rounded-md shadow mb-6">
                            <h3 class="text-lg font-bold mb-4">Jump Back In</h3>
                            <div class="flex flex-col md:flex-row gap-4 items-center">
                                <img src="<?php echo htmlspecialchars($img); ?>" class="w-full md:w-48 h-28 object-cover rounded-md">
                                <div class="flex-1 w-full">
                                    <h4 class="font-bold text-base"><?php echo htmlspecialchars($last_course['title']); ?></h4>
                                    <p class="text-sm text-gray-500 mb-2">By <?php echo htmlspecialchars($last_course['instructor_name']); ?></p>
                                    
                                    <div class="flex items-center justify-between text-xs mb-1 text-gray-500">
                                        <span><?php echo $last_course['percent']; ?>% Complete</span>
                                        <span><?php echo $last_course['completed_lessons']; ?>/<?php echo $last_course['total_lessons']; ?> Lessons</span>
                                    </div>
                                    <div class="relative bg-gray-200 rounded-full h-2 w-full">
                                        <div class="bg-blue-600 h-2 rounded-full progress-bar" style="width: <?php echo $last_course['percent']; ?>%"></div>
                                    </div>
                                </div>
                                <a href="course-watch.php?id=<?php echo $last_course['id']; ?>" class="bg-blue-600 text-white px-6 py-2 rounded-md font-semibold hover:bg-blue-700 transition w-full md:w-auto text-center">Resume</a>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- TAB B: COURSES -->
                    <div>
                        <!-- Active Courses -->
                        <?php if (!empty($in_progress_courses)): ?>
                            <h3 class="text-lg font-bold mb-4 text-gray-700">In Progress</h3>
                            <div class="grid md:grid-cols-2 gap-6 mb-8">
                                <?php foreach ($in_progress_courses as $c): 
                                    $img = !empty($c['thumbnail']) ? str_replace("../", "", $c['thumbnail']) : "assets/images/courses/img-1.jpg";
                                ?>
                                <div class="bg-white rounded-md shadow p-4 flex gap-4">
                                    <img src="<?php echo htmlspecialchars($img); ?>" class="w-24 h-20 object-cover rounded-md flex-shrink-0">
                                    <div class="flex-1 min-w-0">
                                        <h4 class="font-bold text-sm truncate"><?php echo htmlspecialchars($c['title']); ?></h4>
                                        <div class="mt-3">
                                            <div class="flex justify-between text-xs mb-1 text-gray-500">
                                                <span>Progress</span>
                                                <span><?php echo $c['percent']; ?>%</span>
                                            </div>
                                            <div class="bg-gray-200 h-1.5 rounded-full w-full">
                                                <div class="bg-blue-500 h-1.5 rounded-full" style="width: <?php echo $c['percent']; ?>%"></div>
                                            </div>
                                        </div>
                                        <a href="course-watch.php?id=<?php echo $c['id']; ?>" class="text-xs font-semibold text-blue-600 mt-2 block hover:underline">Continue Learning &rarr;</a>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Completed Courses -->
                        <?php if (!empty($completed_courses)): ?>
                            <h3 class="text-lg font-bold mb-4 text-gray-700">Completed</h3>
                            <div class="grid md:grid-cols-3 gap-6">
                                <?php foreach ($completed_courses as $c): 
                                    $img = !empty($c['thumbnail']) ? str_replace("../", "", $c['thumbnail']) : "assets/images/courses/img-1.jpg";
                                ?>
                                <div class="bg-white rounded-md shadow overflow-hidden group">
                                    <div class="relative h-32">
                                        <img src="<?php echo htmlspecialchars($img); ?>" class="w-full h-full object-cover opacity-70 group-hover:opacity-100 transition">
                                        <div class="absolute inset-0 bg-black bg-opacity-30 flex items-center justify-center">
                                            <ion-icon name="checkmark-circle" class="text-4xl text-green-400 bg-white rounded-full"></ion-icon>
                                        </div>
                                    </div>
                                    <div class="p-4 text-center">
                                        <h4 class="font-bold text-sm truncate mb-2"><?php echo htmlspecialchars($c['title']); ?></h4>
                                        <a href="course-watch.php?id=<?php echo $c['id']; ?>" class="text-xs bg-gray-100 px-3 py-1 rounded text-gray-600 hover:bg-gray-200">Review Course</a>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if (empty($in_progress_courses) && empty($completed_courses)): ?>
                            <div class="text-center py-12 text-gray-500">
                                <ion-icon name="book-outline" class="text-4xl mb-2"></ion-icon>
                                <p>You haven't enrolled in any courses yet.</p>
                                <a href="index.php" class="text-blue-600 font-semibold">Browse Library</a>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- TAB C: BADGES -->
                    <div>
                        <?php if (!empty($badges)): ?>
                            <div class="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-5 gap-4">
                                <?php foreach ($badges as $badge): 
                                    $bg = "bg-" . ($badge['color'] ?? 'blue') . "-100";
                                    $txt = "text-" . ($badge['color'] ?? 'blue') . "-600";
                                ?>
                                <div class="bg-white rounded-md shadow p-4 text-center badge-card border border-gray-100 hover:border-blue-200">
                                    <div class="w-16 h-16 mx-auto rounded-full <?php echo $bg; ?> <?php echo $txt; ?> flex items-center justify-center text-3xl mb-3 shadow-inner">
                                        <ion-icon name="<?php echo htmlspecialchars($badge['icon']); ?>"></ion-icon>
                                    </div>
                                    <h4 class="font-bold text-gray-800 text-sm mb-1"><?php echo htmlspecialchars($badge['name']); ?></h4>
                                    <p class="text-[10px] text-gray-500 leading-tight mb-2 h-8 overflow-hidden"><?php echo htmlspecialchars($badge['description']); ?></p>
                                    <span class="text-[10px] uppercase font-bold text-gray-400 bg-gray-50 px-2 py-1 rounded">
                                        <?php echo date("M d, Y", strtotime($badge['earned_at'])); ?>
                                    </span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-center py-16 bg-white rounded-md shadow">
                                <div class="mb-4 text-6xl text-gray-200"><ion-icon name="trophy-outline"></ion-icon></div>
                                <h3 class="text-xl font-semibold text-gray-600">No Badges Yet</h3>
                                <p class="text-gray-500">Complete courses and participate in the community to earn achievements.</p>
                            </div>
                        <?php endif; ?>
                    </div>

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