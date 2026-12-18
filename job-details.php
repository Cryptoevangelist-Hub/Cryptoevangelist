<?php
// DISABLE DEBUGGING FOR PRODUCTION (Uncomment if needed)
// ini_set('display_errors', 1); error_reporting(E_ALL);

session_start();
require_once 'db.php';

// 1. INPUT HANDLING (Slug or ID)
$job = null;
if (isset($_GET['slug'])) {
    $stmt = $conn->prepare("SELECT * FROM jobs WHERE slug = ?");
    $stmt->bind_param("s", $_GET['slug']);
} elseif (isset($_GET['id'])) {
    $stmt = $conn->prepare("SELECT * FROM jobs WHERE id = ?");
    $id = intval($_GET['id']);
    $stmt->bind_param("i", $id);
} else {
    header("Location: career.php"); exit;
}

$stmt->execute();
$job = $stmt->get_result()->fetch_assoc();

if (!$job) {
    header("Location: career.php"); exit;
}

// 2. SMART LOGIC: STATUS CHECK
$is_expired = (strtotime($job['expires_at']) < time()) || ($job['status'] == 'Closed');
$job_id = $job['id'];
$job_cat = $job['category'];

// 3. COURSE BRIDGE ENGINE (Manual Selection vs Auto-match)
$upsell_course = null;
$user_owns_course = false;
$user_id = $_SESSION['user_id'] ?? 0;

// --- FIX: INITIALIZE BOOKMARK STATUS ---
// We do this first so $is_saved is NEVER "Undefined"
$is_saved = false;
if ($user_id > 0) {
    // Check if this specific job is bookmarked by the user
    $save_check = $conn->query("SELECT id FROM job_bookmarks WHERE user_id = $user_id AND job_id = " . intval($job['id']));
    if ($save_check && $save_check->num_rows > 0) {
        $is_saved = true;
    }
}

// Step 1: Check if a course was MANUALLY recommended in the backend
if (!empty($job['recommended_course_id'])) {
    $c_stmt = $conn->prepare("SELECT id, title, thumbnail, price FROM courses WHERE id = ? AND status = 'Active'");
    $c_stmt->bind_param("i", $job['recommended_course_id']);
    $c_stmt->execute();
    $upsell_res = $c_stmt->get_result();
} else {
    // Step 2: Fallback to Category match (Auto-match logic)
    $c_stmt = $conn->prepare("SELECT id, title, thumbnail, price FROM courses WHERE category = ? AND status = 'Active' LIMIT 1");
    $c_stmt->bind_param("s", $job_cat);
    $c_stmt->execute();
    $upsell_res = $c_stmt->get_result();
}

// Step 3: Global Fallback (Most Popular/Expensive) if still nothing found
if ($upsell_res->num_rows == 0) {
    $upsell_res = $conn->query("SELECT id, title, thumbnail, price FROM courses WHERE status = 'Active' ORDER BY price DESC LIMIT 1");
}

if ($upsell_res && $upsell_res->num_rows > 0) {
    $upsell_course = $upsell_res->fetch_assoc();
    // Check ownership
    if ($user_id > 0) {
        $check_enroll = $conn->query("SELECT id FROM enrollments WHERE user_id = $user_id AND course_id = " . $upsell_course['id']);
        if ($check_enroll && $check_enroll->num_rows > 0) {
            $user_owns_course = true;
        }
    }
}

// 4. SIMILAR JOBS ENGINE
$sim_sql = "SELECT id, title, slug, company_name, company_logo, location_type FROM jobs WHERE category = ? AND id != ? AND status='Active' AND expires_at > NOW() LIMIT 3";
$sim_stmt = $conn->prepare($sim_sql);
$sim_stmt->bind_param("si", $job_cat, $job_id);
$sim_stmt->execute();
$similar_jobs = $sim_stmt->get_result();

// 5. HELPER DATA
$logo = !empty($job['company_logo']) ? str_replace("../", "", $job['company_logo']) : 'assets/images/jobs/default_company.png';
$initial = strtoupper(substr($job['company_name'], 0, 1));
$bg_color = 'bg-blue-600'; 

// Application Logic
$app_link = "click-tracker.php?id=" . $job['id']; 
$btn_text = "Apply Now";
if ($is_expired) {
    $app_link = "#";
    $btn_text = "Applications Closed";
}

// --- SMART SALARY DISPLAY ENGINE ---
$salary_display = "Competitive";

if ($job['salary_min'] > 0) {
    // 1. Clean the Data (Handle the "0" bug)
    $db_currency = $job['salary_currency'];
    $db_period = $job['salary_period'];

    // If database has '0' or is empty, fallback to USD/Year (or NGN if you prefer)
    if (empty($db_currency) || $db_currency == '0') $db_currency = 'USD';
    if (empty($db_period) || $db_period == '0') $db_period = 'Year';

    // 2. Map Codes to Symbols
    $currency_map = [
        'USD' => '$', 
        'NGN' => '₦', 
        'EUR' => '€', 
        'GBP' => '£', 
        'BTC' => '₿',
        'ETH' => 'Ξ'
    ];

    // Get Symbol (Use map, or fallback to text code like 'CAD')
    $symbol = $currency_map[$db_currency] ?? $db_currency;

    // 3. Format Numbers
    $min = number_format($job['salary_min']);
    $max = number_format($job['salary_max']);
    
    // 4. Format Period (Ensure "Month" becomes "per Month")
    $period_display = ucfirst($db_period); // e.g. "Year", "Month", "Hour"

    // 5. Final Output
    $salary_display = "$symbol$min - $symbol$max / $period_display";
}

// Read Time
$word_count = str_word_count(strip_tags($job['description']));
$read_time = ceil($word_count / 200); 

// --- 6. ADVANCED GOOGLE JOBS SCHEMA (JSON-LD) ---
$base_url = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'];
$schema = [
    "@context" => "https://schema.org/",
    "@type" => "JobPosting",
    "title" => $job['title'],
    "description" => $job['description'],
    "identifier" => [
        "@type" => "PropertyValue",
        "name" => $job['company_name'],
        "value" => $job['id']
    ],
    "datePosted" => date("Y-m-d", strtotime($job['created_at'])),
    "validThrough" => date("Y-m-d", strtotime($job['expires_at'])),
    "employmentType" => strtoupper(str_replace('-', '_', $job['job_type'])), 
    "hiringOrganization" => [
        "@type" => "Organization",
        "name" => $job['company_name'],
        "sameAs" => $base_url,
        "logo" => $base_url . "/" . $logo
    ],
    "baseSalary" => [
        "@type" => "MonetaryAmount",
        // Smart Currency: Use DB value, fallback to USD only if broken
        "currency" => (!empty($job['salary_currency']) && $job['salary_currency'] != '0') ? $job['salary_currency'] : 'USD',
        "value" => [
            "@type" => "QuantitativeValue",
            "minValue" => $job['salary_min'],
            "maxValue" => $job['salary_max'],
            // Smart Period: Use DB value (e.g. MONTH), fallback to YEAR only if broken
            "unitText" => (!empty($job['salary_period']) && $job['salary_period'] != '0') ? strtoupper($job['salary_period']) : 'YEAR'
        ]
    ],
    "directApply" => true 
];

// SCHEMA LOCATION LOGIC (The Smart Upgrade)
if ($job['location_type'] == 'Remote') {
    // Remote Logic
    $schema['jobLocationType'] = "TELECOMMUTE";
    $schema['applicantLocationRequirements'] = [
        "@type" => "Country",
        "name" => $job['remote_scope']
    ];
} else {
    // OnSite & Hybrid Logic (Granular Address)
    $schema['jobLocation'] = [
        "@type" => "Place",
        "address" => [
            "@type" => "PostalAddress",
            "streetAddress" => $job['location_address'],
            "addressLocality" => $job['location_city'],
            "addressRegion" => $job['location_state'],
            "postalCode" => $job['location_zip'],
            "addressCountry" => $job['location_country']
        ]
    ];
    
    // Optional: Mark Hybrid in employmentType if supported later, 
    // or append to description automatically.
}

// 7. BADGE LOGIC
$badge_html = '';
if ($job['location_type'] == 'Remote') {
    $badge_html = '<span class="bg-green-100 text-green-700 px-2 py-0.5 rounded text-xs font-bold uppercase">Remote</span>';
} elseif ($job['location_type'] == 'Hybrid') {
    $badge_html = '<span class="bg-indigo-100 text-indigo-700 px-2 py-0.5 rounded text-xs font-bold uppercase">Hybrid</span>';
} else {
    $badge_html = '<span class="bg-gray-100 text-gray-700 px-2 py-0.5 rounded text-xs font-bold uppercase">On-Site</span>';
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title><?php echo htmlspecialchars($job['title']); ?> at <?php echo htmlspecialchars($job['company_name']); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    
    <!-- Open Graph Social Sharing -->
    <meta property="og:title" content="Hiring: <?php echo htmlspecialchars($job['title']); ?>">
    <meta property="og:description" content="Apply now at <?php echo htmlspecialchars($job['company_name']); ?>. <?php echo $salary_display; ?>.">
    <meta property="og:image" content="<?php echo $base_url . '/' . $logo; ?>">
    <meta property="og:url" content="<?php echo $base_url . $_SERVER['REQUEST_URI']; ?>">
    <meta name="twitter:card" content="summary_large_image">

    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- Inject Smart Schema for Google -->
    <script type="application/ld+json">
        <?php echo json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); ?>
    </script>

    <style>
        /* Custom Styles */
        .company-avatar {
            width: 80px; height: 80px;
            display: flex; align-items: center; justify-content: center;
            font-size: 32px; font-weight: 800; color: white;
            border-radius: 16px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
        }
        .apply-sticky-mobile {
            position: fixed; bottom: 0; left: 0; right: 0;
            background: white; padding: 15px;
            box-shadow: 0 -4px 20px rgba(0,0,0,0.1);
            z-index: 99; display: none;
        }
        @media (max-width: 768px) { .apply-sticky-mobile { display: block; } }
        
        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af !important; }
        html.night-mode .border-gray-100, html.night-mode .border-b { border-color: #374151 !important; }
        html.night-mode .bg-gray-50 { background-color: #111827 !important; }
        html.night-mode .apply-sticky-mobile { background-color: #1f2937; border-top: 1px solid #374151; }
        
        /* Hybrid Badge Dark Mode */
        html.night-mode .bg-indigo-100 { background-color: rgba(99, 102, 241, 0.2) !important; color: #818cf8 !important; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="<?php echo isset($_SESSION['user_id']) ? 'is-verticle' : ''; ?>">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <!-- Breadcrumbs -->
                <div class="flex items-center space-x-2 text-sm text-gray-500 mb-6">
                    <a href="career.php" class="hover:text-blue-600">Jobs</a>
                    <span class="text-gray-300">/</span>
                    <a href="career.php?q=<?php echo urlencode($job['category']); ?>" class="hover:text-blue-600"><?php echo htmlspecialchars($job['category']); ?></a>
                    <span class="text-gray-300">/</span>
                    <span class="text-gray-700 font-medium truncate max-w-xs">Job Details</span>
                </div>

                <!-- JOB HEADER -->
                <div class="bg-white rounded-xl shadow-sm p-6 md:p-10 mb-8 border border-gray-100 relative overflow-hidden">
                    <!-- Expired Overlay -->
                    <?php if($is_expired): ?>
                        <div class="absolute top-0 right-0 bg-red-600 text-white text-xs font-bold px-8 py-1 transform rotate-45 translate-x-8 translate-y-4 shadow-md">CLOSED</div>
                    <?php endif; ?>

                    <div class="flex flex-col md:flex-row items-start md:items-center gap-6">
                        <!-- Logo -->
                        <div class="flex-shrink-0">
                            <?php if (!empty($job['company_logo']) && strpos($job['company_logo'], 'default') === false): ?>
                                <img src="<?php echo htmlspecialchars($logo); ?>" class="company-avatar object-contain bg-white border">
                            <?php else: ?>
                                <div class="company-avatar <?php echo $bg_color; ?>">
                                    <?php echo $initial; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Title Info -->
                        <div class="flex-1">
                            <div class="flex items-center gap-2 mb-2">
                                <h1 class="text-2xl md:text-3xl font-extrabold text-gray-900"> <?php echo htmlspecialchars($job['title']); ?> </h1>
                                <!-- LOCATION BADGE (Remote/Hybrid/Onsite) -->
                                <?php echo $badge_html; ?>
                            </div>
                            
                            <div class="flex flex-wrap items-center gap-4 text-sm text-gray-500">
                                <span class="font-semibold text-blue-600 text-base"><ion-icon name="business" class="mr-1 align-middle"></ion-icon> <?php echo htmlspecialchars($job['company_name']); ?></span>
                                
                                <span class="flex items-center"><ion-icon name="location" class="mr-1"></ion-icon> 
                                    <?php 
                                        if ($job['location_type'] == 'Remote') {
                                            echo 'Remote (' . htmlspecialchars($job['remote_scope']) . ')';
                                        } else {
                                            // Show smart location for Hybrid/Onsite
                                            echo htmlspecialchars($job['location_city'] . ', ' . $job['location_state']);
                                        }
                                    ?>
                                </span>
                                
                                <span class="flex items-center"><ion-icon name="time" class="mr-1"></ion-icon> Posted <?php echo date("M d", strtotime($job['created_at'])); ?></span>
                                
                                <span class="bg-gray-100 px-2 py-0.5 rounded text-xs"><?php echo $read_time; ?> min read</span>
                            </div>
                        </div>

                        <!-- Header CTA (Desktop) -->
                        <div class="hidden md:block text-right">
                            <div class="text-2xl font-bold text-gray-900 mb-2"><?php echo $salary_display; ?></div>
                            <button onclick="toggleJobSave(<?php echo $job['id']; ?>, this)" class="mb-3 block w-full border border-gray-300 text-gray-600 px-8 py-3 rounded-md font-bold hover:bg-gray-50 transition flex items-center justify-center gap-2 <?php echo $is_saved ? 'text-blue-600 bg-blue-50 border-blue-200' : ''; ?>">
    <ion-icon name="<?php echo $is_saved ? 'bookmark' : 'bookmark-outline'; ?>" class="text-xl"></ion-icon>
    <span><?php echo $is_saved ? 'Saved' : 'Save Job'; ?></span>
</button>
                            <a href="<?php echo $app_link; ?>" target="_blank" class="block w-full bg-blue-600 text-white px-8 py-3 rounded-md font-bold hover:bg-blue-700 transition shadow-lg flex items-center justify-center <?php echo $is_expired ? 'opacity-50 cursor-not-allowed pointer-events-none' : ''; ?>">
    <?php echo $btn_text; ?>
</a>
                            <div class="text-xs text-gray-400 mt-2 text-center">
    <!-- Using HTML Entity &#128293; ensures the Fire Emoji always works -->
    &#128293; <?php echo number_format($job['clicks'] + 12); ?> applicants
</div>
                        </div>
                    </div>
                </div>

                <div class="lg:flex lg:space-x-10">

                    <!-- LEFT: Description -->
                    <div class="lg:w-2/3">
                        <div class="bg-white rounded-xl shadow-sm p-6 md:p-10 border border-gray-100">
                            <h3 class="text-lg font-bold text-gray-900 mb-6 border-b pb-2">Job Description</h3>
                            
                            <div class="prose max-w-none text-gray-600 leading-relaxed space-y-4">
                                <?php echo $job['description']; ?>
                            </div>

                            <div class="mt-10 pt-8 border-t">
                                <h4 class="font-bold text-gray-900 mb-4">Share this opportunity</h4>
                                <div class="flex gap-3">
                                    <a href="#" class="bg-blue-600 text-white p-2 rounded-full w-10 h-10 flex items-center justify-center hover:bg-blue-700"><ion-icon name="logo-facebook"></ion-icon></a>
                                    <a href="#" class="bg-blue-400 text-white p-2 rounded-full w-10 h-10 flex items-center justify-center hover:bg-blue-500"><ion-icon name="logo-twitter"></ion-icon></a>
                                    <a href="#" class="bg-green-500 text-white p-2 rounded-full w-10 h-10 flex items-center justify-center hover:bg-green-600"><ion-icon name="logo-whatsapp"></ion-icon></a>
                                    <button onclick="navigator.clipboard.writeText(window.location.href); UIkit.notification('Link Copied!')" class="bg-gray-200 text-gray-600 p-2 rounded-full w-10 h-10 flex items-center justify-center hover:bg-gray-300"><ion-icon name="link"></ion-icon></button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- RIGHT: Sidebar (Smart Widgets) -->
                    <div class="lg:w-1/3 mt-8 lg:mt-0 space-y-6">
                        
                        <!-- 1. JOB OVERVIEW WIDGET (UPGRADED) -->
                        <div class="bg-white rounded-xl shadow-sm p-6 border border-gray-100">
                            <h4 class="font-bold text-gray-900 mb-6 text-lg border-b pb-3">Job Overview</h4>
                            
                            <div class="space-y-6"> <!-- Adds 24px space between items -->
                                
                                <!-- Date Posted -->
                                <div class="flex items-center">
                                    <div class="bg-blue-50 text-blue-600 w-10 h-10 rounded-full flex items-center justify-center text-xl mr-4 flex-shrink-0">
                                        <ion-icon name="calendar-clear-outline"></ion-icon>
                                    </div>
                                    <div>
                                        <span class="block text-xs text-gray-500 font-bold uppercase tracking-wide">Date Posted</span>
                                        <span class="block text-sm font-bold text-gray-900 mt-0.5">
                                            <?php echo date("F d, Y", strtotime($job['created_at'])); ?>
                                        </span>
                                    </div>
                                </div>

                                <!-- Deadline -->
                                <div class="flex items-center">
                                    <div class="bg-red-50 text-red-600 w-10 h-10 rounded-full flex items-center justify-center text-xl mr-4 flex-shrink-0">
                                        <ion-icon name="hourglass-outline"></ion-icon>
                                    </div>
                                    <div>
                                        <span class="block text-xs text-gray-500 font-bold uppercase tracking-wide">Deadline</span>
                                        <span class="block text-sm font-bold text-red-600 mt-0.5">
                                            <?php echo date("F d, Y", strtotime($job['expires_at'])); ?>
                                        </span>
                                    </div>
                                </div>

                                <!-- Job Type -->
                                <div class="flex items-center">
                                    <div class="bg-indigo-50 text-indigo-600 w-10 h-10 rounded-full flex items-center justify-center text-xl mr-4 flex-shrink-0">
                                        <ion-icon name="briefcase-outline"></ion-icon>
                                    </div>
                                    <div>
                                        <span class="block text-xs text-gray-500 font-bold uppercase tracking-wide">Job Type</span>
                                        <span class="block text-sm font-bold text-gray-900 mt-0.5">
                                            <?php echo htmlspecialchars($job['job_type']); ?>
                                        </span>
                                    </div>
                                </div>

                                <!-- Experience Level -->
                                <div class="flex items-center">
                                    <div class="bg-green-50 text-green-600 w-10 h-10 rounded-full flex items-center justify-center text-xl mr-4 flex-shrink-0">
                                        <ion-icon name="layers-outline"></ion-icon>
                                    </div>
                                    <div>
                                        <span class="block text-xs text-gray-500 font-bold uppercase tracking-wide">Experience</span>
                                        <span class="block text-sm font-bold text-gray-900 mt-0.5">
                                            <?php echo htmlspecialchars($job['experience_level']); ?>
                                        </span>
                                    </div>
                                </div>

                            </div>
                        </div>

                        <!-- 2. COURSE BRIDGE (SMART UPSELL) -->
                        <?php if ($upsell_course): 
                            $c_img = !empty($upsell_course['thumbnail']) ? str_replace("../", "", $upsell_course['thumbnail']) : 'assets/images/courses/img-1.jpg';
                            $c_link = $user_owns_course ? "course-watch.php?id=" . $upsell_course['id'] : "enroll-gate.php?id=" . $upsell_course['id'];
                            $c_btn = $user_owns_course ? "Review Skills" : "Get Certified";
                            $c_badge = $user_owns_course ? "Ready to Apply?" : "Boost Your Chances";
                        ?>
                        <div class="bg-gradient-to-br from-blue-600 to-indigo-700 rounded-xl shadow-lg p-6 text-white relative overflow-hidden group">
                            <div class="absolute top-0 right-0 bg-yellow-400 text-blue-900 text-[10px] font-bold px-3 py-1 rounded-bl-lg shadow-sm">
                                <?php echo $c_badge; ?>
                            </div>
                            
                            <h4 class="font-bold text-lg mb-2 relative z-10">Skill Gap Analysis</h4>
                            <p class="text-blue-100 text-xs mb-4 relative z-10">This role requires skills covered in our verified curriculum.</p>
                            
                            <div class="flex items-center gap-3 bg-white bg-opacity-10 p-2 rounded-lg mb-4 backdrop-blur-sm relative z-10">
                                <img src="<?php echo htmlspecialchars($c_img); ?>" class="w-12 h-12 rounded object-cover">
                                <div>
                                    <div class="font-bold text-sm line-clamp-1"><?php echo htmlspecialchars($upsell_course['title']); ?></div>
                                    <div class="text-xs opacity-80">Recommended for this job</div>
                                </div>
                            </div>
                            
                            <a href="<?php echo $c_link; ?>" class="block w-full bg-white text-blue-700 text-center py-2 rounded-md font-bold text-sm hover:bg-gray-100 transition relative z-10">
                                <?php echo $c_btn; ?>
                            </a>

                            <!-- Decoration -->
                            <ion-icon name="school" class="absolute -bottom-4 -right-4 text-9xl text-white opacity-10 transform rotate-12 group-hover:rotate-0 transition duration-700"></ion-icon>
                        </div>
                        <?php endif; ?>
                        

                    </div>
                    
</div> <!-- End of lg:flex (Main columns) -->

                <!-- 3. SIMILAR JOBS (MOVED TO BOTTOM & RESTYLED) -->
                <?php if ($similar_jobs->num_rows > 0): ?>
                <div class="mt-12 pt-10 border-t border-gray-100">
                    <h3 class="text-xl font-bold text-gray-900 mb-6">Similar Opportunities</h3>
                    
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                        <?php while($sim = $similar_jobs->fetch_assoc()): 
                            $s_img = !empty($sim['company_logo']) ? str_replace("../", "", $sim['company_logo']) : 'assets/images/jobs/default_company.png';
                            
                            // Optional: Friendly badge color
                            $badge_color = 'bg-gray-100 text-gray-600';
                            if($sim['location_type'] === 'Remote') $badge_color = 'bg-green-100 text-green-700';
                        ?>
                        <a href="job-details.php?slug=<?php echo $sim['slug']; ?>" class="bg-white rounded-xl shadow-sm p-5 border border-gray-100 hover:shadow-md hover:-translate-y-1 transition transform duration-200 group block">
                            <div class="flex items-start justify-between mb-4">
                                <img src="<?php echo htmlspecialchars($s_img); ?>" class="w-12 h-12 rounded-lg object-contain border bg-gray-50">
                                <span class="<?php echo $badge_color; ?> text-[10px] font-bold px-2 py-1 rounded uppercase tracking-wide"><?php echo $sim['location_type']; ?></span>
                            </div>
                            
                            <h4 class="font-bold text-gray-900 group-hover:text-blue-600 transition line-clamp-1 mb-1 text-lg">
                                <?php echo htmlspecialchars($sim['title']); ?>
                            </h4>
                            <p class="text-sm text-gray-500 font-medium">
                                <?php echo htmlspecialchars($sim['company_name']); ?>
                            </p>
                            
                            <div class="mt-4 flex items-center text-xs text-blue-600 font-semibold group-hover:underline">
                                View Job <ion-icon name="arrow-forward" class="ml-1"></ion-icon>
                            </div>
                        </a>
                        <?php endwhile; ?>
                    </div>
                </div>
                <?php endif; ?>

            
                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php if(isset($_SESSION['user_id'])) include 'includes/sidebar.php'; ?>

       <!-- MOBILE STICKY ACTION BAR -->
        <div class="apply-sticky-mobile md:hidden border-t border-gray-200 p-4 bg-white shadow-lg z-50">
            <!-- Salary Info -->
            <div class="text-center text-gray-900 font-bold mb-3 text-lg">
                <?php echo $salary_display; ?>
            </div>
            
            <div class="flex gap-3">
                <!-- Save Button (Mobile Icon Style) -->
                <button onclick="toggleJobSave(<?php echo $job['id']; ?>, this)" class="bg-gray-50 text-gray-500 px-5 rounded-md border border-gray-200 flex items-center justify-center transition active:scale-95 <?php echo $is_saved ? 'text-blue-600 bg-blue-50 border-blue-200' : ''; ?>">
                    <ion-icon name="<?php echo $is_saved ? 'bookmark' : 'bookmark-outline'; ?>" class="text-2xl"></ion-icon>
                </button>

                <!-- Apply Button -->
                <a href="<?php echo $app_link; ?>" target="_blank" class="flex-1 bg-blue-600 text-white text-center py-3 rounded-md font-bold shadow-md <?php echo $is_expired ? 'opacity-50 pointer-events-none' : ''; ?>">
                    <?php echo $btn_text; ?>
                </a>
            </div>
        </div>

    </div>

    <?php include 'includes/footer.php'; ?>
    <script>
function toggleJobSave(jobId, btn) {
    <?php if(!isset($_SESSION['user_id'])): ?>
        window.location.href = 'login.php';
        return;
    <?php endif; ?>

    let formData = new FormData();
    formData.append('action', 'toggle_job_save');
    formData.append('job_id', jobId);

    fetch('includes/ajax_actions.php', { method: 'POST', body: formData })
    .then(res => res.json())
    .then(data => {
        if(data.status === 'success') {
            const icon = btn.querySelector('ion-icon');
            const text = btn.querySelector('span');
            
            if(data.saved) {
                // Saved State
                icon.setAttribute('name', 'bookmark');
                text.innerText = 'Saved';
                btn.classList.add('text-blue-600', 'bg-blue-50', 'border-blue-200');
                UIkit.notification({message: 'Job saved to your dashboard!', status: 'success', pos: 'top-right'});
            } else {
                // Unsaved State
                icon.setAttribute('name', 'bookmark-outline');
                text.innerText = 'Save Job';
                btn.classList.remove('text-blue-600', 'bg-blue-50', 'border-blue-200');
                UIkit.notification({message: 'Job removed from saved.', status: 'warning', pos: 'top-right'});
            }
        }
    });
}
</script>

</body>
</html>