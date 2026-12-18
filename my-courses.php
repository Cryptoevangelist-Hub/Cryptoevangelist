<?php
session_start();
require_once 'db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// 2. Fetch System Settings (For LinkedIn Template)
$settings = [];
$set_res = $conn->query("SELECT setting_key, setting_value FROM system_settings");
while ($r = $set_res->fetch_assoc()) {
    $settings[$r['setting_key']] = $r['setting_value'];
}

// Fallback LinkedIn Template
$def_linkedin = "I just completed the \"{course_title}\" course on Crypto Evangelist Hub.\n\nExcited to continue building practical Web3 and digital skills for the future.\n\nLearned through @cryptoevangelistai\n\n#Web3 #Blockchain #CryptoEducation #DigitalSkills #CryptoEvangelistHub";
$linkedin_template = !empty($settings['linkedin_share_caption']) ? $settings['linkedin_share_caption'] : $def_linkedin;

// 3. Fetch User Data
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();
$user_avatar = !empty($current_user['avatar']) ? str_replace("../", "", $current_user['avatar']) : "assets/images/avatars/placeholder.png";

// 4. Fetch Enrolled Courses
$sql = "SELECT c.id, c.title, c.thumbnail, c.instructor_name, e.enrolled_at 
        FROM enrollments e 
        JOIN courses c ON e.course_id = c.id 
        WHERE e.user_id = ? 
        ORDER BY e.enrolled_at DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

$ongoing_courses = [];
$completed_courses = [];

while($row = $result->fetch_assoc()) {
    $cid = $row['id'];
    
    // A. Calculate Progress
    $tot_lessons = $conn->query("SELECT COUNT(*) FROM lessons WHERE course_id = $cid")->fetch_row()[0];
    $done_lessons = $conn->query("SELECT COUNT(DISTINCT lesson_id) FROM course_progress WHERE course_id = $cid AND user_id = $user_id")->fetch_row()[0];
    $percent = ($tot_lessons > 0) ? round(($done_lessons / $tot_lessons) * 100) : 0;
    
    // B. Check for Certificate
    $has_cert = false;
    $cert_code = "Pending Claim";
    $cert_date = "";
    
    $cert_res = $conn->query("SELECT certificate_code, issued_at FROM certificates WHERE user_id = $user_id AND course_id = $cid");
    if ($cert_res->num_rows > 0) {
        $has_cert = true;
        $c_data = $cert_res->fetch_assoc();
        $cert_code = $c_data['certificate_code'];
        $cert_date = date("M d, Y", strtotime($c_data['issued_at']));
    }

    // Add stats to row
    $row['percent'] = $percent;
    $row['total_lessons'] = $tot_lessons;
    $row['completed_lessons'] = $done_lessons;
    $row['has_certificate'] = $has_cert;
    $row['cert_code'] = $cert_code;
    $row['cert_date'] = $cert_date;
    
    // C. SORTING LOGIC
    if (($percent >= 100 && $tot_lessons > 0) || $has_cert) { 
        $completed_courses[] = $row;
    } else {
        $ongoing_courses[] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>My Courses & Achievements - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <script>if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }</script>
    <style>
        /* Night Mode Overrides */
        html.night-mode body, html.night-mode .bg-white, html.night-mode .sidebar, html.night-mode .header_inner { background-color: #1f2937 !important; color: #f3f4f6 !important; border-color: #374151 !important; }
        html.night-mode .text-black, html.night-mode .text-gray-500, html.night-mode .text-gray-600, html.night-mode h1, html.night-mode h2, html.night-mode h3, html.night-mode h4, html.night-mode h6, html.night-mode .font-semibold, html.night-mode ion-icon { color: #e5e7eb !important; }
        html.night-mode .shadow-md, html.night-mode .shadow { box-shadow: none !important; border: 1px solid #374151; }
        html.night-mode .bg-gray-100, html.night-mode .bg-gray-50, html.night-mode input, html.night-mode select, html.night-mode textarea { background-color: #111827 !important; color: #fff !important; border-color: #374151 !important; }
        html.night-mode .border-b, html.night-mode .border-gray-200, html.night-mode .border-gray-100 { border-color: #374151 !important; }
    </style>
</head>

<body>
    <div id="wrapper" class="is-verticle">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container max-w-6xl mx-auto">

                <!-- Page Header & Tab Navigation -->
                <div class="border-b items-end justify-between mb-6 md:mb-10 sm:flex">
                    <div class="flex-1 md:mb-0 mb-3">
                        <div class="text-2xl font-bold text-gray-900 md:mb-3"> My Dashboard </div>
                        <p class="text-gray-500 text-sm mt-1 mb-4">Track your progress and showcase your real-world digital skills.</p>
                        <nav class="cd-secondary-nav md:m-0 nav-small">
                            <ul id="my-courses-tabs-nav" uk-switcher="connect: #my-courses-tabs; animation: uk-animation-fade">
                                <li class="active"><a href="#" class="lg:px-4 font-bold text-base"> In Progress (<?php echo count($ongoing_courses); ?>) </a></li>
                                <li><a href="#" class="lg:px-4 font-bold text-base"> Achievements & Certs (<?php echo count($completed_courses); ?>) </a></li> 
                            </ul>
                        </nav> 
                    </div>
                </div>

                <ul id="my-courses-tabs" class="uk-switcher">
                    
                    <!-- ========================================== -->
                    <!-- TAB 1: IN PROGRESS COURSES                 -->
                    <!-- ========================================== -->
                    <li>
                        <div class="grid md:grid-cols-2 gap-6">
                            <?php if (!empty($ongoing_courses)): ?>
                                <?php foreach($ongoing_courses as $course): 
                                     $img = !empty($course['thumbnail']) ? str_replace("../", "", $course['thumbnail']) : "assets/images/courses/img-1.jpg";
                                ?>
                                <div class="bg-white shadow rounded-xl border border-gray-100 hover:shadow-md transition">
                                    <div class="flex relative p-2">
                                        <a href="course-watch.php?id=<?php echo $course['id']; ?>" class="md:w-36 overflow-hidden relative rounded-lg w-28 flex-shrink-0">
                                            <img src="<?php echo htmlspecialchars($img); ?>" alt="" class="w-full h-full absolute inset-0 object-cover">
                                            <img src="assets/images/icon-play.svg" class="w-10 h-10 uk-position-center" alt="">
                                        </a>
                                        <div class="flex-1 p-4">
                                            <a href="course-watch.php?id=<?php echo $course['id']; ?>" class="font-bold text-gray-900 line-clamp-2 mb-2 text-sm md:text-base hover:text-blue-600 transition"> 
                                                <?php echo htmlspecialchars($course['title']); ?> 
                                            </a>
                                            <div class="text-xs text-gray-500 mb-3"> 
                                                By <?php echo htmlspecialchars($course['instructor_name']); ?> 
                                            </div>
                                            <div class="flex items-center justify-between space-x-4 mt-auto">
                                                <div class="flex-1 relative">
                                                    <div class="mb-1 text-gray-400 text-xs font-medium flex justify-between"> 
                                                        <span><?php echo $course['percent']; ?>%</span>
                                                        <span><?php echo $course['completed_lessons']; ?>/<?php echo $course['total_lessons']; ?></span>  
                                                    </div>
                                                    <div class="relative bg-gray-100 rounded-full overflow-hidden w-full h-1.5"> 
                                                        <div class="h-full bg-blue-600 rounded-full" style="width: <?php echo $course['percent']; ?>%"></div>
                                                    </div>
                                                </div>
                                                <a href="course-watch.php?id=<?php echo $course['id']; ?>" class="flex items-center justify-center h-8 px-4 rounded-lg text-xs bg-gray-50 border border-gray-200 text-gray-700 font-bold hover:bg-blue-600 hover:text-white transition">
                                                    <?php echo ($course['percent'] > 0) ? "Resume" : "Start"; ?>
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="col-span-2 text-center py-16 bg-white rounded-xl shadow-sm border border-gray-100">
                                    <div class="w-16 h-16 bg-gray-50 rounded-full flex items-center justify-center mx-auto mb-4 border border-gray-100">
                                        <ion-icon name="rocket-outline" class="text-3xl text-gray-400"></ion-icon>
                                    </div>
                                    <h3 class="text-xl font-bold text-gray-900 mb-2">No courses in progress.</h3>
                                    <p class="text-gray-500 mb-6 text-sm">Ready to build a new skill? Start a course today.</p>
                                    <a href="courses.php" class="bg-blue-600 text-white px-8 py-3 rounded-lg font-bold hover:bg-blue-700 transition shadow-md">Explore Courses</a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </li>

                    <!-- ========================================== -->
                    <!-- TAB 2: ACHIEVEMENTS (NEW DESIGN)           -->
                    <!-- ========================================== -->
                    <li>
                        <!-- Smart Header & Search -->
                        <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center mb-8 gap-4 bg-gray-50 p-6 rounded-2xl border border-gray-100 shadow-sm">
                            <div>
                                <h3 class="text-2xl font-extrabold text-gray-900">My Achievements</h3>
                                <p class="text-sm text-gray-500 mt-1">Official certificates for your completed courses.</p>
                            </div>
                            <!-- Real-time JS Search Bar -->
                            <div class="relative w-full sm:w-80">
                                <ion-icon name="search-outline" class="absolute left-4 top-1/2 transform -translate-y-1/2 text-gray-400 text-lg"></ion-icon>
                                <input type="text" id="certSearch" onkeyup="filterCertificates()" placeholder="Search achievements..." class="w-full pl-11 pr-4 py-3 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 focus:border-transparent outline-none transition shadow-sm bg-white">
                            </div>
                        </div>

                        <!-- Achievements Grid -->
                        <div class="grid md:grid-cols-2 gap-8" id="certGrid">
                            <?php if (!empty($completed_courses)): ?>
                                <?php foreach($completed_courses as $course): 
                                    $img = !empty($course['thumbnail']) ? str_replace("../", "", $course['thumbnail']) : "assets/images/courses/img-1.jpg";
                                    
                                    // Generate Dynamic LinkedIn Share URL
                                    $linkedin_text = str_replace('{course_title}', $course['title'], $linkedin_template);
                                    $linkedin_url = "https://www.linkedin.com/feed/?shareActive=true&text=" . urlencode($linkedin_text);
                                ?>
                                
                                <!-- Premium Achievement Card -->
                                <div class="cert-card bg-white rounded-2xl border border-gray-200 shadow-sm p-6 lg:p-8 hover:shadow-lg transition-all duration-300 flex flex-col h-full" data-title="<?php echo strtolower(htmlspecialchars($course['title'])); ?>">
                                    
                                    <!-- Course Info -->
                                    <div class="flex items-center gap-5 mb-6">
                                        <div class="w-20 h-20 rounded-xl overflow-hidden flex-shrink-0 border border-gray-100 shadow-sm relative">
                                            <img src="<?php echo htmlspecialchars($img); ?>" class="w-full h-full object-cover">
                                            <?php if($course['has_certificate']): ?>
                                            <div class="absolute -top-1 -right-1 bg-green-500 text-white w-6 h-6 rounded-full flex items-center justify-center border-2 border-white shadow-sm">
                                                <ion-icon name="checkmark-sharp" class="text-sm"></ion-icon>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <h4 class="font-bold text-gray-900 leading-tight text-lg line-clamp-2 mb-1" title="<?php echo htmlspecialchars($course['title']); ?>">
                                                <?php echo htmlspecialchars($course['title']); ?>
                                            </h4>
                                            <?php if($course['has_certificate']): ?>
                                                <p class="text-sm text-gray-500 font-medium"><?php echo $course['cert_date']; ?></p>
                                            <?php else: ?>
                                                <p class="text-sm text-orange-600 font-bold flex items-center bg-orange-50 w-fit px-2 py-0.5 rounded border border-orange-100">
                                                    <ion-icon name="alert-circle" class="mr-1"></ion-icon> Action Required
                                                </p>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <hr class="border-gray-100 mb-5">

                                    <!-- Certificate ID Section -->
                                    <div class="mb-6 flex-1">
                                        <p class="text-xs uppercase tracking-widest text-gray-400 font-bold mb-2">Certificate ID</p>
                                        <div class="flex items-center justify-between">
                                            <span class="font-mono text-gray-900 font-bold text-base tracking-wide"><?php echo htmlspecialchars($course['cert_code']); ?></span>
                                            <?php if($course['has_certificate']): ?>
                                                <button onclick="copyToClipboard('<?php echo htmlspecialchars($course['cert_code']); ?>')" class="text-blue-600 hover:text-blue-800 transition p-2 bg-blue-50 rounded-lg shadow-sm border border-blue-100" title="Copy ID">
                                                    <ion-icon name="copy-outline" class="text-lg"></ion-icon>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <!-- Action Buttons -->
                                    <div class="flex flex-col gap-3 mt-auto pt-2">
                                        <?php if($course['has_certificate']): ?>
                                            
                                            <!-- View / Download (Solid Blue) -->
                                            <a href="certificate-view.php?code=<?php echo $course['cert_code']; ?>" target="_blank" 
                                               class="bg-blue-600 hover:bg-blue-700 text-white w-full py-3.5 rounded-xl font-bold text-sm transition-all flex items-center justify-center shadow-md">
                                                <ion-icon name="download-outline" class="mr-2 text-lg"></ion-icon> View / Download
                                            </a>
                                            
                                            <!-- Share on LinkedIn (White with Blue Text & Border) -->
                                            <a href="<?php echo $linkedin_url; ?>" target="_blank" 
                                               class="bg-white border-2 border-gray-200 text-blue-700 hover:border-blue-300 hover:bg-blue-50 w-full py-3 rounded-xl font-bold text-sm transition-all flex items-center justify-center">
                                                <ion-icon name="logo-linkedin" class="mr-2 text-lg"></ion-icon> Share on LinkedIn
                                            </a>
                                            
                                        <?php else: ?>
                                            <!-- Needs to Claim First (Solid Green) -->
                                            <a href="claim-certificate.php?id=<?php echo $course['id']; ?>" 
                                               class="bg-green-600 hover:bg-green-700 text-white w-full py-3.5 rounded-xl font-bold text-sm transition-all flex items-center justify-center shadow-md animate-pulse">
                                                <ion-icon name="ribbon-outline" class="mr-2 text-lg"></ion-icon> Claim Certificate Now
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="col-span-full text-center py-20 bg-white rounded-2xl border border-gray-200 border-dashed">
                                    <div class="w-20 h-20 bg-yellow-50 rounded-full flex items-center justify-center mx-auto mb-5 border border-yellow-100">
                                        <ion-icon name="trophy-outline" class="text-4xl text-yellow-500"></ion-icon>
                                    </div>
                                    <h3 class="text-2xl font-bold text-gray-900 mb-2">No achievements yet.</h3>
                                    <p class="text-gray-500 mb-8 text-base">Finish your enrolled courses to earn your official certificates!</p>
                                    <button onclick="UIkit.switcher('#my-courses-tabs-nav').show(0);" class="bg-gray-900 text-white px-8 py-3.5 rounded-xl font-bold hover:bg-gray-800 transition shadow-lg">View In Progress Courses</button>
                                </div>
                            <?php endif; ?>
                        </div>
                    </li>
                </ul>

            </div>
           
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
    </div>
    
    <!-- Smart Scripts -->
    <script>
        // 1. Tab Memory Logic (Remember which tab they were on)
        document.addEventListener("DOMContentLoaded", function() {
            function activateTabFromHash() {
                var hash = window.location.hash; 
                if (hash) {
                    var index = parseInt(hash.replace('#', ''));
                    if (!isNaN(index)) {
                        var element = document.getElementById('my-courses-tabs-nav');
                        if (element) {
                            UIkit.switcher(element).show(index); 
                            window.scrollTo(0, 0); 
                        }
                    }
                }
            }
            setTimeout(activateTabFromHash, 100);
            window.addEventListener('hashchange', activateTabFromHash);
        });

        // 2. Real-Time Certificate Search Logic
        function filterCertificates() {
            let input = document.getElementById('certSearch').value.toLowerCase();
            let cards = document.querySelectorAll('.cert-card');
            
            cards.forEach(card => {
                let title = card.getAttribute('data-title');
                if (title.includes(input)) {
                    card.style.display = "flex";
                } else {
                    card.style.display = "none";
                }
            });
        }

        // 3. Copy ID to Clipboard
        function copyToClipboard(text) {
            navigator.clipboard.writeText(text).then(function() {
                UIkit.notification({
                    message: "<div class='flex items-center'><ion-icon name='checkmark-circle' class='text-lg mr-2'></ion-icon> Certificate ID Copied!</div>", 
                    status: 'success', 
                    pos: 'bottom-right', 
                    timeout: 2500
                });
            }, function(err) {
                console.error('Could not copy text: ', err);
            });
        }
    </script>
    
    <?php include 'includes/footer.php'; ?>
</body>
</html>