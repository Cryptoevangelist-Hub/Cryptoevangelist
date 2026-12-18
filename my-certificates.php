<?php
session_start();
require_once 'db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) { header("Location: login.php"); exit; }
$user_id = $_SESSION['user_id'];

// 2. Fetch User Data
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();
$user_avatar = !empty($current_user['avatar']) ? $current_user['avatar'] : "assets/images/avatars/placeholder.png";

$all_achievements = [];

// =======================================================================
// 3. FETCH MASTER DIPLOMAS (Roadmap Completions)
// =======================================================================
$path_sql = "SELECT lp.id, lp.title, lp.thumbnail 
             FROM user_learning_paths ulp 
             JOIN learning_paths lp ON ulp.path_id = lp.id 
             WHERE ulp.user_id = $user_id";
$path_res = $conn->query($path_sql);

if ($path_res) {
    while ($path = $path_res->fetch_assoc()) {
        $pid = $path['id'];
        
        // Count required courses
        $req_count = $conn->query("SELECT COUNT(*) FROM learning_path_courses WHERE learning_path_id = $pid AND (is_required = 1 OR is_required IS NULL)")->fetch_row()[0];
        
        if ($req_count > 0) {
            // Count earned certs for this specific path
            $earned_count = $conn->query("SELECT COUNT(DISTINCT course_id) FROM certificates 
                                          WHERE user_id = $user_id 
                                          AND course_id IN (SELECT course_id FROM learning_path_courses WHERE learning_path_id = $pid AND (is_required = 1 OR is_required IS NULL))")->fetch_row()[0];
            
            // If they have all required certs, they earned the Master Diploma!
            if ($earned_count >= $req_count) {
                // Get the date of the LAST certificate earned to use as the Diploma issue date
                $last_cert_date = $conn->query("SELECT MAX(issued_at) FROM certificates WHERE user_id = $user_id AND course_id IN (SELECT course_id FROM learning_path_courses WHERE learning_path_id = $pid)")->fetch_row()[0];
                $issue_date = $last_cert_date ? $last_cert_date : date('Y-m-d H:i:s');
                
                $all_achievements[] = [
                    'type' => 'roadmap',
                    'title' => $path['title'],
                    'thumbnail' => !empty($path['thumbnail']) ? str_replace('../', '', $path['thumbnail']) : 'assets/images/courses/img-1.jpg',
                    'issued_at' => $issue_date,
                    'code' => 'CEH-PRO-' . date("Y", strtotime($issue_date)) . '-' . $user_id . $pid,
                    'link' => 'master-certificate.php?code=' . base64_encode($user_id . '-' . $pid)
                ];
            }
        }
    }
}

// =======================================================================
// 4. FETCH REGULAR CERTIFICATES (Single Courses)
// =======================================================================
$sql = "SELECT c.*, co.title, co.thumbnail 
        FROM certificates c 
        JOIN courses co ON c.course_id = co.id 
        WHERE c.user_id = $user_id";
$res = $conn->query($sql);

if ($res) {
    while($row = $res->fetch_assoc()) {
        $all_achievements[] = [
            'type' => 'course',
            'title' => $row['title'],
            'thumbnail' => !empty($row['thumbnail']) ? str_replace("../", "", $row['thumbnail']) : 'assets/images/courses/img-1.jpg',
            'issued_at' => $row['issued_at'],
            'code' => $row['certificate_code'],
            'link' => 'certificate-view.php?code=' . $row['certificate_code']
        ];
    }
}

// 5. SORT ALL ACHIEVEMENTS BY DATE (Newest First)
usort($all_achievements, function($a, $b) {
    return strtotime($b['issued_at']) - strtotime($a['issued_at']);
});
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>My Certificates - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style> 
        html.night-mode body, html.night-mode .main_content { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .bg-white { background-color: #111318 !important; border-color: #1f2937 !important; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-800 { color: #d1d5db !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .border-gray-200, html.night-mode .border-gray-100 { border-color: #1f2937 !important; }
    </style>
    <script> if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode'; </script>
</head>
<body class="bg-gray-50">

    <div id="wrapper" class="is-verticle">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container p-4 md:p-8 max-w-7xl mx-auto">
                
                <div class="mb-8">
                    <h3 class="text-2xl md:text-3xl font-black text-gray-900 flex items-center gap-2">
                        <ion-icon name="ribbon" class="text-blue-600"></ion-icon> My Achievements
                    </h3>
                    <p class="text-sm text-gray-500 mt-1">Official credentials for your completed courses and roadmaps.</p>
                </div>

                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <?php if (!empty($all_achievements)): ?>
                        <?php foreach($all_achievements as $ach): 
                            $is_roadmap = ($ach['type'] === 'roadmap');
                        ?>
                        
                        <div class="bg-white rounded-2xl shadow-sm hover:shadow-md transition border <?php echo $is_roadmap ? 'border-yellow-400' : 'border-gray-200'; ?> relative overflow-hidden group p-5">
                            
                            <!-- Premium Roadmap Glow -->
                            <?php if($is_roadmap): ?>
                                <div class="absolute -right-6 -top-6 w-24 h-24 bg-yellow-500/10 rounded-full blur-xl pointer-events-none"></div>
                            <?php endif; ?>

                            <div class="flex items-center space-x-4 mb-5 relative z-10">
                                <div class="w-16 h-16 rounded-xl overflow-hidden flex-shrink-0 shadow-sm border border-gray-100 dark:border-gray-800">
                                    <img src="<?php echo htmlspecialchars($ach['thumbnail']); ?>" class="w-full h-full object-cover">
                                </div>
                                <div class="flex-1">
                                    <?php if($is_roadmap): ?>
                                        <div class="text-[9px] font-black uppercase tracking-widest text-yellow-600 mb-1 flex items-center gap-1">
                                            <ion-icon name="trophy"></ion-icon> Professional Diploma
                                        </div>
                                    <?php else: ?>
                                        <div class="text-[9px] font-black uppercase tracking-widest text-blue-600 mb-1 flex items-center gap-1">
                                            <ion-icon name="checkmark-circle"></ion-icon> Course Certificate
                                        </div>
                                    <?php endif; ?>
                                    
                                    <h4 class="font-bold text-gray-900 text-sm leading-tight line-clamp-2"><?php echo htmlspecialchars($ach['title']); ?></h4>
                                </div>
                            </div>
                            
                            <div class="border-t border-gray-100 dark:border-gray-800 pt-4 flex justify-between items-center relative z-10">
                                <div>
                                    <span class="block text-[10px] font-bold text-gray-400 uppercase tracking-widest mb-0.5">Date Issued</span>
                                    <span class="text-xs font-bold text-gray-700 dark:text-gray-300"><?php echo date("M d, Y", strtotime($ach['issued_at'])); ?></span>
                                </div>
                                
                                <a href="<?php echo htmlspecialchars($ach['link']); ?>" target="_blank" class="<?php echo $is_roadmap ? 'bg-yellow-500 hover:bg-yellow-600 text-black shadow-yellow-500/20' : 'bg-blue-600 hover:bg-blue-700 text-white shadow-blue-500/20'; ?> px-4 py-2 rounded-lg text-xs font-bold shadow-lg transition flex items-center gap-1.5 transform group-hover:-translate-y-0.5">
                                    <ion-icon name="download-outline"></ion-icon> View
                                </a>
                            </div>
                            
                            <!-- ID Tag -->
                            <div class="mt-4 text-center">
                                <span class="text-[9px] font-mono text-gray-400 bg-gray-50 dark:bg-gray-800/50 px-2 py-1 rounded">ID: <?php echo $ach['code']; ?></span>
                            </div>
                        </div>

                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="col-span-full text-center py-16 bg-white dark:bg-[#111318] rounded-2xl shadow-sm border border-gray-200 dark:border-gray-800">
                            <div class="w-20 h-20 bg-gray-50 dark:bg-gray-800 rounded-full flex items-center justify-center text-4xl text-gray-400 mx-auto mb-4">
                                <ion-icon name="medal-outline"></ion-icon>
                            </div>
                            <h3 class="text-lg font-bold text-gray-900 mb-1">No Achievements Yet</h3>
                            <p class="text-sm text-gray-500 mb-6">Complete a course to earn your first official certificate!</p>
                            <a href="courses.php" class="bg-blue-600 text-white px-6 py-2.5 rounded-xl font-bold shadow-lg hover:bg-blue-700 transition">Explore Courses</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>
        
        <?php include 'includes/sidebar.php'; ?>
    </div>
    
    <?php include 'includes/footer.php'; ?>
    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>