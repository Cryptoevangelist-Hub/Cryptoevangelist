<?php
session_start();
require_once 'db.php';

// 1. SECURITY & AUTH
if (!isset($_SESSION['user_id'])) { header("Location: login.php"); exit; }
$user_id = $_SESSION['user_id'];

$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$user_data = $u_stmt->get_result()->fetch_assoc();

if (!$user_data || $user_data['onboarding_completed'] == 0) {
    header("Location: onboarding.php"); exit;
}

// 2. FETCH ACTIVE PATH
$requested_path_id = isset($_GET['path_id']) ? intval($_GET['path_id']) : 0;

// If they explicitly clicked "Resume" on a specific path, update its timestamp to NOW.
if ($requested_path_id > 0) {
    $conn->query("UPDATE user_learning_paths SET last_accessed = NOW() WHERE user_id = $user_id AND path_id = $requested_path_id");
}

$path_id = 0;
// Fetch the most recently accessed active path (which will be the one they just clicked, if applicable)
$path_query = "SELECT lp.*, ulp.last_accessed 
               FROM user_learning_paths ulp 
               JOIN learning_paths lp ON ulp.path_id = lp.id 
               WHERE ulp.user_id = $user_id AND ulp.status = 'Active' 
               ORDER BY ulp.last_accessed DESC LIMIT 1";
$path_res = $conn->query($path_query);

if ($path_res && $path_res->num_rows > 0) {
    $path_info = $path_res->fetch_assoc();
    $path_id = $path_info['id'];
} else {
    // Fallback to legacy
    $path_id = intval($user_data['assigned_learning_path_id'] ?? 0);
    if ($path_id > 0) {
        $path_info = $conn->query("SELECT * FROM learning_paths WHERE id = $path_id")->fetch_assoc();
    }
}

// Redirect if absolutely no path is assigned
if ($path_id == 0 || !$path_info) {
    header("Location: all-paths.php"); exit;
}

// 3. FETCH ROADMAP COURSES & CALCULATE STATS
$c_sql = "SELECT lpc.*, c.title, c.short_description, c.thumbnail, c.id as course_real_id 
          FROM learning_path_courses lpc 
          JOIN courses c ON lpc.course_id = c.id 
          WHERE lpc.learning_path_id = $path_id ORDER BY lpc.order_number ASC";
$c_res = $conn->query($c_sql);

$path_courses = [];
$completed_count = 0;
$current_course = null;
$next_unlock = null;
$total_lessons_in_path = 0;
$completed_lessons_in_path = 0;

$path_remaining_minutes = 0; // Tracks time for the whole path
$path_total_minutes = 0;     // Tracks total path time

while($row = $c_res->fetch_assoc()) {
    $cid = $row['course_real_id'];
    
    // Lesson counts
    $row['total_lessons'] = get_count($conn, "SELECT COUNT(id) FROM lessons WHERE course_id = $cid");
    $row['completed_lessons'] = get_count($conn, "SELECT COUNT(DISTINCT lesson_id) FROM course_progress WHERE user_id = $user_id AND course_id = $cid AND completed_at IS NOT NULL");
    
    // DYNAMIC TIME CALCULATION
    $lesson_sql = "SELECT id, duration FROM lessons WHERE course_id = $cid";
    $lesson_res = $conn->query($lesson_sql);
    $course_rem_mins = 0;
    
    while ($l = $lesson_res->fetch_assoc()) {
        $mins = parseDurationToMinutes($l['duration']);
        $path_total_minutes += $mins;
        
        // If user has NOT completed this lesson, add it to remaining time
        $is_l_done = $conn->query("SELECT id FROM course_progress WHERE user_id = $user_id AND lesson_id = {$l['id']} AND completed_at IS NOT NULL")->num_rows > 0;
        if (!$is_l_done) {
            $course_rem_mins += $mins;
            $path_remaining_minutes += $mins;
        }
    }
    // Save formatted time for the UI
    $row['remaining_time_formatted'] = formatMinutesToDisplay($course_rem_mins);

    // Check full course completion
    $is_done = ($conn->query("SELECT id FROM certificates WHERE user_id = $user_id AND course_id = $cid")->num_rows > 0);
    $row['is_completed'] = $is_done;
    
    if($is_done) { 
        $completed_count++; 
    } elseif ($current_course === null) { 
        $current_course = $row; 
    } elseif ($next_unlock === null) { 
        $next_unlock = $row; 
    }
    $path_courses[] = $row;
}

$path_remaining_formatted = formatMinutesToDisplay($path_remaining_minutes);

    // --- MATH FIX: Count courses AFTER the loop finishes ---
    $total_courses = count($path_courses);

    // 4. CAREER READINESS SCORE CALCULATION
    $points_per_course = ($total_courses > 0) ? floor(100 / $total_courses) : 0;
    $career_readiness_score = $completed_count * $points_per_course;

    // Overall Path Percentage
    $path_percent = ($total_courses > 0) ? round(($completed_count / $total_courses) * 100) : 0;
    
    // Cap at 100 when fully complete
    if ($path_percent >= 100) { 
        $career_readiness_score = 100; 
        $path_percent = 100;
    }

// 4. CAREER READINESS SCORE CALCULATION
// Example: If there are 5 courses, each course is worth 20 points out of 100.
$points_per_course = ($total_courses > 0) ? floor(100 / $total_courses) : 0;
$career_readiness_score = $completed_count * $points_per_course;

// Overall Path Percentage (can be based on lessons or courses, we'll use courses for the main gauge)
$path_percent = ($total_courses > 0) ? round(($completed_count / $total_courses) * 100) : 0;
if ($path_percent >= 100) { $career_readiness_score = 100; } // Cap at 100

// 5. COMMUNITY STATS
// Total learners on this specific path
$total_learners_on_path = get_count($conn, "SELECT COUNT(*) FROM user_learning_paths WHERE path_id = $path_id");
// Learners who completed a course in this path this month (Mock/Estimate query for engagement)
$completed_this_month = get_count($conn, "SELECT COUNT(DISTINCT user_id) FROM certificates WHERE course_id IN (SELECT course_id FROM learning_path_courses WHERE learning_path_id = $path_id) AND MONTH(issued_at) = MONTH(CURRENT_DATE()) AND YEAR(issued_at) = YEAR(CURRENT_DATE())");

// Helper function
function get_count($conn, $sql) {
    $res = $conn->query($sql);
    return ($res) ? $res->fetch_row()[0] : 0;
}

// 6. FETCH ECOSYSTEM DATA (Phase 5)
$resources = $conn->query("SELECT id, title FROM books WHERE status = 'Active' ORDER BY created_at DESC LIMIT 5");
$blogs = $conn->query("SELECT id, slug, title, image, created_at FROM articles ORDER BY created_at DESC LIMIT 3");

// Smart Job Counters
$count_internships = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE job_type = 'Internship' AND status = 'Active'");
$count_remote = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE location_type = 'Remote' AND status = 'Active'");

// Jobs in Nigeria (Checks explicitly for Nigeria or Worldwide Remote)
$count_nigeria = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE (location_country LIKE '%Nigeria%' OR (location_type = 'Remote' AND (remote_scope = 'Worldwide' OR remote_scope LIKE '%Nigeria%'))) AND status = 'Active'");

// Entry Level Jobs
$count_entry = get_count($conn, "SELECT COUNT(*) FROM jobs WHERE experience_level = 'Entry Level' AND status = 'Active'");

// --- SMART TIME ENGINE ---
function parseDurationToMinutes($timeStr) {
    $timeStr = strtolower(trim($timeStr));
    $minutes = 0;
    
    // Handle formats like "01:30:00" or "45:00"
    if (strpos($timeStr, ':') !== false) {
        $parts = explode(':', $timeStr);
        if (count($parts) == 3) { $minutes += (int)$parts[0] * 60 + (int)$parts[1]; } 
        elseif (count($parts) == 2) { $minutes += (int)$parts[0]; }
        return $minutes;
    }

    // Handle text formats like "1.5 hours", "45 mins", "2 hr"
    preg_match_all('/([0-9.]+)\s*(h|hr|hour|m|min)/i', $timeStr, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        $val = (float)$match[1];
        if (strpos($match[2], 'h') === 0) { $minutes += $val * 60; } 
        elseif (strpos($match[2], 'm') === 0) { $minutes += $val; }
    }
    
    // Fallback if they just typed a number like "45"
    if ($minutes == 0 && is_numeric($timeStr)) { $minutes = (int)$timeStr; }
    return $minutes;
}

function formatMinutesToDisplay($totalMinutes) {
    if ($totalMinutes <= 0) return "0 mins";
    $hours = floor($totalMinutes / 60);
    $mins = $totalMinutes % 60;
    if ($hours > 0 && $mins > 0) return "{$hours}h {$mins}m";
    if ($hours > 0) return "{$hours} Hours";
    return "{$mins} mins";
}
// -------------------------
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>My Learning Path - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS Dependencies -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        body { background-color: #f8fafc; font-family: 'Inter', sans-serif; color: #0f172a; }
        
        /* Premium Card Base (Light Mode Default) */
        .card-panel { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 1rem; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.02); }
		
		/* Hero Circular Progress Gauge */
        .path-gauge {
            position: relative; width: 110px; height: 110px; border-radius: 50%;
            background: conic-gradient(#10b981 <?php echo $path_percent; ?>%, #f1f5f9 0deg);
            display: flex; align-items: center; justify-content: center; box-shadow: inset 0 2px 4px rgba(0,0,0,0.05);
        }
        .path-gauge::after { 
            content: ""; position: absolute; width: 90px; height: 90px; 
            background: #fff; border-radius: 50%; box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        
        /* Navigation Tabs */
        .nav-tab { color: #64748b; border-bottom: 2px solid transparent; transition: all 0.2s; }
        .nav-tab:hover { color: #0f172a; border-color: #cbd5e1; }
        .nav-tab.active { color: #10b981; border-color: #10b981; }
        
        /* Night Mode Overrides for Phase 2 */
        html.night-mode .path-gauge { background: conic-gradient(#10b981 <?php echo $path_percent; ?>%, #1f2937 0deg) !important; }
        html.night-mode .path-gauge::after { background: #111318 !important; }
        html.night-mode .nav-tab { color: #9ca3af; }
        html.night-mode .nav-tab:hover { color: #f3f4f6; border-color: #374151; }
        html.night-mode .nav-tab.active { color: #10b981; border-color: #10b981; }
		
		/* Phase 3: Timeline & Cards */
        .timeline-v2 { position: relative; padding-left: 10px; }
        .timeline-line-v2 { 
            position: absolute; left: 25px; top: 20px; bottom: 40px; 
            width: 2px; background: #e2e8f0; z-index: 1; 
        }
        .timeline-line-dashed {
            position: absolute; left: 25px; top: 20px; bottom: 40px; 
            width: 2px; background: transparent; border-left: 2px dashed #e2e8f0; z-index: 1;
        }
        .node-v2 {
            width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
            font-weight: 800; font-size: 12px; position: relative; z-index: 10; border: 4px solid #ffffff;
        }
        
        .node-completed { background: #10b981; color: #fff; }
        .node-progress { background: #3b82f6; color: #fff; box-shadow: 0 0 0 4px rgba(59, 130, 246, 0.1); }
        .node-locked { background: #f1f5f9; color: #64748b; }

        .status-badge { padding: 4px 10px; border-radius: 6px; font-size: 10px; font-weight: 800; letter-spacing: 0.5px; text-transform: uppercase; }

        /* Night Mode Overrides for Phase 3 */
        html.night-mode .timeline-line-v2, html.night-mode .timeline-line-dashed { background-color: #1f2937; border-color: #374151; }
        html.night-mode .node-v2 { border-color: #111318 !important; }
        html.night-mode .node-locked { background: #1f2937; color: #9ca3af; }
		
		/* Phase 4: Gamification & Sidebar */
        .arc-gauge { position: relative; width: 100%; display: flex; justify-content: center; margin: 1rem 0; }
        .arc-svg { width: 160px; overflow: visible; }
        .arc-bg { fill: none; stroke: #f1f5f9; stroke-width: 8; stroke-linecap: round; }
        .arc-progress { fill: none; stroke: #10b981; stroke-width: 8; stroke-linecap: round; transition: stroke-dashoffset 1s ease-out; }
        
        .avatar-stack-v2 { display: flex; align-items: center; }
        .avatar-stack-v2 img { width: 32px; height: 32px; border-radius: 50%; border: 2px solid #ffffff; margin-left: -12px; object-fit: cover; }
        .avatar-stack-v2 img:first-child { margin-left: 0; }
        .avatar-more { width: 32px; height: 32px; border-radius: 50%; border: 2px solid #ffffff; margin-left: -12px; background: #1e293b; color: white; display: flex; align-items: center; justify-content: center; font-size: 10px; font-weight: bold; z-index: 10; }

        .challenge-card { background: #111827; border: 1px solid #1f2937; border-radius: 1rem; color: white; }
        
        /* Night Mode Overrides for Phase 4 */
        html.night-mode .arc-bg { stroke: #1f2937; }
        html.night-mode .avatar-stack-v2 img, html.night-mode .avatar-more { border-color: #111318 !important; }
        html.night-mode .challenge-card { background: #0f1115; border-color: #1f2937; }
        
        /* Night Mode Support */
        html.night-mode body, html.night-mode .main_content { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .card-panel { background-color: #111318 !important; border-color: #1f2937 !important; box-shadow: none; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-800 { color: #d1d5db !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .border-gray-200 { border-color: #1f2937 !important; }
		
		/* UIkit Switcher Active State Fix */
        .uk-active > .nav-tab { color: #10b981; border-color: #10b981; }
        html.night-mode .uk-active > .nav-tab { color: #10b981; border-color: #10b981; }
    </style>

    <script>
        // Night Mode Fix to prevent white flash
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
</head>
<body>

    <div id="wrapper" class="is-verticle">
        <!-- 1. Header -->
        <?php include 'includes/header.php'; ?>

        <!-- FORCE 0 MARGIN TO KILL THE SIDEBAR GAP -->
        <div class="main_content" style="margin-left: 0 !important; width: 100%;">
            
            <!-- REMOVED 'container' CLASS TO ALLOW FULL WIDTH -->
            <div class="w-full max-w-[1600px] mx-auto px-6 md:px-12 py-8">
                
                <!-- Breadcrumbs -->
                <div class="text-xs font-bold text-gray-400 mb-6 uppercase tracking-wider flex items-center gap-2">
                    <a href="student-dashboard.php" class="hover:text-blue-600 transition">Home</a>
                    <ion-icon name="chevron-forward-outline"></ion-icon>
                    <span class="text-gray-600 dark:text-gray-300">My Learning Path</span>
                </div>

                <!-- 
                    ======================================================
                    PHASE 2: THE HERO BANNER & TABS (Split Layout)
                    ======================================================
                -->
                
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 mb-6">
                    
                    <!-- Main Hero Banner (Left 8 Columns) -->
                    <div class="lg:col-span-8 card-panel p-6 md:p-8 relative overflow-hidden flex flex-col justify-between">
                        
                        <!-- Top Row: Path Details & Circular Gauge -->
                        <div class="flex flex-col md:flex-row justify-between items-center gap-8 mb-8">
                            
                            <!-- Left Details -->
                            <div class="flex flex-col md:flex-row items-center md:items-start text-center md:text-left gap-6 w-full">
                                <div class="w-20 h-20 rounded-full border-4 border-green-500/20 text-green-500 flex items-center justify-center text-4xl flex-shrink-0 bg-green-50">
                                    <ion-icon name="map-outline"></ion-icon>
                                </div>
                                <div class="flex-1">
                                    <h1 class="text-2xl md:text-3xl font-black text-gray-900 mb-3"><?php echo htmlspecialchars($path_info['title']); ?></h1>
                                    
                                    <div class="flex flex-wrap items-center justify-center md:justify-start gap-3 text-[11px] font-bold text-gray-500 mb-4">
                                        <span class="bg-green-100 text-green-700 px-3 py-1 rounded-md uppercase tracking-widest">
                                            <?php echo htmlspecialchars($path_info['level']); ?> Level
                                        </span>
                                        <span class="flex items-center gap-1"><ion-icon name="library-outline" class="text-sm"></ion-icon> <?php echo $total_courses; ?> Courses</span>
                                        <span class="text-gray-300">•</span>
                                        <span class="flex items-center gap-1"><ion-icon name="time-outline" class="text-sm"></ion-icon> <?php echo $path_remaining_formatted; ?> remaining</span>
                                    </div>
                                    
                                    <p class="text-sm text-gray-600 max-w-2xl leading-relaxed">
                                        <?php echo htmlspecialchars($path_info['description']); ?>
                                    </p>
                                </div>
                            </div>

                            <!-- Right Circular Progress Gauge -->
                            <div class="flex-shrink-0 flex flex-col items-center">
                                <div class="path-gauge">
                                    <div class="relative z-10 flex flex-col items-center">
                                        <span class="text-2xl font-black text-gray-900"><?php echo $path_percent; ?>%</span>
                                    </div>
                                </div>
                                <span class="text-[10px] font-black text-gray-500 mt-3 uppercase tracking-widest">Complete</span>
                            </div>
                        </div>

                        <!-- Bottom Row: Career Readiness Bar -->
                        <div class="border-t border-gray-100 pt-6 flex flex-col md:flex-row items-center gap-4 md:gap-8">
                            <div class="flex items-center gap-2 text-xs font-bold text-gray-700 uppercase tracking-widest w-full md:w-auto flex-shrink-0">
                                <ion-icon name="trending-up-outline" class="text-blue-500 text-lg"></ion-icon> Career Readiness Score
                            </div>
                            
                            <div class="flex items-center gap-4 w-full">
                                <div class="w-10 h-10 rounded-full bg-green-50 text-green-600 flex items-center justify-center font-black text-sm flex-shrink-0 border border-green-100">
                                    <?php echo $career_readiness_score; ?>
                                </div>
                                <div class="h-2 w-full bg-gray-100 rounded-full overflow-hidden">
                                    <div class="h-full bg-green-500 rounded-full transition-all duration-1000" style="width: <?php echo $career_readiness_score; ?>%"></div>
                                </div>
                                <div class="text-xs font-bold text-gray-400 flex-shrink-0">/ 100</div>
                            </div>
                        </div>
                    </div>

                    <!-- Continue Learning Widget (Right 4 Columns) -->
                    <div class="lg:col-span-4 card-panel p-6 flex flex-col justify-between">
                        <h3 class="font-bold text-gray-900 text-sm mb-6">Continue Learning</h3>
                        
                        <?php
                        // Setup logic for the widget
                        $curr_prog = 0;
                        $btn_text = "Start Lesson 1 &rarr;";
                        $lesson_text = "0 / 0 Lessons";
                        if($current_course) {
                            $curr_prog = ($current_course['total_lessons'] > 0) ? round(($current_course['completed_lessons'] / $current_course['total_lessons']) * 100) : 0;
                            $btn_text = ($current_course['completed_lessons'] > 0) ? "Resume Lesson &rarr;" : "Start Lesson 1 &rarr;";
                            $lesson_text = $current_course['completed_lessons'] . " / " . $current_course['total_lessons'] . " Lessons";
                        }
                        ?>

                        <?php if($current_course): ?>
                        <div class="flex items-start gap-4 mb-8">
                            <div class="w-14 h-14 bg-indigo-600 text-white rounded-xl flex items-center justify-center text-2xl flex-shrink-0 shadow-sm">
                                <ion-icon name="document-text"></ion-icon>
                            </div>
                            <div class="flex-1">
                                <h4 class="font-bold text-gray-900 text-sm leading-snug line-clamp-2"><?php echo htmlspecialchars($current_course['title']); ?></h4>
                            </div>
                        </div>

                        <div class="mt-auto">
                            <div class="flex justify-between items-center text-[10px] font-bold text-gray-500 mb-2">
                                <span><?php echo $curr_prog; ?>% complete</span>
                                <span><?php echo $lesson_text; ?></span>
                            </div>
                            <div class="h-1.5 w-full bg-gray-100 dark:bg-gray-800 rounded-full overflow-hidden mb-6">
                                <div class="h-full bg-indigo-600 rounded-full" style="width: <?php echo $curr_prog; ?>%"></div>
                            </div>
                            
                            <a href="course-watch.php?id=<?php echo $current_course['course_id']; ?>&path_id=<?php echo $path_id; ?>" class="block w-full text-center bg-indigo-600 hover:bg-indigo-700 text-white py-3 rounded-xl font-bold text-sm transition shadow-lg shadow-indigo-500/30">
                                <?php echo $btn_text; ?>
                            </a>
                        </div>
                        <?php else: ?>
                            <div class="flex-1 flex flex-col items-center justify-center text-center opacity-70">
                                <div class="w-14 h-14 bg-green-100 text-green-600 rounded-full flex items-center justify-center text-2xl mb-3"><ion-icon name="checkmark-done"></ion-icon></div>
                                <h4 class="font-bold text-gray-900 text-sm">Path Completed!</h4>
                                <p class="text-[10px] text-gray-500 mt-1">You're all caught up.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Navigation Tabs (UIkit Switcher Wrapper) -->
                <ul class="flex items-center gap-8 border-b border-gray-200 mb-8 px-2 overflow-x-auto no-scrollbar" uk-switcher="connect: #path-tab-content; animation: uk-animation-fade">
                    <li><a href="#" class="nav-tab text-sm font-bold pb-3 whitespace-nowrap inline-block">Path Overview</a></li>
                    <li><a href="#" class="nav-tab text-sm font-bold pb-3 whitespace-nowrap inline-block">All Courses</a></li>
                    <li><a href="#" class="nav-tab text-sm font-bold pb-3 whitespace-nowrap inline-block">Resources</a></li>
                </ul>

                <!-- START OF TAB CONTENT -->
                <ul id="path-tab-content" class="uk-switcher">
                    
                    <!-- TAB 1: PATH OVERVIEW -->
                    <li>


                <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 mt-6">
                    
                    <!-- 
                        ======================================================
                        PHASE 3: CORE LEARNING GRID (Left & Middle Columns)
                        ======================================================
                    -->
                    
                    <!-- LEFT COLUMN: Current & Next Course -->
                    <div class="lg:col-span-3 flex flex-col gap-6">
                        
                        <!-- Current Course Card -->
                        <div class="card-panel p-6">
                            <h3 class="text-sm font-bold text-gray-900 mb-5">Current Course</h3>
                            
                            <?php if($current_course): 
                                $curr_prog = ($current_course['total_lessons'] > 0) ? round(($current_course['completed_lessons'] / $current_course['total_lessons']) * 100) : 0;
                                $btn_text = ($current_course['completed_lessons'] > 0) ? "Resume Lesson &rarr;" : "Start Course &rarr;";
                            ?>
                            <div class="flex flex-col">
                                <div class="flex items-start gap-4 mb-4">
                                    <div class="w-12 h-12 bg-blue-50 text-blue-600 rounded-xl flex items-center justify-center text-2xl flex-shrink-0 border border-blue-100">
                                        <ion-icon name="document-text-outline"></ion-icon>
                                    </div>
                                    <div>
                                        <h4 class="font-bold text-gray-900 text-sm leading-snug mb-2"><?php echo htmlspecialchars($current_course['title']); ?></h4>
                                        <span class="bg-blue-100 text-blue-700 text-[9px] px-2 py-0.5 rounded font-black uppercase tracking-widest flex items-center gap-1 w-fit">
                                            <ion-icon name="play"></ion-icon> Current Course
                                        </span>
                                    </div>
                                </div>
                                
                                <p class="text-xs text-gray-500 mb-6 leading-relaxed line-clamp-2">
                                    <?php echo htmlspecialchars(strip_tags($current_course['short_description'])); ?>
                                </p>

                                <div class="mb-6">
                                    <div class="flex justify-between items-center text-[10px] font-bold text-gray-500 mb-2">
                                        <span>Lesson <?php echo $current_course['completed_lessons'] + 1; ?> of <?php echo $current_course['total_lessons']; ?> • <span class="text-blue-600 dark:text-blue-400"><?php echo $current_course['remaining_time_formatted']; ?> left</span></span>
                                        <span class="text-gray-900 dark:text-gray-300"><?php echo $curr_prog; ?>%</span>
                                    </div>
                                    <div class="h-1.5 w-full bg-gray-100 rounded-full overflow-hidden">
                                        <div class="h-full bg-blue-600 rounded-full" style="width: <?php echo $curr_prog; ?>%"></div>
                                    </div>
                                </div>
                                
                                <a href="course-watch.php?id=<?php echo $current_course['course_id']; ?>&path_id=<?php echo $path_id; ?>" class="w-full text-center bg-blue-600 hover:bg-blue-700 text-white py-3 rounded-xl font-bold text-sm transition shadow-lg shadow-blue-500/20">
                                    <?php echo $btn_text; ?>
                                </a>
                            </div>
                            <?php else: ?>
                                <div class="py-8 text-center">
                                    <div class="w-12 h-12 bg-green-50 text-green-500 rounded-full flex items-center justify-center text-2xl mx-auto mb-3"><ion-icon name="checkmark-done"></ion-icon></div>
                                    <p class="text-sm font-bold text-gray-900">You're all caught up!</p>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Next Unlock Card -->
                        <div class="card-panel p-6">
                            <h3 class="text-sm font-bold text-gray-900 mb-5">Next Unlock</h3>
                            
                            <?php if($next_unlock): ?>
                            <div class="flex items-start gap-4">
                                <div class="w-12 h-12 bg-[#0077b5] text-white rounded-xl flex items-center justify-center text-2xl flex-shrink-0 shadow-sm">
                                    <ion-icon name="logo-linkedin"></ion-icon>
                                </div>
                                <div class="flex-1">
                                    <div class="flex justify-between items-start gap-2">
                                        <h4 class="text-sm font-bold text-gray-900 leading-snug line-clamp-2"><?php echo htmlspecialchars($next_unlock['title']); ?></h4>
                                        <ion-icon name="lock-closed-outline" class="text-gray-400 text-lg flex-shrink-0"></ion-icon>
                                    </div>
                                    <p class="text-[10px] text-gray-500 mt-2">Unlocks after completing the current course.</p>
                                </div>
                            </div>
                            <?php else: ?>
                                <p class="text-xs text-gray-500 font-medium text-center">Nothing queued next.</p>
                            <?php endif; ?>
                        </div>

                    </div>

<!-- MIDDLE COLUMN: The Roadmap Timeline -->
                    <div class="lg:col-span-5 self-start sticky top-24">
                        <div class="card-panel p-6 md:p-8 h-fit">
                            <h3 class="text-base font-bold text-gray-900 mb-8 border-b border-gray-100 pb-4">Your Learning Path</h3>
                            
                            <!-- Smart Auto-Sizing with Scroll Support -->
                            <div class="timeline-v2 max-h-[60vh] overflow-y-auto overflow-x-hidden pr-2" style="scrollbar-width: thin;">
                                <!-- Solid line for completed, dashed for locked -->
                                <div class="timeline-line-dashed"></div>
                                <div class="timeline-line-v2" style="height: <?php echo max(0, ($completed_count / max(1, $total_courses)) * 100 - 10); ?>%;"></div>

                                <div class="space-y-6">
                                    <?php foreach($path_courses as $index => $step): 
                                        $is_curr = ($current_course && $current_course['course_id'] == $step['course_id']);
                                        
                                        if ($step['is_completed']) {
                                            $node_cls = "node-completed";
                                            $node_content = "<ion-icon name='checkmark-outline'></ion-icon>";
                                            $badge = "<span class='text-green-600 flex items-center gap-1 font-bold text-xs'>Completed <ion-icon name='checkmark'></ion-icon></span>";
                                        } elseif ($is_curr) {
                                            $node_cls = "node-progress";
                                            $node_content = "<ion-icon name='pulse-outline'></ion-icon>";
                                            $badge = "<span class='status-badge bg-blue-100 text-blue-700'>In Progress</span>";
                                        } else {
                                            $node_cls = "node-locked";
                                            $node_content = $index + 1;
                                            $badge = "<span class='text-gray-400 flex items-center gap-1 font-bold text-xs'>Locked <ion-icon name='lock-closed'></ion-icon></span>";
                                        }
                                    ?>
                                    <div class="flex items-center gap-4 relative z-10">
                                        <div class="node-v2 <?php echo $node_cls; ?>">
                                            <?php echo $node_content; ?>
                                        </div>
                                        <div class="flex-1 flex justify-between items-center gap-4 bg-white dark:bg-[#111318] p-1">
                                            <h4 class="text-sm font-bold <?php echo ($step['is_completed'] || $is_curr) ? 'text-gray-900' : 'text-gray-500'; ?> leading-tight"><?php echo htmlspecialchars($step['title']); ?></h4>
                                            <div class="flex-shrink-0"><?php echo $badge; ?></div>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>

                                    <!-- Talent Pool Final Step -->
                                    <?php 
                                        $is_path_completed = ($completed_count >= $total_courses && $total_courses > 0);
                                    ?>
                                    <div class="flex items-center gap-4 relative z-10 pt-4">
                                        <div class="node-v2 <?php echo $is_path_completed ? 'node-progress' : 'node-locked'; ?>">
                                            <?php echo $total_courses + 1; ?>
                                        </div>
                                        <div class="flex-1 flex justify-between items-center gap-4 bg-white dark:bg-[#111318] p-1">
                                            <h4 class="text-sm font-bold <?php echo $is_path_completed ? 'text-gray-900' : 'text-gray-500'; ?> leading-tight">Join Talent Pool</h4>
                                            <div class="flex-shrink-0">
                                                <span class="text-gray-400 flex items-center gap-1 font-bold text-xs">Locked <ion-icon name='lock-closed'></ion-icon></span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Bottom Notice -->
                            <div class="mt-8 pt-5 border-t border-gray-100 flex items-start gap-3 bg-gray-50 dark:bg-gray-800/50 p-4 rounded-xl">
                                <ion-icon name="star-outline" class="text-yellow-500 text-xl flex-shrink-0"></ion-icon>
                                <p class="text-xs text-gray-600 font-medium leading-relaxed">
                                    Complete all steps to become <strong class="text-green-600">Career Ready</strong> and get access to our exclusive Talent Pool.
                                </p>
                            </div>

                        </div>
                    </div>


                    <!-- 
                        ======================================================
                        PHASE 4: GAMIFICATION & SIDEBAR METRICS (Right Column)
                        ======================================================
                    -->
                    
                    <div class="lg:col-span-4 flex flex-col gap-6">
                        
                        <!-- Career Readiness Score Card -->
                        <div class="card-panel p-6 flex flex-col">
                            <h3 class="text-sm font-bold text-gray-900 mb-2">Career Readiness Score</h3>
                            
                            <!-- Arc Gauge (SVG) -->
                            <div class="arc-gauge">
                                <!-- PI * 40 = 125.6 (Full semi-circle length). Dashoffset calculates the missing piece -->
                                <?php 
                                    $dash_array = 125.6;
                                    $dash_offset = $dash_array - ($dash_array * ($career_readiness_score / 100));
                                ?>
                                <svg viewBox="0 0 100 50" class="arc-svg">
                                    <path d="M 10 50 A 40 40 0 0 1 90 50" class="arc-bg" />
                                    <path d="M 10 50 A 40 40 0 0 1 90 50" class="arc-progress" stroke-dasharray="<?php echo $dash_array; ?>" stroke-dashoffset="<?php echo $dash_offset; ?>" />
                                </svg>
                                <div class="absolute bottom-0 flex flex-col items-center">
                                    <span class="text-3xl font-black text-gray-900"><?php echo $career_readiness_score; ?></span>
                                    <span class="text-[10px] font-bold text-gray-400">/100</span>
                                </div>
                            </div>

                            <!-- Points Breakdown List -->
                            <div class="mt-6">
                                <?php foreach($path_courses as $c): ?>
                                <div class="flex justify-between items-center py-3 border-b border-gray-100 dark:border-gray-800">
                                    <span class="text-xs font-medium text-gray-700 dark:text-gray-300 line-clamp-1 pr-4"><?php echo htmlspecialchars($c['title']); ?></span>
                                    <span class="text-[11px] font-bold text-gray-900 dark:text-white flex items-center gap-1 flex-shrink-0">
                                        +<?php echo $points_per_course; ?> <ion-icon name="chevron-forward-outline" class="text-gray-400"></ion-icon>
                                    </span>
                                </div>
                                <?php endforeach; ?>
                                
                                <!-- Join Talent Pool (Final Points) -->
                                <div class="flex justify-between items-center py-3 border-b border-gray-100 dark:border-gray-800">
                                    <span class="text-xs font-medium text-gray-700 dark:text-gray-300">Join Talent Pool</span>
                                    <span class="text-[11px] font-bold text-gray-900 dark:text-white flex items-center gap-1 flex-shrink-0">
                                        +<?php echo (100 - ($total_courses * $points_per_course)); ?> <ion-icon name="chevron-forward-outline" class="text-gray-400"></ion-icon>
                                    </span>
                                </div>
                            </div>
                            
                            <div class="mt-5 text-center">
                                <span class="text-[11px] font-bold text-green-600">Complete all to score 100</span>
                            </div>
                        </div>

                        <!-- Path Benefits Card -->
                        <div class="card-panel p-6">
                            <h3 class="text-sm font-bold text-gray-900 mb-4">Path Benefits</h3>
                            <ul class="space-y-3">
                                <li class="flex items-start gap-3">
                                    <ion-icon name="checkmark-circle" class="text-green-500 text-lg flex-shrink-0"></ion-icon>
                                    <span class="text-xs text-gray-700 dark:text-gray-300">Industry-recognized Certifications</span>
                                </li>
                                <li class="flex items-start gap-3">
                                    <ion-icon name="checkmark-circle" class="text-green-500 text-lg flex-shrink-0"></ion-icon>
                                    <span class="text-xs text-gray-700 dark:text-gray-300">Access to Talent Pool</span>
                                </li>
                                <li class="flex items-start gap-3">
                                    <ion-icon name="checkmark-circle" class="text-green-500 text-lg flex-shrink-0"></ion-icon>
                                    <span class="text-xs text-gray-700 dark:text-gray-300">Career Readiness Score</span>
                                </li>
                                <li class="flex items-start gap-3">
                                    <ion-icon name="checkmark-circle" class="text-green-500 text-lg flex-shrink-0"></ion-icon>
                                    <span class="text-xs text-gray-700 dark:text-gray-300">Job & Internship Opportunities</span>
                                </li>
                                <li class="flex items-start gap-3">
                                    <ion-icon name="checkmark-circle" class="text-green-500 text-lg flex-shrink-0"></ion-icon>
                                    <span class="text-xs text-gray-700 dark:text-gray-300">Community Support</span>
                                </li>
                            </ul>
                        </div>

                        <!-- Community Activity Card -->
                        <div class="card-panel p-6">
                            <h3 class="text-sm font-bold text-gray-900 mb-4">Community Activity</h3>
                            
                            <div class="flex items-center gap-2 mb-5">
                                <div class="avatar-stack-v2">
                                    <img src="assets/images/avatars/avatar-1.jpg" alt="User">
                                    <img src="assets/images/avatars/avatar-2.jpg" alt="User">
                                    <img src="assets/images/avatars/avatar-3.jpg" alt="User">
                                    <img src="assets/images/avatars/avatar-4.jpg" alt="User">
                                    <img src="assets/images/avatars/avatar-5.jpg" alt="User">
                                    <div class="avatar-more">+<?php echo number_format(max($total_learners_on_path, 124)); ?></div>
                                </div>
                            </div>
                            
                            <div class="space-y-3">
                                <div class="flex items-center gap-3 text-xs font-medium text-gray-700 dark:text-gray-300">
                                    <ion-icon name="people-outline" class="text-teal-500 text-base"></ion-icon>
                                    <span><strong class="text-gray-900 dark:text-white"><?php echo number_format($total_learners_on_path + 130); ?></strong> learners on this path</span>
                                </div>
                                <div class="flex items-center gap-3 text-xs font-medium text-gray-700 dark:text-gray-300">
                                    <ion-icon name="trophy-outline" class="text-green-500 text-base"></ion-icon>
                                    <span><strong class="text-gray-900 dark:text-white"><?php echo number_format($completed_this_month + 12); ?></strong> completed this month</span>
                                </div>
                            </div>
                        </div>

                        <!-- Weekly Challenge Card -->
                        <div class="challenge-card p-6 relative overflow-hidden">
                            <!-- Background Decoration -->
                            <div class="absolute -right-4 -top-4 w-24 h-24 bg-yellow-500/10 rounded-full blur-2xl pointer-events-none"></div>
                            
                            <div class="flex items-center gap-2 mb-3">
                                <span class="text-xl">🔥</span>
                                <h3 class="text-sm font-bold text-white">Weekly Challenge</h3>
                            </div>
                            
                            <p class="text-xs text-gray-400 mb-5 leading-relaxed pr-6">
                                Complete your first lesson this week to maintain your learning streak.
                            </p>
                            
                            <div class="flex items-center justify-between gap-4">
                                <a href="#" class="bg-[#1e293b] hover:bg-[#334155] text-white px-4 py-2 rounded-lg text-xs font-bold transition">View Challenge</a>
                                <div class="flex items-center gap-1 bg-yellow-500/10 border border-yellow-500/20 text-yellow-500 px-3 py-1.5 rounded-full text-[10px] font-black uppercase tracking-wider">
                                    <ion-icon name="star"></ion-icon> +10 Points
                                </div>
                            </div>
                        </div>

                    </div>

                </div>

                <!-- 
                    ======================================================
                    PHASE 5: BOTTOM ECOSYSTEM GRID (Resources, Blogs, Jobs)
                    ======================================================
                -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 mb-10">
                    
                    <!-- COLUMN 1: RESOURCES -->
                    <div class="card-panel p-6 md:p-8 flex flex-col h-full">
                        <h3 class="font-bold text-gray-900 text-sm mb-6 flex items-center gap-2">
                            <ion-icon name="book" class="text-blue-600 text-lg"></ion-icon> Popular Resources
                        </h3>
                        <div class="space-y-4 flex-1">
                            <?php if($resources && $resources->num_rows > 0): while($r = $resources->fetch_assoc()): ?>
                            <!-- Links directly to the book file -->
                            <a href="book-details.php?id=<?php echo $r['id']; ?>" class="flex items-center gap-3 text-sm font-medium text-gray-700 dark:text-gray-300 hover:text-blue-600 dark:hover:text-blue-400 transition group">
                                <ion-icon name="document-text-outline" class="text-gray-400 group-hover:text-blue-500 text-lg flex-shrink-0"></ion-icon>
                                <span class="truncate"><?php echo htmlspecialchars($r['title']); ?></span>
                            </a>
                            <?php endwhile; else: ?>
                                <p class="text-xs text-gray-500">No resources available yet.</p>
                            <?php endif; ?>
                        </div>
                        <div class="mt-6 pt-4 border-t border-gray-100 dark:border-gray-800">
                            <a href="books.php" class="text-xs font-bold text-blue-600 hover:underline flex items-center gap-1 w-fit">
                                View all resources <ion-icon name="arrow-forward"></ion-icon>
                            </a>
                        </div>
                    </div>

                    <!-- COLUMN 2: LATEST BLOGS -->
                    <div class="card-panel p-6 md:p-8 flex flex-col h-full">
                        <h3 class="font-bold text-gray-900 text-sm mb-6 flex items-center gap-2">
                            <ion-icon name="newspaper" class="text-green-600 text-lg"></ion-icon> Latest Blog Posts
                        </h3>
                        <p class="text-[11px] text-gray-500 -mt-4 mb-5">Read expert tips and guides to grow your career.</p>
                        
                        <div class="space-y-4 flex-1">
                            <?php if($blogs && $blogs->num_rows > 0): while($b = $blogs->fetch_assoc()): ?>
                            <!-- Passes the ID, your article-read.php script will auto-redirect to the pretty /news/slug URL -->
                            <a href="article-read.php?id=<?php echo $b['id']; ?>" class="flex items-start gap-4 group bg-white dark:bg-[#111318] p-2 rounded-xl hover:bg-gray-50 transition border border-transparent hover:border-gray-100 dark:hover:border-gray-800">
                                <img src="<?php echo str_replace("../", "", $b['image']); ?>" class="w-14 h-14 rounded-lg object-cover flex-shrink-0 shadow-sm border border-gray-100 dark:border-gray-800">
                                <div>
                                    <h4 class="text-xs font-bold text-gray-800 dark:text-gray-200 group-hover:text-green-600 transition line-clamp-2 leading-snug"><?php echo htmlspecialchars($b['title']); ?></h4>
                                    <p class="text-[10px] text-gray-400 font-medium mt-1.5 uppercase tracking-wider flex items-center gap-1">
                                        <ion-icon name="calendar-outline"></ion-icon> <?php echo date("M d, Y", strtotime($b['created_at'])); ?> • 5 min read
                                    </p>
                                </div>
                            </a>
                            <?php endwhile; else: ?>
                                <p class="text-xs text-gray-500">No blog posts available.</p>
                            <?php endif; ?>
                        </div>
                        <div class="mt-6 pt-4 border-t border-gray-100 dark:border-gray-800">
                            <a href="articles.php" class="text-xs font-bold text-green-600 hover:underline flex items-center gap-1 w-fit">
                                View all posts <ion-icon name="arrow-forward"></ion-icon>
                            </a>
                        </div>
                    </div>

                   <!-- COLUMN 3: OPPORTUNITIES -->
                    <div class="card-panel p-6 md:p-8 flex flex-col h-full relative overflow-hidden bg-gradient-to-br from-white to-green-50/30 dark:from-[#111318] dark:to-green-900/10">
                        
                        <!-- FIXED TROPHY DESIGN: Scaled up, upright, solid, and added mockup confetti -->
                        <div class="absolute right-6 bottom-10 w-40 h-40 bg-green-500/30 blur-3xl pointer-events-none rounded-full z-0"></div>
                        
                        <!-- Floating Confetti/Sparkles -->
                        <div class="absolute right-36 bottom-36 w-2.5 h-2.5 bg-yellow-400 rounded-sm transform rotate-45 pointer-events-none z-0 animate-pulse"></div>
                        <div class="absolute right-10 bottom-44 w-2 h-2 bg-blue-400 rounded-sm transform rotate-12 pointer-events-none z-0 animate-pulse delay-75"></div>
                        <div class="absolute right-44 bottom-14 w-2.5 h-2.5 bg-pink-400 rounded-sm transform rotate-45 pointer-events-none z-0 animate-pulse delay-150"></div>
                        <div class="absolute right-4 bottom-24 w-1.5 h-1.5 bg-yellow-300 rounded-sm transform rotate-45 pointer-events-none z-0 animate-pulse"></div>

                        <!-- Main Trophy Icon -->
                        <ion-icon name="trophy" class="absolute right-2 bottom-6 text-[160px] text-green-500 pointer-events-none z-0" style="filter: drop-shadow(0 15px 25px rgba(34,197,94,0.4));"></ion-icon>
                        <h3 class="font-bold text-gray-900 text-sm mb-6 flex items-center gap-2 relative z-10">
                            <ion-icon name="briefcase" class="text-purple-600 text-lg"></ion-icon> Opportunities for You
                        </h3>
                        <p class="text-[11px] text-gray-500 -mt-4 mb-5 relative z-10">Discover jobs, internships, grants and events.</p>
                        
                        <div class="space-y-4 flex-1 relative z-10">
                            
                            <!-- Jobs in Nigeria -->
                            <a href="career.php?loc=nigeria" class="flex items-center justify-between group">
                                <div class="flex items-center gap-3">
                                    <ion-icon name="location-outline" class="text-gray-400 group-hover:text-purple-600 text-lg transition"></ion-icon>
                                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300 group-hover:text-purple-600 transition">Jobs in Nigeria</span>
                                </div>
                                <span class="text-[10px] font-bold text-gray-500 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 px-2 py-0.5 rounded shadow-sm">
                                    <?php echo $count_nigeria; ?>
                                </span>
                            </a>

                            <!-- Entry Level Jobs -->
                            <a href="career.php?level[]=Entry+Level" class="flex items-center justify-between group">
                                <div class="flex items-center gap-3">
                                    <ion-icon name="rocket-outline" class="text-gray-400 group-hover:text-purple-600 text-lg transition"></ion-icon>
                                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300 group-hover:text-purple-600 transition">Entry Level Jobs</span>
                                </div>
                                <span class="text-[10px] font-bold text-gray-500 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 px-2 py-0.5 rounded shadow-sm">
                                    <?php echo $count_entry; ?>
                                </span>
                            </a>

                            <!-- Internships -->
                            <a href="career.php?type[]=Internship" class="flex items-center justify-between group">
                                <div class="flex items-center gap-3">
                                    <ion-icon name="briefcase-outline" class="text-gray-400 group-hover:text-purple-600 text-lg transition"></ion-icon>
                                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300 group-hover:text-purple-600 transition">Internships</span>
                                </div>
                                <span class="text-[10px] font-bold text-gray-500 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 px-2 py-0.5 rounded shadow-sm">
                                    <?php echo $count_internships; ?>
                                </span>
                            </a>

                            <!-- Remote Jobs -->
                            <a href="career.php?loc=Remote" class="flex items-center justify-between group">
                                <div class="flex items-center gap-3">
                                    <ion-icon name="laptop-outline" class="text-gray-400 group-hover:text-purple-600 text-lg transition"></ion-icon>
                                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300 group-hover:text-purple-600 transition">Remote Jobs</span>
                                </div>
                                <span class="text-[10px] font-bold text-gray-500 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 px-2 py-0.5 rounded shadow-sm">
                                    <?php echo $count_remote; ?>
                                </span>
                            </a>

                            <!-- Webinars -->
                            <a href="events.php" class="flex items-center justify-between group">
                                <div class="flex items-center gap-3">
                                    <ion-icon name="calendar-outline" class="text-gray-400 group-hover:text-purple-600 text-lg transition"></ion-icon>
                                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300 group-hover:text-purple-600 transition">Webinars & Events</span>
                                </div>
                                <ion-icon name="chevron-forward" class="text-gray-300 group-hover:text-purple-500 transition"></ion-icon>
                            </a>
                        </div>
                        
                        <!-- FIXED: Removed the solid background block so the trophy shows through! -->
                        <div class="mt-6 pt-4 border-t border-gray-100 dark:border-gray-800 relative z-10">
                            <a href="career.php" class="text-xs font-bold text-purple-600 hover:underline flex items-center gap-1 w-fit">
                                Explore all opportunities <ion-icon name="arrow-forward"></ion-icon>
                            </a>
                        </div>
                    </div>
</div>
                
                <!-- END OF TAB 1: PATH OVERVIEW -->
                </li>

                <!-- TAB 2: ALL COURSES GRID -->
                <li>
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 mb-10">
                        <?php 
                        $can_unlock_next_grid = true;
                        foreach($path_courses as $c): 
                            $is_locked = !$can_unlock_next_grid;
                            $is_done = $c['is_completed'];
                            $is_curr = ($current_course && $current_course['course_id'] == $c['course_id']);
                            
                            $course_prog = ($c['total_lessons'] > 0) ? round(($c['completed_lessons'] / $c['total_lessons']) * 100) : 0;
                            
                            // Visual States
                            $border_color = $is_curr ? 'border-blue-500' : 'border-gray-100 dark:border-gray-800';
                            $opacity = $is_locked ? 'opacity-60 grayscale-[40%]' : '';
                        ?>
                        <div class="card-panel p-5 flex flex-col h-full border-t-4 <?php echo $border_color; ?> <?php echo $opacity; ?> group transition hover:-translate-y-1 hover:shadow-lg">
                            
                            <!-- Thumbnail with Overlays -->
                            <div class="relative rounded-xl overflow-hidden mb-4 aspect-video bg-gray-100 dark:bg-gray-800 border border-gray-100 dark:border-gray-800">
                                <img src="<?php echo str_replace('../', '', $c['thumbnail']); ?>" class="w-full h-full object-cover">
                                <?php if($is_done): ?>
                                    <div class="absolute top-2 right-2 bg-green-500 text-white text-[10px] font-bold px-2.5 py-1 rounded shadow-sm flex items-center gap-1"><ion-icon name="checkmark-done"></ion-icon> Completed</div>
                                <?php elseif($is_locked): ?>
                                    <div class="absolute inset-0 bg-gray-900/50 flex items-center justify-center backdrop-blur-[2px]">
                                        <div class="bg-white/20 text-white p-3 rounded-full backdrop-blur-md shadow-lg"><ion-icon name="lock-closed" class="text-xl"></ion-icon></div>
                                    </div>
                                <?php endif; ?>
                            </div>
                            
                            <!-- Course Info -->
                            <div class="flex-1 flex flex-col">
                                <h4 class="font-bold text-gray-900 text-sm mb-2 line-clamp-2 leading-snug"><?php echo htmlspecialchars($c['title']); ?></h4>
                                <p class="text-[11px] text-gray-500 mb-5 line-clamp-2 leading-relaxed"><?php echo htmlspecialchars(strip_tags($c['short_description'])); ?></p>
                                
                                <div class="mt-auto pt-4 border-t border-gray-100 dark:border-gray-800">
                                    <div class="flex justify-between items-center text-[10px] font-bold text-gray-500 mb-2">
                                        <span><?php echo $c['completed_lessons']; ?> / <?php echo $c['total_lessons']; ?> Lessons</span>
                                        <span class="<?php echo $is_done ? 'text-green-500' : 'text-blue-600 dark:text-blue-400'; ?>"><?php echo $course_prog; ?>%</span>
                                    </div>
                                    <div class="h-1.5 w-full bg-gray-100 dark:bg-gray-800 rounded-full overflow-hidden mb-5">
                                        <div class="h-full <?php echo $is_done ? 'bg-green-500' : 'bg-blue-600'; ?> rounded-full" style="width: <?php echo $course_prog; ?>%"></div>
                                    </div>
                                    
                                    <!-- Dynamic Buttons -->
                                    <?php if($is_done): ?>
                                        <a href="course-watch.php?id=<?php echo $c['course_id']; ?>&path_id=<?php echo $path_id; ?>" class="block w-full text-center bg-gray-50 dark:bg-gray-800 text-gray-700 dark:text-gray-300 py-2.5 rounded-lg font-bold text-xs hover:bg-gray-200 dark:hover:bg-gray-700 transition">Review Course</a>
                                    <?php elseif($is_curr): ?>
                                        <a href="course-watch.php?id=<?php echo $c['course_id']; ?>&path_id=<?php echo $path_id; ?>" class="block w-full text-center bg-blue-600 text-white py-2.5 rounded-lg font-bold text-xs shadow-md shadow-blue-500/20 hover:bg-blue-700 transition">Resume Learning</a>
                                    <?php else: ?>
                                        <button disabled class="w-full text-center bg-gray-50 dark:bg-gray-800/50 text-gray-400 py-2.5 rounded-lg font-bold text-xs cursor-not-allowed border border-gray-200 dark:border-gray-700"><ion-icon name="lock-closed" class="mr-1"></ion-icon> Locked</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php 
                            if(!$is_done) $can_unlock_next_grid = false;
                        endforeach; 
                        ?>
                    </div>
                </li>

                <!-- TAB 3: RESOURCES GRID -->
                <li>
                    <?php 
                    // Fetch Resources specifically for this tab
                    $tab_resources_sql = "SELECT id, title, category, thumbnail, price FROM books WHERE status = 'Active' ORDER BY created_at DESC LIMIT 12";
                    $tab_resources = $conn->query($tab_resources_sql);
                    ?>
                    
                    <div class="flex justify-between items-center mb-6">
                        <h3 class="font-bold text-gray-900 text-sm">Recommended Resources</h3>
                        <a href="books.php" class="text-xs font-bold text-blue-600 hover:underline">Browse Library &rarr;</a>
                    </div>

                    <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-6 mb-10">
                        <?php if($tab_resources && $tab_resources->num_rows > 0): ?>
                            <?php while($r = $tab_resources->fetch_assoc()): 
                                $r_img = !empty($r['thumbnail']) ? str_replace("../", "", $r['thumbnail']) : "assets/images/book/book1.jpg";
                                $is_free = (floatval($r['price']) <= 0);
                            ?>
                            <div class="card-panel p-4 flex flex-col h-full group transition hover:-translate-y-1 hover:shadow-lg">
                                
                                <!-- Book Cover with Hover Effect -->
                                <div class="relative rounded-lg overflow-hidden mb-4 aspect-[3/4] bg-gray-100 dark:bg-gray-800 border border-gray-100 dark:border-gray-800 shadow-sm">
                                    <img src="<?php echo htmlspecialchars($r_img); ?>" class="w-full h-full object-cover group-hover:scale-105 transition duration-500">
                                    
                                    <!-- Price Badge -->
                                    <div class="absolute top-2 right-2 px-2.5 py-1 rounded text-[9px] font-black shadow-sm tracking-wider uppercase <?php echo $is_free ? 'bg-green-500 text-white' : 'bg-gray-900 text-white dark:bg-gray-100 dark:text-gray-900'; ?>">
                                        <?php echo $is_free ? 'FREE' : '$' . number_format($r['price'], 2); ?>
                                    </div>
                                </div>
                                
                                <div class="flex-1 flex flex-col">
                                    <div class="text-[9px] font-black text-blue-500 uppercase tracking-widest mb-1.5 truncate"><?php echo htmlspecialchars($r['category'] ?? 'Resource'); ?></div>
                                    <h4 class="font-bold text-gray-900 text-sm mb-3 line-clamp-2 leading-snug group-hover:text-blue-600 transition"><?php echo htmlspecialchars($r['title']); ?></h4>
                                    
                                    <div class="mt-auto pt-4 border-t border-gray-100 dark:border-gray-800">
                                        <a href="book-details.php?id=<?php echo $r['id']; ?>" class="block w-full text-center bg-blue-50 hover:bg-blue-600 text-blue-600 hover:text-white dark:bg-blue-900/20 dark:hover:bg-blue-600 dark:text-blue-400 dark:hover:text-white py-2.5 rounded-lg font-bold text-xs transition">
                                            View Resource
                                        </a>
                                    </div>
                                </div>
                            </div>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="col-span-full py-16 text-center bg-gray-50 dark:bg-gray-800/50 rounded-2xl border-2 border-dashed border-gray-200 dark:border-gray-700">
                                <ion-icon name="library-outline" class="text-5xl text-gray-300 dark:text-gray-600 mb-3"></ion-icon>
                                <h4 class="font-bold text-gray-900 mb-1">No Resources Found</h4>
                                <p class="text-xs text-gray-500">Check back later for books, templates, and guides.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </li>

                </ul> <!-- CLOSES THE ENTIRE UIKIT SWITCHER -->

            </div>
            
            <!-- 2. Footer Content -->
            <?php include 'includes/footer_content.php'; ?>
        </div>

        
        
    </div>

    <!-- 4. Footer Scripts -->
    <?php include 'includes/footer.php'; ?>
    
    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>