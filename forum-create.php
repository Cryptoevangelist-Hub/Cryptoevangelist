<?php
// Enable Error Reporting for debugging (Remove in production if desired)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
require_once 'db.php';

// Check if Spam Guard exists before including to prevent crash
if (file_exists('includes/spam_guard.php')) {
    require_once 'includes/spam_guard.php';
} else {
    // Fallback function if file missing (Prevents 500 error)
    function check_spam_protection($uid, $content, $conn) {
        return ['status' => true, 'sanitized_content' => $content];
    }
}

// 1. SECURITY CHECK
if (!isset($_SESSION['user_id'])) {
    // Redirect to login with return path
    $return = base64_encode('forum-create.php');
    header("Location: login.php?return=$return");
    exit;
}

$user_id = $_SESSION['user_id'];
$message = "";

// 2. FETCH CATEGORIES
$cats_result = $conn->query("SELECT * FROM forum_categories ORDER BY title ASC");

// 3. HANDLE FORM SUBMISSION
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['create_topic'])) {
    
    // Sanitize Inputs
    $title = trim($_POST['title']);
    $category_id = intval($_POST['category']);
    $content = $_POST['content']; // Rich text content
    
    // Basic Validation
    if (empty($title) || empty($content) || $category_id == 0) {
        $message = '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-6">Please fill in all fields.</div>';
    } else {
        
        // --- SPAM PROTECTION CHECK ---
        // We pass Title + Content to check for keywords/links
        $spam_check = check_spam_protection($user_id, $title . ' ' . $content, $conn); 
        
        if ($spam_check['status'] === false) {
            // Block the post
            $message = '<div class="bg-yellow-100 border border-yellow-400 text-yellow-700 px-4 py-3 rounded relative mb-6">' . $spam_check['msg'] . '</div>';
        } 
        else {
            // Success: Use Sanitized Content (Nofollow links added)
            $content = $spam_check['sanitized_content']; 
            
            // A. Generate SEO Slug
            // Convert to lowercase, remove special chars, replace spaces with hyphens
            $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title)));
            
            // Check for duplicates
            $check_slug = $conn->query("SELECT id FROM forum_threads WHERE slug = '$slug'");
            if ($check_slug->num_rows > 0) {
                $slug .= '-' . time(); // Append timestamp to make unique
            }

            // B. Insert Thread
            $stmt = $conn->prepare("INSERT INTO forum_threads (category_id, user_id, title, slug, content, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
            $stmt->bind_param("iisss", $category_id, $user_id, $title, $slug, $content);
            
            if ($stmt->execute()) {
                
                // C. Gamification: Award +5 Reputation
                $conn->query("UPDATE users SET reputation = reputation + 5 WHERE id = $user_id");
                
                // D. Redirect to the new thread
                header("Location: forum-thread.php?slug=" . $slug);
                exit;
                
            } else {
                $message = '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-6">Database Error: ' . $conn->error . '</div>';
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Create New Topic - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- TinyMCE Rich Text Editor -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js" referrerpolicy="origin"></script>
    
    <!-- Night Mode Logic & Styles -->
    <script>
        var isNight = localStorage.getItem('gmtNightMode');
        if (isNight) { document.documentElement.className += ' night-mode'; }
        
        tinymce.init({
            selector: '#thread_content',
            height: 400,
            skin: isNight ? 'oxide-dark' : 'oxide',
            content_css: isNight ? 'dark' : 'default',
            plugins: 'link image lists codesample',
            toolbar: 'bold italic underline | alignleft aligncenter alignright | bullist numlist | link image codesample',
            menubar: false,
            statusbar: false
        });
    </script>

    <style>
        /* Night Mode Form Overrides */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode select { 
            background-color: #111827 !important; 
            color: white !important; 
            border-color: #374151 !important; 
        }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <div class="max-w-3xl mx-auto">

                    <!-- Breadcrumbs -->
                    <div class="flex items-center space-x-2 text-sm text-gray-500 mb-6">
                        <a href="forum.php" class="hover:text-blue-600 hover:underline">Forum</a>
                        <span class="text-gray-300">/</span>
                        <span class="text-gray-700 font-medium">Create Topic</span>
                    </div>

                    <div class="mb-8">
                        <h1 class="text-3xl font-bold mb-2"> Start a Discussion </h1>
                        <p class="text-gray-500"> Share your analysis, ask questions, or discuss the latest crypto trends. </p>
                    </div>

                    <?php echo $message; ?>

                    <div class="bg-white rounded-md shadow-md p-6 lg:p-8">
                        
                        <form method="POST" action="">
                            
                            <!-- Title -->
                            <div class="mb-6">
                                <label class="block text-sm font-semibold mb-2 text-gray-700">Topic Title <span class="text-red-500">*</span></label>
                                <input type="text" name="title" class="shadow-sm border rounded-md w-full py-3 px-4 focus:ring-2 focus:ring-blue-500 focus:border-blue-500 transition text-lg font-medium" placeholder="e.g. Bitcoin Price Analysis for Q4 2025" required>
                                <p class="text-xs text-gray-400 mt-1">Keep it short and descriptive.</p>
                            </div>

                            <!-- Category -->
                            <div class="mb-6">
                                <label class="block text-sm font-semibold mb-2 text-gray-700">Select Category <span class="text-red-500">*</span></label>
                                <select name="category" class="shadow-sm border rounded-md w-full py-3 px-4 focus:ring-2 focus:ring-blue-500 focus:border-blue-500 transition" required>
                                    <option value="" disabled selected>Choose a category...</option>
                                    <?php if($cats_result->num_rows > 0): ?>
                                        <?php while($cat = $cats_result->fetch_assoc()): ?>
                                            <option value="<?php echo $cat['id']; ?>">
                                                <?php echo htmlspecialchars($cat['title']); ?>
                                            </option>
                                        <?php endwhile; ?>
                                    <?php endif; ?>
                                </select>
                            </div>

                            <!-- Content Editor -->
                            <div class="mb-8">
                                <label class="block text-sm font-semibold mb-2 text-gray-700">Discussion Content <span class="text-red-500">*</span></label>
                                <textarea id="thread_content" name="content" placeholder="Write your post here..."></textarea>
                            </div>

                            <!-- Actions -->
                            <div class="flex items-center justify-between border-t pt-6">
                                <a href="forum.php" class="text-gray-500 hover:text-gray-700 font-medium transition"> Cancel </a>
                                <button type="submit" name="create_topic" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition transform hover:-translate-y-0.5">
                                    Post Topic
                                </button>
                            </div>

                        </form>

                    </div>
                    
                    <div class="mt-6 text-center text-sm text-gray-400">
                        Please follow our <a href="#" class="text-blue-500 hover:underline">Community Guidelines</a>. Be respectful.
                    </div>

                </div>

            </div>
            
            <!-- Footer -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- Sidebar -->
        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- Scripts -->
    <?php include 'includes/footer.php'; ?>

</body>
</html>