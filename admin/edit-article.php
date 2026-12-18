<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

if (!isset($_GET['id'])) {
    header("Location: articles.php");
    exit;
}

$article_id = intval($_GET['id']);
$message = "";

// 2. Fetch User Data (For Header)
$user_id = $_SESSION['user_id'];
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();
$user_avatar = !empty($current_user['avatar']) ? "../" . $current_user['avatar'] : "../assets/images/avatars/placeholder.png";

// 3. Global Settings Fetch (Site Name/Logo)
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
while($row = $set_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$site_logo = !empty($settings['site_logo']) ? "../" . $settings['site_logo'] : "../assets/images/logo.png";

// 4. Fetch Existing Article
$stmt = $conn->prepare("SELECT * FROM articles WHERE id = ?");
$stmt->bind_param("i", $article_id);
$stmt->execute();
$article = $stmt->get_result()->fetch_assoc();

if (!$article) { die("Article not found."); }

// 5. Handle Update Submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $title = trim($_POST['title']);
    $content = $_POST['content']; // Rich Text HTML
    $category = $_POST['category'];
    $tags = $_POST['tags'];
    $meta_desc = $_POST['meta_desc'];
    $meta_keywords = $_POST['meta_keywords'];
    
    // Handle Image Upload (Only update if new image selected)
    $image = $article['image'];
    if (isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
        $target_dir = "../assets/images/blog/";
        if (!file_exists($target_dir)) { mkdir($target_dir, 0777, true); }
        $filename = time() . "_" . basename($_FILES["image"]["name"]);
        if (move_uploaded_file($_FILES["image"]["tmp_name"], $target_dir . $filename)) {
            $image = "assets/images/blog/" . $filename;
        }
    }

    $stmt = $conn->prepare("UPDATE articles SET title=?, content=?, image=?, category=?, tags=?, meta_desc=?, meta_keywords=? WHERE id=?");
    $stmt->bind_param("sssssssi", $title, $content, $image, $category, $tags, $meta_desc, $meta_keywords, $article_id);

    if ($stmt->execute()) {
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4" role="alert"><p>Article Updated Successfully!</p></div>';
        // Refresh Data
        $stmt = $conn->prepare("SELECT * FROM articles WHERE id = ?");
        $stmt->bind_param("i", $article_id);
        $stmt->execute();
        $article = $stmt->get_result()->fetch_assoc();
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4" role="alert"><p>Error: ' . $conn->error . '</p></div>';
    }
}

// 6. Fetch Categories
$cat_result = $conn->query("SELECT * FROM categories WHERE type = 'Article' OR type = 'Other' ORDER BY title ASC");

// 7. Notification Engine (For Header)
$notif_list = [];
$unread_count = 0;
if ($user_id > 0) {
    $n_sql = "SELECT * FROM notifications WHERE user_id = $user_id ORDER BY created_at DESC LIMIT 5";
    $n_result = $conn->query($n_sql);
    if ($n_result) {
        while ($row = $n_result->fetch_assoc()) {
            $notif_list[] = $row;
        }
    }
    $u_sql = "SELECT COUNT(*) as total FROM notifications WHERE user_id = $user_id AND is_read = 0";
    $unread_count = $conn->query($u_sql)->fetch_assoc()['total'];
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Edit Article - <?php echo htmlspecialchars($settings['site_name'] ?? 'Courseplus'); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- TinyMCE Rich Text Editor -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js" referrerpolicy="origin"></script>
    <script>
      tinymce.init({
        selector: '#rich_content',
        height: 500,
        plugins: 'image link lists media table code help wordcount',
        toolbar: 'undo redo | formatselect | bold italic backcolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | removeformat | image | help',
        content_style: 'body { font-family:Inter,sans-serif; font-size:14px }'
      });
    </script>
    
    <!-- Night Mode Custom CSS -->
    <style>
        /* Base Backgrounds and Text */
        html.night-mode body, 
        html.night-mode .bg-white, 
        html.night-mode .main_content {
            background-color: #1f2937 !important; /* Dark Blue-Grey */
            color: #f3f4f6 !important; /* Light Text */
        }

        /* Form Inputs (Text, Select, Textarea) */
        html.night-mode input, 
        html.night-mode select, 
        html.night-mode textarea {
            background-color: #111827 !important; /* Very Dark Blue */
            color: #ffffff !important;
            border-color: #374151 !important; /* Dark Grey Border */
        }

        /* Cards and Containers */
        html.night-mode .shadow, 
        html.night-mode .rounded-md {
            box-shadow: none !important;
            border: 1px solid #374151 !important; /* Add border to replace shadow in dark mode */
        }

        /* Section Backgrounds (like SEO box) */
        html.night-mode .bg-gray-50, 
        html.night-mode .hover\:bg-gray-50:hover {
            background-color: #111827 !important;
            border-color: #374151 !important;
        }

        /* Text Colors */
        html.night-mode .text-gray-500, 
        html.night-mode .text-gray-600, 
        html.night-mode label {
            color: #9ca3af !important; /* Light Grey for labels */
        }
        
        /* Heading Colors */
        html.night-mode h3, 
        html.night-mode h4 {
            color: #ffffff !important;
        }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <!-- 1. Header Include -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">
                <div class="lg:w-10/12 mx-auto">
                    
                    <!-- Breadcrumb -->
                    <div class="flex items-center mb-10">
                        <a href="articles.php" class="-ml-2 inline-flex p-1.5 text-xl hover:bg-gray-100 rounded-full">
                            <ion-icon name="chevron-back-outline"></ion-icon>
                        </a>
                        <h3 class="font-semibold md:text-xl text-lg ml-2"> Edit Article: <?php echo htmlspecialchars($article['title']); ?> </h3>
                    </div>

                    <?php echo $message; ?>

                    <div class="bg-white rounded-md shadow p-6">
                        <form method="POST" action="" enctype="multipart/form-data">
                            
                            <!-- Title & Category -->
                            <div class="grid sm:grid-cols-2 gap-6 mb-6">
                                <div class="col-span-2">
                                    <label class="font-medium mb-1 block">Article Title <span class="text-red-600">*</span></label>
                                    <input type="text" name="title" value="<?php echo htmlspecialchars($article['title']); ?>" class="shadow-none with-border w-full p-3 border rounded" required>
                                </div>
                                
                                <div>
                                    <label class="font-medium mb-1 block">Category</label>
                                    <select name="category" class="shadow-none with-border w-full p-3 border rounded">
                                        <?php while($cat = $cat_result->fetch_assoc()): ?>
                                            <option value="<?php echo htmlspecialchars($cat['title']); ?>" <?php if($cat['title'] == $article['category']) echo 'selected'; ?>>
                                                <?php echo htmlspecialchars($cat['title']); ?>
                                            </option>
                                        <?php endwhile; ?>
                                        <option value="Market Update" <?php if($article['category'] == 'Market Update') echo 'selected'; ?>>Market Update</option>
                                        <option value="Crypto" <?php if($article['category'] == 'Crypto') echo 'selected'; ?>>Crypto</option>
                                    </select>
                                </div>
                                
                                <div>
                                    <label class="font-medium mb-1 block">Tags</label>
                                    <input type="text" name="tags" value="<?php echo htmlspecialchars($article['tags'] ?? ''); ?>" class="shadow-none with-border w-full p-3 border rounded">
                                </div>
                            </div>

                            <!-- Rich Text Editor -->
                            <div class="mb-6">
                                <label class="font-medium mb-1 block">Content</label>
                                <textarea id="rich_content" name="content"><?php echo htmlspecialchars($article['content']); ?></textarea>
                            </div>

                            <!-- SEO Section -->
                            <div class="bg-gray-50 p-5 rounded-md border border-gray-200 mb-6">
                                <h4 class="text-lg font-semibold text-blue-600 mb-4">SEO Configuration</h4>
                                
                                <div class="grid sm:grid-cols-1 gap-4">
                                    <div>
                                        <label class="font-medium mb-1 block">Meta Description</label>
                                        <textarea name="meta_desc" rows="3" class="shadow-none with-border w-full p-3 border rounded"><?php echo htmlspecialchars($article['meta_desc'] ?? ''); ?></textarea>
                                    </div>
                                    <div>
                                        <label class="font-medium mb-1 block">Meta Keywords</label>
                                        <input type="text" name="meta_keywords" value="<?php echo htmlspecialchars($article['meta_keywords'] ?? ''); ?>" class="shadow-none with-border w-full p-3 border rounded">
                                    </div>
                                </div>
                            </div>

                            <!-- Featured Image -->
                            <div class="mb-6">
                                <label class="font-medium mb-1 block">Featured Image</label>
                                
                                <?php if(!empty($article['image'])): 
                                     $img_show = filter_var($article['image'], FILTER_VALIDATE_URL) ? $article['image'] : "../" . str_replace("../", "", $article['image']);
                                ?>
                                    <div class="mb-3">
                                        <img src="<?php echo $img_show; ?>" class="h-40 rounded shadow-md object-cover">
                                    </div>
                                <?php endif; ?>

                                <div class="border border-dashed p-4 rounded text-center">
                                    <input type="file" name="image" class="w-full">
                                    <p class="text-xs text-gray-500 mt-2">Upload new image to replace current one (JPG/PNG)</p>
                                </div>
                            </div>

                            <!-- Submit -->
                            <div class="mt-6 flex justify-end">
                                <button type="submit" class="bg-blue-600 text-white px-8 py-3 rounded-md font-medium shadow hover:bg-blue-700 transition">Update Article</button>
                            </div>

                        </form>
                    </div>
                </div>
            </div>
            
             
            <!-- 2. Footer Content Include -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- 3. Sidebar Include -->
        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- 4. Footer Scripts Include -->
    <?php include 'includes/footer.php'; ?>
</body>
</html>