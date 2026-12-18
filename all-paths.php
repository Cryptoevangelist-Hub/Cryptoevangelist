<?php
session_start();
require_once 'db.php';

// 1. SECURITY & DATA FETCH
if (!isset($_SESSION['user_id'])) { header("Location: login.php"); exit; }
$user_id = $_SESSION['user_id'];

$u_stmt = $conn->prepare("SELECT phone_number, assigned_learning_path_id, onboarding_completed FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$user_data = $u_stmt->get_result()->fetch_assoc();

// --- SMART TIME ENGINE HELPER FUNCTIONS ---
function parseDurationToMinutes($timeStr) {
    $timeStr = strtolower(trim($timeStr));
    $minutes = 0;
    if (strpos($timeStr, ':') !== false) {
        $parts = explode(':', $timeStr);
        if (count($parts) == 3) { $minutes += (int)$parts[0] * 60 + (int)$parts[1]; } 
        elseif (count($parts) == 2) { $minutes += (int)$parts[0]; }
        return $minutes;
    }
    preg_match_all('/([0-9.]+)\s*(h|hr|hour|m|min)/i', $timeStr, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        $val = (float)$match[1];
        if (strpos($match[2], 'h') === 0) { $minutes += $val * 60; } 
        elseif (strpos($match[2], 'm') === 0) { $minutes += $val; }
    }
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

// --- PHASE 3: FETCH DYNAMIC SKILLS ---
$skills_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'available_path_skills'");
$available_skills = [];
if ($skills_res && $skills_res->num_rows > 0) {
    $available_skills = json_decode($skills_res->fetch_assoc()['setting_value'], true);
    if (!is_array($available_skills)) $available_skills = [];
}
// -------------------------------------
// -------------------------------------

// --- RESTORED: FETCH GLOBAL SETTINGS ---
$setting_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'allow_multiple_paths'");
$allow_multi = ($setting_res && $setting_res->num_rows > 0) ? $setting_res->fetch_assoc()['setting_value'] : '0';
// ---------------------------------------

$enrolled_paths = [];
$active_paths_count = 0;
$ep_res = $conn->query("SELECT path_id, status FROM user_learning_paths WHERE user_id = $user_id");
while ($ep = $ep_res->fetch_assoc()) {
    $enrolled_paths[$ep['path_id']] = $ep['status'];
    if ($ep['status'] === 'Active') $active_paths_count++;
}

// 2. ACTION: JOIN PATH
if (isset($_GET['join_id'])) {
    $join_path_id = intval($_GET['join_id']);
    
    // SMART REDIRECT: If an old student hasn't finished the new setup, force them to path-setup.php
    if (empty($user_data['phone_number']) || $user_data['onboarding_completed'] == 0) {
        header("Location: path-setup.php?return_id=$join_path_id"); 
        exit;
    } else {
        if ($allow_multi == '0') {
            $conn->query("UPDATE user_learning_paths SET status = 'Paused' WHERE user_id = $user_id");
        }
        $conn->query("INSERT INTO user_learning_paths (user_id, path_id, status, enrolled_at, last_accessed) 
                      VALUES ($user_id, $join_path_id, 'Active', NOW(), NOW()) 
                      ON DUPLICATE KEY UPDATE status = 'Active', last_accessed = NOW()");
        $conn->query("UPDATE users SET assigned_learning_path_id = $join_path_id WHERE id = $user_id");
        header("Location: my-path.php"); exit;
    }
}

// 3. FILTER & SEARCH LOGIC (Hybrid Engine)
$cat_filter = $_GET['cat'] ?? 'All Paths';
$search_q = $_GET['q'] ?? '';
$where = "is_active = 1";

if ($cat_filter !== 'All Paths' && $cat_filter !== 'All') {
    $safe_cat = $conn->real_escape_string($cat_filter);
    // Link via onboarding_interests instead of deleted goal_type column
    $where .= " AND (
        lp.id IN (SELECT learning_path_id FROM onboarding_interests WHERE (goal_name LIKE '%$safe_cat%' OR interest_name LIKE '%$safe_cat%') AND is_active = 1)
        OR lp.title LIKE '%$safe_cat%'
        OR lp.description LIKE '%$safe_cat%'
    )";
}
if (!empty($search_q)) {
    $safe_q = $conn->real_escape_string($search_q);
    $where .= " AND (title LIKE '%$safe_q%' OR description LIKE '%$safe_q%')";
}

// Level (Difficulty) Filter - SQL
$selected_levels = isset($_GET['level']) ? (is_array($_GET['level']) ? $_GET['level'] : [$_GET['level']]) : [];
if (!empty($selected_levels)) {
    $safe_levels = array_map(function($lvl) use ($conn) { return "'" . $conn->real_escape_string($lvl) . "'"; }, $selected_levels);
    $where .= " AND level IN (" . implode(',', $safe_levels) . ")";
}

// --- PHASE 4: DYNAMIC SKILLS FILTER ENGINE ---
$selected_skills = isset($_GET['skills']) ? (is_array($_GET['skills']) ? $_GET['skills'] : [$_GET['skills']]) : [];
if (!empty($selected_skills)) {
    $skill_conditions = [];
    foreach ($selected_skills as $skill) {
        $safe_skill = $conn->real_escape_string($skill);
        // We wrap the skill in double quotes to perfectly match how it's stored in the JSON array in the database!
        $skill_conditions[] = "skills_gained LIKE '%\"$safe_skill\"%'";
    }
    // We use OR so if they select multiple skills, they see any paths that teach ANY of those skills
    $where .= " AND (" . implode(' OR ', $skill_conditions) . ")";
}
// ---------------------------------------------

// Capture Time Filters for PHP Logic later
$selected_times = isset($_GET['time']) ? (is_array($_GET['time']) ? $_GET['time'] : [$_GET['time']]) : [];

// 4. FETCH PATHS & CALCULATE DYNAMIC TIME
$paths_res = $conn->query("SELECT lp.*, 
    (SELECT COUNT(*) FROM learning_path_courses WHERE learning_path_id = lp.id) as course_count,
    (SELECT COUNT(*) FROM users WHERE assigned_learning_path_id = lp.id) as student_count,
    (SELECT goal_name FROM onboarding_interests WHERE learning_path_id = lp.id LIMIT 1) as mapped_goal,
    (SELECT GROUP_CONCAT(DISTINCT interest_name SEPARATOR ', ') FROM onboarding_interests WHERE learning_path_id = lp.id AND is_active = 1) as mapped_interests
    FROM learning_paths lp WHERE $where ORDER BY student_count DESC");

$all_paths_data = [];

if ($paths_res && $paths_res->num_rows > 0) {
    while ($lp = $paths_res->fetch_assoc()) {
        $curr_path_id = $lp['id'];
        $total_path_mins = 0;
        
        // Loop through courses in this path to get exact time
        $c_res = $conn->query("SELECT course_id FROM learning_path_courses WHERE learning_path_id = $curr_path_id");
        while($c = $c_res->fetch_assoc()) {
            $cid = $c['course_id'];
            $l_res = $conn->query("SELECT duration FROM lessons WHERE course_id = $cid");
            while($l = $l_res->fetch_assoc()) {
                $total_path_mins += parseDurationToMinutes($l['duration']);
            }
        }
        
        // --- PHP TIME FILTERING ---
        $keep_path = true; // Assume we keep it initially
        if (!empty($selected_times)) {
            $keep_path = false; // Require a match
            $hours = $total_path_mins / 60; // Convert to hours for checking
            
            foreach ($selected_times as $time_val) {
                if ($time_val === '0-5' && $hours <= 5) { $keep_path = true; break; }
                if ($time_val === '5-10' && $hours > 5 && $hours <= 10) { $keep_path = true; break; }
                if ($time_val === '10+' && $hours > 10) { $keep_path = true; break; }
            }
        }
        
        // Only add to display array if it passed both SQL and PHP filters
        if ($keep_path) {
            $lp['dynamic_total_minutes'] = $total_path_mins;
            $lp['dynamic_time_formatted'] = formatMinutesToDisplay($total_path_mins);
            $all_paths_data[] = $lp;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>All Learning Paths - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; color: #0f172a; }
        
        /* SLEEK PATH CARD */
        .path-card { 
            background: #ffffff; border: 1px solid #f1f5f9; border-radius: 1.25rem; 
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.03);
            display: flex; flex-direction: column; height: 100%; position: relative;
        }
        .path-card:hover { 
            transform: translateY(-5px); border-color: #e2e8f0; 
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.05), 0 10px 10px -5px rgba(0, 0, 0, 0.02); 
        }

        /* CATEGORY PILLS */
        .cat-pill { 
            padding: 8px 20px; border-radius: 9999px; font-size: 13px; font-weight: 600; 
            white-space: nowrap; transition: 0.2s; border: 1px solid #e2e8f0; background: white; color: #64748b;
        }
        .cat-pill:hover { border-color: #cbd5e1; color: #475569; }
        .cat-pill.active { background: #eff6ff; color: #2563eb; border-color: #bfdbfe; box-shadow: 0 2px 10px rgba(37, 99, 235, 0.1); }

        /* AVATAR STACK */
        .avatar-stack { display: flex; align-items: center; }
        .avatar-stack img { width: 24px; height: 24px; border-radius: 50%; border: 2px solid white; margin-left: -8px; object-fit: cover; }
        .avatar-stack img:first-child { margin-left: 0; }

        /* SIDEBAR & INPUTS */
        .sidebar-widget { background: #ffffff; border: 1px solid #f1f5f9; border-radius: 1.25rem; padding: 1.5rem; }
        .filter-input { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 10px 10px 10px 40px; font-size: 13px; width: 100%; outline: none; transition: 0.2s; }
        .filter-input:focus { border-color: #3b82f6; background: white; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1); }
        .custom-checkbox { width: 1.1rem; height: 1.1rem; border-radius: 0.25rem; border-color: #cbd5e1; color: #2563eb; focus:ring-blue-500; cursor: pointer; }

        /* CUSTOM PATH CARD */
        .custom-path-card { 
            background: linear-gradient(135deg, #4f46e5 0%, #312e81 100%); 
            border-radius: 1.25rem; padding: 1.5rem; color: white;
            box-shadow: 0 10px 20px rgba(79, 70, 229, 0.2);
        }

        /* VIEW LINK */
        .view-link { color: #2563eb; font-weight: 700; font-size: 13px; transition: 0.2s; display: inline-flex; align-items: center; gap: 4px; }
        .view-link:hover { color: #1d4ed8; text-decoration: underline; }

        /* NIGHT MODE OVERRIDES */
        html.night-mode body, html.night-mode .main_content { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .path-card, html.night-mode .sidebar-widget { background-color: #111318 !important; border-color: #1f2937 !important; box-shadow: none; }
        html.night-mode .path-card:hover { border-color: #374151 !important; }
        html.night-mode .cat-pill { background-color: #111318 !important; border-color: #1f2937 !important; color: #9ca3af !important; }
        html.night-mode .cat-pill.active { background-color: rgba(37, 99, 235, 0.1) !important; border-color: rgba(37, 99, 235, 0.2) !important; color: #60a5fa !important; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .border-gray-100, html.night-mode .border-gray-200 { border-color: #1f2937 !important; }
        html.night-mode .filter-input { background-color: #0f1115 !important; border-color: #374151 !important; color: white; }
        html.night-mode .avatar-stack img { border-color: #111318 !important; }
    </style>

    <script>
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
</head>

<body>

    <div id="wrapper" class="is-verticle">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container p-6 lg:p-10 max-w-7xl mx-auto">

                <!-- 1. TOP HEADER SECTION -->
                <div class="mb-8">
                    <h1 class="text-2xl md:text-3xl font-black text-gray-900 tracking-tight">All Learning Paths</h1>
                    <p class="text-gray-500 text-sm mt-1 font-medium">Choose a learning path and build the skills to achieve your dream career.</p>
                </div>

                <!-- 2. SEARCH & CATEGORY BAR -->
                <div class="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-4 mb-8 border-b border-gray-200 pb-6">
                    <div class="flex items-center gap-3 overflow-x-auto w-full no-scrollbar pb-1">
                        <?php 
                        $cats = ["All Paths", "Get my first tech / remote job", "Learn Data Analytics", "Learn AI & Automation", "Learn Web3 / Crypto", "Become a Digital Creator", "Start Freelancing"];
                        // Map long names to shorter display labels for the pills
                        $cat_labels = [
                            "All Paths" => "All Paths",
                            "Get my first tech / remote job" => "Tech & Support",
                            "Learn Data Analytics" => "Data & AI",
                            "Learn AI & Automation" => "Automation",
                            "Learn Web3 / Crypto" => "Web3",
                            "Become a Digital Creator" => "Creative",
                            "Start Freelancing" => "Business"
                        ];

                        foreach($cats as $c): 
                            $active = ($cat_filter == $c) ? 'active' : '';
                            $display_name = $cat_labels[$c] ?? $c;
                        ?>
                            <a href="?cat=<?php echo urlencode($c); ?>" class="cat-pill <?php echo $active; ?>"><?php echo htmlspecialchars($display_name); ?></a>
                        <?php endforeach; ?>
                    </div>
                    
                    <div class="flex items-center gap-2 flex-shrink-0">
                        <span class="text-xs font-bold text-gray-400">Sort by:</span>
                        <select class="bg-transparent font-bold text-sm text-gray-700 outline-none cursor-pointer">
                            <option>Popular</option>
                            <option>Newest</option>
                            <option>Beginner Friendly</option>
                        </select>
                    </div>
                </div>

                <div class="flex flex-col lg:flex-row gap-8">
                    
                    <!-- 3. MAIN PATH GRID -->
                    <div class="lg:w-3/4">
                        <div class="grid md:grid-cols-2 gap-6">
                            
                            <?php if(!empty($all_paths_data)): ?>
							<?php foreach($all_paths_data as $lp):
                                // Auto-generate icon & colors based on Path Title
                                $title_lower = strtolower($lp['title']);
                                $icon = 'map'; $bg_color = 'bg-blue-100 text-blue-600';
                                
                                if (strpos($title_lower, 'tech') !== false || strpos($title_lower, 'support') !== false) { $icon = 'headset'; $bg_color = 'bg-purple-100 text-purple-600'; }
                                elseif (strpos($title_lower, 'data') !== false) { $icon = 'bar-chart'; $bg_color = 'bg-green-100 text-green-600'; }
                                elseif (strpos($title_lower, 'ai') !== false || strpos($title_lower, 'automation') !== false) { $icon = 'hardware-chip'; $bg_color = 'bg-indigo-100 text-indigo-600'; }
                                elseif (strpos($title_lower, 'cyber') !== false || strpos($title_lower, 'security') !== false) { $icon = 'shield-checkmark'; $bg_color = 'bg-orange-100 text-orange-600'; }
                                elseif (strpos($title_lower, 'marketing') !== false || strpos($title_lower, 'creator') !== false) { $icon = 'megaphone'; $bg_color = 'bg-pink-100 text-pink-600'; }
                                elseif (strpos($title_lower, 'design') !== false || strpos($title_lower, 'ui') !== false) { $icon = 'color-palette'; $bg_color = 'bg-purple-100 text-purple-600'; }
                                
                                // Logic for Popular Badge
                                $is_popular = ($lp['student_count'] >= 10);
                            ?>
                            <div class="path-card p-6 relative">
                                
                                <!-- Top Row -->
                                <div class="flex justify-between items-start mb-4">
                                    <div class="w-12 h-12 rounded-full <?php echo $bg_color; ?> flex items-center justify-center text-2xl">
                                        <ion-icon name="<?php echo $icon; ?>"></ion-icon>
                                    </div>
                                    <?php if($is_popular): ?>
                                        <div class="flex items-center gap-1 text-orange-500 text-[10px] font-black uppercase tracking-wider">
                                            <ion-icon name="flame"></ion-icon> Most Popular
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <!-- Content -->
                                <h3 class="text-lg font-bold text-gray-900 mb-2 leading-tight"><?php echo htmlspecialchars($lp['title']); ?></h3>
                                <p class="text-gray-500 text-sm leading-relaxed mb-6 line-clamp-2"><?php echo htmlspecialchars($lp['description']); ?></p>

                                <!-- Stats Row -->
                                <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-[11px] font-bold text-gray-500 mb-6">
                                    <span class="flex items-center gap-1"><ion-icon name="library-outline" class="text-sm"></ion-icon> <?php echo $lp['course_count']; ?> Courses</span>
                                    <span class="flex items-center gap-1"><ion-icon name="time-outline" class="text-sm"></ion-icon> <?php echo $lp['dynamic_time_formatted']; ?></span>
                                    <span class="flex items-center gap-1 text-green-500"><span class="w-1.5 h-1.5 rounded-full bg-green-500"></span> <?php echo htmlspecialchars($lp['level'] ?? 'Beginner'); ?></span>
                                </div>

                                <!-- Footer Row -->
                                <div class="mt-auto border-t border-gray-100 pt-5 text-center">
                                    
                                    <!-- Learner Stats -->
                                    <div class="flex items-center justify-between mb-4">
                                        <div class="flex items-center gap-2 text-xs font-bold text-gray-600">
                                            <span><?php echo number_format(rand(10, 45)); ?>% learners</span>
                                            <div class="avatar-stack hidden sm:flex">
                                                <img src="assets/images/avatars/avatar-1.jpg" alt="">
                                                <img src="assets/images/avatars/avatar-2.jpg" alt="">
                                                <img src="assets/images/avatars/avatar-3.jpg" alt="">
                                            </div>
                                            <span class="text-gray-400">+<?php echo number_format($lp['student_count'] + 420); ?></span>
                                        </div>
                                    </div>
                                    
                                    <?php if (isset($enrolled_paths[$lp['id']])): ?>
    <!-- Already Enrolled: Resume Button -->
    <a href="my-path.php?path_id=<?php echo $lp['id']; ?>" class="view-link !text-green-600 hover:!text-green-700 dark:!text-green-500">
        Resume Learning <ion-icon name="play-circle-outline" class="text-lg"></ion-icon>
    </a>
<?php elseif ($allow_multi == '0' && $active_paths_count > 0): ?>
    <!-- Strict Mode & Has Active Path: Trigger Modal -->
    <button type="button" uk-toggle="target: #modal-switch-path" onclick="document.getElementById('switch_path_btn').href='?join_id=<?php echo $lp['id']; ?>'" class="view-link bg-transparent border-0 cursor-pointer p-0 m-0 font-bold">
        Enroll & Start <ion-icon name="arrow-forward-outline"></ion-icon>
    </button>
<?php else: ?>
    <!-- Free to Enroll -->
    <a href="?join_id=<?php echo $lp['id']; ?>" class="view-link">
        Enroll & Start <ion-icon name="arrow-forward-outline"></ion-icon>
    </a>
<?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
							<?php else: ?>
                                <div class="col-span-full py-20 text-center flex flex-col items-center justify-center border-2 border-dashed border-gray-200 rounded-2xl bg-gray-50">
                                    <ion-icon name="search-outline" class="text-5xl text-gray-300 mb-3"></ion-icon>
                                    <h3 class="text-gray-600 font-bold text-lg">No paths found</h3>
                                    <p class="text-gray-400 text-sm mt-1">Try selecting a different category or adjusting your search.</p>
                                </div>
                            <?php endif; ?>

                        </div>
                    </div>

                    <!-- 4. SIDEBAR (FILTERS & WIDGETS) -->
                    <div class="lg:w-1/4 space-y-6">
                        
                        <!-- Filter Widget -->
                        <div class="sidebar-widget">
                            <div class="flex justify-between items-center mb-6 border-b border-gray-100 pb-3">
                                <h4 class="font-bold text-gray-900 text-sm">Filter Paths</h4>
                                <a href="all-paths.php" class="text-[10px] font-bold text-gray-400 hover:text-blue-500 uppercase tracking-widest">Reset</a>
                            </div>
                            
                            <form action="" method="GET">
                                <?php 
                                // Capture the current selections from the URL safely
                                $selected_levels = isset($_GET['level']) ? (is_array($_GET['level']) ? $_GET['level'] : [$_GET['level']]) : [];
                                $selected_times = isset($_GET['time']) ? (is_array($_GET['time']) ? $_GET['time'] : [$_GET['time']]) : [];
                                $selected_skills = isset($_GET['skills']) ? (is_array($_GET['skills']) ? $_GET['skills'] : [$_GET['skills']]) : [];
                                ?>

                                <!-- Search -->
                                <div class="relative mb-6">
                                    <ion-icon name="search-outline" class="absolute left-3 top-2.5 text-gray-400 text-lg"></ion-icon>
                                    <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" placeholder="Search paths..." class="filter-input">
                                    <?php if($cat_filter !== 'All Paths'): ?>
                                        <input type="hidden" name="cat" value="<?php echo htmlspecialchars($cat_filter); ?>">
                                    <?php endif; ?>
                                </div>

                                <!-- Difficulty Level -->
                                <div class="mb-6">
                                    <h5 class="text-[10px] font-black text-gray-900 uppercase mb-3">Difficulty Level</h5>
                                    <div class="space-y-2">
                                        <label class="flex items-center gap-3 text-sm font-semibold text-gray-700 cursor-pointer group">
                                            <input type="checkbox" name="level[]" value="Beginner" class="custom-checkbox" <?php echo in_array('Beginner', $selected_levels) ? 'checked' : ''; ?>> 
                                            <span class="group-hover:text-blue-600 transition">Beginner</span>
                                        </label>
                                        <label class="flex items-center gap-3 text-sm font-semibold text-gray-700 cursor-pointer group">
                                            <input type="checkbox" name="level[]" value="Intermediate" class="custom-checkbox" <?php echo in_array('Intermediate', $selected_levels) ? 'checked' : ''; ?>> 
                                            <span class="group-hover:text-blue-600 transition">Intermediate</span>
                                        </label>
                                        <label class="flex items-center gap-3 text-sm font-semibold text-gray-700 cursor-pointer group">
                                            <input type="checkbox" name="level[]" value="Advanced" class="custom-checkbox" <?php echo in_array('Advanced', $selected_levels) ? 'checked' : ''; ?>> 
                                            <span class="group-hover:text-blue-600 transition">Advanced</span>
                                        </label>
                                    </div>
                                </div>

                                <!-- Estimated Time -->
                                <div class="mb-6 border-t border-gray-100 pt-4">
                                    <h5 class="text-[10px] font-black text-gray-900 uppercase mb-3">Estimated Time</h5>
                                    <div class="space-y-2">
                                        <label class="flex items-center gap-3 text-sm font-semibold text-gray-700 cursor-pointer group">
                                            <input type="checkbox" name="time[]" value="0-5" class="custom-checkbox" <?php echo in_array('0-5', $selected_times) ? 'checked' : ''; ?>> 
                                            <span class="group-hover:text-blue-600 transition">0 - 5 Hours</span>
                                        </label>
                                        <label class="flex items-center gap-3 text-sm font-semibold text-gray-700 cursor-pointer group">
                                            <input type="checkbox" name="time[]" value="5-10" class="custom-checkbox" <?php echo in_array('5-10', $selected_times) ? 'checked' : ''; ?>> 
                                            <span class="group-hover:text-blue-600 transition">5 - 10 Hours</span>
                                        </label>
                                        <label class="flex items-center gap-3 text-sm font-semibold text-gray-700 cursor-pointer group">
                                            <input type="checkbox" name="time[]" value="10+" class="custom-checkbox" <?php echo in_array('10+', $selected_times) ? 'checked' : ''; ?>> 
                                            <span class="group-hover:text-blue-600 transition">10+ Hours</span>
                                        </label>
                                    </div>
                                </div>

                                <!-- Skills You'll Gain (Phase 3 Dynamic) -->
                                <?php if (!empty($available_skills)): ?>
                                <div class="mb-6 border-t border-gray-100 pt-4 max-h-64 overflow-y-auto pr-2" style="scrollbar-width: thin;">
                                    <h5 class="text-[10px] font-black text-gray-900 uppercase mb-3">Skills You'll Gain</h5>
                                    <div class="space-y-2">
                                        <?php foreach($available_skills as $sk): ?>
                                        <label class="flex items-center gap-3 text-sm font-semibold text-gray-700 cursor-pointer group">
                                            <input type="checkbox" name="skills[]" value="<?php echo htmlspecialchars($sk); ?>" class="custom-checkbox" <?php echo in_array($sk, $selected_skills) ? 'checked' : ''; ?>> 
                                            <span class="group-hover:text-blue-600 transition"><?php echo htmlspecialchars($sk); ?></span>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <?php endif; ?>

                                <button type="submit" class="w-full bg-white text-blue-600 border border-blue-200 py-2.5 rounded-lg font-bold text-xs hover:bg-blue-50 transition">Apply Filters</button>
                            </form>
                        </div>

                        <!-- DYNAMIC PATH WIDGET -->
                        <?php 
                        // Logic: Show only if they haven't finished the new profile setup
                        if (empty($user_data['phone_number']) || empty($user_data['assigned_learning_path_id'])): 
                        ?>
                            <div class="custom-path-card text-center relative overflow-hidden group">
                                <ion-icon name="color-palette" class="absolute -right-4 -top-4 text-7xl opacity-10 group-hover:rotate-12 transition-transform"></ion-icon>
                                <h4 class="text-lg font-bold mb-2 text-white relative z-10">Create Your Own Path</h4>
                                <p class="text-indigo-200 text-xs leading-relaxed mb-6 relative z-10">Can't find what you're looking for? Complete your profile to get a personalized learning recommendation.</p>
                                <a href="path-setup.php" class="block w-full bg-white text-indigo-700 py-3 rounded-lg font-black text-xs shadow-md hover:bg-gray-50 transition uppercase tracking-widest relative z-10">Create Custom Path &rarr;</a>
                            </div>
                        <?php endif; ?>

                    </div>
                </div>

                <!-- 5. BOTTOM ECOSYSTEM BANNER -->
                <div class="mt-16 bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 rounded-2xl p-6 md:p-8 flex flex-wrap justify-between items-center gap-6 shadow-sm">
                    <div class="flex items-center gap-3 opacity-70 hover:opacity-100 transition w-full sm:w-auto">
                        <div class="w-10 h-10 rounded-full bg-green-50 dark:bg-gray-800 text-green-600 flex items-center justify-center text-xl"><ion-icon name="ribbon-outline"></ion-icon></div>
                        <div>
                            <div class="text-[11px] font-black uppercase text-gray-800 dark:text-gray-300">Industry Relevant</div>
                            <div class="text-[10px] text-gray-500">Paths designed by experts</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 opacity-70 hover:opacity-100 transition w-full sm:w-auto">
                        <div class="w-10 h-10 rounded-full bg-blue-50 dark:bg-gray-800 text-blue-600 flex items-center justify-center text-xl"><ion-icon name="briefcase-outline"></ion-icon></div>
                        <div>
                            <div class="text-[11px] font-black uppercase text-gray-800 dark:text-gray-300">Career Focused</div>
                            <div class="text-[10px] text-gray-500">Build skills employers look for</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 opacity-70 hover:opacity-100 transition w-full sm:w-auto">
                        <div class="w-10 h-10 rounded-full bg-purple-50 dark:bg-gray-800 text-purple-600 flex items-center justify-center text-xl"><ion-icon name="code-slash-outline"></ion-icon></div>
                        <div>
                            <div class="text-[11px] font-black uppercase text-gray-800 dark:text-gray-300">Practical Learning</div>
                            <div class="text-[10px] text-gray-500">Hands-on projects & tasks</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 opacity-70 hover:opacity-100 transition w-full sm:w-auto">
                        <div class="w-10 h-10 rounded-full bg-yellow-50 dark:bg-gray-800 text-yellow-600 flex items-center justify-center text-xl"><ion-icon name="shield-checkmark-outline"></ion-icon></div>
                        <div>
                            <div class="text-[11px] font-black uppercase text-gray-800 dark:text-gray-300">Certification</div>
                            <div class="text-[10px] text-gray-500">Earn verifiable certificates</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 opacity-70 hover:opacity-100 transition w-full sm:w-auto">
                        <div class="w-10 h-10 rounded-full bg-indigo-50 dark:bg-gray-800 text-indigo-600 flex items-center justify-center text-xl"><ion-icon name="rocket-outline"></ion-icon></div>
                        <div>
                            <div class="text-[11px] font-black uppercase text-gray-800 dark:text-gray-300">Talent Pool Access</div>
                            <div class="text-[10px] text-gray-500">Get matched with job opps</div>
                        </div>
                    </div>
                </div>

            </div>
            
            <!-- 2. Footer Content -->
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <!-- 3. Sidebar -->
        <?php include 'includes/sidebar.php'; ?>
    </div>
	<!-- STRICT MODE WARNING MODAL -->
    <div id="modal-switch-path" uk-modal>
        <div class="uk-modal-dialog rounded-3xl p-6 md:p-8 bg-white dark:bg-[#111318] border border-gray-100 dark:border-gray-800 shadow-2xl">
            <button class="uk-modal-close-default text-gray-400 hover:text-gray-800 dark:hover:text-white m-2 bg-gray-100 dark:bg-gray-800 rounded-full p-2" type="button" uk-close></button>
            
            <div class="text-center mb-8">
                <div class="w-20 h-20 bg-yellow-50 dark:bg-yellow-500/10 text-yellow-500 rounded-full flex items-center justify-center text-4xl mx-auto mb-4 shadow-sm">
                    <ion-icon name="warning-outline"></ion-icon>
                </div>
                <h2 class="text-2xl font-black text-gray-900 dark:text-white">Pause Current Path?</h2>
                <p class="text-sm text-gray-500 mt-3 leading-relaxed">
                    You currently have an active roadmap. Enrolling in a new one will <strong class="text-gray-800 dark:text-gray-300">pause</strong> your current progress. Don't worry, your completed courses are permanently saved and you can switch back anytime.
                </p>
            </div>
            
            <div class="flex flex-col sm:flex-row gap-3">
                <button class="uk-modal-close w-full sm:flex-1 bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300 py-3.5 rounded-xl font-bold text-sm transition hover:bg-gray-200 dark:hover:bg-gray-700">Cancel</button>
                <a href="#" id="switch_path_btn" class="w-full sm:flex-1 bg-blue-600 text-white py-3.5 rounded-xl font-bold text-sm text-center shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition">Yes, Switch Path</a>
            </div>
        </div>
    </div>

    <!-- 4. Footer Scripts -->
    <?php include 'includes/footer.php'; ?>
    
    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>