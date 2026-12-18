<?php
session_start();
require_once 'db.php';

// 1. Get Course ID
if (!isset($_GET['id'])) {
    header("Location: courses.php");
    exit;
}
$course_id = intval($_GET['id']);
$user_id = $_SESSION['user_id'] ?? 0; // 0 if guest

// 2. Fetch Course Details
$stmt = $conn->prepare("SELECT * FROM courses WHERE id = ?");
$stmt->bind_param("i", $course_id);
$stmt->execute();
$course = $stmt->get_result()->fetch_assoc();

if (!$course) die("Course not found.");

// 3. Check Enrollment Status
$is_enrolled = false;
if ($user_id > 0) {
    $check_enroll = $conn->query("SELECT id FROM enrollments WHERE user_id = $user_id AND course_id = $course_id");
    if ($check_enroll->num_rows > 0) {
        $is_enrolled = true;
    }
}
if ($user_id > 0) {
    $check_enroll = $conn->query("SELECT id FROM enrollments WHERE user_id = $user_id AND course_id = $course_id");
    if ($check_enroll->num_rows > 0) {
        $is_enrolled = true;
    }
}

// --- SMART PATH CONTEXT & GUIDANCE ---
$path_id = isset($_GET['path_id']) ? intval($_GET['path_id']) : 0;
$is_out_of_sync = false; // Is the user jumping ahead?
$roadmap_info = null;

if ($user_id > 0) {
    // 1. Auto-Detect Path Context if missing
    if ($path_id == 0) {
        $auto_path = $conn->query("SELECT assigned_learning_path_id FROM users WHERE id = $user_id AND assigned_learning_path_id > 0");
        if ($auto_path->num_rows > 0) { $path_id = $auto_path->fetch_assoc()['assigned_learning_path_id']; }
    }

    // 2. Check if this course is part of the assigned path
    if ($path_id > 0) {
        $path_check = $conn->query("SELECT * FROM learning_path_courses WHERE learning_path_id = $path_id AND course_id = $course_id");
        if ($path_check->num_rows > 0) {
            $roadmap_info = $path_check->fetch_assoc();
            
            // 3. Determine if they are jumping ahead (For UI warning only)
            $my_order = $roadmap_info['order_number'];
            $prev_incomplete = $conn->query("
                SELECT lpc.id FROM learning_path_courses lpc 
                WHERE lpc.learning_path_id = $path_id 
                AND lpc.order_number < $my_order 
                AND lpc.course_id NOT IN (SELECT course_id FROM certificates WHERE user_id = $user_id)
                LIMIT 1
            ");
            if ($prev_incomplete->num_rows > 0) {
                $is_out_of_sync = true;
            }
        }
    }
}

// --- NEW WISHLIST CHECK ---
$in_wishlist = false;
if ($user_id > 0) {
    $check_wish = $conn->query("SELECT id FROM wishlist WHERE user_id = $user_id AND course_id = $course_id");
    if ($check_wish->num_rows > 0) {
        $in_wishlist = true;
    }
}


// --- HANDLE REVIEW SUBMISSION ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_review'])) {
    if ($is_enrolled) {
        $rating = intval($_POST['rating']);
        $comment = trim($_POST['review_text']);
        
        if ($rating > 0 && !empty($comment)) {
            // Check if already reviewed
            $check_rev = $conn->query("SELECT id FROM reviews WHERE user_id = $user_id AND course_id = $course_id");
            
            if ($check_rev->num_rows == 0) {
                $stmt = $conn->prepare("INSERT INTO reviews (user_id, course_id, rating, comment, created_at) VALUES (?, ?, ?, ?, NOW())");
                $stmt->bind_param("iiis", $user_id, $course_id, $rating, $comment);
                $stmt->execute();
                
                // Optional: Update Notification for Instructor
                // ...
                
                // Refresh to show review
                header("Location: course-details.php?id=$course_id#reviews");
                exit;
            }
        }
    }
}


// 4. Fetch Dynamic Data
// A. MODULES & LESSONS (Hierarchical)
$modules = [];
$mod_sql = "SELECT * FROM course_modules WHERE course_id = $course_id ORDER BY sort_order ASC";
$mod_res = $conn->query($mod_sql);

if ($mod_res) {
    while($m = $mod_res->fetch_assoc()) {
        // Fetch lessons for this module
        $l_sql = "SELECT * FROM lessons WHERE module_id = " . $m['id'] . " ORDER BY sort_order ASC";
        $m['lessons'] = $conn->query($l_sql)->fetch_all(MYSQLI_ASSOC);
        $modules[] = $m;
    }
}

// Fetch Uncategorized Lessons (Legacy Support)
$legacy_lessons = $conn->query("SELECT * FROM lessons WHERE course_id = $course_id AND module_id = 0 ORDER BY sort_order ASC")->fetch_all(MYSQLI_ASSOC);
if (!empty($legacy_lessons)) {
    // Add a fake module for them
    $modules[] = [
        'title' => 'General / Introduction',
        'lessons' => $legacy_lessons
    ];
}

// B. FAQs
$faq_res = $conn->query("SELECT * FROM course_faqs WHERE course_id = $course_id");

// C. Announcements
$ann_res = $conn->query("SELECT a.*, u.username, u.avatar FROM course_announcements a JOIN users u ON a.user_id = u.id WHERE a.course_id = $course_id ORDER BY a.created_at DESC");

// D. Reviews
$rev_res = $conn->query("SELECT r.*, u.username, u.avatar FROM reviews r JOIN users u ON r.user_id = u.id WHERE r.course_id = $course_id ORDER BY r.created_at DESC");
$total_reviews = $rev_res->num_rows;

// Rating Calc
$avg_rating = 0;
if ($total_reviews > 0) {
    $avg_sql = $conn->query("SELECT AVG(rating) as avg FROM reviews WHERE course_id = $course_id");
    $avg_rating = round($avg_sql->fetch_assoc()['avg'], 1);
}

// Fetch Dynamic Currency & SEO Settings
$sys_res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('currency', 'currency_symbol', 'site_name')");
$sys_set = [];
if ($sys_res) {
    while ($sr = $sys_res->fetch_assoc()) {
        $sys_set[$sr['setting_key']] = $sr['setting_value'];
    }
}
$currency_code   = strtoupper($sys_set['currency'] ?? 'NGN');
$currency_symbol = $sys_set['currency_symbol'] ?? '₦';
$site_name_seo   = $sys_set['site_name'] ?? 'Crypto Evangelist Hub';

$course_price        = floatval($course['price'] ?? 0);
$course_orig_price   = floatval($course['original_price'] ?? 0);
$course_has_slash    = ($course_orig_price > $course_price && $course_orig_price > 0);
$course_discount_pct = $course_has_slash ? round((($course_orig_price - $course_price) / $course_orig_price) * 100) : 0;


// User Data for Header (if logged in)
$user_avatar = "assets/images/avatars/placeholder.png";
$username = "Guest";
if ($user_id > 0) {
    $u_res = $conn->query("SELECT username, avatar FROM users WHERE id = $user_id");
    if($u = $u_res->fetch_assoc()){
        $username = $u['username'];
        $user_avatar = !empty($u['avatar']) ? $u['avatar'] : $user_avatar;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <?php
        $protocol_seo  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $site_url      = $protocol_seo . '://' . ($_SERVER['HTTP_HOST'] ?? 'cryptoevangelist.ai');
        $canonical_url = $site_url . '/course-details?id=' . $course_id;
        $raw_seo_desc  = trim(strip_tags(html_entity_decode($course['meta_desc'] ?: ($course['short_description'] ?: $course['description']))));
        $seo_desc      = mb_substr(preg_replace('/\s+/', ' ', $raw_seo_desc), 0, 160);
        $seo_image     = $site_url . '/' . ltrim(str_replace('../', '', $course['thumbnail'] ?: 'assets/images/courses/img-1.jpg'), '/');
    ?>
    <title><?php echo htmlspecialchars($course['title']); ?> - <?php echo htmlspecialchars($site_name_seo); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="<?php echo htmlspecialchars($seo_desc); ?>">
    <?php if (!empty($course['meta_keywords'])): ?>
    <meta name="keywords" content="<?php echo htmlspecialchars($course['meta_keywords']); ?>">
    <?php endif; ?>
    <link rel="canonical" href="<?php echo htmlspecialchars($canonical_url); ?>">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?php echo htmlspecialchars($course['title']); ?>">
    <meta property="og:description" content="<?php echo htmlspecialchars($seo_desc); ?>">
    <meta property="og:image" content="<?php echo htmlspecialchars($seo_image); ?>">
    <meta property="og:url" content="<?php echo htmlspecialchars($canonical_url); ?>">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style> 
        /* Night Mode Fixes */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-600, html.night-mode .text-gray-500 { color: #9ca3af !important; }
        
        /* Sidebar Fixes */
        html.night-mode .sidebar, html.night-mode .sidebar_inner {
            background-color: #1f2937 !important; border-right: 1px solid #374151 !important;
        }
        html.night-mode .sidebar a { color: #9ca3af !important; }
        html.night-mode .sidebar a:hover { background-color: #374151 !important; color: #fff !important; }
        /* RESTORE TEXT FORMATTING FOR COURSE DESCRIPTION */
    .formatted-content h1, 
    .formatted-content h2, 
    .formatted-content h3 { 
        font-weight: 800; 
        margin-top: 1.5rem; 
        margin-bottom: 0.75rem; 
        color: #1f2937;
        font-size: 1.25rem;
    }
    .formatted-content p { 
        margin-bottom: 1rem; 
        line-height: 1.75; 
    }
    .formatted-content ul { 
        list-style-type: disc; 
        padding-left: 1.5rem; 
        margin-bottom: 1rem; 
    }
    .formatted-content ol { 
        list-style-type: decimal; 
        padding-left: 1.5rem; 
        margin-bottom: 1rem; 
    }
    .formatted-content li {
        margin-bottom: 0.5rem;
    }
    .formatted-content strong {
        font-weight: 700;
        color: #111827;
    }
	
</style>
    <style id="eva-enroll-offset"></style>
   <!-- GOOGLE SCHEMA & DURATION LOGIC -->
    <?php
    // --- 1. CALCULATE TOTAL DURATION (New Module Logic) ---
    $total_minutes = 0;
    
    // We assume $modules is already populated from the top PHP block
    if (!empty($modules)) {
        foreach ($modules as $mod) {
            foreach ($mod['lessons'] as $l) {
                $d_str = $l['duration']; // e.g. "10:30" or "5 min"
                
                // Logic: Parse different formats
                if (strpos($d_str, ':') !== false) {
                    // Handle "MM:SS" format
                    $parts = explode(':', $d_str);
                    $mins = intval($parts[0]);
                    $secs = isset($parts[1]) ? intval($parts[1]) : 0;
                    $total_minutes += $mins + ($secs / 60);
                } else {
                    // Handle text like "10 min"
                    $clean_num = preg_replace('/[^0-9]/', '', $d_str);
                    $total_minutes += intval($clean_num);
                }
            }
        }
    }
    
    // Convert to ISO 8601 (PT#H#M)
    $whole_minutes = (int) round($total_minutes);
    $iso_hours     = (int) floor($whole_minutes / 60);
    $iso_mins      = $whole_minutes % 60;
    $iso_duration  = "PT" . $iso_hours . "H" . $iso_mins . "M";

    // --- 2. PREPARE REVIEWS FOR SCHEMA ---
    $schema_reviews = [];
    if (isset($rev_res) && $rev_res->num_rows > 0) {
        $rev_res->data_seek(0);
        while($r = $rev_res->fetch_assoc()) {
            $schema_reviews[] = [
                "@type" => "Review",
                "author" => [ "@type" => "Person", "name" => $r['username'] ],
                "datePublished" => date("Y-m-d", strtotime($r['created_at'])),
                "reviewRating" => [ "@type" => "Rating", "ratingValue" => $r['rating'] ],
                "reviewBody" => htmlspecialchars($r['comment'])
            ];
        }
        $rev_res->data_seek(0); // Reset for HTML
    }

// --- 3. BUILD GOOGLE RICH RESULTS JSON-LD ---
    $schema_desc = trim(strip_tags(html_entity_decode($course['short_description'] ?: $course['description'])));
    $schema_desc = mb_substr(preg_replace('/\s+/', ' ', $schema_desc), 0, 500);
    if ($schema_desc === '') { $schema_desc = $course['title']; }

    $course_instance = [
        "@type" => "CourseInstance",
        "courseMode" => "online",
        "instructor" => [
            "@type" => "Person",
            "name" => !empty($course['instructor_name']) ? $course['instructor_name'] : $site_name_seo
        ]
    ];
    if ($total_minutes > 0) {
        $course_instance["courseWorkload"] = $iso_duration;
    }

    $json_data = [
        "@context" => "https://schema.org",
        "@type" => "Course",
        "name" => $course['title'],
        "description" => $schema_desc,
        "url" => $canonical_url,
        "inLanguage" => !empty($course['language']) ? $course['language'] : "en",
        "educationalLevel" => !empty($course['level']) ? $course['level'] : "Beginner",
        "provider" => [
            "@type" => "Organization",
            "name" => $site_name_seo,
            "sameAs" => $site_url
        ],
        "image" => [$seo_image],
        "hasCourseInstance" => [$course_instance],
        "offers" => [
            "@type" => "Offer",
            "url" => $canonical_url,
            "category" => ($course_price > 0) ? "Paid" : "Free",
            "priceCurrency" => $currency_code,
            "price" => number_format($course_price, 2, '.', ''),
            "availability" => "https://schema.org/InStock"
        ]
    ];

    // Add Ratings if exist
    if (isset($total_reviews) && $total_reviews > 0) {
        $json_data["aggregateRating"] = [
            "@type" => "AggregateRating",
            "ratingValue" => $avg_rating,
            "reviewCount" => $total_reviews
        ];
        $json_data["review"] = $schema_reviews;
    }
    ?>

    <!-- Output JSON-LD -->
    <script type="application/ld+json">
        <?php echo json_encode($json_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); ?>
    </script>

    <!-- CSS FOR PREVIEW LOCK (Placed here for organization) -->
    <style>
    .preview-lock-overlay {
        position: absolute;
        top: 0; left: 0; width: 100%; height: 100%;
        background: rgba(0, 0, 0, 0.85);
        backdrop-filter: blur(5px);
        z-index: 50;
        display: none; 
        flex-direction: column;
        align-items: center;
        justify-content: center;
        text-align: center;
        padding: 20px;
    }
    .preview-lock-content ion-icon { font-size: 3rem; color: #fbbf24; margin-bottom: 15px; }
    .preview-lock-content h3 { color: white; font-weight: 700; font-size: 1.5rem; margin-bottom: 5px; }
    .preview-lock-content p { color: #d1d5db; margin-bottom: 20px; font-size: 0.9rem; }
    </style>
    
    <!-- Load Vimeo API -->
    <script src="https://player.vimeo.com/api/player.js"></script>
</head>

<body>

    <div id="wrapper" class="<?php echo ($user_id > 0) ? 'is-verticle' : ''; ?>">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">

            <!-- Course Preview Hero -->
            <div class="bg-gradient-to-tr from-blue-600 to-indigo-700 text-white">
                <div class="container p-0">
                    <div class="lg:flex items-center lg:space-x-12 lg:py-14 lg:px-20 p-5">
    
                        <div class="lg:w-4/12">
                            <div class="w-full h-44 overflow-hidden rounded-lg relative lg:mb-0 mb-4 shadow-lg border-4 border-white border-opacity-10">
                                <?php 
                                    $thumb = !empty($course['thumbnail']) ? str_replace("../", "", $course['thumbnail']) : 'assets/images/courses/img-1.jpg';
                                ?>
                                <img src="<?php echo htmlspecialchars($thumb); ?>" class="w-full h-full object-cover">
                                <?php if(!empty($course['video_url'])): ?>
                                <a href="#trailer-modal" class="uk-position-center" uk-toggle>
                                    <img src="assets/images/icon-play.svg" class="w-16 h-16" alt="Play Trailer">
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <div class="lg:w-8/12">
                            <div class="uppercase font-semibold text-yellow-400 mb-2"> <?php echo htmlspecialchars($course['category']); ?> </div>
                            <h1 class="lg:leading-10 lg:text-3xl text-white text-2xl font-bold"> <?php echo htmlspecialchars($course['title']); ?> </h1>
                            <div class="mt-4 text-lg text-gray-100 opacity-90 leading-relaxed"> 
    <?php echo html_entity_decode(stripcslashes($course['short_description'])); ?> 
</div>
                            
                            <div class="mt-6 flex gap-4 text-sm font-medium text-gray-100">
                                <div class="flex items-center"> 
                                    <span class="bg-yellow-500 text-white px-2 py-0.5 rounded text-xs mr-2"> <?php echo $avg_rating; ?> </span>
                                    <div class="flex text-yellow-300">
                                        <?php for($i=1; $i<=5; $i++) echo ($i <= round($avg_rating)) ? '<ion-icon name="star"></ion-icon>' : '<ion-icon name="star-outline"></ion-icon>'; ?>
                                    </div>
                                    <span class="ml-2"> (<?php echo $total_reviews; ?> reviews) </span>
                                </div>
                                <div class="flex items-center">
                                    <ion-icon name="people-outline" class="mr-2 text-lg"></ion-icon> 
                                    <?php 
                                        $enrol_count = $conn->query("SELECT COUNT(*) FROM enrollments WHERE course_id = $course_id")->fetch_row()[0];
                                        echo $enrol_count . ' Enrolled'; 
                                    ?>
                                </div>
                            </div>

                            <div class="mt-6 text-sm text-gray-300">
                                Created by <span class="text-white font-semibold"><?php echo htmlspecialchars($course['instructor_name']); ?></span> <span class="mx-2">&bull;</span> 
                                Last updated 
                                <?php 
        // FIX: Check if updated_at exists, otherwise use created_at
        $date_source = (!empty($course['updated_at']) && $course['updated_at'] != '0000-00-00 00:00:00') 
                       ? $course['updated_at'] 
                       : $course['created_at'];
        
        echo date("F Y", strtotime($date_source)); 
    ?>
</div>
                        </div>
    
                    </div>
                </div>
            </div>

            <!--  Sticky Navigation -->
            <div class="bg-white border-b z-20 mb-4 overflow-hidden" uk-sticky="media: 992; offset:70">
                <div class="mcontainer py-0 lg:px-20 flex justify-between items-center"> 
                    <nav class="cd-secondary-nav nav-small flex-1">
                        <ul class="space-x-3" uk-scrollspy-nav="closest: li; scroll: true">
                            <li><a href="#Overview" uk-scroll>Overview</a></li>
                            <li><a href="#curriculum" uk-scroll>Curriculum</a></li> 
                            <li><a href="#faq" uk-scroll>FAQ</a></li>
                            <li><a href="#announcement" uk-scroll>Announcement</a></li>
                            <li><a href="#reviews" uk-scroll>Reviews</a></li>
                        </ul>
                    </nav>
                    <div class="flex items-center space-x-3 p-2">
    
    <?php if ($is_enrolled): ?>
        <!-- ENROLLED: Go to Class (Always Unlocked Now) -->
        <?php $watch_url = "course-watch.php?id=" . $course_id . ($path_id > 0 ? "&path_id=" . $path_id : ""); ?>
        
        <?php if ($is_out_of_sync): ?>
            <div class="hidden md:flex items-center text-[10px] font-bold text-yellow-600 bg-yellow-50 px-3 py-2 rounded-lg border border-yellow-100 mr-2">
                <ion-icon name="alert-circle" class="mr-1"></ion-icon> Roadmap Jump Detected
            </div>
        <?php endif; ?>

        <a href="<?php echo $watch_url; ?>" class="bg-blue-600 text-white px-8 py-2.5 rounded-xl font-bold shadow-lg hover:bg-blue-700 transition flex items-center"> 
            Go to Class <ion-icon name="arrow-forward-outline" class="ml-2"></ion-icon>
        </a>
        
    <?php else: ?>
        <!-- NOT ENROLLED: Show Wishlist & Enroll -->
        <a href="wishlist-toggle.php?id=<?php echo $course_id; ?>" class="<?php echo $in_wishlist ? 'bg-red-100 text-red-600' : 'bg-gray-100 text-gray-700'; ?> px-4 py-2.5 rounded-xl font-semibold transition"> 
            <ion-icon name="<?php echo $in_wishlist ? 'heart' : 'heart-outline'; ?>"></ion-icon>
        </a>
        
		<a href="enroll-gate.php?id=<?php echo $course_id; ?>" class="bg-blue-600 text-white px-7 py-2.5 rounded-xl font-bold shadow-lg hover:bg-blue-700 transition inline-flex items-center gap-2"> 
            <span>Enroll (<?php echo ($course_price > 0) ? htmlspecialchars($currency_symbol) . number_format($course_price, 2) : 'Free'; ?>)</span>
            <?php if ($course_has_slash): ?>
                <del class="text-xs text-blue-200 font-normal opacity-80"><?php echo htmlspecialchars($currency_symbol) . number_format($course_orig_price, 2); ?></del>
            <?php endif; ?>
        </a>
    <?php endif; ?>
    
</div>
                </div>
            </div>

            <div class="container p-0">
                <div class="space-y-5 lg:w-9/12 mx-auto">
                        
                    <!-- OVERVIEW -->
                    <div class="tube-card p-5 lg:p-8" id="Overview">
                        <h3 class="text-xl font-bold mb-4"> Course Description </h3>
                        <!-- Added 'formatted-content' class here -->
                        <div class="text-gray-600 leading-8 formatted-content">
                        <?php 
    // This strips out any <div> tags or inline styles that break your clean layout
    $clean_desc = strip_tags(html_entity_decode(stripcslashes($course['description'])), '<p><br><b><strong><ul><li><h3><h4>');
    echo $clean_desc; 
?>
        </div>
                        
                        <?php if(!empty($course['outcomes'])): ?>
                        <div class="mt-8">
                            <h3 class="text-lg font-bold mb-4"> What you'll learn </h3>
                            <div class="text-gray-600 outcome-list">
    <?php echo html_entity_decode(stripcslashes($course['outcomes'])); ?>
</div>
                        </div>
                        <?php endif; ?>
                    </div>
    
                    <!-- CURRICULUM (UDEMY STYLE) -->
                    <div id="curriculum" class="tube-card p-5 lg:p-8">
                        <h3 class="text-xl font-bold mb-4"> Curriculum </h3>
                        
                        <ul uk-accordion="multiple: true" class="divide-y space-y-3">
                            
                            <?php if (!empty($modules)): ?>
                                <?php foreach($modules as $index => $mod): 
                                    $isOpen = ($index === 0) ? 'uk-open' : ''; // Open first module by default
                                    $lesson_count = count($mod['lessons']);
                                ?>
                                <li class="<?php echo $isOpen; ?>">
                                    <a class="uk-accordion-title text-md mx-2 font-semibold bg-gray-50 p-3 rounded hover:bg-gray-100 transition" href="#">  
                                        <div class="flex justify-between w-full pr-4">
                                            <span><?php echo htmlspecialchars($mod['title']); ?></span>
                                            <span class="text-xs text-gray-500 font-normal mt-1"><?php echo $lesson_count; ?> lectures</span>
                                        </div>
                                    </a>
                                    <div class="uk-accordion-content mt-1">
                                        <ul class="course-curriculum-list font-medium text-gray-700">
                                            <?php if ($lesson_count > 0): ?>
                                                <?php foreach($mod['lessons'] as $lesson): ?>
                                                <li class="hover:bg-gray-50 p-2 rounded flex items-center justify-between border-b border-gray-100 last:border-0">
                                                    <div class="flex items-center">
                                                        <?php if($is_enrolled): ?>
                                                            <ion-icon name="play-circle" class="text-2xl mr-3 text-blue-600"></ion-icon>
                                                        <?php else: ?>
                                                            <ion-icon name="lock-closed" class="text-xl mr-3 text-gray-400"></ion-icon>
                                                        <?php endif; ?>
                                                        
                                                        <span> <?php echo htmlspecialchars($lesson['title']); ?> </span>
                                                    </div>
                                                    <div class="flex items-center">
                                                        <span class="text-sm text-gray-500 mr-4"> <?php echo htmlspecialchars($lesson['duration']); ?> </span>
                                                        
                                                        <?php if($is_enrolled): ?>
                                                            <a href="course-watch.php?id=<?php echo $course_id; ?>&lesson_id=<?php echo $lesson['id']; ?>" class="bg-gray-100 text-gray-600 px-3 py-1 rounded text-xs hover:bg-blue-600 hover:text-white transition"> Watch </a>
                                                        <<?php elseif(!empty($lesson['video_url'])): // Preview Logic ?>
    <!-- Opens the Course Trailer Modal -->
    <a href="#trailer-modal" uk-toggle class="text-blue-600 text-xs hover:underline font-bold flex items-center"> 
        <ion-icon name="videocam-outline" class="mr-1"></ion-icon> Preview 
    </a>
<?php endif; ?>
                                                    </div>
                                                </li>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <li class="text-gray-400 italic p-3 text-sm">No lessons in this module yet.</li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                </li>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="text-gray-500 italic">No curriculum available.</p>
                            <?php endif; ?>

                        </ul>
                    </div>
                    
    
                    <!-- FAQ (FUNCTIONAL) -->
                    <div id="faq" class="tube-card p-5 lg:p-8">
                        <h3 class="text-xl font-bold mb-4"> Frequently Asked Questions </h3>
                        <ul uk-accordion="multiple: true" class="divide-y space-y-3">
                            <?php if ($faq_res->num_rows > 0): ?>
                                <?php while($faq = $faq_res->fetch_assoc()): ?>
                                <li>
                                    <a class="uk-accordion-title text-md mx-2 font-semibold" href="#"> <?php echo htmlspecialchars($faq['question']); ?> </a>
                                    <div class="uk-accordion-content mt-3 p-4 bg-gray-50 rounded">
                                        <div class="text-gray-600"> 
    <?php echo html_entity_decode(stripcslashes($faq['answer'])); ?> 
</div>
                                    </div>
                                </li>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <p class="text-gray-500">No FAQs available for this course.</p>
                            <?php endif; ?>
                        </ul>
                    </div>
    
                    <!-- ANNOUNCEMENTS (UPGRADED) -->
                    <div id="announcement" class="tube-card p-5 lg:p-8">
                        <h3 class="text-xl font-bold mb-6 text-gray-800 border-b pb-4"> Instructor Announcements </h3>
                        
                        <div class="space-y-6">
                            <?php if ($ann_res->num_rows > 0): ?>
                                <?php while($ann = $ann_res->fetch_assoc()): 
                                    $a_avatar = !empty($ann['avatar']) ? $ann['avatar'] : 'assets/images/avatars/placeholder.png';
                                    if(strpos($a_avatar, '../') !== false) $a_avatar = str_replace("../", "", $a_avatar);
                                    
                                   // CLEAN MESSAGE
                                    $msg = html_entity_decode(stripcslashes($ann['message']));

                                    // SMART LINKIFY: Only linkify URLs that are NOT already linked
                                    // 1. First, temporarily hide existing tags to protect them
                                    $msg = preg_replace_callback('#<a\s[^>]*>.*?</a>#si', function($m) {
                                        return '[[LINK_PROTECTED:'.base64_encode($m[0]).']]';
                                    }, $msg);

                                    // 2. Linkify remaining plain text URLs
                                    $msg = preg_replace(
                                        '~(?<!src=[\'"])(?<!href=[\'"])(?<!>)(https?://[^\s<]+)~i',
                                        '<a href="$1" target="_blank" class="text-blue-600 font-medium hover:underline" style="color:#2563eb !important;">$1</a>', 
                                        $msg
                                    );

                                    // 3. Restore protected links
                                    $msg = preg_replace_callback('/\[\[LINK_PROTECTED:(.*?)\]\]/', function($m) {
                                        return base64_decode($m[1]);
                                    }, $msg);
                                ?>
                                <div class="flex gap-4 items-start">
                                    <!-- Avatar -->
                                    <div class="flex-shrink-0">
                                        <img src="<?php echo htmlspecialchars($a_avatar); ?>" class="w-12 h-12 rounded-full object-cover border border-gray-200 shadow-sm">
                                    </div>
                                    
                                    <!-- Content Bubble -->
                                    <div class="flex-grow bg-gray-50 p-5 rounded-xl rounded-tl-none border border-gray-100 shadow-sm">
                                       <div class="flex justify-between items-start mb-2">
                                            <div>
                                                <h4 class="text-base font-bold text-gray-900"> <?php echo htmlspecialchars($ann['title']); ?> </h4>
                                                <div class="text-xs text-gray-500 font-medium"> 
                                                    <?php echo htmlspecialchars($ann['username']); ?> 
                                                    <span class="mx-1">&bull;</span> <!-- Fixed Bullet Point -->
                                                    <?php echo date("F j, Y", strtotime($ann['created_at'])); ?> 
                                                </div>
                                            </div>
                                            <ion-icon name="megaphone-outline" class="text-blue-500 text-lg opacity-50"></ion-icon>
                                        </div>
                                        
                                        <!-- Message Body -->
                                        <div class="text-sm text-gray-700 leading-relaxed prose max-w-none message-content"> 
                                            <style>
                                                /* Force Link Color */
                                                .message-content a { color: #2563eb !important; text-decoration: underline !important; font-weight: 600; }
                                                .message-content a:hover { color: #1d4ed8 !important; }
                                            </style>
                                            <?php echo $msg; ?> 
                                        </div>
                                    </div>
                                </div>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <div class="text-center py-10 bg-gray-50 rounded-lg border border-dashed border-gray-300">
                                    <div class="w-16 h-16 bg-blue-50 text-blue-500 rounded-full flex items-center justify-center mx-auto mb-3 text-2xl">
                                        <ion-icon name="notifications-off-outline"></ion-icon>
                                    </div>
                                    <h4 class="text-gray-900 font-bold">No Announcements Yet</h4>
                                    <p class="text-gray-500 text-sm mt-1">The instructor hasn't posted any updates.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                     
                   <!-- REVIEWS TAB -->
                    <div id="reviews" class="tube-card p-5 lg:p-8">
                        <h3 class="text-xl font-bold mb-4"> Reviews </h3>
                        
                        <!-- Review Form (Only for Enrolled Students) -->
                        <?php if ($is_enrolled): ?>
                            <?php 
                                // Check if user already reviewed
                                $my_review_check = $conn->query("SELECT * FROM reviews WHERE user_id = $user_id AND course_id = $course_id");
                            ?>
                            
                            <?php if ($my_review_check->num_rows == 0): ?>
                                <div class="bg-gray-50 p-6 rounded-md border border-gray-100 mb-8">
                                    <h4 class="font-bold text-gray-700 mb-3">Write a Review</h4>
                                    <form method="POST">
                                        <div class="mb-4">
                                            <label class="block text-sm font-medium mb-1">Rating</label>
                                            <div class="flex flex-col gap-2">
    <!-- 5 Stars -->
    <label class="cursor-pointer flex items-center hover:bg-gray-50 p-2 rounded">
        <input type="radio" name="rating" value="5" checked class="mr-3"> 
        <div class="text-yellow-400 text-lg flex space-x-1">
            <ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon>
        </div>
    </label>
    
    <!-- 4 Stars -->
    <label class="cursor-pointer flex items-center hover:bg-gray-50 p-2 rounded">
        <input type="radio" name="rating" value="4" class="mr-3"> 
        <div class="text-yellow-400 text-lg flex space-x-1">
            <ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon><ion-icon name="star-outline"></ion-icon>
        </div>
    </label>
    
    <!-- 3 Stars -->
    <label class="cursor-pointer flex items-center hover:bg-gray-50 p-2 rounded">
        <input type="radio" name="rating" value="3" class="mr-3"> 
        <div class="text-yellow-400 text-lg flex space-x-1">
            <ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon><ion-icon name="star"></ion-icon><ion-icon name="star-outline"></ion-icon><ion-icon name="star-outline"></ion-icon>
        </div>
    </label>
</div>
                                        <div class="mb-4">
                                            <label class="block text-sm font-medium mb-1">Your Feedback</label>
                                            <textarea name="review_text" rows="3" class="w-full border rounded p-3 text-sm focus:ring-2 focus:ring-blue-500" placeholder="How was the course?" required></textarea>
                                        </div>
                                        <button type="submit" name="submit_review" class="bg-blue-600 text-white px-6 py-2 rounded-md font-bold hover:bg-blue-700 transition">Submit Review</button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <div class="bg-blue-50 text-blue-700 p-4 rounded-md mb-8 text-sm">
                                    <ion-icon name="checkmark-circle" class="mr-1 align-middle text-lg"></ion-icon> 
                                    You have already reviewed this course. Thank you!
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>

                        <!-- Existing Reviews List -->
                        <div class="space-y-5">
                            <?php if ($rev_res->num_rows > 0): ?>
                                <?php 
                                    // Reset pointer just in case
                                    $rev_res->data_seek(0); 
                                    while($rev = $rev_res->fetch_assoc()): 
                                    $r_avatar = !empty($rev['avatar']) ? $rev['avatar'] : 'assets/images/avatars/placeholder.png';
                                    $r_avatar = str_replace("../", "", $r_avatar);
                                ?>
                                <div class="flex gap-x-4">
                                    <img src="<?php echo htmlspecialchars($r_avatar); ?>" class="rounded-full w-10 h-10 object-cover border border-gray-200">
                                    <div class="flex-1">
                                        <div class="flex justify-between items-center">
                                            <h4 class="font-bold text-sm text-gray-800"> <?php echo htmlspecialchars($rev['username']); ?> </h4>
                                            <div class="flex text-yellow-400 text-xs">
                                                <?php for($i=1; $i<=5; $i++) echo ($i <= $rev['rating']) ? '<ion-icon name="star"></ion-icon>' : '<ion-icon name="star-outline"></ion-icon>'; ?>
                                            </div>
                                        </div>
                                        <span class="text-xs text-gray-400 mb-1 block"> <?php echo date("M d, Y", strtotime($rev['created_at'])); ?> </span>
                                        <p class="text-sm text-gray-600 mt-1"> <?php echo htmlspecialchars($rev['comment']); ?> </p>
                                    </div>
                                </div>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <div class="text-center py-8 text-gray-500">
                                    <ion-icon name="star-outline" class="text-4xl mb-2 opacity-50"></ion-icon>
                                    <p>No reviews yet.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Footer -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- Sidebar -->
        <?php if($user_id > 0) include 'includes/sidebar.php'; ?>

    </div>

   <!-- Video Preview Modal (Smart Watchdog Version) -->
    <div id="trailer-modal" uk-modal>
        <div class="uk-modal-dialog shadow-lg rounded-md overflow-hidden">
            <button class="uk-modal-close-default m-2.5 z-50 bg-white rounded-full p-1" type="button" uk-close></button>
            
            <div class="relative w-full bg-black" style="padding-bottom: 56.25%; height: 0;">
                
                <!-- THE VIDEO PLAYER (SMART DETECT) -->
                <?php 
                    $preview_url = trim($course['video_url']);
                    $provider = $course['video_provider'];

                    // 1. YouTube Logic
                    if ($provider === 'YouTube' || strpos($preview_url, 'youtu') !== false) {
                        parse_str(parse_url($preview_url, PHP_URL_QUERY), $params);
                        $yt_id = $params['v'] ?? '';
                        if (empty($yt_id)) { $path = parse_url($preview_url, PHP_URL_PATH); $yt_id = ltrim($path, '/'); }
                        
                        $final_url = "https://www.youtube.com/embed/" . $yt_id . "?enablejsapi=1&autoplay=0&controls=1&modestbranding=1&rel=0";
                        echo '<iframe id="preview-player" src="'.$final_url.'" class="absolute top-0 left-0 w-full h-full" frameborder="0" allow="encrypted-media" allowfullscreen></iframe>';
                    } 
                    
                    // 2. Bunny Stream / MediaDelivery (THE FIX)
                    elseif (strpos($preview_url, 'mediadelivery') !== false || strpos($preview_url, 'bunny') !== false) {
                        // Force Embed Mode
                        $preview_url = str_replace('/play/', '/embed/', $preview_url);
                        // Ensure Sound Works (Start Paused)
                        $preview_url .= (strpos($preview_url, '?') !== false ? "&" : "?") . "autoplay=false&muted=false";
                        
                        echo '<iframe id="preview-player" src="'.$preview_url.'" class="absolute top-0 left-0 w-full h-full" frameborder="0" loading="lazy" allow="accelerometer; gyroscope; autoplay; encrypted-media; picture-in-picture;" allowfullscreen="true"></iframe>';
                    }

                    // 3. Vimeo Logic
                    elseif ($provider === 'Vimeo' || strpos($preview_url, 'vimeo') !== false) {
                        echo '<iframe id="preview-player" src="'.$preview_url.'" class="absolute top-0 left-0 w-full h-full" frameborder="0" allow="fullscreen" allowfullscreen></iframe>';
                    } 
                    
                    // 4. HTML5 Logic (MP4 Files Only)
                    else {
                        echo '<video id="preview-player" src="'.$preview_url.'" class="absolute top-0 left-0 w-full h-full" controls controlsList="nodownload"></video>';
                    }
                ?>

                <!-- 2. THE UPSELL OVERLAY (Hidden by default, z-index: 50) -->
                <div class="preview-lock-overlay" id="preview-overlay" style="display: none;">
                    <div class="preview-lock-content">
                        <ion-icon name="lock-closed"></ion-icon>
                        <h3>Free Preview Ended</h3>
                        <p>Enjoyed the intro? Enroll now to access the full course.</p>
                        <a href="enroll-gate.php?id=<?php echo $course_id; ?>" class="bg-blue-600 text-white px-8 py-3 rounded-full font-bold shadow-lg hover:bg-blue-700 transition transform hover:scale-105 inline-flex items-center gap-2">
                            <span>Enroll Now for <?php echo ($course_price > 0) ? htmlspecialchars($currency_symbol) . number_format($course_price, 2) : 'Free'; ?></span>
                            <?php if ($course_has_slash): ?>
                                <del class="text-xs text-blue-200 font-normal"><?php echo htmlspecialchars($currency_symbol) . number_format($course_orig_price, 2); ?></del>
                            <?php endif; ?>
                        </a>
                    </div>
                </div>

            </div>
            
            <div class="p-6">
                <h3 class="text-lg font-bold text-gray-900 mb-1"> <?php echo htmlspecialchars($course['title']); ?> </h3>
                <div class="text-gray-600 text-sm leading-relaxed"> 
                    <?php echo html_entity_decode(stripcslashes($course['short_description'])); ?> 
                </div>
            </div>
        </div>
    </div>

   <!-- Scripts Footer -->
    <?php include 'includes/footer.php'; ?>

    <!-- Smart Preview Logic -->
    <script>
        const videoType = "<?php echo ($provider == 'YouTube' || strpos($preview_url, 'youtu') !== false) ? 'youtube' : (($provider == 'Vimeo' || strpos($preview_url, 'vimeo') !== false) ? 'vimeo' : 'html5'); ?>";
        const overlay = document.getElementById('preview-overlay');
        let ytPlayer, vimeoPlayer;

        // --- 1. YOUTUBE SETUP (Auto-Inject API) ---
        if (videoType === 'youtube') {
            // Load API if not already present
            if (!window.YT) {
                var tag = document.createElement('script');
                tag.src = "https://www.youtube.com/iframe_api";
                var firstScriptTag = document.getElementsByTagName('script')[0];
                firstScriptTag.parentNode.insertBefore(tag, firstScriptTag);
            }
        }

        // Called automatically by YouTube API when ready
        function onYouTubeIframeAPIReady() {
            if (videoType === 'youtube') {
                ytPlayer = new YT.Player('preview-player', {
                    events: {
                        'onStateChange': onYtStateChange
                    }
                });
            }
        }

        function onYtStateChange(event) {
            // event.data 0 means ENDED
            if (event.data === 0) {
                showUpsell();
            }
        }

        // --- 2. VIMEO SETUP ---
        if (videoType === 'vimeo') {
            const iframe = document.getElementById('preview-player');
            // Ensure Vimeo Library is loaded (Added in head previously)
            if (typeof Vimeo !== 'undefined') {
                vimeoPlayer = new Vimeo.Player(iframe);
                vimeoPlayer.on('ended', function() {
                    showUpsell();
                });
            }
        }

        // --- 3. HTML5 SETUP ---
        if (videoType === 'html5') {
            const vid = document.getElementById('preview-player');
            if (vid) {
                vid.addEventListener('ended', function() {
                    showUpsell();
                });
            }
        }

        // --- SHOW UPSELL ---
        function showUpsell() {
            // Force display Flex and High Z-Index
            overlay.style.display = 'flex';
            overlay.style.zIndex = '999'; 
        }

        // --- RESET ON CLOSE ---
        UIkit.util.on('#trailer-modal', 'hidden', function () {
            overlay.style.display = 'none';
            
            // Stop Videos
            if(videoType === 'html5') {
                document.getElementById('preview-player').pause();
            }
            if(videoType === 'youtube' && ytPlayer && ytPlayer.stopVideo) {
                ytPlayer.stopVideo();
            }
            if(videoType === 'vimeo' && vimeoPlayer) {
                vimeoPlayer.pause();
            }
        });
    </script>
    <!-- MOBILE STICKY FOOTER (Visible only on small screens) -->
    <div id="mobile-enroll-bar" class="fixed bottom-0 left-0 w-full bg-white dark:bg-[#111318] border-t border-gray-200 dark:border-gray-800 p-4 z-50 md:hidden shadow-[0_-4px_6px_-1px_rgba(0,0,0,0.1)]">
        <div class="flex items-center gap-4">
            
            <!-- Price Display -->
            <div class="flex-shrink-0">
                <span class="block text-xs text-gray-500 font-medium uppercase tracking-wide">Total Price</span>
                <div class="flex items-baseline gap-1.5">
                    <span class="text-xl font-extrabold text-gray-900 dark:text-white">
                        <?php echo ($course_price > 0) ? htmlspecialchars($currency_symbol) . number_format($course_price, 2) : 'Free'; ?>
                    </span>
                    <?php if ($course_has_slash): ?>
                        <del class="text-xs text-gray-400 font-semibold"><?php echo htmlspecialchars($currency_symbol) . number_format($course_orig_price, 2); ?></del>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Action Button (Mobile) -->
<?php if ($is_enrolled): ?>
    <?php $watch_url = "course-watch.php?id=" . $course_id . ($path_id > 0 ? "&path_id=" . $path_id : ""); ?>
    <a href="<?php echo $watch_url; ?>" class="flex-1 bg-green-600 text-white text-center py-3 rounded-xl font-bold shadow-md">
        Continue Learning
    </a>
<?php else: ?>
    <a href="enroll-gate.php?id=<?php echo $course_id; ?>" class="flex-1 bg-blue-600 text-white text-center py-3 rounded-xl font-bold shadow-md">
        Enroll Now
    </a>
<?php endif; ?>
            
        </div>
    </div>
    
    <script>
    (function () {
        var bar = document.getElementById('mobile-enroll-bar');
        var headStyle = document.getElementById('eva-enroll-offset');
        if (!bar || !headStyle) return;

        function applyOffsetToShadow(cssText) {
            var host = document.getElementById('rp-eva-host');
            if (!host || !host.shadowRoot) return;
            var s = host.shadowRoot.getElementById('eva-enroll-shadow');
            if (!s) {
                s = document.createElement('style');
                s.id = 'eva-enroll-shadow';
                host.shadowRoot.appendChild(s);
            }
            s.textContent = cssText;
        }

        function syncEvaOffset() {
            // Check computed display + height (offsetParent is always null for position:fixed)
            var cs = window.getComputedStyle(bar);
            var barHeight = (cs.display === 'none' || cs.visibility === 'hidden')
                ? 0
                : Math.ceil(bar.getBoundingClientRect().height);

            if (barHeight > 0) {
                var lift = barHeight + 14;
                headStyle.textContent = '#rp-eva-host { --bnav-offset: ' + lift + 'px !important; }';
                applyOffsetToShadow(
                    ':host, .rp-root { --bnav-offset: ' + lift + 'px !important; }' +
                    '.rp-launcher { translate: 0 -' + lift + 'px !important; transition: translate .28s cubic-bezier(.2,.8,.2,1), transform .2s ease; }' +
                    '.rp-root[data-open="true"] .rp-launcher { translate: 0 0 !important; }'
                );
            } else {
                headStyle.textContent = '';
                applyOffsetToShadow('');
            }
        }

        syncEvaOffset();
        window.addEventListener('resize', syncEvaOffset);
        window.addEventListener('scroll', syncEvaOffset, { passive: true });
        if (window.ResizeObserver) {
            new ResizeObserver(syncEvaOffset).observe(bar);
        }

        // Catch #rp-eva-host the moment chat.js mounts it
        if (!document.getElementById('rp-eva-host') && window.MutationObserver) {
            var obs = new MutationObserver(function () {
                if (document.getElementById('rp-eva-host')) {
                    syncEvaOffset();
                    obs.disconnect();
                }
            });
            obs.observe(document.body, { childList: true });
        }
    })();
    </script>
</body>
</html>
</body>
</html>