<?php
session_start();
require_once 'db.php';

// 1. USER STATE
$is_logged_in = isset($_SESSION['user_id']);

// 2. FILTERING ENGINE
$where_sql = "status = 'Active' AND expires_at >= CURDATE()"; // Only show live jobs

// Inputs
$search_q = isset($_GET['q']) ? trim($_GET['q']) : '';
$type_q = isset($_GET['type']) ? $_GET['type'] : []; // Array
$level_q = isset($_GET['level']) ? $_GET['level'] : []; // Array
$loc_q = isset($_GET['loc']) ? $_GET['loc'] : ''; // Remote vs Onsite

// Build Query
if (!empty($search_q)) {
    $safe_q = $conn->real_escape_string($search_q);
    $where_sql .= " AND (title LIKE '%$safe_q%' OR company_name LIKE '%$safe_q%' OR category LIKE '%$safe_q%')";
}

// Job Type Filter (Checkbox logic)
if (!empty($type_q)) {
    $types_str = "'" . implode("','", array_map([$conn, 'real_escape_string'], $type_q)) . "'";
    $where_sql .= " AND job_type IN ($types_str)";
}

// Experience Level Filter
if (!empty($level_q)) {
    $levels_str = "'" . implode("','", array_map([$conn, 'real_escape_string'], $level_q)) . "'";
    $where_sql .= " AND experience_level IN ($levels_str)";
}

// Location Filter (Smart Logic)
if ($loc_q == 'Remote') {
    $where_sql .= " AND location_type = 'Remote'";
} elseif ($loc_q == 'Nigeria') {
    // Find jobs explicitly in Nigeria OR Remote jobs available in Nigeria
    $where_sql .= " AND (location_country LIKE '%Nigeria%' OR (location_type = 'Remote' AND (remote_scope = 'Worldwide' OR remote_scope LIKE '%Nigeria%')))";
}

// 3. PAGINATION
$limit = 10;
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($page - 1) * $limit;

$count_sql = "SELECT COUNT(*) as total FROM jobs WHERE $where_sql";
$total_jobs = $conn->query($count_sql)->fetch_assoc()['total'];
$total_pages = ceil($total_jobs / $limit);

// 4. FETCH DATA
$sql = "SELECT * FROM jobs WHERE $where_sql ORDER BY is_featured DESC, created_at DESC LIMIT $offset, $limit";
$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Career Launchpad - Crypto Jobs</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon">
    
    <!-- CSS -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Custom Job Card Styling */
        .job-card { transition: all 0.2s ease-in-out; border: 1px solid #f3f4f6; }
        .job-card:hover { transform: translateY(-3px); box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1); border-color: #dbeafe; }
        
        /* Badges */
        .badge-urgent { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
        .badge-new { background: #ecfdf5; color: #059669; border: 1px solid #a7f3d0; }
        
        /* Smart Avatar Fallback */
        .company-initial {
            display: flex; align-items: center; justify-content: center;
            width: 56px; height: 56px; border-radius: 12px;
            font-size: 24px; font-weight: 800; color: white;
            text-transform: uppercase;
        }

        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .job-card { background-color: #1f2937; border-color: #374151; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af !important; }
        html.night-mode .text-gray-900 { color: white !important; }
        html.night-mode .bg-gray-50 { background-color: #111827 !important; border-color: #374151; }
        html.night-mode input { background-color: #111827 !important; color: white; border-color: #374151; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="<?php echo $is_logged_in ? 'is-verticle' : ''; ?>">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <!-- Header Area -->
                <div class="flex flex-col md:flex-row justify-between items-end mb-8 gap-4">
                    <div>
                        <div class="text-3xl font-bold mb-2"> Career Launchpad </div>
                        <p class="text-gray-500 text-lg">Find your dream role in Web3, Tech and emerging Technologies.</p>
                    </div>
                    
                    <!-- Mobile Filter Toggle (Visible only on mobile) -->
                    <button class="lg:hidden bg-blue-600 text-white px-5 py-2.5 rounded-md font-bold shadow flex items-center w-full md:w-auto justify-center" uk-toggle="target: #mobile-filters">
                        <ion-icon name="filter" class="mr-2 text-xl"></ion-icon> Filters & Sort
                    </button>
                </div>

                <div class="lg:flex lg:space-x-10">

                    <!-- LEFT: Sidebar Filters (Desktop) -->
                    <div class="lg:w-1/4 hidden lg:block">
                        <div class="bg-white rounded-md shadow-sm p-6 sticky top-24">
                            <form method="GET" action="career.php">
                                
                                <!-- Search -->
                                <div class="mb-6">
                                    <label class="font-bold text-sm block mb-2">Search</label>
                                    <div class="relative">
                                        <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" class="w-full pl-9 pr-3 py-2 border rounded bg-gray-50 focus:bg-white" placeholder="Job title or keyword...">
                                        <ion-icon name="search" class="absolute left-3 top-3 text-gray-400"></ion-icon>
                                    </div>
                                </div>

                                <!-- Location Smart Filter -->
                                <div class="mb-6">
                                    <label class="font-bold text-sm block mb-2">Location</label>
                                    <select name="loc" class="w-full border rounded p-2 bg-gray-50">
                                        <option value="">Anywhere</option>
                                        <option value="Remote" <?php echo $loc_q == 'Remote' ? 'selected' : ''; ?>>Remote Only</option>
                                        <option value="Nigeria" <?php echo $loc_q == 'Nigeria' ? 'selected' : ''; ?>>Nigeria Based</option>
                                    </select>
                                </div>

                                <!-- Job Type (Checkboxes) -->
                                <div class="mb-6">
                                    <label class="font-bold text-sm block mb-3">Job Type</label>
                                    <div class="space-y-2">
                                        <?php 
                                        $types = ['Full-time', 'Contract', 'Internship', 'Freelance'];
                                        foreach($types as $t): 
                                            $checked = in_array($t, (array)$type_q) ? 'checked' : '';
                                        ?>
                                        <label class="flex items-center cursor-pointer">
                                            <input type="checkbox" name="type[]" value="<?php echo $t; ?>" class="form-checkbox h-4 w-4 text-blue-600 rounded" <?php echo $checked; ?>>
                                            <span class="ml-2 text-sm text-gray-600"><?php echo $t; ?></span>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <!-- Experience (Checkboxes) -->
                                <div class="mb-6">
                                    <label class="font-bold text-sm block mb-3">Experience Level</label>
                                    <div class="space-y-2">
                                        <?php 
                                        $levels = ['Entry Level', 'Mid Level', 'Senior', 'Executive'];
                                        foreach($levels as $l): 
                                            $checked = in_array($l, (array)$level_q) ? 'checked' : '';
                                        ?>
                                        <label class="flex items-center cursor-pointer">
                                            <input type="checkbox" name="level[]" value="<?php echo $l; ?>" class="form-checkbox h-4 w-4 text-blue-600 rounded" <?php echo $checked; ?>>
                                            <span class="ml-2 text-sm text-gray-600"><?php echo $l; ?></span>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <button type="submit" class="bg-blue-600 text-white w-full py-2.5 rounded-md font-bold hover:bg-blue-700 transition">Apply Filters</button>
                                <?php if($_GET): ?>
                                    <a href="career.php" class="block text-center mt-3 text-sm text-gray-500 hover:text-red-500">Clear All</a>
                                <?php endif; ?>

                            </form>
                        </div>
                    </div>

                    <!-- RIGHT: Job Listings -->
                    <div class="lg:w-3/4 w-full">
                        
                        <!-- Count & Sort -->
                        <div class="flex justify-between items-center mb-4">
                            <span class="text-sm text-gray-500 font-medium">Found <?php echo $total_jobs; ?> Jobs</span>
                        </div>

                        <!-- Job Grid -->
                        <div class="grid gap-4">
                            
                            <?php if ($result->num_rows > 0): ?>
                                <?php while($row = $result->fetch_assoc()): 
                                    // Smart Badge Logic
                                    $is_new = (strtotime($row['created_at']) > strtotime('-2 days'));
                                    $is_urgent = (strtotime($row['expires_at']) < strtotime('+3 days'));
                                    
                                    // Logo Logic
                                    $has_logo = !empty($row['company_logo']) && strpos($row['company_logo'], 'default') === false;
                                    $logo_path = str_replace("../", "", $row['company_logo']);
                                    $bg_color = 'bg-blue-500'; 
                                    $initial = strtoupper(substr($row['company_name'], 0, 1));
                                    
                                    // --- ROBUST SMART SALARY FORMATTING ---
                                    $salary = "Competitive";
                                    if ($row['salary_min'] > 0) {
                                        // 1. Currency Symbol Map
                                        $curr_map = [
                                            'USD' => '$', 'NGN' => '₦', 'EUR' => '€', 
                                            'GBP' => '£', 'BTC' => '₿', 'ETH' => 'Ξ'
                                        ];
                                        
                                        // 2. Fallback for "0" or empty currency
                                        $code = $row['salary_currency'];
                                        if (empty($code) || $code == '0') $code = 'USD';
                                        
                                        $symbol = $curr_map[$code] ?? $code;

                                        // 3. Smart Number Shortener (e.g. 5,000,000 -> 5M, 120,000 -> 120k)
                                        $min = $row['salary_min'];
                                        $max = $row['salary_max'];

                                        $s_min = ($min >= 1000000) ? round($min/1000000, 1).'M' : (($min >= 1000) ? round($min/1000).'k' : number_format($min));
                                        $s_max = ($max >= 1000000) ? round($max/1000000, 1).'M' : (($max >= 1000) ? round($max/1000).'k' : number_format($max));

                                        $salary = $symbol . $s_min . ' - ' . $symbol . $s_max;
                                    }
                                    
                                    // Location display
                                    $loc_display = ($row['location_type'] == 'Remote') ? "Remote (" . $row['remote_scope'] . ")" : $row['location_city'] . ", " . $row['location_country'];
                                ?>
                                <div class="job-card bg-white p-5 rounded-lg flex flex-col md:flex-row items-start md:items-center gap-5 relative group">
                                    
                                    <!-- Avatar -->
                                    <div class="flex-shrink-0">
                                        <?php if ($has_logo): ?>
                                            <img src="<?php echo htmlspecialchars($logo_path); ?>" class="w-14 h-14 rounded-lg object-contain border p-1 bg-white">
                                        <?php else: ?>
                                            <div class="company-initial <?php echo $bg_color; ?>">
                                                <?php echo $initial; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <!-- Content -->
                                    <div class="flex-1 min-w-0">
                                        <!-- Badges Row -->
                                        <div class="flex gap-2 mb-1">
                                            <?php if($is_new): ?><span class="badge-new text-[10px] px-2 py-0.5 rounded font-bold uppercase">New</span><?php endif; ?>
                                            <?php if($is_urgent): ?><span class="badge-urgent text-[10px] px-2 py-0.5 rounded font-bold uppercase">Closing Soon</span><?php endif; ?>
                                            <?php if($row['is_featured']): ?><span class="bg-yellow-100 text-yellow-700 border border-yellow-200 text-[10px] px-2 py-0.5 rounded font-bold uppercase">Featured</span><?php endif; ?>
                                        </div>

                                        <h3 class="text-lg font-bold text-gray-900 group-hover:text-blue-600 transition">
                                            <a href="job-details.php?slug=<?php echo $row['slug']; ?>">
                                                <?php echo htmlspecialchars($row['title']); ?>
                                            </a>
                                        </h3>
                                        <div class="text-sm text-gray-500 font-medium mb-2"><?php echo htmlspecialchars($row['company_name']); ?></div>
                                        
                                        <div class="flex flex-wrap gap-4 text-xs text-gray-500">
                                            <div class="flex items-center"><ion-icon name="location-outline" class="mr-1"></ion-icon> <?php echo htmlspecialchars($loc_display); ?></div>
                                            <!-- UPDATED SALARY DISPLAY -->
                                            <div class="flex items-center"><ion-icon name="wallet-outline" class="mr-1"></ion-icon> <?php echo $salary; ?></div>
                                            <div class="flex items-center"><ion-icon name="time-outline" class="mr-1"></ion-icon> <?php echo $row['job_type']; ?></div>
                                        </div>
                                    </div>

                                    <!-- Action -->
                                    <div class="mt-4 md:mt-0 w-full md:w-auto">
                                        <a href="job-details.php?slug=<?php echo $row['slug']; ?>" class="block w-full md:w-auto text-center bg-gray-100 text-gray-700 px-6 py-2 rounded-md font-bold hover:bg-blue-600 hover:text-white transition">
                                            View Job
                                        </a>
                                    </div>
                                </div>
                                <?php endwhile; ?>
                            <?php else: ?>
                                
                                <!-- ZERO RESULT STATE -->
                                <div class="bg-white rounded-lg shadow-sm p-12 text-center border border-dashed border-gray-300">
                                    <div class="text-6xl text-gray-200 mb-4"><ion-icon name="search"></ion-icon></div>
                                    <h3 class="text-xl font-bold text-gray-700 mb-2">No jobs found</h3>
                                    <p class="text-gray-500 mb-6">We couldn't find any jobs matching your filters.</p>
                                    <a href="career.php" class="bg-blue-600 text-white px-6 py-2.5 rounded-md font-bold hover:bg-blue-700">Clear All Filters</a>
                                </div>

                            <?php endif; ?>
                        </div>

                        <!-- Pagination -->
                        <?php if ($total_pages > 1): ?>
                        <div class="flex justify-center mt-10 space-x-2">
                            <?php for ($i = 1; $i <= $total_pages; $i++): 
                                $params = $_GET;
                                $params['page'] = $i;
                                $query_str = http_build_query($params);
                            ?>
                                <a href="?<?php echo $query_str; ?>" class="px-4 py-2 rounded-md font-semibold transition <?php echo ($i == $page) ? 'bg-blue-600 text-white' : 'bg-white border text-gray-600 hover:bg-gray-50'; ?>">
                                    <?php echo $i; ?>
                                </a>
                            <?php endfor; ?>
                        </div>
                        <?php endif; ?>

                    </div>

                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php if($is_logged_in) include 'includes/sidebar.php'; ?>

        <!-- MOBILE FILTER OFF-CANVAS -->
        <div id="mobile-filters" uk-offcanvas="overlay: true">
            <div class="uk-offcanvas-bar bg-white text-gray-800 p-6 overflow-y-auto">
                <button class="uk-offcanvas-close" type="button" uk-close></button>
                
                <h3 class="font-bold text-xl mb-6">Filter Jobs</h3>
                
                <form method="GET" action="career.php" class="space-y-6">
                    
                    <!-- 1. Search -->
                    <div>
                        <label class="font-bold text-sm block mb-2 text-gray-700">Keywords</label>
                        <div class="relative">
                            <input type="text" name="q" value="<?php echo htmlspecialchars($search_q); ?>" class="w-full border border-gray-300 rounded p-2 pl-9 focus:border-blue-500 transition" placeholder="Job title...">
                            <ion-icon name="search" class="absolute left-3 top-3 text-gray-400"></ion-icon>
                        </div>
                    </div>

                    <!-- 2. Location -->
                    <div>
                        <label class="font-bold text-sm block mb-2 text-gray-700">Location</label>
                        <select name="loc" class="w-full border border-gray-300 rounded p-2 bg-white focus:border-blue-500 transition">
                            <option value="">Any Location</option>
                            <option value="Remote" <?php echo $loc_q == 'Remote' ? 'selected' : ''; ?>>Remote Only</option>
                            <option value="Nigeria" <?php echo $loc_q == 'Nigeria' ? 'selected' : ''; ?>>Nigeria Based</option>
                        </select>
                    </div>

                    <hr class="border-gray-100">

                    <!-- 3. Job Type (Checkboxes) -->
                    <div>
                        <label class="font-bold text-sm block mb-3 text-gray-700">Job Type</label>
                        <div class="space-y-3">
                            <?php 
                            $types = ['Full-time', 'Contract', 'Internship', 'Freelance'];
                            foreach($types as $t): 
                                $checked = in_array($t, (array)$type_q) ? 'checked' : '';
                            ?>
                            <label class="flex items-center cursor-pointer">
                                <input type="checkbox" name="type[]" value="<?php echo $t; ?>" class="form-checkbox h-5 w-5 text-blue-600 rounded border-gray-300 focus:ring-blue-500" <?php echo $checked; ?>>
                                <span class="ml-3 text-sm text-gray-600"><?php echo $t; ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <hr class="border-gray-100">

                    <!-- 4. Experience Level (Checkboxes) -->
                    <div>
                        <label class="font-bold text-sm block mb-3 text-gray-700">Experience Level</label>
                        <div class="space-y-3">
                            <?php 
                            $levels = ['Entry Level', 'Mid Level', 'Senior', 'Executive'];
                            foreach($levels as $l): 
                                $checked = in_array($l, (array)$level_q) ? 'checked' : '';
                            ?>
                            <label class="flex items-center cursor-pointer">
                                <input type="checkbox" name="level[]" value="<?php echo $l; ?>" class="form-checkbox h-5 w-5 text-blue-600 rounded border-gray-300 focus:ring-blue-500" <?php echo $checked; ?>>
                                <span class="ml-3 text-sm text-gray-600"><?php echo $l; ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="pt-4">
                        <button type="submit" class="bg-blue-600 text-white w-full py-3 rounded-md font-bold hover:bg-blue-700 shadow-md transition">
                            Show Results
                        </button>
                        <a href="career.php" class="block text-center mt-3 text-sm text-gray-500 underline">Reset Filters</a>
                    </div>

                </form>
            </div>
        </div>
        
    </div>

    <?php include 'includes/footer.php'; ?>

</body>
</html>