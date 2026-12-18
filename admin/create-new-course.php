<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// Fetch Settings (Currency)
$settings = [];
$set_res = $conn->query("SELECT setting_key, setting_value FROM system_settings");
while($row = $set_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$currency_symbol = $settings['currency_symbol'] ?? '₦';

// 2. Fetch Categories (Course Categories)
$cats_result = $conn->query("SELECT * FROM categories WHERE type = 'Course' ORDER BY title ASC");

$message = "";

// 3. Handle Form Submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Basic
    $title = $conn->real_escape_string($_POST['title']);
    $short_desc = $conn->real_escape_string($_POST['short_description']);
    $description = $conn->real_escape_string($_POST['description']);
    $category = $conn->real_escape_string($_POST['category']);
    $level = $conn->real_escape_string($_POST['level']);
    
    // CUSTOM CREATED BY / INSTRUCTOR NAME (Fixes Screenshot 1)
    $custom_creator = trim($_POST['instructor_name'] ?? '');
    $instructor_name = !empty($custom_creator) ? $conn->real_escape_string($custom_creator) : 'Crypto Evangelist Hub';
    
    // Requirements & Outcomes
    $requirements = $conn->real_escape_string($_POST['requirements']);
    $outcomes = $conn->real_escape_string($_POST['outcomes']);
    
    // Talent Pool CTA
    $talent_pool_enabled = isset($_POST['talent_pool_enabled']) ? 1 : 0;
    $talent_pool_url = $conn->real_escape_string($_POST['talent_pool_url'] ?? '');
    
    // Pricing & Tax
    // Pricing & Tax
    $price = !empty($_POST['price']) ? round(floatval($_POST['price']), 2) : 0.00;
    $orig_raw = trim($_POST['original_price'] ?? '');
    $original_price = ($orig_raw !== '' && is_numeric($orig_raw) && floatval($orig_raw) > 0) ? round(floatval($orig_raw), 2) : null;
    if ($original_price !== null && $original_price <= $price) { $original_price = null; }
    $tax_status = in_array($_POST['tax_status'] ?? '', ['standard', 'zero_rated', 'exempt', 'non_taxable']) ? $_POST['tax_status'] : 'exempt';
    
    // Status Logic
    $user_role = $_SESSION['role'] ?? 'Instructor';
    $status = ($user_role === 'Admin') ? 'Active' : 'Pending';
    
    // Media
    $video_provider = $conn->real_escape_string($_POST['video_provider']);
    $video_url = $conn->real_escape_string($_POST['video_url']);
    
    // SEO
    $meta_keywords = $conn->real_escape_string($_POST['meta_keywords']);
    $meta_desc = $conn->real_escape_string($_POST['meta_desc']);

    // Handle Image Upload
    $thumbnail = "";
    if (isset($_FILES['thumbnail']) && $_FILES['thumbnail']['error'] == 0) {
        $target_dir = "../assets/images/courses/";
        if (!file_exists($target_dir)) { mkdir($target_dir, 0777, true); }
        
        $filename = time() . "_" . basename($_FILES["thumbnail"]["name"]);
        $target_file = $target_dir . $filename;
        
        $imageFileType = strtolower(pathinfo($target_file, PATHINFO_EXTENSION));
        $valid_extensions = array("jpg","jpeg","png","gif","webp");
        
        if(in_array($imageFileType, $valid_extensions)) {
            if (move_uploaded_file($_FILES["thumbnail"]["tmp_name"], $target_file)) {
                $thumbnail = "assets/images/courses/" . $filename;
            }
        }
    }

// Insert into Database with custom creator, slashed price, and tax status
    $sql = "INSERT INTO courses (title, short_description, description, category, level, price, original_price, tax_status, video_provider, video_url, meta_keywords, meta_desc, thumbnail, requirements, outcomes, talent_pool_enabled, talent_pool_url, instructor_name, status, created_at) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
            
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("sssssddssssssssisss", $title, $short_desc, $description, $category, $level, $price, $original_price, $tax_status, $video_provider, $video_url, $meta_keywords, $meta_desc, $thumbnail, $requirements, $outcomes, $talent_pool_enabled, $talent_pool_url, $instructor_name, $status);
	
    if ($stmt->execute()) {
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4 font-bold" role="alert"><p>Course Created Successfully!</p></div>';
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4 font-bold" role="alert"><p>Error: ' . $conn->error . '</p></div>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Create New Course - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        html.night-mode body, html.night-mode .bg-white, html.night-mode .main_content {
            background-color: #1f2937 !important; color: #f3f4f6 !important;
        }
        html.night-mode input, html.night-mode select, html.night-mode textarea {
            background-color: #111827 !important; color: #ffffff !important; border-color: #374151 !important;
        }
        html.night-mode .border-gray-200 { border-color: #374151 !important; }
    </style>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js" referrerpolicy="origin"></script>
</head>

<body>
    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">
                <div class="lg:w-11/12 mx-auto">

                    <div class="flex items-center mb-10">
                        <a href="courses.php" class="-ml-2 inline-flex p-1.5 text-xl hover:bg-gray-100 rounded-full transition">
                            <ion-icon name="chevron-back-outline"></ion-icon>
                        </a>
                        <h3 class="font-semibold md:text-xl text-lg ml-2"> Create New Course </h3>
                    </div>

                    <div class="bg-white rounded-md shadow">
                        <?php echo $message; ?>

                        <h3 class="px-8 pt-5 mb-2 text-lg font-semibold"> Course Adding Form </h3>
                        
                        <div class="z-20 bg-white overflow-hidden border-b" uk-sticky="cls-active:shadow rounded-none ;media 992; offset:67;bottom:true">
                            <nav class="cd-secondary-nav extanded px-6">
                                <ul class="space-x-3" uk-switcher="connect: #form_tabs; animation: uk-animation-fade">
                                    <li><a href="#">Basic</a></li>
                                    <li><a href="#">Requirements</a></li>
                                    <li><a href="#">Pricing</a></li> 
                                    <li><a href="#">Media</a></li> 
                                    <li><a href="#">SEO</a></li> 
                                    <li><a href="#">Talent Pool</a></li>
                                    <li><a href="#">Finish</a></li> 
                                </ul>
                            </nav>
                        </div>

                        <form method="POST" action="" enctype="multipart/form-data">
                             
                            <ul id="form_tabs" class="uk-switcher">
                                
                                <!-- 1. BASIC INFO -->
                                <li>
                                    <div class="p-8">
                                        <div class="grid sm:grid-cols-3 align-items-baseline sm:gap-6 gap-2 md:mt-4">
                                            
                                            <label class="font-medium"> Course Title <span class="text-red-600">*</span></label>
                                            <div class="col-span-2">
                                                <input type="text" name="title" class="shadow-none with-border" placeholder="e.g. Advanced Crypto Trading" required>
                                            </div>
                                            
                                            <!-- CUSTOM CREATOR / INSTRUCTOR (Screenshot 1 Fix) -->
                                            <label class="font-medium"> Created By / Instructor </label>
                                            <div class="col-span-2">
                                                <input type="text" name="instructor_name" class="shadow-none with-border" placeholder="e.g. Crypto Evangelist Academy">
                                                <p class="text-xs text-gray-500 mt-1">Leave blank to default to "Crypto Evangelist Hub".</p>
                                            </div>

                                            <label class="font-medium self-start"> Short Description </label>
                                            <div class="col-span-2">
                                                <textarea name="short_description" class="with-border col-span-2 p-4 min-h-full resize-none tiny-editor" rows="2" placeholder="Brief summary (max 150 chars)"></textarea>
                                            </div>
            
                                            <label class="font-medium self-start"> Full Description </label>
                                            <div class="col-span-2">
                                                <textarea class="with-border col-span-2 p-4 tiny-editor" name="description" rows="5" placeholder="Detailed course content..."></textarea>
                                            </div>
            
                                            <label class="font-medium self-center">Category <span class="text-red-600">*</span> </label>
                                            <select class="selectpicker border rounded-md col-span-2" name="category">
                                                <option value="">Select Category</option>
                                                <?php if($cats_result->num_rows > 0): ?>
                                                    <?php while($cat = $cats_result->fetch_assoc()): ?>
                                                        <option value="<?php echo htmlspecialchars($cat['title']); ?>"> 
                                                            <?php echo htmlspecialchars($cat['title']); ?> 
                                                        </option>
                                                    <?php endwhile; ?>
                                                <?php endif; ?>
                                            </select>
            
                                            <label class="font-medium self-center"> Level </label>
                                            <select name="level" class="selectpicker border rounded-md col-span-2">
                                                <option value="Beginner">Beginner</option>
                                                <option value="Intermediate">Intermediate</option>
                                                <option value="Advanced">Advanced</option>
                                            </select>
                                        </div>
                                    </div>
                                </li>
                                
                                <!-- 2. REQUIREMENTS & OUTCOMES -->
                                <li>
                                    <div class="p-8 w-4/5 mx-auto py-12 md:space-y-10 space-y-4">
                                        <div>
                                            <label class="font-medium mb-2 block">Requirements</label>
                                            <textarea name="requirements" rows="4" class="with-border w-full p-3 tiny-editor" placeholder="- Basic understanding of Bitcoin&#10;- A computer with internet access"></textarea>
                                        </div>
                                        <div>
                                            <label class="font-medium mb-2 block">What you'll learn (Outcomes)</label>
                                            <textarea name="outcomes" rows="4" class="with-border w-full p-3 tiny-editor" placeholder="- How to set up a wallet&#10;- Analyzing market trends"></textarea>
                                        </div>
                                    </div>
                                </li>
    
                                <!-- 3. PRICING & TAX (Dynamic Currency & Tax Classification) -->
                                <li>
                                    <div class="p-8 w-4/5 mx-auto py-12 md:space-y-8 space-y-4">
                                        <div class="flex items-center justify-between space-x-2 mb-2">
                                            <div>
                                                <h4 class="font-semibold mb-1 text-base">Course Price (<?php echo htmlspecialchars($currency_symbol); ?>)</h4>
                                                <div class="text-sm text-gray-500"> Leave 0 for Free Course </div>
                                            </div>
                                        </div>

                                        <div class="grid sm:grid-cols-3 align-items-baseline sm:gap-6 gap-2">
                                            <label class="font-medium"> Current Selling Price </label>
                                            <div class="col-span-2">
                                                <input type="number" name="price" step="0.01" min="0" value="0.00" class="shadow-none with-border">
                                            </div>

                                            <label class="font-medium"> Original / Slashed Price (Optional) </label>
                                            <div class="col-span-2">
                                                <input type="number" name="original_price" step="0.01" min="0" class="shadow-none with-border" placeholder="e.g. 15000">
                                                <p class="text-xs text-gray-400 mt-1">Must be higher than current selling price to show struck-through.</p>
                                            </div>

                                            <label class="font-medium"> VAT Classification </label>
                                            <div class="col-span-2">
                                                <select name="tax_status" class="border rounded p-2.5 w-full bg-white dark:bg-gray-900 text-sm">
                                                    <option value="exempt" selected>Exempt (Educational Course) — 0%</option>
                                                    <option value="zero_rated">Zero-Rated — 0%</option>
                                                    <option value="standard">Standard-Rated (Subject to VAT when enabled)</option>
                                                    <option value="non_taxable">Non-Taxable / Outside Scope</option>
                                                </select>
                                                <p class="text-xs text-gray-400 mt-1">Taxes are only charged if VAT collection is active in Payment Settings.</p>
                                            </div>
                                        </div>
                                    </div>
                                </li>
                                
                                <!-- 4. MEDIA -->
                                <li>
                                    <div class="p-8 w-4/5 mx-auto py-12 space-y-5">
                                        <div class="grid sm:grid-cols-3 align-items-baseline sm:gap-6 gap-2 md:mt-4">
                                            <label class="font-medium self-center">Provider</label>
                                            <select class="selectpicker border rounded-md col-span-2" name="video_provider">
                                                <option value="YouTube">YouTube</option>
                                                <option value="Vimeo">Vimeo</option>
                                                <option value="HTML5">HTML5 (MP4)</option>
                                            </select>

                                            <label class="font-medium">Video URL</label>
                                            <div class="col-span-2">
                                                <input type="text" name="video_url" class="shadow-none with-border" placeholder="e.g. ...">
                                            </div>

                                            <label class="font-medium self-start">Thumbnail</label>
                                            <div class="col-span-2">
                                                <div class="border border-dashed p-4 text-center rounded-md hover:bg-gray-50 transition cursor-pointer relative">
                                                    <ion-icon name="image-outline" class="text-3xl text-gray-400"></ion-icon>
                                                    <p class="mb-2 text-gray-500 text-sm">Click to Upload (JPG/PNG)</p>
                                                    <input type="file" name="thumbnail" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer">
                                                </div>  
                                            </div>
                                        </div>
                                    </div>
                                </li>
                                
                                <!-- 5. SEO -->
                                <li>
                                    <div class="p-8 w-4/5 mx-auto py-12 space-y-5">
                                        <div class="grid sm:grid-cols-3 align-items-baseline sm:gap-6 gap-2 md:mt-4">
                                            <label class="font-medium self-start"> Meta Keywords </label>
                                            <textarea class="with-border col-span-2 p-4 resize-none" name="meta_keywords" rows="2" placeholder="crypto, bitcoin, trading"></textarea>
            
                                            <label class="font-medium self-start"> Meta Description </label>
                                            <div class="col-span-2">
                                                <textarea class="with-border col-span-2 p-4" name="meta_desc" placeholder="SEO Summary..."></textarea>
                                            </div>
                                        </div>
                                    </div>
                                </li>
                                
                                <!-- 6. TALENT POOL -->
                                <li>
                                    <div class="p-8 w-4/5 mx-auto py-12 space-y-6">
                                        <div class="bg-blue-50 border border-blue-200 rounded-xl p-6 relative overflow-hidden">
                                            <ion-icon name="rocket-outline" class="absolute -right-4 -bottom-4 text-8xl text-blue-500 opacity-10"></ion-icon>
                                            
                                            <div class="flex justify-between items-center mb-6 relative z-10">
                                                <div>
                                                    <h4 class="font-bold text-blue-900 text-lg">Enable Talent Pool CTA</h4>
                                                    <p class="text-sm text-blue-700 mt-1">Show a "Join Talent Pool" button to students who complete this course.</p>
                                                </div>
                                                <label class="switch">
                                                    <input type="checkbox" name="talent_pool_enabled" id="talent_pool_toggle" onchange="toggleTalentUrl()">
                                                    <span class="switch-button"></span>
                                                </label>
                                            </div>

                                            <div id="talent_url_box" class="hidden relative z-10 border-t border-blue-200 pt-5 mt-2">
                                                <label class="font-bold text-sm text-blue-900 block mb-2">External Link / Task Form URL</label>
                                                <input type="url" name="talent_pool_url" class="shadow-sm border rounded p-3 w-full bg-white focus:ring-2 focus:ring-blue-500 outline-none" placeholder="https://docs.google.com/forms/..." >
                                            </div>
                                        </div>
                                    </div>
                                </li>

                                <!-- 7. FINISH -->
                                <li>
                                    <div class="max-w-sm mx-auto px-20 py-20 text-center">
                                        <ion-icon name="checkmark-circle" class="text-5xl text-green-500 mb-4"></ion-icon>
                                        <h6 class="font-semibold text-2xl mb-2"> Ready to Publish?</h6>
                                        <h1 class="font-medium mb-6 text-gray-500">Review your details and click submit.</h1>
                                        <button type="submit" class="bg-blue-600 px-6 py-2.5 font-medium rounded-md text-white w-full hover:bg-blue-700 transition">Create Course</button>
                                    </div>
                                </li>

                            </ul>

                        </form>
                    </div>
                </div>
            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>
    <script>
    tinymce.init({
        selector: '.tiny-editor', height: 300, menubar: false,
        plugins: 'link lists image code',
        toolbar: 'undo redo | formatselect | bold italic underline | bullist numlist | link code',
        setup: function (editor) { editor.on('change', function () { editor.save(); }); }
    });

    function toggleTalentUrl() {
        var toggle = document.getElementById('talent_pool_toggle');
        var urlBox = document.getElementById('talent_url_box');
        if (toggle.checked) {
            urlBox.classList.remove('hidden');
        } else {
            urlBox.classList.add('hidden');
        }
    }
    </script>
</body>
</html>