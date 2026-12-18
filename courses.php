<?php
session_start();
require_once 'db.php';

// 1. User State
$is_logged_in = isset($_SESSION['user_id']);
$user_id = $is_logged_in ? $_SESSION['user_id'] : 0;

// Fetch Dynamic Store Currency Symbol
$sym_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'currency_symbol' LIMIT 1");
$currency_symbol = $sym_res ? ($sym_res->fetch_assoc()['setting_value'] ?? '₦') : '₦';

// 2. Filter Logic
$where_sql = "status = 'Active'";
$search_q = isset($_GET['q']) ? trim($_GET['q']) : '';
$category_q = isset($_GET['category']) ? trim($_GET['category']) : '';
$level_q = isset($_GET['level']) ? trim($_GET['level']) : '';
$price_q = isset($_GET['price']) ? trim($_GET['price']) : '';

if (!empty($search_q)) {
    $safe_q = $conn->real_escape_string($search_q);
    $where_sql .= " AND (title LIKE '%$safe_q%' OR short_description LIKE '%$safe_q%')";
}

if (!empty($category_q) && $category_q != 'All') {
    $safe_cat = $conn->real_escape_string($category_q);
    $where_sql .= " AND category = '$safe_cat'";
}

if (!empty($level_q)) {
    $safe_lvl = $conn->real_escape_string($level_q);
    $where_sql .= " AND level = '$safe_lvl'";
}

if ($price_q == 'free') {
    $where_sql .= " AND price = 0";
} elseif ($price_q == 'paid') {
    $where_sql .= " AND price > 0";
}

// 3. Pagination
$limit = 12;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $limit;

$count_sql = "SELECT COUNT(*) as total FROM courses WHERE $where_sql";
$total_rows = $conn->query($count_sql)->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

// 4. Fetch Main Course Grid
$sql = "SELECT * FROM courses WHERE $where_sql ORDER BY created_at DESC LIMIT $offset, $limit";
$result = $conn->query($sql);

// 5. Fetch Featured Courses
$feat_sql = "SELECT * FROM courses WHERE status = 'Active' ORDER BY RAND() LIMIT 6";
$feat_result = $conn->query($feat_sql);

// 6. Fetch Categories
$cat_res = $conn->query("SELECT DISTINCT category FROM courses WHERE status = 'Active'");
$all_cats = [];
while($c = $cat_res->fetch_assoc()) $all_cats[] = $c['category'];
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Explore Courses - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">

    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        html.night-mode body, html.night-mode .bg-white, html.night-mode .main_content { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .border-gray-200 { border-color: #374151 !important; }
        html.night-mode .card { background-color: #111827 !important; border: 1px solid #374151; }
        html.night-mode select, html.night-mode input { background-color: #111827 !important; color: white !important; border-color: #374151 !important; }

        /* LIFT ASK EVA ON MOBILE (Fix for Screenshot 2) */
        @media (max-width: 768px) {
            #ask-eva-btn, .ask-eva-floating, [id*="ask-eva"], [class*="ask-eva"] {
                bottom: 85px !important;
                z-index: 9999 !important;
            }
        }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="<?php echo $is_logged_in ? 'is-verticle' : ''; ?>">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container md:space-y-10 space-y-5">
                
                <!-- HERO & NAV -->
                <div>
                    <div class="mb-2 flex justify-between items-end">
                        <div>
                            <div class="text-xl font-semibold"> Explore Learning </div>
                            <div class="text-sm mt-2 text-gray-500"> Build digital skills in Web3, data, cybersecurity, and modern careers.</div>
                        </div>
                        <div class="hidden sm:block">
                            <form action="" method="GET" class="relative">
                                <input type="text" name="q" class="bg-gray-100 h-10 px-5 pr-10 rounded-full text-sm focus:outline-none" placeholder="Search..." value="<?php echo htmlspecialchars($search_q); ?>">
                                <button type="submit" class="absolute right-0 top-0 mt-3 mr-4">
                                  <ion-icon name="search"></ion-icon>
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Category Tabs -->
                    <nav class="cd-secondary-nav border-b md:m-0 -mx-4 nav-small">
                        <ul>
                            <li class="<?php echo ($category_q == '') ? 'active' : ''; ?>"><a href="courses.php" class="lg:px-2"> All </a></li>
                            <?php foreach($all_cats as $cat): ?>
                            <li class="<?php echo ($category_q == $cat) ? 'active' : ''; ?>">
                                <a href="?category=<?php echo urlencode($cat); ?>" class="lg:px-2"> <?php echo htmlspecialchars($cat); ?> </a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </nav>
    
                    <!-- FEATURED SLIDER -->
                    <?php if(empty($search_q) && empty($category_q)): ?>
                    <div class="mt-3">
                        <h4 class="py-3 border-b font-semibold text-gray-700 mx-1 mb-4"> <ion-icon name="star" class="text-yellow-500 mr-2"></ion-icon> Featured Today </h4>
                        <div class="relative" uk-slider="finite: true">
                            <div class="uk-slider-container px-1 py-3">
                                <ul class="uk-slider-items uk-child-width-1-3@m uk-child-width-1-2@s uk-grid-small uk-grid">
                                    <?php while($feat = $feat_result->fetch_assoc()): 
                                        $f_img = !empty($feat['thumbnail']) ? str_replace("../", "", $feat['thumbnail']) : "assets/images/courses/img-1.jpg";
                                        $f_p     = floatval($feat['price'] ?? 0);
                                        $f_orig  = floatval($feat['original_price'] ?? 0);
                                        $f_price = ($f_p > 0) ? htmlspecialchars($currency_symbol) . number_format($f_p, 2) : 'Free';
                                        $f_slash = ($f_orig > $f_p && $f_orig > 0) ? ' <del class="text-xs text-gray-400 font-normal ml-1">' . htmlspecialchars($currency_symbol) . number_format($f_orig, 2) . '</del>' : '';
										
                                        
                                        $lid = $feat['id'];
                                        $lc = $conn->query("SELECT COUNT(*) FROM lessons WHERE course_id = $lid")->fetch_row()[0];
                                        $creator_name = !empty($feat['instructor_name']) ? $feat['instructor_name'] : 'Crypto Evangelist Hub';
                                    ?>
                                    <li>
                                        <a href="course-details.php?id=<?php echo $feat['id']; ?>" class="uk-link-reset">
                                            <div class="card uk-transition-toggle">
                                                <div class="card-media h-40">
                                                    <div class="card-media-overly"></div>
                                                    <img src="<?php echo htmlspecialchars($f_img); ?>" alt="" class="w-full h-full object-cover">
                                                    <span class="icon-play"></span>
                                                </div>
                                                <div class="card-body p-4">
                                                    <div class="font-semibold line-clamp-2"> <?php echo htmlspecialchars($feat['title']); ?> </div>
                                                    <div class="flex space-x-2 items-center text-sm pt-3 text-gray-500">
                                                        <div> <?php echo htmlspecialchars($feat['level']); ?> </div>
                                                        <div> · </div>
                                                        <div> <?php echo $lc; ?> lectures </div>
                                                    </div>
                                                    <div class="pt-1 flex items-center justify-between">
                                                        <div class="text-xs font-semibold text-gray-600 truncate max-w-[130px]"> <?php echo htmlspecialchars($creator_name); ?> </div>
                                                        <div class="text-base font-bold text-blue-600"><?php echo $f_price . $f_slash; ?> </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </a>
                                    </li>
                                    <?php endwhile; ?>
                                </ul>

                                <a class="absolute bg-white top-1/4 flex items-center justify-center p-2 -left-4 rounded-full shadow-md text-xl w-9 z-10 dark:bg-gray-800 dark:text-white" href="#" uk-slider-item="previous"> <i class="icon-feather-chevron-left"></i></a>
                                <a class="absolute bg-white top-1/4 flex items-center justify-center p-2 -right-4 rounded-full shadow-md text-xl w-9 z-10 dark:bg-gray-800 dark:text-white" href="#" uk-slider-item="next"> <i class="icon-feather-chevron-right"></i></a>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- MAIN COURSE LIST -->
                <div>
                    <div class="md:flex justify-between items-center mb-8 pt-4 border-t">
                        <div>
                            <div class="text-xl font-semibold"> All Courses </div>
                            <div class="text-sm mt-2 font-medium text-gray-500 leading-6"> 
                                Showing <?php echo $result->num_rows; ?> results based on your filters.
                            </div>
                        </div>
    
                        <div class="flex items-center justify-end">
                            <a href="#" class="bg-gray-100 border ml-2 px-3 py-2 rounded-md hover:bg-gray-200 transition" uk-toggle="target: #course-filter;flip: true"> 
                                <span class="flex items-center gap-2"><svg class="w-4 h-4" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M3 3a1 1 0 011-1h12a1 1 0 011 1v3a1 1 0 01-.293.707L12 11.414V15a1 1 0 01-.293.707l-2 2A1 1 0 018 17v-5.586L3.293 6.707A1 1 0 013 6V3z" clip-rule="evenodd"></path></svg> Filter</span>
                            </a>
                        </div>
                    </div>
                  
                    <!-- GRID -->
                    <div class="grid lg:grid-cols-3 md:grid-cols-2 gap-5">
                        <?php if ($result->num_rows > 0): ?>
                            <?php while($row = $result->fetch_assoc()): 
                                $img = !empty($row['thumbnail']) ? str_replace("../", "", $row['thumbnail']) : "assets/images/courses/img-1.jpg";
                                $c_p     = floatval($row['price'] ?? 0);
                                $c_orig  = floatval($row['original_price'] ?? 0);
                                $price   = ($c_p > 0) ? htmlspecialchars($currency_symbol) . number_format($c_p, 2) : 'Free';
                                $c_slash = ($c_orig > $c_p && $c_orig > 0) ? ' <del class="text-xs text-gray-400 font-normal ml-1">' . htmlspecialchars($currency_symbol) . number_format($c_orig, 2) . '</del>' : '';
                                $cid = $row['id'];
                                $creator_name = !empty($row['instructor_name']) ? $row['instructor_name'] : 'Crypto Evangelist Hub';
                                
                                $l_count = $conn->query("SELECT COUNT(*) FROM lessons WHERE course_id = $cid")->fetch_row()[0];

                                $link = "course-details.php?id=$cid";
                                if($is_logged_in) {
                                    $check = $conn->query("SELECT id FROM enrollments WHERE user_id = $user_id AND course_id = $cid");
                                    if($check->num_rows > 0) {
                                        $link = "course-watch.php?id=$cid";
                                    }
                                }
                            ?>
                            <a href="<?php echo $link; ?>" class="uk-link-reset">
                                <div class="card uk-transition-toggle flex flex-col h-full">
                                    <div class="card-media h-40">
                                        <div class="card-media-overly"></div>
                                        <img src="<?php echo htmlspecialchars($img); ?>" alt="" class="w-full h-full object-cover">
                                        <span class="icon-play"></span>
                                    </div>
                                    <div class="card-body p-4 flex-1 flex flex-col">
                                        <div class="font-semibold line-clamp-2 mb-2"> <?php echo htmlspecialchars($row['title']); ?> </div>
                                        <div class="flex space-x-2 items-center text-sm text-gray-500 mb-4">
                                            <div> <?php echo htmlspecialchars($row['level']); ?> </div>
                                            <div>·</div>
                                            <div> <?php echo $l_count; ?> lectures </div>
                                        </div>
                                        <div class="pt-1 flex items-center justify-between mt-auto">
                                            <!-- CLEAN CREATOR NAME (No more raw username) -->
                                            <div class="text-xs font-semibold text-gray-600 truncate max-w-[130px]"> <?php echo htmlspecialchars($creator_name); ?> </div>
                                            <div class="text-base font-bold text-blue-600"> <?php echo $price . $c_slash; ?> </div>
                                        </div>
                                    </div>
                                </div>
                            </a>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="col-span-3 text-center py-10">
                                <p class="text-gray-500">No courses found matching your criteria.</p>
                                <a href="courses.php" class="text-blue-500 hover:underline">Clear Filters</a>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Pagination -->
                    <?php if ($total_pages > 1): ?>
                    <div class="flex justify-center mt-9 space-x-2 text-base font-semibold text-gray-400 items-center">
                        <?php if ($page > 1): ?>
                        <a href="?page=<?php echo $page - 1; ?>&q=<?php echo $search_q; ?>&category=<?php echo $category_q; ?>" class="py-1 px-3 bg-gray-200 rounded text-gray-600">Prev</a>
                        <?php endif; ?>
                        
                        <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                            <a href="?page=<?php echo $i; ?>&q=<?php echo $search_q; ?>&category=<?php echo $category_q; ?>" class="py-1 px-3 rounded <?php echo ($i == $page) ? 'bg-blue-600 text-white' : 'bg-gray-200'; ?>"> <?php echo $i; ?></a>
                        <?php endfor; ?>

                        <?php if ($page < $total_pages): ?>
                        <a href="?page=<?php echo $page + 1; ?>&q=<?php echo $search_q; ?>&category=<?php echo $category_q; ?>" class="py-1 px-3 bg-gray-200 rounded text-gray-600">Next</a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                </div>
            </div>

            <!-- OFFCANVAS FILTER FORM -->
            <div id="course-filter" uk-offcanvas="mode: reveal; overlay: true; flip: true">
                <div class="uk-offcanvas-bar bg-white lg:w-[400px] w-[90vw] overflow-hidden flex justify-between flex-col shadow-2xl !p-0">
                    <form method="GET" action="courses.php" class="h-full flex flex-col w-full">
                        <div class="px-6 py-5 flex items-center shadow-sm border-b border-gray-100 bg-white z-10">
                            <ion-icon name="arrow-back" class="text-2xl text-gray-500 hover:text-gray-900 uk-offcanvas-close cursor-pointer transition mr-4"></ion-icon>
                            <h3 class="font-bold text-lg text-gray-900 m-0"> Filter Courses </h3>
                        </div>
                        
                        <div class="p-6 flex-1 overflow-y-auto bg-gray-50/50">
                            <input type="hidden" name="q" value="<?php echo htmlspecialchars($search_q); ?>">
                            <input type="hidden" name="category" value="<?php echo htmlspecialchars($category_q); ?>">

                            <div class="mb-10">
                                <h3 class="font-bold text-gray-900 text-base mb-4"> Skill Level </h3>
                                <div class="flex flex-wrap gap-x-6 gap-y-4">
                                    <label class="flex items-center gap-2 cursor-pointer group">
                                        <input name="level" type="radio" value="" <?php echo ($level_q == '') ? 'checked' : ''; ?> class="w-4 h-4 text-blue-600">
                                        <span class="text-sm font-medium text-gray-600">All Levels</span>
                                    </label>
                                    <label class="flex items-center gap-2 cursor-pointer group">
                                        <input name="level" type="radio" value="Beginner" <?php echo ($level_q == 'Beginner') ? 'checked' : ''; ?> class="w-4 h-4 text-blue-600">
                                        <span class="text-sm font-medium text-gray-600">Beginner</span>
                                    </label>
                                    <label class="flex items-center gap-2 cursor-pointer group">
                                        <input name="level" type="radio" value="Intermediate" <?php echo ($level_q == 'Intermediate') ? 'checked' : ''; ?> class="w-4 h-4 text-blue-600">
                                        <span class="text-sm font-medium text-gray-600">Intermediate</span>
                                    </label>
                                    <label class="flex items-center gap-2 cursor-pointer group">
                                        <input name="level" type="radio" value="Advanced" <?php echo ($level_q == 'Advanced') ? 'checked' : ''; ?> class="w-4 h-4 text-blue-600">
                                        <span class="text-sm font-medium text-gray-600">Advanced</span>
                                    </label>
                                </div>
                            </div>

                            <div>
                                <h3 class="font-bold text-gray-900 text-base mb-4"> Pricing </h3>
                                <div class="flex flex-wrap gap-x-6 gap-y-4">
                                    <label class="flex items-center gap-2 cursor-pointer group">
                                        <input name="price" type="radio" value="" <?php echo ($price_q == '') ? 'checked' : ''; ?> class="w-4 h-4 text-blue-600">
                                        <span class="text-sm font-medium text-gray-600">Any Price</span>
                                    </label>
                                    <label class="flex items-center gap-2 cursor-pointer group">
                                        <input name="price" type="radio" value="free" <?php echo ($price_q == 'free') ? 'checked' : ''; ?> class="w-4 h-4 text-blue-600">
                                        <span class="text-sm font-medium text-gray-600">Free</span>
                                    </label>
                                    <label class="flex items-center gap-2 cursor-pointer group">
                                        <input name="price" type="radio" value="paid" <?php echo ($price_q == 'paid') ? 'checked' : ''; ?> class="w-4 h-4 text-blue-600">
                                        <span class="text-sm font-medium text-gray-600">Paid</span>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="p-6 border-t border-gray-100 bg-white grid grid-cols-2 gap-4 z-10">
                            <a href="courses.php" class="bg-gray-100 text-gray-700 py-3 rounded-lg text-center text-sm font-bold hover:bg-gray-200 transition"> Reset </a>
                            <button type="submit" class="bg-blue-600 text-white py-3 rounded-lg text-sm font-bold hover:bg-blue-700 transition shadow-lg shadow-blue-600/30"> Apply </button>
                        </div>
                    </form>
                </div>
            </div>

            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php if($is_logged_in) include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>
</body>
</html>