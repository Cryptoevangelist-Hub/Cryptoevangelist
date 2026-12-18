<?php
session_start();
require_once 'db.php';

// 1. DETERMINE USER STATE
$is_logged_in = isset($_SESSION['user_id']);
$user_id = $is_logged_in ? $_SESSION['user_id'] : 0;

$article = null;

// 2. FETCH ARTICLE
if (isset($_GET['slug'])) {
    // A. Accessed via Pretty URL (Correct)
    $slug = $_GET['slug'];
    $stmt = $conn->prepare("SELECT * FROM articles WHERE slug = ?");
    $stmt->bind_param("s", $slug);
    $stmt->execute();
    $article = $stmt->get_result()->fetch_assoc();

} elseif (isset($_GET['id'])) {
    // B. Accessed via ID (Incorrect - Needs Redirect)
    $id = intval($_GET['id']);
    $stmt = $conn->prepare("SELECT * FROM articles WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $article = $stmt->get_result()->fetch_assoc();

    // --- 301 REDIRECT LOGIC ---
    if ($article && !empty($article['slug'])) {
        // Construct the pretty link
        $pretty_url = "/news/" . $article['slug'];
        
        // Permanent 301 Redirect to the pretty version
        header("HTTP/1.1 301 Moved Permanently");
        header("Location: " . $pretty_url);
        exit;
    }
}

// Redirect if article not found
if (!$article) {
    header("Location: articles.php");
    exit;
}

// *** DEFINING THE ID (Crucial Fix) ***
$article_id = $article['id'];

// Optional: Increment View Count
$conn->query("UPDATE articles SET views = views + 1 WHERE id = $article_id");

// 3. Handle Comment Submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['comment'])) {
    if ($user_id > 0) {
        $comment = trim($_POST['comment']);
        if (!empty($comment)) {
            $c_stmt = $conn->prepare("INSERT INTO article_comments (user_id, article_id, comment, created_at) VALUES (?, ?, ?, NOW())");
            $c_stmt->bind_param("iis", $user_id, $article_id, $comment);
            $c_stmt->execute();
        }
    } else {
        $error = "Please login to comment.";
    }
}

// 4. Fetch Comments
$comm_sql = "SELECT c.*, u.username, u.avatar FROM article_comments c JOIN users u ON c.user_id = u.id WHERE article_id = $article_id ORDER BY c.created_at DESC";
$comm_result = $conn->query($comm_sql);

// 5. Fetch Recent Posts (Sidebar)
$recent_sql = "SELECT * FROM articles ORDER BY created_at DESC LIMIT 5";
$recent_result = $conn->query($recent_sql);

// 6. User Data (For Header)
$current_user = ['username' => 'Guest'];
$user_avatar = "assets/images/avatars/placeholder.png";
if ($user_id > 0) {
    $u_res = $conn->query("SELECT * FROM users WHERE id=$user_id");
    if($u_res) {
        $current_user = $u_res->fetch_assoc();
        $user_avatar = !empty($current_user['avatar']) ? $current_user['avatar'] : "assets/images/avatars/placeholder.png";
    }
}

$img = !empty($article['image']) ? str_replace("../", "", $article['image']) : "assets/images/blog/blog-1.jpg";
?>

<!DOCTYPE html>
<html lang="en">
<head> 
<base href="/">
    <title><?php echo htmlspecialchars($article['title']); ?> - News</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <!-- Night Mode, Typography & Sidebar CSS -->
    <style>
        /* 1. Base Dark Mode Backgrounds (Body & Main Wrapper) */
        html.night-mode body, 
        html.night-mode .main_content,
        html.night-mode .bg-gray-50 {
            background-color: #0f172a !important; /* Deep Dark Blue */
            color: #e2e8f0 !important;
        }

        /* 2. Card Backgrounds (Article & Right Sidebar) */
        html.night-mode .tube-card,
        html.night-mode .bg-white, 
        html.night-mode .shadow-sm,
        html.night-mode .rounded-md {
            background-color: #1e293b !important; /* Dark Slate */
            border-color: #334155 !important;
            color: #e2e8f0 !important;
            box-shadow: none !important;
        }

        /* 3. Typography Colors */
        html.night-mode h1, html.night-mode h2, html.night-mode h3, 
        html.night-mode h4, html.night-mode strong, html.night-mode b {
            color: #ffffff !important; /* Pure White Headers */
        }

        html.night-mode p, html.night-mode li, 
        html.night-mode span, html.night-mode div {
            color: #cbd5e1 !important; /* Light Grey Text */
        }

        /* 4. Form Elements */
        html.night-mode textarea, 
        html.night-mode input {
            background-color: #0f172a !important;
            color: #fff !important;
            border: 1px solid #334155 !important;
        }
        
        /* 5. Article Content Logic */
        .article-content p {
            margin-bottom: 1.5rem;
            line-height: 1.8;
            font-size: 1.1rem;
        }
        .article-content img {
            border-radius: 0.5rem;
            margin: 1.5rem 0;
            max-width: 100%;
            border: 1px solid #e5e7eb;
        }
        html.night-mode .article-content img {
            border-color: #334155;
            opacity: 0.9;
        }

        /* 6. SIDEBAR FIXES (Crucial for your issue) */
        html.night-mode .sidebar,
        html.night-mode .sidebar_inner {
            background-color: #1f2937 !important; /* Matches Header Dark Grey */
            border-right: 1px solid #374151 !important;
        }
        
        /* Sidebar Links in Night Mode */
        html.night-mode .sidebar a {
            color: #9ca3af !important; /* Grey text */
        }
        
        html.night-mode .sidebar a:hover,
        html.night-mode .sidebar li.active a {
            background-color: #374151 !important; /* Lighter highlight on hover */
            color: #ffffff !important; /* White text on hover */
        }
        
        /* Sidebar Icons */
        html.night-mode .sidebar ion-icon {
            color: #e5e7eb !important;
        }
		/* Fix Hyperlink Colors and Image visibility */
.article-body a {
    color: #2563eb !important;
    text-decoration: underline !important;
    font-weight: 600;
}

html.night-mode .article-body a {
    color: #60a5fa !important;
}

.article-body img {
    max-width: 100%;
    height: auto;
    border-radius: 8px;
    display: block;
    margin: 1.5rem 0;
}

/* Ensure images inserted via TinyMCE show up even if they have extra slashes */
.article-body {
    word-wrap: break-word;
    overflow-wrap: break-word;
}
    </style>
    <script>
        if (localStorage.getItem('gmtNightMode')) {
            document.documentElement.className += ' night-mode';
        }
    </script>
</head>

<body>

    <div id="wrapper" class="<?php echo ($user_id > 0) ? 'is-verticle' : ''; ?>">

        <!-- 1. Header Include -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container p-0">

                <div class="lg:flex lg:space-x-4 lg:-mx-4">
                
                    <div class="lg:w-9/12 lg:space-y-6">
                        
                        <div class="tube-card">
    
                            <div class="h-44 mb-4 md:h-72 overflow-hidden relative rounded-t-lg w-full">
                                <img src="<?php echo htmlspecialchars($img); ?>" alt="" class="w-full h-full absolute inset-0 object-cover">
                            </div>
    
                            <div class="md:p-6 p-4">
    
                                <h1 class="lg:text-2xl text-xl font-semibold mb-6"> <?php echo htmlspecialchars($article['title']); ?> </h1>
        
                                <div class="flex items-center space-x-3 my-3 pb-4 border-b">
                                    <div class="text-xs"> Published on <?php echo date("F j, Y", strtotime($article['created_at'])); ?> </div>
                                    <div class="text-xs"> Source: <?php echo htmlspecialchars($article['source_name']); ?> </div>
                                </div>
        
                                <!-- Article Body with Improved Typography -->
                                <div class="article-body space-y-3 text-lg leading-8 text-gray-600">
                                    <?php 
    // 1. Remove backslashes (Fixes \" and \r\n)
    $clean_content = stripslashes($article['content']);

    // 2. Decode HTML entities
    $clean_content = html_entity_decode($clean_content);

    // 3. Render content allowing links and images
    // Added <a>, <img>, <iframe> (for videos), and <div> to the allowed list
    echo strip_tags($clean_content, '<p><br><b><strong><h2><h3><h4><h5><h6><ul><li><ol><a><img><iframe><div><span>'); 
?>
                                </div>
    
                                <!-- Share Functionality -->
                            <div class="relative mt-8">
                                <a href="#" class="mt-3 inline-flex items-center space-x-3"> 
                                    <ion-icon name="share-social-outline" class="p-2 rounded-md text-lg bg-gray-200"></ion-icon>
                                    <div> Interesting? <span class="text-blue-600 font-semibold"> Share it </span> </div>
                                </a>
                                
                                <div class="bg-white w-96 shadow-md hidden mx-auto p-2 mt-12 rounded-md text-gray-500 border"
                                   uk-drop="mode: hover;pos: right-center;animation: uk-animation-slide-right-small; offset:15">
                                   
                                   <?php 
                                        $share_url = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://$_SERVER[HTTP_HOST]$_SERVER[REQUEST_URI]";
                                        $share_title = urlencode($article['title']);
                                   ?>
                                   <div class="grid grid-cols-4 gap-2 text-sm w-full">
                                    <a href="https://www.facebook.com/sharer/sharer.php?u=<?php echo $share_url; ?>" target="_blank" class="p-2 text-center hover:bg-gray-100 rounded-md text-sm space-y-1"> 
                                        <ion-icon name="logo-facebook" class="text-2xl text-blue-600"></ion-icon> <div> Facebook </div> 
                                    </a>
                                    <a href="https://twitter.com/intent/tweet?text=<?php echo $share_title; ?>&url=<?php echo $share_url; ?>" target="_blank" class="p-2 text-center hover:bg-gray-100 rounded-md text-sm space-y-1"> 
                                        <ion-icon name="logo-twitter" class="text-2xl text-blue-400"></ion-icon> <div> Twitter </div> 
                                    </a>
                                    <a href="https://api.whatsapp.com/send?text=<?php echo $share_title . ' ' . $share_url; ?>" target="_blank" class="p-2 text-center hover:bg-gray-100 rounded-md text-sm space-y-1"> 
                                        <ion-icon name="logo-whatsapp" class="text-2xl text-green-500"></ion-icon> <div> Whatsapp </div> 
                                    </a>
                                    <a href="mailto:?subject=<?php echo $share_title; ?>&body=Check this out: <?php echo $share_url; ?>" class="p-2 text-center hover:bg-gray-100 rounded-md text-sm space-y-1"> 
                                        <ion-icon name="mail-outline" class="text-2xl text-gray-600"></ion-icon> <div> Email </div> 
                                    </a>
                                   </div>
                                </div>
                            </div>
    
                            </div>
    
                        </div>
    
                        <!-- Comments Section -->
                        <div class="tube-card p-6">
    
                            <h1 class="block text-xl font-semibold mb-6"> Comments (<?php echo $comm_result->num_rows; ?>) </h1>
    
                            <!-- Comment Form -->
                            <?php if($user_id > 0): ?>
                            <form method="POST" class="mb-6">
                                <textarea name="comment" class="w-full border rounded-md p-3" rows="3" placeholder="Write a comment..." required></textarea>
                                <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded-md mt-2">Post Comment</button>
                            </form>
                            <?php else: ?>
                                <p class="mb-6 text-gray-500"><a href="login.php" class="text-blue-600">Login</a> to leave a comment.</p>
                            <?php endif; ?>

                            <div class="space-y-5">
                                <?php while($comm = $comm_result->fetch_assoc()): 
                                    $c_avatar = !empty($comm['avatar']) ? $comm['avatar'] : "assets/images/avatars/placeholder.png";
                                ?>
                                <div class="flex gap-x-4 relative rounded-md">
                                    <img src="<?php echo htmlspecialchars($c_avatar); ?>" alt="" class="rounded-full shadow w-12 h-12 object-cover">
                                    <div>
                                        <h4 class="text-base m-0 font-semibold"> <?php echo htmlspecialchars($comm['username']); ?></h4>
                                        <span class="text-gray-700 text-sm"><?php echo date("M j, Y", strtotime($comm['created_at'])); ?></span>
                                        <p class="mt-2 text-sm leading-6">
                                            <?php echo htmlspecialchars($comm['comment']); ?>
                                        </p>
                                    </div>
                                </div>
                                <?php endwhile; ?>
                            </div>
    
                        </div>
    
                    </div>

                    
                    <!--  Sidebar  -->
                    <div class="lg:w-80 w-full mt-4 lg:mt-0">
                        <div class="space-y-5" uk-sticky="offset:22; bottom:true ; top:30 ; animation: uk-animation-slide-top-small">
                            <div class="tube-card p-6">
                                <h4 class="text-lg -mb-0.5 font-semibold"> Recently Posted </h4>
                                <ul class="mt-4 space-y-4"> 
                                <?php while($rec = $recent_result->fetch_assoc()): 
                                    /// FIX: Add "/" to make it absolute path
$rec_link = !empty($rec['slug']) ? "/news/" . $rec['slug'] : "/article-read.php?id=" . $rec['id'];
                                ?>
                                <li>
                                    <a href="<?php echo $rec_link; ?>" class="hover:bg-gray-50 rounded-md p-2 -mx-2 block">
                                        <h3 class="font-medium line-clamp-2"> <?php echo htmlspecialchars($rec['title']); ?> </h3>
                                        <div class="text-xs text-gray-500 mt-1"> <?php echo date("M d, Y", strtotime($rec['created_at'])); ?> </div>
                                    </a>
                                </li>
                                <?php endwhile; ?>
                            </ul>
                            </div>
                            <!-- Hot Topics / Categories -->
                        <div class="bg-white rounded-md shadow-sm p-4 mt-5">
                            <h3 class="text-lg font-semibold mb-3"> Hot Topics </h3>
                            <div class="flex flex-wrap gap-2">
                                <?php 
                                // Fetch categories for sidebar
                                $topics_result = $conn->query("SELECT category, COUNT(*) as usage_count FROM articles GROUP BY category ORDER BY usage_count DESC LIMIT 10");
                                if ($topics_result->num_rows > 0):
                                    while($topic = $topics_result->fetch_assoc()): ?>
                                        <a href="articles.php?category=<?php echo urlencode($topic['category']); ?>" class="bg-gray-100 px-3 py-1.5 rounded text-sm hover:bg-gray-200 transition text-gray-600"> 
                                            <?php echo htmlspecialchars($topic['category']); ?> 
                                        </a>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <p class="text-gray-500 text-sm">No topics trending yet.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                        </div>
                    </div>
    
                </div>

            </div>

            <!-- 1. Visual Footer (Must be INSIDE main_content) -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- Sidebar -->
        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- 2. Scripts Footer (Must be OUTSIDE wrapper) -->
    <?php include 'includes/footer.php'; ?>
</body>
</html>