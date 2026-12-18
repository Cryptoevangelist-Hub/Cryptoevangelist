<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$message = "";

// 2. Fetch Categories for Dropdown
// We need to fetch categories to populate the select box
$cat_result = $conn->query("SELECT * FROM categories WHERE type = 'Article' OR type = 'Other' ORDER BY title ASC");

// 3. Handle Form Submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // Sanitize Inputs
    $title = $conn->real_escape_string(trim($_POST['title']));
    $content = $_POST['content']; // Rich text usually needs less sanitization or specific HTML purifier
    $category = $conn->real_escape_string($_POST['category']);
    $tags = $conn->real_escape_string($_POST['tags']);
    $meta_desc = $conn->real_escape_string($_POST['meta_desc']);
    $meta_keywords = $conn->real_escape_string($_POST['meta_keywords']);
    
    // Generate Slug (URL Friendly Version of Title)
    // e.g., "Crypto News 2025" -> "crypto-news-2025"
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title)));
    
    // Check if Slug Exists, Append Timestamp if necessary
    $check_slug = $conn->query("SELECT id FROM articles WHERE slug = '$slug'");
    if ($check_slug->num_rows > 0) {
        $slug = $slug . '-' . time();
    }

    // Image Upload Logic
    $image_path = "";
    
    if (isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
        $target_dir = "../assets/images/blog/";
        
        // Create directory if it doesn't exist
        if (!file_exists($target_dir)) {
            mkdir($target_dir, 0777, true);
        }

        // Generate unique filename to prevent overwrites
        $file_extension = pathinfo($_FILES["image"]["name"], PATHINFO_EXTENSION);
        $new_filename = time() . "_" . uniqid() . "." . $file_extension;
        $target_file = $target_dir . $new_filename;

        // Validation (Allow only specific formats)
        $allowed_types = array('jpg', 'jpeg', 'png', 'gif', 'webp');
        if (in_array(strtolower($file_extension), $allowed_types)) {
            if (move_uploaded_file($_FILES["image"]["tmp_name"], $target_file)) {
                // Store path relative to root (remove ../ for DB storage if preferred, 
                // but usually keeping it consistent is key. Here we store "assets/..." for easier frontend access)
                $image_path = "assets/images/blog/" . $new_filename; 
            } else {
                $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Failed to move uploaded file. Check folder permissions.</div>';
            }
        } else {
            $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Invalid file type. Only JPG, PNG, GIF, and WEBP allowed.</div>';
        }
    } else {
        // Default image if none uploaded
        $image_path = "assets/images/blog/blog-1.jpg"; 
    }

    // Insert into Database
    if (empty($message)) { // Only proceed if no upload errors
        $sql = "INSERT INTO articles (title, slug, content, image, category, tags, meta_desc, meta_keywords, source_name, is_automated, created_at) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'System', 0, NOW())";
        
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("ssssssss", $title, $slug, $content, $image_path, $category, $tags, $meta_desc, $meta_keywords);

        if ($stmt->execute()) {
            $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Article Published Successfully!</div>';
        } else {
            $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Database Error: ' . $conn->error . '</div>';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Write New Article - Courseplus Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- TinyMCE (Rich Text Editor) -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js" referrerpolicy="origin"></script>
    <script>
      // Check if Night Mode is active in LocalStorage
      var isNight = localStorage.getItem('gmtNightMode');
      
      tinymce.init({
        selector: '#rich_content',
        height: 400,
        // If night mode, load dark skin, otherwise default
        skin: isNight ? 'oxide-dark' : 'oxide',
        content_css: isNight ? 'dark' : 'default',
        plugins: 'anchor autolink charmap codesample emoticons image link lists media searchreplace table visualblocks wordcount',
        toolbar: 'undo redo | blocks fontfamily fontsize | bold italic underline strikethrough | link image media table | align lineheight | numlist bullist indent outdent | emoticons charmap | removeformat',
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
                        <a href="articles.php" class="-ml-2 inline-flex p-1.5 text-xl hover:bg-gray-100 rounded-full transition">
                            <ion-icon name="chevron-back-outline"></ion-icon>
                        </a>
                        <h3 class="font-semibold md:text-xl text-lg ml-2"> Write New Article </h3>
                    </div>

                    <!-- Notification Message -->
                    <?php echo $message; ?>

                    <div class="bg-white rounded-md shadow p-6">
                        <form method="POST" action="" enctype="multipart/form-data">
                            
                            <!-- Basic Info Section -->
                            <div class="grid sm:grid-cols-2 gap-6 mb-6">
                                
                                <!-- Title -->
                                <div class="col-span-2">
                                    <label class="font-medium mb-1 block">Article Title <span class="text-red-600">*</span></label>
                                    <input type="text" name="title" placeholder="e.g. Bitcoin Breaks All-Time High" class="shadow-none with-border w-full p-3 border rounded" required>
                                </div>
                                
                                <!-- Category -->
                                <div>
                                    <label class="font-medium mb-1 block">Category <span class="text-red-600">*</span></label>
                                    <select name="category" class="shadow-none with-border w-full p-3 border rounded" required>
                                        <option value="">Select Category</option>
                                        <?php if($cat_result->num_rows > 0): ?>
                                            <?php while($cat = $cat_result->fetch_assoc()): ?>
                                                <option value="<?php echo htmlspecialchars($cat['title']); ?>"><?php echo htmlspecialchars($cat['title']); ?></option>
                                            <?php endwhile; ?>
                                        <?php else: ?>
                                            <option value="Market Update">Market Update</option>
                                            <option value="Education">Education</option>
                                        <?php endif; ?>
                                    </select>
                                </div>
                                
                                <!-- Tags -->
                                <div>
                                    <label class="font-medium mb-1 block">Tags (Comma Separated)</label>
                                    <input type="text" name="tags" placeholder="Crypto, BTC, Finance" class="shadow-none with-border w-full p-3 border rounded">
                                </div>

                            </div>

                            <!-- Content Section (Rich Text) -->
                            <div class="mb-6">
                                <label class="font-medium mb-1 block">Article Content</label>
                                <textarea id="rich_content" name="content" placeholder="Write your article here..."></textarea>
                            </div>

                            <!-- Media Section -->
                            <div class="mb-6">
                                <label class="font-medium mb-1 block">Featured Image</label>
                                <div class="border-2 border-dashed border-gray-300 rounded-md p-6 text-center hover:bg-gray-50 transition">
                                    <ion-icon name="image-outline" class="text-3xl text-gray-400 mb-2"></ion-icon>
                                    <p class="text-sm text-gray-500 mb-2">Drag and drop or click to upload</p>
                                    <input type="file" name="image" class="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-semibold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100">
                                </div>
                            </div>

                            <!-- SEO Section (Collapsible Look) -->
                            <div class="bg-gray-50 p-5 rounded-md border border-gray-200 mb-6">
                                <h4 class="text-lg font-semibold text-blue-600 mb-4 flex items-center">
                                    <ion-icon name="globe-outline" class="mr-2"></ion-icon> SEO Configuration
                                </h4>
                                
                                <div class="grid sm:grid-cols-1 gap-4">
                                    <div>
                                        <label class="font-medium mb-1 block">Meta Description</label>
                                        <textarea name="meta_desc" rows="3" class="shadow-none with-border w-full p-3 border rounded" placeholder="Short summary for search engines (max 160 chars)"></textarea>
                                    </div>
                                    <div>
                                        <label class="font-medium mb-1 block">Meta Keywords</label>
                                        <input type="text" name="meta_keywords" placeholder="bitcoin, crypto, blockchain" class="shadow-none with-border w-full p-3 border rounded">
                                    </div>
                                </div>
                            </div>

                            <!-- Submit Button -->
                            <div class="mt-6 flex justify-end">
                                <button type="submit" class="bg-blue-600 text-white px-8 py-3 rounded-md font-medium shadow hover:bg-blue-700 transition flex items-center">
                                    <ion-icon name="paper-plane-outline" class="mr-2"></ion-icon> Publish Article
                                </button>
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