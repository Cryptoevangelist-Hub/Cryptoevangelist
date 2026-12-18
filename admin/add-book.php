<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// Fetch Settings (For Title & Dynamic Currency)
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
while($row = $set_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';
$currency_symbol = $settings['currency_symbol'] ?? '₦';

$message = "";
// Fetch Categories
$cat_sql = "SELECT * FROM categories WHERE type = 'Book' ORDER BY title ASC";
$cat_result = $conn->query($cat_sql);

// --- HELPER: CLEAN INPUT DATA ---
function clean_text($string) {
    if (empty($string)) return "";
    if (!mb_check_encoding($string, 'UTF-8')) {
        $string = mb_convert_encoding($string, 'UTF-8', 'auto');
    }
    $string = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $string);
    $search = [chr(145), chr(146), chr(147), chr(148), chr(151)];
    $replace = ["'", "'", '"', '"', '-'];
    $string = str_replace($search, $replace, $string);
    return trim($string);
}

// Handle Upload
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $title = clean_text($_POST['title']);
    $category = clean_text($_POST['category']);
    $description = clean_text($_POST['description']); 
    $price = !empty($_POST['price']) ? round(floatval($_POST['price']), 2) : 0.00;
    $orig_raw = trim($_POST['original_price'] ?? '');
    $original_price = ($orig_raw !== '' && is_numeric($orig_raw) && floatval($orig_raw) > 0) ? round(floatval($orig_raw), 2) : null;
    if ($original_price !== null && $original_price <= $price) { $original_price = null; }
    $tax_status = in_array($_POST['tax_status'], ['standard', 'zero_rated', 'exempt', 'non_taxable']) ? $_POST['tax_status'] : 'exempt';
    
    // 1. Upload Thumbnail
    $thumbnail = "";
    if (isset($_FILES['thumbnail']) && $_FILES['thumbnail']['error'] == 0) {
        $target_dir = "../assets/images/book/";
        if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
        $filename = time() . "_cover_" . basename($_FILES["thumbnail"]["name"]);
        if (move_uploaded_file($_FILES["thumbnail"]["tmp_name"], $target_dir . $filename)) {
            $thumbnail = "assets/images/book/" . $filename;
        }
    }

    // 2. Upload Document
    $file_path = "";
    if (isset($_FILES['book_file']) && $_FILES['book_file']['error'] == 0) {
        $doc_dir = "../assets/books/";
        if (!file_exists($doc_dir)) mkdir($doc_dir, 0777, true);
        $docname = time() . "_file_" . basename($_FILES["book_file"]["name"]);
        if (move_uploaded_file($_FILES["book_file"]["tmp_name"], $doc_dir . $docname)) {
            $file_path = "assets/books/" . $docname;
        }
    }

    // Security / Approval Logic
    $user_role = $_SESSION['role'] ?? 'Instructor';
    $status = ($user_role === 'Admin') ? 'Active' : 'Pending';

    // Insert into DB with Price, Original Price & Tax Status
    $stmt = $conn->prepare("INSERT INTO books (title, category, description, price, original_price, tax_status, thumbnail, file_path, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param("sssddssss", $title, $category, $description, $price, $original_price, $tax_status, $thumbnail, $file_path, $status);

    if ($stmt->execute()) {
        if ($status === 'Active') {
            $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4 font-bold">Resource Added Successfully!</div>';
        } else {
            $message = '<div class="bg-yellow-100 border-l-4 border-yellow-500 text-yellow-700 p-4 mb-4 font-bold">Resource Submitted for Approval! Visible once approved by Admin.</div>';
        }
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4 font-bold">Error: ' . $conn->error . '</div>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Add Resource - <?php echo htmlspecialchars($site_name); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- TinyMCE -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js"></script>
    <script>
        var isNight = localStorage.getItem('gmtNightMode');
        tinymce.init({ 
            selector: '.tiny-editor', height: 300, menubar: false,
            skin: isNight ? 'oxide-dark' : 'oxide', content_css: isNight ? 'dark' : 'default',
            plugins: 'link lists code', 
            toolbar: 'undo redo | bold italic underline | bullist numlist | link | code'
        });
        if (isNight) document.documentElement.className += ' night-mode';
    </script>

    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode input, html.night-mode select { background-color: #111827 !important; color: #fff; border-color: #374151; }
    </style>
</head>

<body>
    <div id="wrapper" class="is-verticle admin-panel">
        
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">
                <div class="lg:w-10/12 mx-auto">
                    
                    <div class="flex items-center mb-10">
                        <a href="books.php" class="-ml-2 inline-flex p-1.5 text-xl hover:bg-gray-100 rounded-full transition"><ion-icon name="chevron-back-outline"></ion-icon></a>
                        <h3 class="font-semibold md:text-xl text-lg ml-2"> Add New Resource (Whitepaper/Book) </h3>
                    </div>

                    <?php echo $message; ?>

                    <div class="bg-white rounded-md shadow p-6">
                        <form method="POST" action="" enctype="multipart/form-data">
                            <div class="grid sm:grid-cols-2 gap-6">
                                
                                <div class="col-span-2">
                                    <label class="font-medium mb-1 block">Title</label>
                                    <input type="text" name="title" class="shadow-none with-border w-full p-3 border rounded" required placeholder="e.g. Crypto Trading Guide 101">
                                </div>
                                
                                <div class="col-span-2">
                                    <label class="font-medium mb-1 block">Description</label>
                                    <textarea name="description" class="tiny-editor"></textarea>
                                </div>
                                
                                <div>
                                    <label class="font-medium mb-1 block">Category</label>
                                    <select name="category" class="shadow-none with-border w-full p-3 border rounded bg-white">
                                        <option value="">Select Category</option>
                                        <?php 
                                        if($cat_result->num_rows > 0) {
                                            $cat_result->data_seek(0);
                                            while($cat = $cat_result->fetch_assoc()) {
                                                echo '<option value="'.htmlspecialchars($cat['title']).'">'.htmlspecialchars($cat['title']).'</option>';
                                            }
                                        } else {
                                            echo '<option value="General">General</option>';
                                        }
                                        ?>
                                    </select>
                                </div>
                                
                                <!-- CURRENT & ORIGINAL SLASHED PRICE -->
                                <div>
                                    <label class="font-medium mb-1 block">Current Selling Price (<?php echo htmlspecialchars($currency_symbol); ?>) - 0 for Free</label>
                                    <input type="number" name="price" step="0.01" min="0" class="shadow-none with-border w-full p-3 border rounded" value="0.00">
                                </div>

                                <div>
                                    <label class="font-medium mb-1 block">Original / Slashed Price (<?php echo htmlspecialchars($currency_symbol); ?>) - Optional</label>
                                    <input type="number" name="original_price" step="0.01" min="0" class="shadow-none with-border w-full p-3 border rounded" placeholder="e.g. 5000">
                                </div>

                                <!-- VAT TAX CLASSIFICATION (Per-Product Tax Treatment) -->
                                <div class="col-span-2 bg-gray-50 dark:bg-gray-800 p-4 rounded-lg border border-gray-200 dark:border-gray-700">
                                    <label class="font-bold text-sm block mb-1">VAT Tax Treatment (Accountant Classification)</label>
                                    <select name="tax_status" class="shadow-none with-border w-full p-2.5 border rounded bg-white dark:bg-gray-900 text-sm">
                                        <option value="exempt" selected>Exempt (Educational Material / Book) — 0%</option>
                                        <option value="zero_rated">Zero-Rated Product — 0%</option>
                                        <option value="standard">Standard-Rated (Subject to 7.5% VAT when VAT is enabled)</option>
                                        <option value="non_taxable">Non-Taxable / Outside VAT Scope</option>
                                    </select>
                                    <p class="text-xs text-gray-500 mt-1">If VAT collection is disabled in Payment Settings, 0% is charged regardless of this setting.</p>
                                </div>

                                <div>
                                    <label class="font-medium mb-1 block">Cover Image (JPG/PNG)</label>
                                    <div class="border-2 border-dashed border-gray-300 rounded p-4 text-center hover:bg-gray-50 relative cursor-pointer">
                                        <ion-icon name="image-outline" class="text-2xl text-gray-400"></ion-icon>
                                        <p class="text-xs text-gray-500">Click to Upload</p>
                                        <input type="file" name="thumbnail" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer" required>
                                    </div>
                                </div>

                                <div>
                                    <label class="font-medium mb-1 block">Document File (PDF/Zip)</label>
                                    <div class="border-2 border-dashed border-gray-300 rounded p-4 text-center hover:bg-gray-50 relative cursor-pointer">
                                        <ion-icon name="document-text-outline" class="text-2xl text-gray-400"></ion-icon>
                                        <p class="text-xs text-gray-500">Click to Upload File</p>
                                        <input type="file" name="book_file" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer" required>
                                    </div>
                                </div>

                            </div>
                            <div class="mt-8 border-t pt-4 text-right">
                                <button type="submit" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition flex items-center inline-flex">
                                    <ion-icon name="cloud-upload-outline" class="mr-2"></ion-icon> Upload Resource
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>
</body>
</html>