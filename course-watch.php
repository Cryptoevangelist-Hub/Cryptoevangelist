<?php
session_start();
require_once 'db.php';
require_once 'includes/recommendation_helper.php';

// 1. SECURITY & AUTH
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$course_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$current_lesson_id = isset($_GET['lesson_id']) ? intval($_GET['lesson_id']) : 0;

// 2. CHECK ENROLLMENT
$enrol_check = $conn->query("SELECT id FROM enrollments WHERE user_id = $user_id AND course_id = $course_id");
if ($enrol_check->num_rows == 0) {
    header("Location: course-details.php?id=" . $course_id);
    exit;
}

/// --- DETECT PATH CONTEXT (Auto-Recovery) ---
$path_id = isset($_GET['path_id']) ? intval($_GET['path_id']) : 0;

if ($user_id > 0 && $path_id == 0) {
    // If the URL lost the path ID, ask the database if this course belongs to their active roadmap!
    $auto_path = $conn->query("
        SELECT ulp.path_id 
        FROM user_learning_paths ulp 
        JOIN learning_path_courses lpc ON ulp.path_id = lpc.learning_path_id 
        WHERE ulp.user_id = $user_id AND ulp.status = 'Active' AND lpc.course_id = $course_id 
        LIMIT 1
    ");
    if ($auto_path && $auto_path->num_rows > 0) {
        $path_id = $auto_path->fetch_assoc()['path_id'];
    }
}

$is_path_mode = ($path_id > 0);

if ($is_path_mode) {
    // 1. Fetch the strict order of courses in this path
    $path_sql = "SELECT course_id, order_number, is_required FROM learning_path_courses WHERE learning_path_id = $path_id ORDER BY order_number ASC";
    $path_res = $conn->query($path_sql);
    
    $target_order = 0;
    $lowest_incomplete_order = 999999;
    
    while ($p_row = $path_res->fetch_assoc()) {
        if ($p_row['course_id'] == $course_id) {
            $target_order = $p_row['order_number'];
        }
        
        // If it's a REQUIRED course, check if the user has a certificate for it
        if (!isset($p_row['is_required']) || $p_row['is_required'] == 1) {
            $chk_cert = $conn->query("SELECT id FROM certificates WHERE user_id = $user_id AND course_id = " . $p_row['course_id']);
            if ($chk_cert->num_rows == 0) {
                // User hasn't finished this. Record its order number if it's the lowest one found.
                if ($p_row['order_number'] < $lowest_incomplete_order) {
                    $lowest_incomplete_order = $p_row['order_number'];
                }
            }
        }
    }
    
    // 2. FLEXIBLE ACCESS: We no longer hard-lock or kick students out of courses.
    /*
    if ($target_order > $lowest_incomplete_order) {
        header("Location: learning-path.php?error=course_locked");
        exit;
    }
    */
}
// --- END COURSE LOCKING ---

// 3. FETCH COURSE DATA
$course_sql = "SELECT * FROM courses WHERE id = $course_id";
$course = $conn->query($course_sql)->fetch_assoc();
if (!$course) die("Course not found.");

// 4. FETCH MODULES & LESSONS (Crash-Proof Logic)
$modules = [];
$flat_lessons = [];

// A. Fetch Modules
$mod_sql = "SELECT * FROM course_modules WHERE course_id = $course_id ORDER BY sort_order ASC";
$mod_res = $conn->query($mod_sql);

if ($mod_res) {
    while($m = $mod_res->fetch_assoc()) {
        // Fetch Lessons for this module (Inline Loop instead of Function)
        $m_id = $m['id'];
        $l_sql = "SELECT * FROM lessons WHERE module_id = $m_id ORDER BY sort_order ASC";
        $l_res = $conn->query($l_sql);
        $m['lessons'] = [];
        
        while($l = $l_res->fetch_assoc()) {
            $m['lessons'][] = $l;
            $flat_lessons[] = $l; // Add to flat list for navigation
        }
        $modules[] = $m;
    }
}

// B. Fetch Uncategorized Lessons (Legacy)
$uncat_sql = "SELECT * FROM lessons WHERE course_id = $course_id AND (module_id = 0 OR module_id IS NULL) ORDER BY sort_order ASC";
$uncat_res = $conn->query($uncat_sql);
$uncat_lessons = [];

if ($uncat_res) {
    while($l = $uncat_res->fetch_assoc()) {
        $uncat_lessons[] = $l;
        $flat_lessons[] = $l;
    }
}

if (!empty($uncat_lessons)) {
    $modules[] = ['id' => 0, 'title' => 'General', 'lessons' => $uncat_lessons];
}

// C. Determine Active Lesson (Smart Resume Engine)
$active_lesson = null;
$active_index = 0;

// 1. If a specific lesson was clicked in the sidebar, open it directly
if ($current_lesson_id > 0) {
    foreach ($flat_lessons as $index => $l) {
        if ($l['id'] == $current_lesson_id) { 
            $active_lesson = $l; 
            $active_index = $index;
            break; 
        }
    }
} 

// 2. SMART AUTO-RESUME: If no lesson was specified in the URL,
// resume at the first lesson the student has NOT completed yet!
if (!$active_lesson && !empty($flat_lessons)) {
    // Fetch all lessons already completed by this student in this course
    $done_ids = [];
    $done_query = $conn->query("
        SELECT lesson_id 
        FROM course_progress 
        WHERE user_id = $user_id 
          AND course_id = $course_id 
          AND completed_at IS NOT NULL
    ");
    if ($done_query) {
        while ($d_row = $done_query->fetch_assoc()) {
            $done_ids[(int)$d_row['lesson_id']] = true;
        }
    }

    // Loop through lessons in order and pick the FIRST one not completed
    foreach ($flat_lessons as $index => $l) {
        if (!isset($done_ids[(int)$l['id']])) {
            $active_lesson = $l;
            $active_index = $index;
            break; // Found where they left off (e.g., Lesson 3)!
        }
    }

    // 3. Fallback: If they completed ALL lessons in this course, open Lesson 1 for review
    if (!$active_lesson) {
        $active_lesson = $flat_lessons[0];
        $active_index = 0;
    }
}

// D. Next/Prev Logic
$prev_lesson = ($active_index > 0) ? $flat_lessons[$active_index - 1]['id'] : null;
$next_lesson_id = ($active_index < count($flat_lessons) - 1) ? $flat_lessons[$active_index + 1]['id'] : null;

// --- SECURE URL ROUTING ---
$path_qs = $is_path_mode ? "&path_id=$path_id" : "";
$next_lesson_url = $next_lesson_id ? "?id=$course_id&lesson_id=$next_lesson_id" . $path_qs : "?id=$course_id&lesson_id=" . $active_lesson['id'] . "&finished=1" . $path_qs;
$next_lesson_title = "Course Completion";

if ($next_lesson_id) {
    foreach($flat_lessons as $l) { if($l['id'] == $next_lesson_id) $next_lesson_title = $l['title']; }
}

// 5. PROGRESS & QUIZ CHECK
$has_quiz = false;
$is_quiz_passed = false;

if ($active_lesson) {
    $q_check = $conn->query("SELECT id FROM lesson_questions WHERE lesson_id = " . $active_lesson['id'] . " LIMIT 1");
    if ($q_check->num_rows > 0) {
        $has_quiz = true;
    }

    if (!$has_quiz) {
        // No quiz? Mark completed immediately.
        $conn->query("INSERT IGNORE INTO course_progress (user_id, course_id, lesson_id, completed_at) VALUES ($user_id, $course_id, " . $active_lesson['id'] . ", NOW())");
        $is_quiz_passed = true; // Auto-pass
    } else {
        // There is a quiz. Did they already pass it?
        // We strictly check for 'completed_at IS NOT NULL' to prevent the 15-second heartbeat from faking a pass!
        $check_prog = $conn->query("SELECT id FROM course_progress WHERE user_id=$user_id AND lesson_id=" . $active_lesson['id'] . " AND completed_at IS NOT NULL");
        if ($check_prog->num_rows > 0) {
            $is_quiz_passed = true;
        }
    }
}

// Calculate Total Progress (Fixed the Heartbeat Bug)
$total_lessons_count = count($flat_lessons);

// We MUST add 'AND completed_at IS NOT NULL' so 15-second video views don't trigger 100% completion!
$comp_sql = "SELECT COUNT(DISTINCT lesson_id) as c FROM course_progress WHERE course_id = $course_id AND user_id = $user_id AND completed_at IS NOT NULL";
$completed_lessons_count = $conn->query($comp_sql)->fetch_assoc()['c'];

// Cap lessons so deleted lessons don't break the math
$completed_lessons_count = min($completed_lessons_count, $total_lessons_count); 
$progress_percent = ($total_lessons_count > 0) ? min(100, round(($completed_lessons_count / $total_lessons_count) * 100)) : 0;

// Certificate Check
$has_cert = ($conn->query("SELECT id FROM certificates WHERE user_id = $user_id AND course_id = $course_id")->num_rows > 0);


// --- LINKEDIN SHARE LOGIC ---
$def_linkedin = "I just completed the \"{course_title}\" course on Crypto Evangelist Hub.\n\nExcited to continue building practical Web3 and digital skills for the future.\n\nLearned through @cryptoevangelistai\n\n#Web3 #Blockchain #CryptoEducation #DigitalSkills #CryptoEvangelistHub";

// Fetch from settings (we fetch individually here since $settings might not have loaded it yet depending on your header)
$li_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'linkedin_share_caption'");
if ($li_res && $li_res->num_rows > 0) {
    $li_val = $li_res->fetch_assoc()['setting_value'];
    if (!empty(trim($li_val))) { $def_linkedin = $li_val; }
}

// Replace the tag with the actual course title
$linkedin_text = str_replace('{course_title}', $course['title'], $def_linkedin);
// URL Encode it so it passes safely through the browser address bar
$linkedin_share_url = "https://www.linkedin.com/feed/?shareActive=true&text=" . urlencode($linkedin_text);

// --- FETCH LESSON RESOURCES (Free Files, Links & Paid Products) ---
$lesson_files = [];
$lesson_links = [];
$lesson_products = [];
$total_resources = 0;

// Dynamic Store Currency
$sym_q = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
$currency_symbol = $sym_q ? ($sym_q->fetch_assoc()['setting_value'] ?? '₦') : '₦';

if ($active_lesson) {
    $current_lid = $active_lesson['id'];
    $res_sql = "
        SELECT lr.*, 
               b.price as product_price, 
               b.original_price as product_orig_price,
               b.thumbnail as product_thumb, 
               b.category as product_cat,
               b.file_path as product_file
        FROM lesson_resources lr
        LEFT JOIN books b ON (lr.resource_type = 'product' AND lr.product_id = b.id)
        WHERE lr.lesson_id = $current_lid 
        ORDER BY lr.sort_order ASC, lr.created_at DESC
    ";
    $res_query = $conn->query($res_sql);
    
    if ($res_query && $res_query->num_rows > 0) {
        $total_resources = $res_query->num_rows;
        while ($r = $res_query->fetch_assoc()) {
            if ($r['resource_type'] === 'product') {
                // Check if current student has already purchased this product
                $chk_buy = $conn->query("SELECT id FROM book_sales WHERE user_id = $user_id AND book_id = " . intval($r['product_id']));
                $r['is_owned'] = ($chk_buy && $chk_buy->num_rows > 0);
                $lesson_products[] = $r;
            } elseif ($r['resource_type'] === 'file') {
                $lesson_files[] = $r;
            } else {
                $lesson_links[] = $r;
            }
        }
    }
}
// ---------------------------------------

// 6. ANNOUNCEMENTS
$ann_sql = "SELECT a.*, u.username, u.avatar FROM course_announcements a JOIN users u ON a.user_id = u.id WHERE a.course_id = $course_id ORDER BY a.created_at DESC";
$ann_result = $conn->query($ann_sql);

// If in path mode, find the next course in the sequence
$next_path_course_id = 0;
if ($is_path_mode && $progress_percent >= 100) {
    $next_sql = "SELECT course_id FROM learning_path_courses 
                 WHERE learning_path_id = $path_id 
                 AND order_number > (SELECT order_number FROM learning_path_courses WHERE learning_path_id = $path_id AND course_id = $course_id)
                 ORDER BY order_number ASC LIMIT 1";
    $next_res = $conn->query($next_sql);
    if ($next_res && $next_res->num_rows > 0) {
        $next_path_course_id = (int)$next_res->fetch_assoc()['course_id'];
    }
}

// --- PHASE 4: SMART RECOMMENDATION FOR THIS COMPLETED COURSE ---
// If the student finished the course AND (they are not in a path OR there are no more courses in this path):
// Trigger the admin recommendation rule mapped specifically to THIS course ID!
$standalone_rec = null;
if ($progress_percent >= 100 && (!$is_path_mode || $next_path_course_id === 0)) {
    $smart_recs = get_smart_recommendations($conn, $user_id, $course_id, 1);
    $standalone_rec = $smart_recs[0] ?? null;
}

// --- PHASE 1: DYNAMIC GRADUATION ENGINE FORK ---
// Check if this is the FINAL course in the path
$is_path_completed = ($is_path_mode && $progress_percent >= 100 && $next_path_course_id == 0);

// 1. Standard Course Variables (Always used for regular course completion)
$course_btn_text = $has_cert ? "Download Certificate" : "Review & Claim Certificate";
$course_btn_link = $has_cert ? "my-certificates.php" : "claim-certificate.php?id=" . $course_id;
$course_btn_icon = $has_cert ? "ribbon-outline" : "star-outline";

// 2. Roadmap Variables (Only used if they hit 100% on the final roadmap course)
$master_code = base64_encode($user_id . '-' . $path_id);

// Check if they have reviewed this final course yet
$has_reviewed = ($conn->query("SELECT id FROM reviews WHERE user_id = $user_id AND course_id = $course_id")->num_rows > 0);

if (!$has_reviewed) {
    // Tollgate: Force them to review first, then return them straight to the Master Diploma!
    $roadmap_btn_text = "Review & Claim Diploma";
    $roadmap_btn_link = "claim-certificate.php?id=" . $course_id . "&return_code=" . $master_code;
    $roadmap_btn_icon = "star-outline";
} else {
    // Clear to claim!
    $roadmap_btn_text = "Claim Professional Diploma";
    $roadmap_btn_link = "master-certificate.php?code=" . $master_code;
    $roadmap_btn_icon = "ribbon-outline";
}
// ------------------------------------------
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title><?php echo htmlspecialchars($course['title']); ?> - Classroom</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        .video-wrapper { position: relative; padding-bottom: 56.25%; height: 0; background: #000; border-radius: 8px; overflow: hidden; box-shadow: 0 10px 30px rgba(0,0,0,0.1); }
        .video-wrapper iframe { position: absolute; top: 0; left: 0; width: 100%; height: 100%; z-index: 10; }
        
        .lesson-active { background-color: #eff6ff; border-left: 4px solid #2563eb; }
        .lesson-active h4 { color: #2563eb !important; font-weight: 700; }

        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white, html.night-mode .sidebar { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .lesson-active { background-color: #111827 !important; border-left-color: #60a5fa; }
        
        /* CONTENT FORMATTING (Restores paragraphs/lists) */
        .lesson-content h1, .lesson-content h2, .lesson-content h3 {
            font-weight: 700; color: #111827; margin-top: 1.5em; margin-bottom: 0.5em;
        }
        .lesson-content p { margin-bottom: 1em; line-height: 1.7; color: #4b5563; }
        .lesson-content ul { list-style: disc; padding-left: 1.5em; margin-bottom: 1em; }
        .lesson-content ol { list-style: decimal; padding-left: 1.5em; margin-bottom: 1em; }
        .lesson-content li { margin-bottom: 0.5em; }
        .lesson-content strong { font-weight: 700; color: #1f2937; }
        .lesson-content a { color: #2563eb; text-decoration: underline; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>
<body class="bg-gray-50">

    <div id="wrapper" class="is-verticle course-watch">  
        
        <!-- SIDEBAR -->
        <div class="sidebar">
            <div class="flex justify-between items-center p-5 border-b border-gray-100">
                <a href="<?php echo $is_path_mode ? 'my-path' : 'my-courses.php'; ?>" class="flex items-center text-blue-600 hover:text-blue-700 transition font-medium">
    <ion-icon name="arrow-back-outline" class="text-xl mr-2"></ion-icon> Back to <?php echo $is_path_mode ? 'Roadmap' : 'Courses'; ?>
</a>
                <span class="btn-close-mobi lg:hidden" uk-toggle="target: #wrapper ; cls: is-active"></span>
            </div>

            <div class="sidebar_inner" data-simplebar>
                <div class="p-5">
                    <h3 class="font-bold text-lg mb-1 leading-tight"> <?php echo htmlspecialchars($course['title']); ?> </h3>
                    <div class="mt-4">
                        <div class="flex justify-between text-xs font-semibold mb-1">
                            <span class="text-blue-600"><?php echo $progress_percent; ?>% Complete</span>
                            <span><?php echo $completed_lessons_count; ?>/<?php echo $total_lessons_count; ?></span>
                        </div>
                        <div class="relative overflow-hidden rounded-full bg-gray-200 h-2">
                            <div class="h-full bg-blue-600" style="width: <?php echo $progress_percent; ?>%"></div>
                        </div>
                    </div>
                    <?php if ($progress_percent >= 100): ?>
                        <div class="mt-5 text-center">
                            <a href="<?php echo $has_cert ? 'my-certificates.php' : 'claim-certificate.php?id='.$course_id; ?>" class="bg-green-600 text-white w-full flex items-center justify-center gap-2 py-2.5 rounded-md font-bold hover:bg-green-700 text-sm transition">
                                <?php if($has_cert): ?>
                                    <ion-icon name="ribbon-outline" class="text-lg"></ion-icon> View Certificate
                                <?php else: ?>
                                    <ion-icon name="star-outline" class="text-lg"></ion-icon> Review & Claim
                                <?php endif; ?>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="border-t border-gray-100 overflow-y-auto h-full pb-20">
                    <ul class="uk-nav-default uk-nav-parent-icon" uk-nav>
                        <?php foreach ($modules as $mod): 
                            $isActiveModule = false;
                            foreach($mod['lessons'] as $l) { if($active_lesson && $l['id'] == $active_lesson['id']) $isActiveModule = true; }
                        ?>
                        <li class="<?php echo $isActiveModule ? 'uk-open' : ''; ?>">
                            <a href="#" class="px-4 py-3 bg-gray-50 font-bold text-gray-700 border-b border-gray-100">
                                <?php echo htmlspecialchars($mod['title']); ?>
                            </a>
                            <ul class="uk-nav-sub">
                                <?php foreach ($mod['lessons'] as $lesson): 
                                    $is_current = ($active_lesson && $lesson['id'] == $active_lesson['id']) ? 'lesson-active' : '';
                                    $chk_done = $conn->query("SELECT id FROM course_progress WHERE user_id=$user_id AND lesson_id=" . $lesson['id']);
                                    $is_done = $chk_done->num_rows > 0;
                                ?>
                                <li class="<?php echo $is_current; ?>">
                                    <a href="?id=<?php echo $course_id; ?>&lesson_id=<?php echo $lesson['id']; ?><?php echo $is_path_mode ? '&path_id='.$path_id : ''; ?>" class="flex items-center px-4 py-2 hover:bg-gray-50 dark:hover:bg-[#111318] transition">
                                        <div class="mr-3 flex-shrink-0">
                                            <ion-icon name="<?php echo $is_done ? 'checkmark-circle' : ($is_current ? 'play-circle' : 'radio-button-off'); ?>" class="<?php echo $is_done ? 'text-green-500' : ($is_current ? 'text-blue-600' : 'text-gray-300'); ?> text-lg"></ion-icon>
                                        </div>
                                        <div class="flex-1 min-w-0">
                                            <div class="text-sm text-gray-700 leading-tight"><?php echo htmlspecialchars($lesson['title']); ?></div>
                                            <div class="text-xs text-gray-400 mt-0.5"><?php echo htmlspecialchars($lesson['duration']); ?></div>
                                        </div>
                                    </a>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <div class="side_overly" uk-toggle="target: #wrapper ; cls: is-collapse is-active"></div>
        </div> 

<!-- Main Content -->
<div class="main_content">
    <div class="container p-4 lg:p-10 max-w-6xl mx-auto">

<?php if ($progress_percent >= 100): ?>
    
    <?php if ($is_path_completed): ?>
<!-- ============================================================== -->
<!-- PHASE 3: THE ROADMAP GRAND FINALE UI                           -->
<!-- ============================================================== -->
<div class="mb-12 animate__animated animate__fadeIn">
    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">

        <!-- 1. TROPHY HEADER -->
<div class="p-6 md:p-10">
    <div class="flex flex-col sm:flex-row items-center gap-8">
        
        <!-- Trophy Icon — bigger, takes visual weight -->
        <div class="w-32 h-32 md:w-40 md:h-40 rounded-3xl bg-yellow-50 border border-yellow-200 flex items-center justify-center flex-shrink-0 relative">
            <span class="text-7xl md:text-8xl leading-none">🏆</span>
            <!-- Checkmark badge -->
            <div class="absolute -bottom-3 -right-3 w-10 h-10 bg-green-500 rounded-full flex items-center justify-center shadow-md border-2 border-white">
                <ion-icon name="checkmark" class="text-white text-xl font-black"></ion-icon>
            </div>
        </div>

        <!-- Text Content — fills all remaining space -->
        <div class="flex-1 w-full min-w-0">
            <span class="inline-block text-[11px] font-extrabold text-green-700 bg-green-100 rounded-full px-4 py-1.5 mb-3 uppercase tracking-widest">
                Course Completed Successfully
            </span>
            <h2 class="text-3xl md:text-4xl font-black text-gray-900 mb-2">
                Congratulations! 🎉
            </h2>
            <p class="text-gray-500 text-sm mb-6 leading-relaxed">
                You've mastered these skills!<br>
                Your certificate is ready for download.
            </p>
            <div class="flex flex-col sm:flex-row gap-3">
                <a href="<?php echo $roadmap_btn_link; ?>" 
                   class="inline-flex items-center justify-center gap-2 bg-green-500 hover:bg-green-600 active:bg-green-700 text-white text-sm font-bold px-7 py-3.5 rounded-xl transition-colors shadow-sm">
                    <ion-icon name="<?php echo $roadmap_btn_icon; ?>" class="text-lg flex-shrink-0"></ion-icon>
                    <?php echo $roadmap_btn_text; ?>
                </a>
                <a href="<?php echo $linkedin_share_url; ?>" target="_blank"
                   class="inline-flex items-center justify-center gap-2 bg-white hover:bg-gray-50 active:bg-gray-100 border border-gray-200 text-gray-700 text-sm font-bold px-7 py-3.5 rounded-xl transition-colors shadow-sm">
                    <ion-icon name="logo-linkedin" class="text-blue-600 text-lg flex-shrink-0"></ion-icon>
                    Share on LinkedIn
                </a>
            </div>
        </div>

    </div>
</div>

        <!-- DIVIDER -->
        <div class="border-t border-gray-100 mx-6 md:mx-10"></div>

        <!-- 2. LINKEDIN SHARE BANNER -->
        <div class="px-6 md:px-10 py-5">
            <div class="flex flex-col sm:flex-row items-center gap-4 justify-between">
                <div class="flex items-center gap-4">
                    <div class="w-12 h-12 rounded-xl bg-blue-600 flex items-center justify-center flex-shrink-0">
                        <ion-icon name="logo-linkedin" class="text-white text-2xl"></ion-icon>
                    </div>
                    <div>
                        <p class="text-sm font-bold text-gray-800">Share your achievement on LinkedIn</p>
                        <p class="text-xs text-gray-400 mt-0.5">Let your network know about your new skills and achievement.</p>
                    </div>
                </div>
                <a href="<?php echo $linkedin_share_url; ?>" target="_blank"
                   class="inline-flex items-center gap-2 bg-white hover:bg-gray-50 border border-gray-200 text-gray-700 text-xs font-bold px-5 py-2.5 rounded-xl transition-colors whitespace-nowrap shadow-sm flex-shrink-0 self-start sm:self-auto">
                    <ion-icon name="logo-linkedin" class="text-blue-600 text-base"></ion-icon>
                    Share on LinkedIn
                </a>
            </div>
        </div>

        <!-- DIVIDER -->
        <div class="border-t border-gray-100 mx-6 md:mx-10"></div>

        <!-- 3. WHAT'S NEXT CARDS -->
        <div class="px-6 md:px-10 py-8">
            <h3 class="text-lg font-black text-gray-900 mb-1">What would you like to do next?</h3>
            <p class="text-gray-400 text-sm mb-7">Choose what's next on your learning journey.</p>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">

                <!-- Card 1: Explore New Learning Path -->
                <div class="border border-gray-200 rounded-2xl overflow-hidden flex flex-col hover:border-gray-300 hover:shadow-md transition-all">
                    <!-- Icon Area -->
                    <div class="h-36 bg-gray-50 flex items-center justify-center border-b border-gray-100">
                        <div class="w-16 h-16 rounded-2xl bg-green-100 flex items-center justify-center">
                            <ion-icon name="compass" class="text-green-500 text-3xl"></ion-icon>
                        </div>
                    </div>
                    <!-- Content -->
                    <div class="p-5 flex flex-col flex-1">
                        <h4 class="text-sm font-black text-gray-900 mb-2">Explore New Learning Path</h4>
                        <p class="text-xs text-gray-500 leading-relaxed flex-1 mb-5">
                            Choose a new learning path and continue building in-demand skills for your future.
                        </p>
                        <a href="all-paths.php" 
                           class="w-full bg-green-500 hover:bg-green-600 active:bg-green-700 text-white text-sm font-bold py-3 rounded-xl text-center transition-colors flex items-center justify-center gap-2">
                            Explore Learning Paths <ion-icon name="arrow-forward" class="flex-shrink-0"></ion-icon>
                        </a>
                    </div>
                </div>

                <!-- Card 2: Explore CryptoEvangelist.ai -->
                <div class="border border-gray-200 rounded-2xl overflow-hidden flex flex-col hover:border-gray-300 hover:shadow-md transition-all">
                    <div class="h-36 bg-gray-50 flex items-center justify-center border-b border-gray-100">
                        <div class="w-16 h-16 rounded-2xl bg-purple-100 flex items-center justify-center">
                            <ion-icon name="grid" class="text-purple-500 text-3xl"></ion-icon>
                        </div>
                    </div>
                    <div class="p-5 flex flex-col flex-1">
                        <h4 class="text-sm font-black text-gray-900 mb-2">Explore CryptoEvangelist.ai</h4>
                        <p class="text-xs text-gray-500 leading-relaxed flex-1 mb-5">
                            Discover more features, resources, opportunities, and tools on the platform.
                        </p>
                        <a href="courses.php" 
                           class="w-full bg-purple-600 hover:bg-purple-700 active:bg-purple-800 text-white text-sm font-bold py-3 rounded-xl text-center transition-colors flex items-center justify-center gap-2">
                            Explore Platform <ion-icon name="arrow-forward" class="flex-shrink-0"></ion-icon>
                        </a>
                    </div>
                </div>

                <!-- Card 3: Back to Dashboard -->
                <div class="border border-gray-200 rounded-2xl overflow-hidden flex flex-col hover:border-gray-300 hover:shadow-md transition-all sm:col-span-2 lg:col-span-1">
                    <div class="h-36 bg-gray-50 flex items-center justify-center border-b border-gray-100">
                        <div class="w-16 h-16 rounded-2xl bg-blue-100 flex items-center justify-center">
                            <ion-icon name="home" class="text-blue-500 text-3xl"></ion-icon>
                        </div>
                    </div>
                    <div class="p-5 flex flex-col flex-1">
                        <h4 class="text-sm font-black text-gray-900 mb-2">Back to Dashboard</h4>
                        <p class="text-xs text-gray-500 leading-relaxed flex-1 mb-5">
                            Return to your dashboard to view your progress, courses, and recommendations.
                        </p>
                        <a href="student-dashboard.php" 
                           class="w-full bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white text-sm font-bold py-3 rounded-xl text-center transition-colors flex items-center justify-center gap-2">
                            Go to Dashboard <ion-icon name="arrow-forward" class="flex-shrink-0"></ion-icon>
                        </a>
                    </div>
                </div>

            </div>
        </div>

        <!-- DIVIDER -->
        <div class="border-t border-gray-100 mx-6 md:mx-10"></div>

        <!-- 4. UNLOCKED BENEFITS -->
        <div class="px-6 md:px-10 py-8">
            <p class="text-xs font-extrabold text-green-600 uppercase tracking-widest mb-6">You have unlocked:</p>

            <!-- Benefits Grid — 3 col on desktop, 2 col on tablet, 1 col on mobile -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-8">

                <!-- Benefit 1 -->
                <div class="flex items-center gap-4 p-4 rounded-xl bg-gray-50 border border-gray-100">
                    <div class="w-10 h-10 rounded-full bg-green-100 flex items-center justify-center flex-shrink-0">
                        <ion-icon name="ribbon-outline" class="text-green-600 text-xl"></ion-icon>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-bold text-gray-800 leading-snug">Industry-Recognized Certificate</p>
                    </div>
                    <div class="w-6 h-6 bg-green-500 rounded-full flex items-center justify-center flex-shrink-0 shadow-sm shadow-green-200">
                        <ion-icon name="checkmark" class="text-white text-xs font-black"></ion-icon>
                    </div>
                </div>

                <!-- Benefit 2 -->
                <div class="flex items-center gap-4 p-4 rounded-xl bg-gray-50 border border-gray-100">
                    <div class="w-10 h-10 rounded-full bg-yellow-100 flex items-center justify-center flex-shrink-0">
                        <ion-icon name="person-outline" class="text-yellow-600 text-xl"></ion-icon>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-bold text-gray-800 leading-snug">Talent Pool Access</p>
                    </div>
                    <div class="w-6 h-6 bg-green-500 rounded-full flex items-center justify-center flex-shrink-0 shadow-sm shadow-green-200">
                        <ion-icon name="checkmark" class="text-white text-xs font-black"></ion-icon>
                    </div>
                </div>

                <!-- Benefit 3 -->
                <div class="flex items-center gap-4 p-4 rounded-xl bg-gray-50 border border-gray-100">
                    <div class="w-10 h-10 rounded-full bg-purple-100 flex items-center justify-center flex-shrink-0">
                        <ion-icon name="briefcase-outline" class="text-purple-600 text-xl"></ion-icon>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-bold text-gray-800 leading-snug">Job Opportunities & Alerts</p>
                    </div>
                    <div class="w-6 h-6 bg-green-500 rounded-full flex items-center justify-center flex-shrink-0 shadow-sm shadow-green-200">
                        <ion-icon name="checkmark" class="text-white text-xs font-black"></ion-icon>
                    </div>
                </div>

                <!-- Benefit 4 -->
                <div class="flex items-center gap-4 p-4 rounded-xl bg-gray-50 border border-gray-100">
                    <div class="w-10 h-10 rounded-full bg-blue-100 flex items-center justify-center flex-shrink-0">
                        <ion-icon name="book-outline" class="text-blue-600 text-xl"></ion-icon>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-bold text-gray-800 leading-snug">Career Growth Resources</p>
                    </div>
                    <div class="w-6 h-6 bg-green-500 rounded-full flex items-center justify-center flex-shrink-0 shadow-sm shadow-green-200">
                        <ion-icon name="checkmark" class="text-white text-xs font-black"></ion-icon>
                    </div>
                </div>

                <!-- Benefit 5 -->
                <div class="flex items-center gap-4 p-4 rounded-xl bg-gray-50 border border-gray-100">
                    <div class="w-10 h-10 rounded-full bg-teal-100 flex items-center justify-center flex-shrink-0">
                        <ion-icon name="people-outline" class="text-teal-600 text-xl"></ion-icon>
                    </div>
                    <div class="flex-1 min-w-0">
                        <p class="text-sm font-bold text-gray-800 leading-snug">Community Access</p>
                    </div>
                    <div class="w-6 h-6 bg-green-500 rounded-full flex items-center justify-center flex-shrink-0 shadow-sm shadow-green-200">
                        <ion-icon name="checkmark" class="text-white text-xs font-black"></ion-icon>
                    </div>
                </div>

            </div>

            <!-- Footer Motivational -->
            <div class="pt-6 border-t border-gray-100 text-center">
                <p class="text-sm text-gray-400 flex items-center justify-center gap-2">
                    <ion-icon name="star" class="text-yellow-400 text-base flex-shrink-0"></ion-icon>
                    Keep learning, keep growing. Your future is unlimited! 🚀
                </p>
            </div>
        </div>

    </div>
</div>

    <?php else: ?>
        <!-- ============================================================== -->
        <!-- PHASE 2: STANDARD COURSE COMPLETION UI (Restored & Fixed)      -->
        <!-- ============================================================== -->
        <div class="mb-12 animate__animated animate__fadeIn">
            
            <!-- 1. Clean White Success Banner (With Emoji Restored) -->
            <div class="bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 shadow-sm rounded-2xl p-6 md:p-8 flex flex-col md:flex-row justify-between items-center gap-6 mb-6">
                <div class="flex items-center text-center md:text-left gap-4 w-full">
                    <!-- Restored Emoji with Purple Checkmark -->
                    <div class="relative w-16 h-16 bg-yellow-100 dark:bg-yellow-500/20 text-yellow-600 rounded-full flex items-center justify-center text-3xl flex-shrink-0">
                        🥳
                        <div class="absolute -bottom-1 -right-1 w-6 h-6 bg-purple-600 rounded-full flex items-center justify-center border-2 border-white dark:border-[#111318]">
                            <ion-icon name="checkmark-done" class="text-white text-[10px]"></ion-icon>
                        </div>
                    </div>
                    <div>
                        <h2 class="text-xl md:text-2xl font-black text-gray-900 dark:text-white tracking-tight">Course Completed Successfully</h2>
                        <p class="text-gray-500 dark:text-gray-400 mt-1 text-sm">
                            <?php echo $has_cert ? "You've mastered these skills! Your certificate is ready for download." : "You've mastered these skills! Leave a quick review to unlock your certificate."; ?>
                        </p>
                    </div>
                </div>
                
                <div class="flex flex-col gap-3 w-full md:w-auto flex-shrink-0">
                    <a href="<?php echo $course_btn_link; ?>" class="bg-blue-600 hover:bg-blue-700 text-white px-6 py-3.5 rounded-xl font-bold transition-all text-center flex items-center justify-center text-sm shadow-lg shadow-blue-500/30">
                        <ion-icon name="<?php echo $course_btn_icon; ?>" class="mr-2 text-lg"></ion-icon> <?php echo $course_btn_text; ?>
                    </a>
                    <?php if ($has_cert): ?>
                    <!-- Top Small LinkedIn Button -->
                    <a href="<?php echo $linkedin_share_url; ?>" target="_blank" class="bg-white dark:bg-transparent hover:bg-gray-50 dark:hover:bg-gray-800 border border-gray-200 dark:border-gray-700 text-blue-600 dark:text-blue-400 px-6 py-3.5 rounded-xl font-bold transition-all text-center flex items-center justify-center text-sm">
                        <ion-icon name="logo-linkedin" class="mr-2 text-lg"></ion-icon> Share on LinkedIn
                    </a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- 1.5 Restored Big LinkedIn Share Card -->
            <?php if ($has_cert): ?>
            <div class="bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 shadow-sm rounded-2xl p-6 flex flex-col md:flex-row justify-between items-center gap-6 mb-8">
                <div class="flex items-center gap-4 text-center md:text-left">
                    <div class="bg-blue-600 text-white w-12 h-12 rounded-lg flex items-center justify-center text-3xl shadow flex-shrink-0 mx-auto md:mx-0">
                        <ion-icon name="logo-linkedin"></ion-icon>
                    </div>
                    <div>
                        <h3 class="font-bold text-gray-900 dark:text-white text-base">Share your achievement on LinkedIn</h3>
                        <p class="text-gray-500 dark:text-gray-400 text-sm mt-0.5">Let your network know about your new skills and achievement.</p>
                    </div>
                </div>
                <a href="<?php echo $linkedin_share_url; ?>" target="_blank" class="bg-white dark:bg-[#1f2937] border border-blue-200 dark:border-gray-700 text-blue-700 dark:text-blue-400 hover:bg-blue-50 dark:hover:bg-gray-800 px-6 py-3 rounded-lg font-bold transition-all text-center flex items-center justify-center text-sm whitespace-nowrap flex-shrink-0 w-full md:w-auto">
                    <ion-icon name="logo-linkedin" class="mr-2 text-lg"></ion-icon> Share on LinkedIn
                </a>
            </div>
            <?php endif; ?>

            <!-- 2. What's Next / Community Grid -->
            <h3 class="text-lg font-bold text-gray-900 dark:text-white mb-4 text-center md:text-left">What would you like to do next?</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                
                <!-- Dynamic Next Stage Routing -->
                <div class="bg-white dark:bg-[#111318] p-6 md:p-8 rounded-2xl border border-gray-200 dark:border-gray-800 shadow-sm hover:shadow-md transition-all flex flex-col">
                    
                    <?php if ($is_path_mode && $next_path_course_id > 0): ?>
                        <!-- 1. ROADMAP ROUTING: Next sequential course in path -->
                        <div class="w-12 h-12 bg-indigo-50 dark:bg-indigo-900/20 rounded-xl flex items-center justify-center mb-5 border border-indigo-100 dark:border-indigo-900/30 text-indigo-600 dark:text-indigo-400">
                            <ion-icon name="map" class="text-2xl"></ion-icon>
                        </div>
                        <span class="text-[10px] font-black uppercase text-indigo-500 tracking-widest mb-1">Next Roadmap Stage</span>
                        <h4 class="text-lg font-bold text-gray-900 dark:text-white mb-2">Continue Your Path</h4>
                        <p class="text-gray-500 text-sm mb-8 leading-relaxed flex-1">You're on a roll! Move on to the next required course in your learning path.</p>
                        <a href="course-details.php?id=<?php echo $next_path_course_id; ?>&path_id=<?php echo $path_id; ?>" class="block w-full text-center py-3 rounded-xl bg-indigo-600 font-bold text-white shadow-lg shadow-indigo-500/30 hover:bg-indigo-700 transition-all text-sm">
                            Start Next Stage &rarr;
                        </a>

                    <?php elseif (!empty($standalone_rec)): ?>
                        <!-- 2. SMART RECOMMENDATION ROUTING: Driven by Admin Rule -->
                        <?php 
                            $rec_is_path = (($standalone_rec['type'] ?? '') === 'path');
                            $rec_icon    = $rec_is_path ? 'map' : 'book';
                            $rec_theme   = $rec_is_path ? 'purple' : 'blue';
                            $rec_badge   = htmlspecialchars($standalone_rec['badge'] ?? 'Recommended Next');
                        ?>
                        <div class="w-12 h-12 bg-<?php echo $rec_theme; ?>-50 dark:bg-<?php echo $rec_theme; ?>-900/20 rounded-xl flex items-center justify-center mb-4 border border-<?php echo $rec_theme; ?>-100 dark:border-<?php echo $rec_theme; ?>-900/30 text-<?php echo $rec_theme; ?>-600 dark:text-<?php echo $rec_theme; ?>-400">
                            <ion-icon name="<?php echo $rec_icon; ?>" class="text-2xl"></ion-icon>
                        </div>
                        <span class="text-[10px] font-black uppercase text-<?php echo $rec_theme; ?>-600 dark:text-<?php echo $rec_theme; ?>-400 tracking-widest mb-1"><?php echo $rec_badge; ?></span>
                        <h4 class="text-lg font-bold text-gray-900 dark:text-white mb-2 truncate" title="<?php echo htmlspecialchars($standalone_rec['title']); ?>">
                            <?php echo htmlspecialchars($standalone_rec['title']); ?>
                        </h4>
                        <p class="text-gray-500 text-sm mb-8 leading-relaxed flex-1">
                            Based on completing this course, this is the perfect next step for your skills.
                        </p>
                        <a href="<?php echo htmlspecialchars($standalone_rec['url']); ?>" class="block w-full text-center py-3 rounded-xl bg-<?php echo $rec_theme; ?>-600 font-bold text-white shadow-lg hover:opacity-90 transition-all text-sm">
                            <?php echo $rec_is_path ? 'View Roadmap &rarr;' : 'Start Course &rarr;'; ?>
                        </a>

                    <?php else: ?>
                        <!-- 3. FALLBACK ROUTING: Generic Catalog -->
                        <div class="w-12 h-12 bg-blue-50 dark:bg-blue-900/20 rounded-xl flex items-center justify-center mb-5 border border-blue-100 dark:border-blue-900/30 text-blue-600 dark:text-blue-400">
                            <ion-icon name="compass" class="text-2xl"></ion-icon>
                        </div>
                        <span class="text-[10px] font-black uppercase text-blue-500 tracking-widest mb-1">Catalog</span>
                        <h4 class="text-lg font-bold text-gray-900 dark:text-white mb-2">Continue Learning</h4>
                        <p class="text-gray-500 text-sm mb-8 leading-relaxed flex-1">Explore more courses and expand your capabilities.</p>
                        <a href="courses.php" class="block w-full text-center py-3 rounded-xl border border-blue-200 dark:border-blue-900/30 font-bold text-blue-600 dark:text-blue-400 hover:bg-blue-50 dark:hover:bg-blue-900/20 transition-all text-sm">
                            Explore More Courses
                        </a>
                    <?php endif; ?>
                    
                </div>

                <!-- Dynamic: Talent Pool OR Community Discussion -->
                <?php if (!empty($course['talent_pool_enabled'])): ?>
                <div class="bg-white dark:bg-[#111318] p-6 md:p-8 rounded-2xl border border-gray-200 dark:border-gray-800 shadow-sm hover:shadow-md transition-all flex flex-col relative overflow-hidden">
                    <ion-icon name="rocket" class="absolute -right-4 -bottom-4 text-7xl text-purple-100 dark:text-purple-900/20 opacity-60 pointer-events-none"></ion-icon>
                    <div class="w-12 h-12 bg-purple-50 dark:bg-purple-900/20 rounded-xl flex items-center justify-center mb-5 border border-purple-100 dark:border-purple-900/30 text-purple-600 dark:text-purple-400 relative z-10">
                        <ion-icon name="rocket-outline" class="text-2xl"></ion-icon>
                    </div>
                    <h4 class="text-lg font-bold text-gray-900 dark:text-white mb-2 relative z-10">Join Talent Pool</h4>
                    <p class="text-gray-500 dark:text-gray-400 text-sm mb-5 leading-relaxed flex-1 relative z-10">Submit your practical project task to get verified and matched with real-world job opportunities.</p>
                    <div class="mb-5 relative z-10">
                        <span class="text-[10px] bg-purple-100 dark:bg-purple-500/20 text-purple-700 dark:text-purple-300 px-3 py-1.5 rounded font-bold uppercase tracking-wider">Only top submissions accepted</span>
                    </div>
                    <a href="<?php echo htmlspecialchars($course['talent_pool_url'] ?? '#'); ?>" target="_blank" class="block w-full text-center py-3 rounded-xl bg-purple-600 font-bold text-white shadow-lg shadow-purple-500/30 hover:bg-purple-700 transition-all text-sm relative z-10">
                        Submit Practical Task
                    </a>
                </div>
                <?php else: ?>
                <div class="bg-white dark:bg-[#111318] p-6 md:p-8 rounded-2xl border border-gray-200 dark:border-gray-800 shadow-sm hover:shadow-md transition-all flex flex-col">
                    <div class="w-12 h-12 bg-purple-50 dark:bg-purple-900/20 rounded-xl flex items-center justify-center mb-5 border border-purple-100 dark:border-purple-900/30 text-purple-600 dark:text-purple-400">
                        <ion-icon name="chatbubbles-outline" class="text-2xl"></ion-icon>
                    </div>
                    <h4 class="text-lg font-bold text-gray-900 dark:text-white mb-2">Join the Discussion</h4>
                    <p class="text-gray-500 dark:text-gray-400 text-sm mb-8 leading-relaxed flex-1">Connect with fellow students, share your projects, and ask questions in our community forum.</p>
                    <a href="forum.php" class="block w-full text-center py-3 rounded-xl border border-purple-200 dark:border-purple-900/30 font-bold text-purple-600 dark:text-purple-400 hover:bg-purple-50 dark:hover:bg-purple-900/20 transition-all text-sm">
                        Visit Community
                    </a>
                </div>
                <?php endif; ?>

            </div>

            <!-- 3. Verification Banner (Restored) -->
            <div class="bg-green-50 dark:bg-green-900/10 border border-green-200 dark:border-green-900/30 rounded-2xl p-5 flex flex-col sm:flex-row justify-between items-center gap-4 shadow-sm">
                <div class="flex items-center gap-4 text-center sm:text-left">
                    <div class="w-10 h-10 bg-white dark:bg-[#0f1115] rounded-full flex items-center justify-center border border-green-200 dark:border-green-800 text-green-600 dark:text-green-400 shadow-sm flex-shrink-0 mx-auto sm:mx-0">
                        <ion-icon name="shield-checkmark-outline" class="text-xl"></ion-icon>
                    </div>
                    <div>
                        <h4 class="font-bold text-gray-900 dark:text-white text-sm">Your achievement is verifiable</h4>
                        <p class="text-gray-600 dark:text-gray-400 text-xs mt-0.5">All certificates come with a unique ID and can be verified anytime.</p>
                    </div>
                </div>
                <a href="verify-certificates.php" class="text-green-700 dark:text-green-400 font-bold text-sm hover:underline whitespace-nowrap">
                    How Verification Works &rarr;
                </a>
            </div>

        </div> <!-- PERFECTLY CLOSES THE ANIMATED WRAPPER -->
    <?php endif; ?>
    
<?php endif; ?>

        <!-- VIDEO & LESSON CONTENT (Visible if in progress OR re-watching) -->
        <div class="mb-8 <?php echo ($progress_percent >= 100) ? 'opacity-60 grayscale-[0.5] hover:grayscale-0 hover:opacity-100 transition-all duration-500' : ''; ?>">
            <?php if ($active_lesson): ?>
                
                <!-- If finished, add a small label above video -->
                <?php if($progress_percent >= 100): ?>
                    <p class="text-xs font-bold text-gray-400 mb-3 uppercase tracking-widest flex items-center">
                        <ion-icon name="refresh-circle" class="mr-1 text-lg"></ion-icon> Re-watching Content
                    </p>
                <?php endif; ?>

                <div class="video-wrapper relative bg-black rounded-xl overflow-hidden shadow-2xl">
                    <!-- AUTO-ADVANCE OVERLAY -->
                    <div id="autoplay-overlay" class="absolute inset-0 z-20 flex flex-col items-center justify-center bg-black bg-opacity-90 text-white backdrop-blur-sm" style="display: none;">
                        <p class="text-gray-300 uppercase tracking-widest text-xs font-bold mb-2">Up Next</p>
                        <h2 class="text-2xl font-bold mb-4 text-center px-4"><?php echo htmlspecialchars($next_lesson_title); ?></h2>
                        <div class="relative w-20 h-20 flex items-center justify-center mb-6">
                            <svg class="absolute w-full h-full transform -rotate-90">
                                <circle cx="40" cy="40" r="36" stroke="rgba(255,255,255,0.2)" stroke-width="4" fill="none"></circle>
                                <circle cx="40" cy="40" r="36" stroke="#2563eb" stroke-width="4" fill="none" stroke-dasharray="226" stroke-dashoffset="0" style="transition: stroke-dashoffset 1s linear;" id="progress-ring"></circle>
                            </svg>
                            <span class="text-3xl font-bold" id="countdown">5</span>
                        </div>
                        <div class="flex gap-4">
                            <button onclick="cancelAutoplay()" class="bg-gray-700 hover:bg-gray-600 text-white px-6 py-2 rounded-full font-bold transition">Cancel</button>
                            <button onclick="goNextNow()" class="bg-blue-600 hover:bg-blue-700 text-white px-6 py-2 rounded-full font-bold transition flex items-center">Play Now <ion-icon name="play-skip-forward" class="ml-2"></ion-icon></button>
                        </div>
                    </div>
					

                    <?php 
                        $video_url = trim($active_lesson['video_url']);
                        
                        // Smart Video Switcher
                        if (strpos($video_url, 'youtu') !== false) {
                            parse_str(parse_url($video_url, PHP_URL_QUERY), $params);
                            $yt_id = $params['v'] ?? '';
                            if (empty($yt_id)) { $path = parse_url($video_url, PHP_URL_PATH); $yt_id = ltrim($path, '/'); }
                            $yt_url = "https://www.youtube.com/embed/" . $yt_id . "?enablejsapi=1&rel=0&modestbranding=1&disablekb=1&autoplay=1";
                            echo '<iframe id="video-frame" src="'.$yt_url.'" class="absolute top-0 left-0 w-full h-full z-10" frameborder="0" allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>';
                        }
                        elseif (strpos($video_url, 'mediadelivery') !== false || strpos($video_url, 'bunny') !== false) {
    $video_url = str_replace('/play/', '/embed/', $video_url);
    $video_url .= (strpos($video_url, '?') !== false ? "&" : "?") . "autoplay=false&muted=false";
    echo '<iframe id="video-frame" src="'.$video_url.'" class="absolute top-0 left-0 w-full h-full z-10" frameborder="0" allow="autoplay; encrypted-media; gyroscope; picture-in-picture" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>';
}
                        else {
                            echo '<video id="video-frame" src="'.$video_url.'" class="absolute top-0 left-0 w-full h-full z-10" controls controlsList="nodownload" autoplay></video>';
                        }
                    ?>
					
					<!-- RESOURCES TOLLGATE OVERLAY (Phase 3) -->
                    <div id="resource-overlay" class="absolute inset-0 z-30 flex flex-col items-center justify-center bg-[#0b0f19]/95 text-white backdrop-blur-md transition-opacity duration-300" style="display: none;">
                        <div class="w-16 h-16 bg-indigo-500/20 text-indigo-400 rounded-full flex items-center justify-center text-3xl mb-5 shadow-lg border border-indigo-500/30">
                            <ion-icon name="folder-open"></ion-icon>
                        </div>
                        <p class="text-indigo-400 uppercase tracking-widest text-[10px] font-black mb-2">Lesson Completed</p>
                        <h2 class="text-2xl md:text-3xl font-black mb-3 text-center px-4 tracking-tight">Important Resources Attached</h2>
                        <p class="text-gray-400 text-xs md:text-sm text-center max-w-sm px-6 mb-8 leading-relaxed">This lesson contains <strong class="text-white"><?php echo $total_resources ?? 0; ?></strong> downloadable file(s) or links to help you practice what you just learned.</p>
                        
                        <div class="flex flex-col sm:flex-row gap-4 w-full sm:w-auto px-6">
                            <button onclick="skipResources()" class="bg-gray-800 hover:bg-gray-700 border border-gray-700 text-gray-300 px-8 py-3.5 rounded-xl font-bold transition text-sm">
                                Skip to Next
                            </button>
                            <button onclick="viewResources()" class="bg-indigo-600 hover:bg-indigo-700 text-white px-8 py-3.5 rounded-xl font-black transition shadow-lg shadow-indigo-500/30 text-sm flex items-center justify-center gap-2 transform hover:-translate-y-1">
                                View Resources <ion-icon name="arrow-down"></ion-icon>
                            </button>
                        </div>
                    </div>
                </div>

                </div>

                <!-- NEW: TROUBLESHOOTING BANNER (Matches Screenshot) -->
                <div class="mt-6 bg-[#f4f9ff] border border-blue-100 rounded-xl p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 transition-all shadow-sm">
                    <div class="flex items-center gap-4">
                        <div class="w-10 h-10 rounded-full bg-blue-600 flex items-center justify-center text-white flex-shrink-0 shadow-md">
                            <span class="font-extrabold text-xl font-serif">?</span>
                        </div>
                        <div>
                            <h4 class="text-base font-extrabold text-gray-900 leading-tight mb-0.5">Having trouble playing this video?</h4>
                            <p class="text-sm text-gray-600">Some browsers or mobile app mode may block video playback.</p>
                        </div>
                    </div>
                    <!-- Button triggers the UIkit modal -->
                    <button uk-toggle="target: #troubleshoot-modal" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2.5 rounded-lg font-bold text-sm flex items-center gap-2 transition shadow-md whitespace-nowrap w-full sm:w-auto justify-center flex-shrink-0">
                        <ion-icon name="help-circle-outline" class="text-lg"></ion-icon> Get help
                    </button>
                </div>

                <!-- Navigation Controls -->
                <div class="mt-6 flex flex-col md:flex-row justify-between items-start md:items-center gap-6">
                    <div>
                        <h1 class="text-2xl font-extrabold text-gray-900"><?php echo htmlspecialchars($active_lesson['title']); ?></h1>
                        <p class="text-gray-500 text-sm mt-1 flex items-center">
                            <ion-icon name="list-outline" class="mr-1"></ion-icon> 
                            Lesson <?php echo $active_index + 1; ?> of <?php echo $total_lessons_count; ?>
                        </p>
                    </div>
                    <div class="flex items-center gap-3">
                        <?php if($prev_lesson): ?>
                            <a href="?id=<?php echo $course_id; ?>&lesson_id=<?php echo $prev_lesson; ?>" class="bg-white border border-gray-200 text-gray-700 px-5 py-2.5 rounded-xl font-bold hover:bg-gray-50 transition-all flex items-center shadow-sm">
                                <ion-icon name="arrow-back-outline" class="mr-2"></ion-icon> Previous
                            </a>
                        <?php endif; ?>
                        
                        <?php if($next_lesson_id): ?>
                            <button onclick="manualNext()" class="bg-blue-600 text-white px-7 py-2.5 rounded-xl font-bold hover:bg-blue-700 transition-all flex items-center shadow-lg shadow-blue-100">
                                Next Lesson <ion-icon name="arrow-forward-outline" class="ml-2"></ion-icon>
                            </button>
                        <?php elseif ($progress_percent < 100): ?>
                             <!-- If this was the last lesson but quiz is needed -->
                             <button onclick="manualNext()" class="bg-green-600 text-white px-7 py-2.5 rounded-xl font-bold hover:bg-green-700 transition-all flex items-center shadow-lg shadow-green-100">
                                Complete Course <ion-icon name="checkmark-done-outline" class="ml-2"></ion-icon>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Quiz Required Notice -->
                <?php 
                    // ONLY show the warning if there is a quiz AND they haven't passed it yet
                    if ($has_quiz && !$is_quiz_passed) {
                        echo '<div class="mt-10 p-8 bg-blue-50 border border-blue-100 rounded-2xl text-center animate__animated animate__pulse">
                                <h3 class="text-xl font-extrabold text-blue-900 mb-2">Final Quiz Required</h3>
                                <p class="text-blue-700 mb-6 opacity-80">You must pass the quiz for this lesson to complete the course and claim your certificate.</p>
                                <a href="take-quiz.php?id='.$active_lesson['id'].'" class="bg-blue-600 text-white px-10 py-3.5 rounded-xl font-bold hover:bg-blue-700 shadow-lg shadow-blue-200 transition-all">Start Lesson Quiz</a>
                              </div>';
                    }
                ?>

            <?php else: ?>
                <div class="p-20 text-center bg-gray-100 rounded-2xl border-2 border-dashed border-gray-200">
                    <ion-icon name="alert-circle-outline" class="text-5xl text-gray-400 mb-3"></ion-icon>
                    <h3 class="text-gray-500 font-bold">No lesson content available for this section.</h3>
                </div>
            <?php endif; ?>
        </div>

               <!-- TABS -->
                <div class="mb-12">
                    <nav class="cd-secondary-nav border-b border-gray-200 dark:border-gray-800 mb-6 nav-small">
                        <ul uk-switcher="connect: #course-tabs; animation: uk-animation-fade">
                            <li><a href="#" class="lg:px-4 font-bold"> Overview </a></li>
                            <li><a href="#" class="lg:px-4 font-bold"> Announcements </a></li>
                            <li>
                                <a href="#" class="lg:px-4 font-bold flex items-center gap-2"> 
                                    Resources 
                                    <?php if(isset($total_resources) && $total_resources > 0): ?>
                                        <span class="bg-blue-100 text-blue-600 dark:bg-blue-500/20 dark:text-blue-400 text-[10px] px-2 py-0.5 rounded-full font-black">
                                            <?php echo $total_resources; ?>
                                        </span>
                                    <?php endif; ?>
                                </a>
                            </li>
                        </ul>
                    </nav>
                    
                    <ul class="uk-switcher" id="course-tabs">
                        
                        <!-- TAB 1: OVERVIEW -->
                        <li>
                            <div class="bg-white dark:bg-[#111318] p-6 rounded-xl shadow-sm border border-gray-100 dark:border-gray-800">
                                <h3 class="text-xl font-bold text-gray-900 dark:text-white mb-4 border-b border-gray-100 dark:border-gray-800 pb-3">Lesson Overview</h3>
                                <div class="lesson-content text-sm text-gray-600 dark:text-gray-400 leading-relaxed">
                                    <?php 
                                    if (!empty($course['description'])) {
                                        $clean_desc = stripcslashes($course['description']);
                                        $html_desc = html_entity_decode($clean_desc);
                                        $html_desc = preg_replace('~(?<!src=[\'"])(?<!href=[\'"])(?<!>)(https?://[^\s<]+)~i', '<a href="$1" target="_blank" class="text-blue-600 hover:underline">$1</a>', $html_desc);
                                        echo $html_desc;
                                    } else {
                                        echo "<p class='italic'>No description available for this course.</p>";
                                    }
                                    ?>
                                </div>
                            </div>
                        </li>

                        <!-- TAB 2: ANNOUNCEMENTS -->
                        <li>
                            <div class="space-y-6">
                                <?php if (isset($ann_result) && $ann_result->num_rows > 0): ?>
                                    <?php while($ann = $ann_result->fetch_assoc()): 
                                        $a_avatar = !empty($ann['avatar']) ? str_replace("../", "", $ann['avatar']) : 'assets/images/avatars/placeholder.png';
                                        $msg = html_entity_decode(stripcslashes($ann['message']));
                                        $msg = preg_replace('~(?<!src=[\'"])(?<!href=[\'"])(?<!>)(https?://[^\s<]+)~i', '<a href="$1" target="_blank" class="text-blue-600 font-bold hover:underline">$1</a>', $msg);
                                    ?>
                                    <div class="flex gap-x-4 bg-white dark:bg-[#111318] p-5 rounded-xl shadow-sm border border-gray-100 dark:border-gray-800">
                                        <img src="<?php echo htmlspecialchars($a_avatar); ?>" class="rounded-full w-10 h-10 object-cover border border-gray-200 dark:border-gray-700">
                                        <div>
                                            <h4 class="text-base font-bold text-gray-800 dark:text-white"> <?php echo htmlspecialchars($ann['title']); ?> </h4>
                                            <div class="text-xs text-gray-500 mb-2"> 
                                                <?php echo htmlspecialchars($ann['username']); ?> • <?php echo date("F j, Y", strtotime($ann['created_at'])); ?> 
                                            </div>
                                            <div class="text-sm text-gray-600 dark:text-gray-400 leading-relaxed announcement-body"> 
                                                <?php echo $msg; ?> 
                                            </div>
                                        </div>
                                    </div>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <div class="bg-blue-50 dark:bg-blue-900/10 border border-blue-100 dark:border-blue-900/30 p-6 rounded-xl text-blue-800 dark:text-blue-400 text-center">
                                        <ion-icon name="megaphone-outline" class="text-3xl mb-2"></ion-icon>
                                        <p class="font-bold">No announcements yet.</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </li>

<!-- TAB 3: RESOURCES (Free Files, Links & Premium Products) -->
                        <li>
                            <div id="lesson-resources-container" class="animate__animated animate__fadeIn">
                                <?php if($total_resources == 0): ?>
                                    <div class="py-16 text-center bg-gray-50 dark:bg-[#0f1115] border-2 border-dashed border-gray-200 dark:border-gray-800 rounded-2xl">
                                        <div class="w-16 h-16 bg-white dark:bg-[#111318] rounded-full flex items-center justify-center text-3xl text-gray-300 dark:text-gray-600 mx-auto mb-4 shadow-sm border border-gray-100 dark:border-gray-800">
                                            <ion-icon name="folder-open-outline"></ion-icon>
                                        </div>
                                        <h3 class="text-base font-bold text-gray-900 dark:text-white mb-1">No Resources Attached</h3>
                                        <p class="text-xs text-gray-500">There are no additional materials for this lesson.</p>
                                    </div>
                                <?php else: ?>

                                    <!-- Banner -->
                                    <div class="bg-blue-50 dark:bg-blue-900/10 border border-blue-100 dark:border-blue-900/30 rounded-2xl p-6 md:p-8 flex items-center gap-6 mb-8 relative overflow-hidden">
                                        <div class="w-14 h-14 bg-blue-600 text-white rounded-2xl flex items-center justify-center text-3xl flex-shrink-0 shadow-lg shadow-blue-500/30 relative z-10">
                                            <ion-icon name="folder-open"></ion-icon>
                                        </div>
                                        <div class="relative z-10">
                                            <h3 class="text-xl font-black text-blue-900 dark:text-blue-400 mb-1">Lesson Materials & Tools</h3>
                                            <p class="text-xs text-blue-700 dark:text-blue-300 font-medium">Supplementary resources to practice what you learned in <strong class="text-blue-900 dark:text-blue-200"><?php echo htmlspecialchars($active_lesson['title']); ?></strong>.</p>
                                        </div>
                                    </div>

                                    <!-- 1. PREMIUM ATTACHED DIGITAL PRODUCTS (In-Course Monetization) -->
                                    <?php if(!empty($lesson_products)): ?>
                                        <div class="mb-8">
                                            <div class="flex items-center justify-between mb-4">
                                                <h4 class="text-[11px] font-black uppercase tracking-widest text-gray-900 dark:text-white">Recommended Resources & Toolkits</h4>
                                                <span class="text-[10px] font-bold text-purple-600 bg-purple-50 dark:bg-purple-900/30 px-2.5 py-0.5 rounded-full border border-purple-200">Optional Bonus</span>
                                            </div>

                                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                <?php foreach($lesson_products as $prod): 
                                                    $is_owned = $prod['is_owned'];
                                                    $p_thumb = !empty($prod['product_thumb']) ? str_replace('../', '', $prod['product_thumb']) : '';
                                                    $p_price = floatval($prod['product_price'] ?? 0);
                                                    $p_orig  = floatval($prod['product_orig_price'] ?? 0);
                                                    $p_slash = ($p_orig > $p_price && $p_orig > 0);
                                                ?>
                                                <div class="bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 rounded-xl p-4 flex items-center gap-4 shadow-sm hover:border-blue-300 transition group">
                                                    <?php if ($p_thumb): ?>
                                                        <img src="<?php echo htmlspecialchars($p_thumb); ?>" class="w-14 h-18 object-cover rounded-lg flex-shrink-0 shadow-sm">
                                                    <?php else: ?>
                                                        <div class="w-14 h-18 bg-purple-50 dark:bg-purple-900/20 text-purple-600 rounded-lg flex items-center justify-center text-2xl flex-shrink-0">
                                                            <ion-icon name="book"></ion-icon>
                                                        </div>
                                                    <?php endif; ?>

                                                    <div class="flex-1 min-w-0">
                                                        <span class="text-[9px] font-black uppercase text-gray-400 tracking-wider"><?php echo htmlspecialchars($prod['product_cat'] ?? 'Guide'); ?></span>
                                                        <h5 class="text-sm font-bold text-gray-900 dark:text-white leading-snug truncate mt-0.5"><?php echo htmlspecialchars($prod['title']); ?></h5>
                                                        
                                                        <div class="mt-2 flex items-center justify-between">
                                                            <div class="text-xs font-black text-gray-900 dark:text-white">
                                                                <?php echo ($p_price <= 0) ? '<span class="text-green-600">Free</span>' : htmlspecialchars($currency_symbol) . number_format($p_price, 2); ?>
                                                                <?php if ($p_slash): ?>
                                                                    <del class="text-[11px] text-gray-400 font-normal ml-1"><?php echo htmlspecialchars($currency_symbol) . number_format($p_orig, 2); ?></del>
                                                                <?php endif; ?>
                                                            </div>

                                                            <!-- SMART OWNERSHIP BUTTON -->
                                                            <?php if ($is_owned): ?>
                                                                <a href="<?php echo htmlspecialchars($prod['product_file']); ?>" download class="inline-flex items-center gap-1 bg-green-600 hover:bg-green-700 text-white px-3 py-1.5 rounded-lg text-xs font-bold shadow-sm transition">
                                                                    <ion-icon name="cloud-download-outline"></ion-icon> Download
                                                                </a>
                                                            <?php else: ?>
                                                                <a href="checkout?type=book&id=<?php echo $prod['product_id']; ?>" class="inline-flex items-center gap-1 bg-gray-900 hover:bg-black text-white px-3 py-1.5 rounded-lg text-xs font-bold shadow-sm transition">
                                                                    Get Resource &rarr;
                                                                </a>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>
                                                </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <!-- 2. DOWNLOADABLE FILES SECTION -->
                                    <?php if(!empty($lesson_files)): ?>
                                        <div class="mb-8">
                                            <h4 class="text-[11px] font-black uppercase tracking-widest text-gray-900 dark:text-white mb-4">Lesson Handouts & Files</h4>
                                            <div class="bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 rounded-xl overflow-hidden shadow-sm divide-y divide-gray-100 dark:divide-gray-800">
                                                <?php foreach($lesson_files as $f): 
                                                    $ext = strtolower($f['file_extension']);
                                                ?>
                                                <div class="p-4 flex items-center justify-between hover:bg-gray-50 dark:hover:bg-[#0f1115] transition">
                                                    <div class="flex items-center gap-4">
                                                        <div class="w-10 h-10 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center text-xl shrink-0">
                                                            <ion-icon name="document"></ion-icon>
                                                        </div>
                                                        <div>
                                                            <h5 class="text-sm font-bold text-gray-900 dark:text-white leading-tight mb-0.5"><?php echo htmlspecialchars($f['title']); ?></h5>
                                                            <div class="text-[10px] font-bold text-gray-400"><?php echo strtoupper($ext); ?> • <?php echo htmlspecialchars($f['file_size']); ?></div>
                                                        </div>
                                                    </div>
                                                    <a href="<?php echo htmlspecialchars($f['file_path_or_url']); ?>" download class="flex items-center gap-1 px-4 py-2 border border-blue-200 text-blue-600 hover:bg-blue-50 rounded-lg text-xs font-bold transition">
                                                        <ion-icon name="download-outline"></ion-icon> Download
                                                    </a>
                                                </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <!-- 3. HELPFUL LINKS SECTION -->
                                    <?php if(!empty($lesson_links)): ?>
                                        <div>
                                            <h4 class="text-[11px] font-black uppercase tracking-widest text-gray-900 dark:text-white mb-4">Helpful Links</h4>
                                            <div class="bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 rounded-xl overflow-hidden shadow-sm divide-y divide-gray-100 dark:divide-gray-800">
                                                <?php foreach($lesson_links as $l): ?>
                                                <div class="p-4 flex items-center justify-between hover:bg-gray-50 dark:hover:bg-[#0f1115] transition">
                                                    <div class="flex items-center gap-4">
                                                        <div class="w-10 h-10 rounded-lg bg-indigo-50 text-indigo-500 flex items-center justify-center text-xl shrink-0">
                                                            <ion-icon name="link-outline"></ion-icon>
                                                        </div>
                                                        <div>
                                                            <h5 class="text-sm font-bold text-gray-900 dark:text-white leading-tight"><?php echo htmlspecialchars($l['title']); ?></h5>
                                                            <div class="text-[10px] font-bold text-gray-400">External Resource</div>
                                                        </div>
                                                    </div>
                                                    <a href="<?php echo htmlspecialchars($l['file_path_or_url']); ?>" target="_blank" class="flex items-center gap-1 px-4 py-2 border border-indigo-200 text-indigo-600 hover:bg-indigo-50 rounded-lg text-xs font-bold transition">
                                                        <ion-icon name="open-outline"></ion-icon> Open
                                                    </a>
                                                </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                <?php endif; ?>
                            </div>
                        </li>
                    </ul> <!-- CLOSES UK-SWITCHER -->
                </div>

    <!-- TROUBLESHOOTING POPUP MODAL -->
    <div id="troubleshoot-modal" class="uk-flex-top" uk-modal="bg-close: true" style="z-index: 99999;">
        <div class="uk-modal-dialog uk-margin-auto-vertical rounded-2xl shadow-2xl w-full max-w-md overflow-hidden bg-white">
            
            <button class="uk-modal-close-default m-4 text-gray-400 hover:text-gray-800 transition bg-gray-100 rounded-full p-2" type="button" uk-close></button>
            
            <div class="p-6 md:p-8">
                <h2 class="text-xl font-extrabold text-gray-900 mb-2 pr-8">Having trouble playing this video?</h2>
                <p class="text-sm text-gray-500 mb-8">Some browsers or mobile app mode may block video playback.</p>
                
                <ul class="space-y-5">
                    <li class="flex items-center gap-4">
                        <div class="w-8 h-8 rounded-full bg-gray-50 flex items-center justify-center border border-gray-100 flex-shrink-0 shadow-sm">
                            <img src="https://upload.wikimedia.org/wikipedia/commons/e/e1/Google_Chrome_icon_%28February_2022%29.svg" class="w-4 h-4" alt="Chrome">
                        </div>
                        <span class="text-sm font-bold text-gray-800">Try using Google Chrome</span>
                    </li>
                    <li class="flex items-center gap-4">
                        <div class="w-8 h-8 rounded-full bg-gray-50 flex items-center justify-center border border-gray-100 flex-shrink-0 shadow-sm">
                            <img src="https://upload.wikimedia.org/wikipedia/commons/9/98/Microsoft_Edge_logo_%282019%29.svg" class="w-4 h-4" alt="Edge">
                        </div>
                        <span class="text-sm font-bold text-gray-800">Try using Microsoft Edge</span>
                    </li>
                    <li class="flex items-center gap-4">
                        <div class="w-8 h-8 rounded-full bg-gray-50 flex items-center justify-center border border-gray-100 flex-shrink-0 shadow-sm">
                            <ion-icon name="refresh" class="text-lg text-gray-600"></ion-icon>
                        </div>
                        <span class="text-sm font-bold text-gray-800">Refresh the page and try again.</span>
                    </li>
                    <li class="flex items-center gap-4">
                        <div class="w-8 h-8 rounded-full bg-gray-50 flex items-center justify-center border border-gray-100 flex-shrink-0 shadow-sm">
                            <ion-icon name="phone-portrait-outline" class="text-lg text-gray-600"></ion-icon>
                        </div>
                        <span class="text-sm font-bold text-gray-800">Avoid using Home Screen / App mode</span>
                    </li>
                </ul>
            </div>

            <div class="bg-gray-50 border-t border-gray-100 p-4 md:p-6 flex flex-col sm:flex-row items-center justify-between gap-4">
                <div class="flex items-start sm:items-center gap-2 text-xs text-gray-500 font-medium">
                    <ion-icon name="bulb-outline" class="text-yellow-500 text-lg flex-shrink-0 mt-0.5 sm:mt-0"></ion-icon>
                    If the issue continues, contact support.
                </div>
                <a href="mailto:support@cryptoevangelist.ai" class="bg-blue-600 hover:bg-blue-700 text-white px-6 py-2.5 rounded-lg font-bold text-sm transition shadow-md w-full sm:w-auto text-center flex-shrink-0">
                    Contact Support
                </a>
            </div>
            
        </div>
    </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
    </div>

    <!-- YouTube API (Must be included) -->
    <script src="https://www.youtube.com/iframe_api"></script>

    <script>
        // Variables from PHP
        const courseId = <?php echo $course_id; ?>;
        const lessonId = <?php echo $active_lesson['id'] ?? 0; ?>;
        const nextUrl = "<?php echo $next_lesson_url; ?>";
        const hasNext = "<?php echo $next_lesson_id ? 'true' : 'false'; ?>";
        const hasQuiz = "<?php echo $has_quiz ? 'true' : 'false'; ?>"; 
		const isQuizPassed = "<?php echo $is_quiz_passed ? 'true' : 'false'; ?>";
		const hasResources = "<?php echo (!empty($lesson_files) || !empty($lesson_links) || !empty($lesson_products)) ? 'true' : 'false'; ?>";
        
        var player, countdownTimer, timeLeft = 5;

        // --- HEARTBEAT TRACKING VARIABLES ---
        let watchInterval = null;
        let accumulatedSeconds = 0;
        const PING_THRESHOLD = 15; // Save to database every 15 seconds of actual playback

        // ---------------------------------------------
        // 1. TIME TRACKING ENGINE (The Heartbeat)
        // ---------------------------------------------
        function startTrackingTime() {
            if (watchInterval !== null) return; // Prevent double intervals
            // console.log("Video Playing: Tracker Started"); // Debug
            
            watchInterval = setInterval(() => {
                accumulatedSeconds++;
                if (accumulatedSeconds >= PING_THRESHOLD) {
                    pingServer(accumulatedSeconds);
                    accumulatedSeconds = 0; // Reset after pinging
                }
            }, 1000);
        }

        function stopTrackingTime() {
            if (watchInterval !== null) {
                clearInterval(watchInterval);
                watchInterval = null;
                // console.log("Video Paused: Tracker Stopped"); // Debug
                
                // Flush remaining seconds to database immediately
                if (accumulatedSeconds > 0) {
                    pingServer(accumulatedSeconds);
                    accumulatedSeconds = 0;
                }
            }
        }

        function pingServer(secondsToSave) {
    if (secondsToSave <= 0 || lessonId === 0) return;
    
    let formData = new FormData();
    formData.append('course_id', courseId);
    formData.append('lesson_id', lessonId);
    formData.append('seconds', secondsToSave);

    // Absolute root path: bypasses any folder blocks or URL rewrites
    fetch('/track_time.php', { method: 'POST', body: formData })
        .catch(error => console.error("Time tracking error"));
}

window.addEventListener('beforeunload', function() {
    if (accumulatedSeconds > 0) {
        let formData = new FormData();
        formData.append('course_id', courseId);
        formData.append('lesson_id', lessonId);
        formData.append('seconds', accumulatedSeconds);
        navigator.sendBeacon('/track_time.php', formData);
    }
});


        // ---------------------------------------------
        // 2. YOUTUBE API HANDLER
        // ---------------------------------------------
        function onYouTubeIframeAPIReady() {
            var frame = document.getElementById('video-frame');
            if (frame && frame.src.indexOf('youtube') > -1) {
                player = new YT.Player('video-frame', {
                    events: { 'onStateChange': onPlayerStateChange }
                });
            }
        }

        function onPlayerStateChange(event) {
            if (event.data == 1) { startTrackingTime(); } // 1 = PLAYING
            else if (event.data == 2 || event.data == 3 || event.data == 0) { stopTrackingTime(); } // PAUSED, BUFFERING, ENDED
            
            if (event.data == 0) { triggerCompletion(); } // ENDED
        }

        // ---------------------------------------------
        // 3. UNIVERSAL MESSAGE LISTENER (Bunny/Vimeo)
        // ---------------------------------------------
        window.addEventListener('message', function(event) {
            try {
                let data = event.data;
                if (typeof data === 'string') {
                    if (data === 'video.play' || data === 'video.playing') { startTrackingTime(); }
                    if (data === 'video.pause') { stopTrackingTime(); }
                    if (data === 'video.ended' || data === 'video.completed') { stopTrackingTime(); triggerCompletion(); return; }
                    try { data = JSON.parse(data); } catch(e) {}
                }
                
                if (data) {
                    if (data.event === 'play' || data.type === 'play') { startTrackingTime(); }
                    if (data.event === 'pause' || data.type === 'pause') { stopTrackingTime(); }
                    if (data.event === 'video.completed' || data.event === 'finish' || data.type === 'ended') { stopTrackingTime(); triggerCompletion(); }
                }
            } catch (e) {}
        });

        // ---------------------------------------------
        // 4. HTML5 VIDEO LISTENER (Fallback)
        // ---------------------------------------------
        document.addEventListener('DOMContentLoaded', () => {
            const vid = document.querySelector('video#video-frame');
            if (vid) {
                vid.addEventListener('play', startTrackingTime);
                vid.addEventListener('pause', stopTrackingTime);
                vid.addEventListener('ended', () => { stopTrackingTime(); triggerCompletion(); });
            }
        });

         // ---------------------------------------------
        // 5. CORE LOGIC (Completion & Overlays)
        // ---------------------------------------------
        function triggerCompletion() {
            console.log("Lesson Completed. Triggering Next Step...");
            console.log("Has Resources: " + hasResources); // This helps us debug if needed
            
            // Priority 1: Mandatory Quiz
            if (hasQuiz === 'true' && isQuizPassed === 'false') {
                showQuizOverlay();
            } 
            // Priority 2: Resources Notification
            else if (hasResources === 'true') {
                showResourceOverlay();
            } 
            // Priority 3: Standard Next Lesson Countdown
            else if (hasNext === 'true') {
                showNextOverlay();
            }
        }

        // --- RESOURCE TOLLGATE FUNCTIONS ---
        function showResourceOverlay() {
            const overlay = document.getElementById('resource-overlay');
            if (overlay) {
                overlay.style.display = 'flex';
            } else {
                console.error("Resource overlay HTML is missing!");
            }
        }

        function viewResources() {
            document.getElementById('resource-overlay').style.display = 'none';
            // Switch UIkit tab to "Resources" (Index 2)
            const switcher = UIkit.switcher(document.querySelector('.cd-secondary-nav ul'));
            if (switcher) switcher.show(2);
            // Scroll down smoothly
            document.getElementById('course-tabs').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        function skipResources() {
            document.getElementById('resource-overlay').style.display = 'none';
            if (hasNext === 'true') {
                showNextOverlay(); 
            } else {
                // THE FIX: If it's the last lesson, finish the course and scroll to the top!
                window.location.href = nextUrl;
            }
        }

        function showQuizOverlay() {
            const overlay = document.getElementById('autoplay-overlay');
            if(!overlay) return;
            
            overlay.querySelector('p').innerText = "Lesson Completed";
            overlay.querySelector('h2').innerText = "Quiz Required to Continue";
            
            const ringContainer = overlay.querySelector('.relative.w-20.h-20');
            if(ringContainer) ringContainer.style.display = 'none';

            const btns = overlay.querySelectorAll('button');
            if(btns.length > 1) {
                const actionBtn = btns[1]; 
                actionBtn.innerHTML = 'Start Quiz <ion-icon name="arrow-forward" class="ml-2"></ion-icon>';
                actionBtn.onclick = function() { window.location.href = "take-quiz.php?id=" + lessonId; };
            }
            overlay.style.display = 'flex';
        }

        function showNextOverlay() {
            const overlay = document.getElementById('autoplay-overlay');
            if(!overlay) return;

            overlay.style.display = 'flex';
            const countDisplay = document.getElementById('countdown');
            const ring = document.getElementById('progress-ring');
            
            timeLeft = 5;
            if(countdownTimer) clearInterval(countdownTimer);

            countdownTimer = setInterval(() => {
                timeLeft--;
                if(countDisplay) countDisplay.innerText = timeLeft;
                if(ring) {
                    const offset = 226 - (timeLeft / 5) * 226;
                    ring.style.strokeDashoffset = offset;
                }
                if (timeLeft <= 0) {
                    clearInterval(countdownTimer);
                    window.location.href = nextUrl;
                }
            }, 1000);
        }

        function cancelAutoplay() {
            if(countdownTimer) clearInterval(countdownTimer);
            document.getElementById('autoplay-overlay').style.display = 'none';
            timeLeft = 5; 
        }

        function goNextNow() { window.location.href = nextUrl; }

        function manualNext() {
            // THE FIX: When clicking "Next" manually, enforce the strict hierarchy!
            if (hasQuiz === 'true' && isQuizPassed === 'false') {
                showQuizOverlay();
            } 
            else if (hasResources === 'true' && document.getElementById('resource-overlay').style.display === 'none') {
                // If they haven't seen the resources overlay yet, show it!
                showResourceOverlay();
            } 
            else {
                window.location.href = nextUrl;
            }
        }
        
        // Failsafe: Scroll to top if the URL says we just finished the last lesson
        document.addEventListener('DOMContentLoaded', () => {
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('finished') === '1') {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        });
    </script>
    
    <?php include 'includes/footer.php'; ?>
</body>
</html>