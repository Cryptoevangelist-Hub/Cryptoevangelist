<?php
session_start();
require_once 'db.php';

// 1. HELPER FUNCTION: Time Ago
function time_elapsed_string($datetime, $full = false) {
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);

    $diff->w = floor($diff->d / 7);
    $diff->d -= $diff->w * 7;

    $string = array(
        'y' => 'year', 'm' => 'month', 'w' => 'week',
        'd' => 'day', 'h' => 'hour', 'i' => 'minute', 's' => 'second',
    );
    foreach ($string as $k => &$v) {
        if ($diff->$k) {
            $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
        } else {
            unset($string[$k]);
        }
    }

    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'just now';
}

// 2. USER STATE
$is_logged_in = isset($_SESSION['user_id']);
$current_user_avatar = $is_logged_in && isset($_SESSION['avatar']) ? $_SESSION['avatar'] : 'assets/images/avatars/placeholder.png';

// 3. FILTER LOGIC
$filter = isset($_GET['filter']) ? $_GET['filter'] : 'recent';
$category_slug = isset($_GET['category']) ? $_GET['category'] : '';
$search_query = isset($_GET['q']) ? trim($_GET['q']) : '';

$where_sql = "1=1";
$order_sql = "t.is_pinned DESC, t.created_at DESC"; // Default: Pinned first, then new

// Filter by Category
if (!empty($category_slug)) {
    $cat_id_sql = "SELECT id FROM forum_categories WHERE slug = '" . $conn->real_escape_string($category_slug) . "'";
    $cat_id_res = $conn->query($cat_id_sql);
    if ($cat_id_res->num_rows > 0) {
        $cat_id = $cat_id_res->fetch_assoc()['id'];
        $where_sql .= " AND t.category_id = $cat_id";
    }
}

// Filter by Search
if (!empty($search_query)) {
    $safe_q = $conn->real_escape_string($search_query);
    $where_sql .= " AND (t.title LIKE '%$safe_q%' OR t.content LIKE '%$safe_q%')";
}

// Filter Tabs
switch ($filter) {
    case 'popular':
        $order_sql = "t.views DESC, reply_count DESC";
        break;
    case 'unanswered':
        // We handle this via HAVING clause in the main query or a specific WHERE
        // For simplicity in this structure, we'll order by least replies
        $order_sql = "reply_count ASC, t.created_at DESC"; 
        break;
    case 'featured':
        $where_sql .= " AND t.is_pinned = 1";
        break;
    default: // recent
        $order_sql = "t.is_pinned DESC, t.created_at DESC";
}

// ------------------------------------
// 4. PAGINATION ENGINE (NEW)
// ------------------------------------
$limit = 20; // Posts per page
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($page - 1) * $limit;

// Count Total Threads (To know if we need a "Load More" button)
// We use the same $where_sql to count filtered results
$count_sql = "SELECT COUNT(*) as total 
              FROM forum_threads t 
              JOIN forum_categories c ON t.category_id = c.id 
              WHERE $where_sql";
$total_rows = $conn->query($count_sql)->fetch_assoc()['total'];
$total_pages = ceil($total_rows / $limit);

// FETCH THREADS (With OFFSET)
$sql = "SELECT t.*, 
               c.title as cat_title, c.slug as cat_slug, c.color as cat_color,
               u.username, u.avatar, u.role,
               (SELECT COUNT(*) FROM forum_replies WHERE thread_id = t.id) as reply_count
        FROM forum_threads t
        JOIN forum_categories c ON t.category_id = c.id
        JOIN users u ON t.user_id = u.id
        WHERE $where_sql
        ORDER BY $order_sql
        LIMIT $offset, $limit"; // <--- Updated Limit

$threads_result = $conn->query($sql);

// 5. FETCH SIDEBAR DATA (Categories & Top Contributors)
$cats_result = $conn->query("SELECT * FROM forum_categories ORDER BY title ASC");
// Fetch Top Users + Their Best Badge Name
$top_users_sql = "
    SELECT u.id, u.username, u.avatar, u.reputation, u.role, u.title_tag,
    (SELECT b.name FROM user_badges ub 
     JOIN badges b ON ub.badge_id = b.id 
     WHERE ub.user_id = u.id 
     ORDER BY b.criteria_value DESC LIMIT 1) as top_badge
    FROM users u
    ORDER BY u.reputation DESC 
    LIMIT 5";
$top_users_res = $conn->query($top_users_sql);

?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Community Forum - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- Night Mode -->
    <script>
        if (localStorage.getItem('gmtNightMode')) {
            document.documentElement.className += ' night-mode';
        }
    </script>
    <style>
        /* Night Mode Overrides */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-400 { color: #9ca3af !important; }
        html.night-mode .border-gray-100 { border-color: #374151 !important; }
        html.night-mode .hover\:bg-gray-50:hover { background-color: #111827 !important; }
        
        /* Category Badges */
        .cat-badge { font-size: 0.7rem; padding: 2px 8px; border-radius: 4px; font-weight: 600; text-transform: uppercase; }
        .cat-blue { background: #dbeafe; color: #1e40af; }
        .cat-green { background: #d1fae5; color: #065f46; }
        .cat-red { background: #fee2e2; color: #991b1b; }
        .cat-purple { background: #f3e8ff; color: #6b21a8; }
        .cat-yellow { background: #fef3c7; color: #92400e; }
    </style>
</head>

<body>

    <div id="wrapper" class="<?php echo $is_logged_in ? 'is-verticle' : ''; ?>">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <!-- Page Header & Actions -->
                <div class="flex justify-between items-end mb-6">
                    <div>
                        <div class="text-3xl font-bold mb-1"> Community Forum </div>
                        <p class="text-gray-500">  Learn together. Ask questions. Share insights as you build real digital skills. </p>
                    </div>
                    <?php if($is_logged_in): ?>
                        <a href="forum-create.php" class="bg-blue-600 text-white px-6 py-2.5 rounded-md font-semibold hover:bg-blue-700 shadow-md transition flex items-center">
                            <ion-icon name="add-circle-outline" class="mr-2 text-xl"></ion-icon> Start a Discussion

                        </a>
                    <?php else: ?>
                        <a href="login.php" class="bg-gray-200 text-gray-700 px-6 py-2.5 rounded-md font-semibold hover:bg-gray-300 transition">
                            Login to Post
                        </a>
                    <?php endif; ?>
                </div>

                <!-- Navigation Tabs -->
                <nav class="cd-secondary-nav border-b md:m-0 nav-small">
                    <ul>
                        <li class="<?php echo $filter == 'recent' ? 'active' : ''; ?>"><a href="forum.php?filter=recent" class="lg:px-2"> Recent </a></li>
                        <li class="<?php echo $filter == 'popular' ? 'active' : ''; ?>"><a href="forum.php?filter=popular" class="lg:px-2"> Popular </a></li>
                        <li class="<?php echo $filter == 'featured' ? 'active' : ''; ?>"><a href="forum.php?filter=featured" class="lg:px-2"> Featured </a></li>
                        <li class="<?php echo $filter == 'unanswered' ? 'active' : ''; ?>"><a href="forum.php?filter=unanswered" class="lg:px-2"> Unanswered </a></li>
                    </ul>
                </nav>

                <div class="lg:flex lg:space-x-12 mt-5">
                    
                    <!-- LEFT COLUMN: THREAD LIST -->
                    <div class="lg:w-2/3 flex-shirink-0">
                        
                        <?php if(!empty($search_query)): ?>
                            <div class="mb-4 text-gray-500">Showing results for: <strong><?php echo htmlspecialchars($search_query); ?></strong> <a href="forum.php" class="text-blue-500 ml-2 text-sm">Clear</a></div>
                        <?php endif; ?>

                        <ul class="card divide-y divide-gray-100 sm:m-0 -mx-5 shadow-md rounded-md overflow-hidden bg-white">
                            
                            <?php if ($threads_result && $threads_result->num_rows > 0): ?>
                                <?php while($thread = $threads_result->fetch_assoc()): 
                                    $t_avatar = !empty($thread['avatar']) ? $thread['avatar'] : 'assets/images/avatars/placeholder.png';
                                    $t_avatar = str_replace("../", "", $t_avatar); // Clean path
                                    $reply_count = $thread['reply_count'];
                                    
                                    // Clean Description snippet
                                    $snippet = strip_tags(html_entity_decode($thread['content']));
                                    if(strlen($snippet) > 120) $snippet = substr($snippet, 0, 120) . "...";
                                ?>
                                <li>
                                    <div class="flex items-start space-x-5 p-7 hover:bg-gray-50 transition relative group">
                                        
                                        <!-- Avatar -->
                                        <img src="<?php echo htmlspecialchars($t_avatar); ?>" alt="" class="w-12 h-12 rounded-full border border-gray-200 object-cover flex-shrink-0">
                                        
                                        <div class="flex-1 min-w-0">
                                            
                                            <!-- Title & Badge -->
                                            <div class="flex items-center gap-2 mb-1">
                                                <?php if($thread['is_pinned']): ?>
                                                    <ion-icon name="pin" class="text-blue-500 text-sm transform rotate-45"></ion-icon>
                                                <?php endif; ?>
                                                
                                                <!-- 1. TITLE LINK -->
                                                <a href="forum-thread.php?slug=<?php echo $thread['slug']; ?>" class="text-lg font-semibold line-clamp-1 hover:text-blue-600 transition text-gray-800">
                                                    <?php echo htmlspecialchars($thread['title']); ?>
                                                </a>
                                                
                                                <?php if($thread['is_solved']): ?>
                                                    <span class="bg-green-100 text-green-600 text-[10px] px-2 py-0.5 rounded-full font-bold border border-green-200">SOLVED</span>
                                                <?php endif; ?>
                                            </div>

                                            <!-- Meta Data -->
                                            <p class="text-sm text-gray-400 mb-2 flex items-center gap-2 flex-wrap"> 
                                                <span>Posted by: 
                                                    <!-- 2. AUTHOR LINK -->
                                                    <a href="profile-public.php?username=<?php echo urlencode($thread['username']); ?>" class="font-medium text-gray-600 hover:text-blue-600 hover:underline transition">
                                                        <?php echo htmlspecialchars($thread['username']); ?>
                                                    </a>
                                                </span>
                                                <span>&bull;</span>
                                                <span><?php echo time_elapsed_string($thread['created_at']); ?></span>
                                                <span>&bull;</span>
                                                
                                                <!-- 3. CATEGORY LINK -->
                                                <a href="forum.php?category=<?php echo $thread['cat_slug']; ?>" class="cat-badge cat-<?php echo $thread['cat_color']; ?> hover:opacity-80 transition">
                                                    <?php echo htmlspecialchars($thread['cat_title']); ?>
                                                </a>
                                            </p>
                                            
                                            <!-- Snippet (Description) -->
                                            <!-- 4. MAKE SNIPPET CLICKABLE TO THREAD -->
                                            <a href="forum-thread.php?slug=<?php echo $thread['slug']; ?>" class="block leading-6 line-clamp-2 mt-1 text-gray-500 text-sm hover:text-gray-700">
                                                <?php echo $snippet; ?>
                                            </a>
                                        </div>

                                        <!-- Stats (Right Side) -->
                                        <div class="sm:flex flex-col items-end space-y-2 hidden min-w-[60px]">
                                            <div class="flex items-center space-x-1 text-gray-500" title="Replies">
                                                <ion-icon name="chatbubbles-outline" class="text-lg"></ion-icon>
                                                <span class="text-lg font-semibold"> <?php echo $reply_count; ?> </span>
                                            </div>
                                            <div class="flex items-center space-x-1 text-gray-400 text-xs" title="Views">
                                                <ion-icon name="eye-outline"></ion-icon>
                                                <span> <?php echo $thread['views']; ?> </span>
                                            </div>
                                        </div>

                                    </div>
                                </li>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <li class="p-10 text-center text-gray-500">
                                    <div class="mb-4 text-4xl opacity-30"><ion-icon name="chatbubbles-off-outline"></ion-icon></div>
                                    <h3 class="text-lg font-medium">No discussions found.</h3>
                                    <p class="text-sm">Be the first to start a conversation in this category!</p>
                                </li>
                            <?php endif; ?>
                        </ul>

                       <!-- Pagination (Dynamic) -->
                        <?php if($page < $total_pages): 
                            // Rebuild URL parameters to keep filters active
                            $params = $_GET;
                            $params['page'] = $page + 1;
                            $next_link = "?" . http_build_query($params);
                        ?>
                        <div class="mt-8 flex justify-center">
                            <a href="<?php echo $next_link; ?>" class="bg-white border px-6 py-2.5 rounded-md shadow-sm text-sm font-bold text-gray-700 hover:bg-gray-50 transition flex items-center"> 
                                Load Next Page <ion-icon name="arrow-forward-outline" class="ml-2"></ion-icon>
                            </a>
                        </div>
                        <?php elseif($total_rows > $limit): ?>
                            <!-- Show "End of List" only if we actually had pagination -->
                            <div class="mt-8 text-center text-gray-400 text-sm">No more discussions to load.</div>
                        <?php endif; ?>
                      
                    </div>
  
                    <!-- RIGHT COLUMN: SIDEBAR -->
                    <div class="lg:w-1/3 pt-5 space-y-8">
                        
                        <!-- Search Widget -->
                        <div class="bg-white rounded-md shadow p-4">
                            <form action="forum.php" method="GET" class="relative">
                                <input type="text" name="q" class="w-full pl-10 pr-3 py-2 border rounded-md bg-gray-50 focus:bg-white focus:ring-2 focus:ring-blue-500 focus:border-blue-500 transition" placeholder="Search topics...">
                                <ion-icon name="search-outline" class="absolute left-3 top-3 text-gray-400 text-lg"></ion-icon>
                            </form>
                        </div>

                        <!-- Categories Widget -->
                        <div class="bg-white rounded-md shadow p-5">
                            <h3 class="text-lg font-semibold mb-4"> Categories </h3>
                            <div class="space-y-2">
                                <a href="forum.php" class="flex items-center justify-between p-2 rounded hover:bg-gray-50 <?php echo $category_slug == '' ? 'bg-blue-50 text-blue-600' : 'text-gray-600'; ?>">
                                    <span class="font-medium">All Topics</span>
                                </a>
                                <?php while($cat = $cats_result->fetch_assoc()): 
                                    $active = ($category_slug == $cat['slug']) ? 'bg-blue-50 text-blue-600' : 'text-gray-600';
                                ?>
                                <a href="forum.php?category=<?php echo $cat['slug']; ?>" class="flex items-center justify-between p-2 rounded hover:bg-gray-50 transition <?php echo $active; ?>">
                                    <div class="flex items-center">
                                        <div class="w-2 h-2 rounded-full mr-3 bg-<?php echo $cat['color']; ?>-500"></div>
                                        <span class="font-medium"><?php echo htmlspecialchars($cat['title']); ?></span>
                                    </div>
                                </a>
                                <?php endwhile; ?>
                            </div>
                        </div>
  
                        <!-- Top Contributors Widget -->
                        <div class="bg-white rounded-md shadow p-5">
                            <h2 class="text-lg font-semibold mb-2"> Top Contributors </h2>
                            <p class="text-xs text-gray-400 mb-4"> Ranked by community reputation. </p>
                            
                            <ul class="space-y-4">
                                <?php if ($top_users_res->num_rows > 0): ?>
                                    <?php 
                                    $rank = 1;
                                    // Reset pointer just in case
                                    $top_users_res->data_seek(0);
                                    while($u = $top_users_res->fetch_assoc()): 
                                        $u_avatar = !empty($u['avatar']) ? $u['avatar'] : 'assets/images/avatars/placeholder.png';
                                        $u_avatar = str_replace("../", "", $u_avatar);
                                        
                                        // Rank Badge Color
                                        $rank_color = "bg-gray-100 text-gray-500";
                                        if($rank == 1) $rank_color = "bg-yellow-100 text-yellow-600";
                                        if($rank == 2) $rank_color = "bg-gray-200 text-gray-700";
                                        if($rank == 3) $rank_color = "bg-orange-100 text-orange-600";

                                        // DISPLAY TITLE LOGIC (Title Tag > Role)
                                        // DISPLAY PRIORITY: Top Badge > Title Tag > Role
if (!empty($u['top_badge'])) {
    $display_title = $u['top_badge'];
} elseif (!empty($u['title_tag'])) {
    $display_title = $u['title_tag'];
} else {
    $display_title = $u['role'];
}
                                    ?>
                                    <li>
                                        <a href="profile-public.php?username=<?php echo urlencode($u['username']); ?>" class="flex items-center space-x-3 group hover:bg-gray-50 p-2 -mx-2 rounded transition">
                                            
                                            <!-- Avatar & Rank -->
                                            <div class="relative">
                                                <img src="<?php echo htmlspecialchars($u_avatar); ?>" alt="" class="w-10 h-10 rounded-full object-cover border border-gray-100 group-hover:border-blue-200 transition">
                                                <div class="absolute -bottom-1 -right-1 w-5 h-5 <?php echo $rank_color; ?> rounded-full flex items-center justify-center text-[10px] font-bold border border-white">
                                                    <?php echo $rank; ?>
                                                </div>
                                            </div>

                                            <!-- Name & Title -->
                                            <div class="flex-1 min-w-0">
                                                <span class="font-bold text-sm block truncate text-gray-700 group-hover:text-blue-600 transition"> 
                                                    <?php echo htmlspecialchars($u['username']); ?> 
                                                </span>
                                                <div class="text-xs text-blue-500 font-medium uppercase tracking-wide"> 
                                                    <?php echo htmlspecialchars($display_title); ?> 
                                                </div>
                                            </div>

                                            <!-- Reputation -->
                                            <div class="flex items-center space-x-1 text-yellow-500" title="Reputation">
                                                <ion-icon name="diamond" class="text-sm"></ion-icon>
                                                <span class="text-sm font-bold text-gray-600"> <?php echo $u['reputation']; ?> </span>
                                            </div>
                                        </a>
                                    </li>
                                    <?php $rank++; endwhile; ?>
                                <?php else: ?>
                                    <li class="text-sm text-gray-500 italic">No contributors yet.</li>
                                <?php endif; ?>
                            </ul>
                        </div>
                  
                    </div>
                      
                </div>

            </div>

           <!-- Footer Content -->
            <?php include 'includes/footer_content.php'; ?>

        </div>
 
        <!-- Sidebar (User Only) -->
        <?php if($is_logged_in) include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- Scripts -->
    <?php include 'includes/footer.php'; ?>

</body>
</html>