<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

if (!isset($_GET['id'])) {
    header("Location: books.php");
    exit;
}

$book_id = intval($_GET['id']);

// Fetch Settings (For Title & Currency)
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
while($row = $set_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';
$currency_symbol = $settings['currency_symbol'] ?? '₦';

$message = "";

// 2. Fetch Existing Book Data
$stmt = $conn->prepare("SELECT * FROM books WHERE id = ?");
$stmt->bind_param("i", $book_id);
$stmt->execute();
$book = $stmt->get_result()->fetch_assoc();

if (!$book) die("Book not found.");

// 3. Fetch Categories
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

// 4. Handle Update
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_book'])) {
    $title = clean_text($_POST['title']);
    $category = clean_text($_POST['category']);
    $description = clean_text($_POST['description']);
$price = !empty($_POST['price']) ? round(floatval($_POST['price']), 2) : 0.00;
    $orig_raw = trim($_POST['original_price'] ?? '');
    $original_price = ($orig_raw !== '' && is_numeric($orig_raw) && floatval($orig_raw) > 0) ? round(floatval($orig_raw), 2) : null;
    if ($original_price !== null && $original_price <= $price) {
        $original_price = null; // Ignore if compare-at price is not higher than selling price
    }
    $tax_status = in_array($_POST['tax_status'] ?? '', ['standard', 'zero_rated', 'exempt', 'non_taxable']) ? $_POST['tax_status'] : ($book['tax_status'] ?? 'exempt');
	
    // A. Handle Thumbnail
    $thumbnail = $book['thumbnail'];
    if (isset($_FILES['thumbnail']) && $_FILES['thumbnail']['error'] == 0) {
        $target_dir = "../assets/images/book/";
        if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
        
        $filename = time() . "_cover_" . basename($_FILES["thumbnail"]["name"]);
        if (move_uploaded_file($_FILES["thumbnail"]["tmp_name"], $target_dir . $filename)) {
            $thumbnail = "assets/images/book/" . $filename;
        }
    }

    // B. Handle Document File
    $file_path = $book['file_path'];
    if (isset($_FILES['book_file']) && $_FILES['book_file']['error'] == 0) {
        $doc_dir = "../assets/books/";
        if (!file_exists($doc_dir)) mkdir($doc_dir, 0777, true);
        
        $docname = time() . "_file_" . basename($_FILES["book_file"]["name"]);
        if (move_uploaded_file($_FILES["book_file"]["tmp_name"], $doc_dir . $docname)) {
            $file_path = "assets/books/" . $docname;
        }
    }

    // --- SECURITY: STATUS LOGIC ---
    $status = $_POST['status'] ?? $book['status'];
    $user_role = $_SESSION['role'] ?? 'Instructor';
    
    if ($user_role !== 'Admin') {
        if ($status === 'Active' && $book['status'] !== 'Active') {
            $status = 'Pending';
        }
    }

// Update DB with Price, Original Price & Tax Status
    $up_stmt = $conn->prepare("UPDATE books SET title=?, category=?, description=?, price=?, original_price=?, tax_status=?, thumbnail=?, file_path=?, status=? WHERE id=?");
    $up_stmt->bind_param("sssddssssi", $title, $category, $description, $price, $original_price, $tax_status, $thumbnail, $file_path, $status, $book_id);
	
    if ($up_stmt->execute()) {
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Book Updated Successfully!</div>';
        $book = $conn->query("SELECT * FROM books WHERE id = $book_id")->fetch_assoc();
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Error: ' . $conn->error . '</div>';
    }
}

// 5. Handle Delete
if (isset($_POST['delete_book'])) {
    $conn->query("DELETE FROM books WHERE id = $book_id");
    header("Location: books.php?msg=deleted");
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Edit Resource - <?php echo htmlspecialchars($site_name); ?></title>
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
                    
                    <div class="flex items-center justify-between mb-10">
                        <div class="flex items-center">
                            <a href="books.php" class="-ml-2 inline-flex p-1.5 text-xl hover:bg-gray-100 rounded-full transition"><ion-icon name="chevron-back-outline"></ion-icon></a>
                            <h3 class="font-semibold md:text-xl text-lg ml-2"> Edit Resource </h3>
                        </div>
                        <form method="POST" onsubmit="return confirm('Are you sure you want to delete this book?');">
                            <button type="submit" name="delete_book" class="text-red-500 hover:bg-red-50 px-3 py-1.5 rounded-md flex items-center font-bold text-sm">
                                <ion-icon name="trash-outline" class="mr-1"></ion-icon> Delete
                            </button>
                        </form>
                    </div>

                    <?php echo $message; ?>

                    <div class="bg-white rounded-md shadow p-6">
                        <form method="POST" enctype="multipart/form-data">
                            <div class="grid sm:grid-cols-2 gap-6">
                                
                                <div class="col-span-2">
                                    <label class="font-medium mb-1 block">Title</label>
                                    <input type="text" name="title" value="<?php echo htmlspecialchars($book['title']); ?>" class="shadow-none with-border w-full p-3 border rounded" required>
                                </div>
                                
                                <div class="col-span-2">
                                    <label class="font-medium mb-1 block">Description</label>
                                    <textarea name="description" class="tiny-editor"><?php echo htmlspecialchars($book['description']); ?></textarea>
                                </div>
                                
                                <div>
                                    <label class="font-medium mb-1 block">Category</label>
                                    <select name="category" class="shadow-none with-border w-full p-3 border rounded bg-white">
                                        <option value="">Select Category</option>
                                        <?php 
                                        if($cat_result->num_rows > 0) {
                                            $cat_result->data_seek(0);
                                            while($cat = $cat_result->fetch_assoc()) {
                                                $selected = ($book['category'] == $cat['title']) ? 'selected' : '';
                                                echo '<option value="'.htmlspecialchars($cat['title']).'" '.$selected.'>'.htmlspecialchars($cat['title']).'</option>';
                                            }
                                        } else {
                                            echo '<option value="General" selected>General</option>';
                                        }
                                        ?>
                                    </select>
                                </div>
                                
                                <!-- CURRENT & ORIGINAL SLASHED PRICE -->
                                <div>
                                    <label class="font-medium mb-1 block">Current Selling Price (<?php echo htmlspecialchars($currency_symbol); ?>)</label>
                                    <input type="number" name="price" step="0.01" min="0" value="<?php echo htmlspecialchars($book['price']); ?>" class="shadow-none with-border w-full p-3 border rounded">
                                    <p class="text-xs text-gray-500 mt-1">Leave 0 for Free.</p>
                                </div>

                                <div>
                                    <label class="font-medium mb-1 block">Original / Slashed Price (<?php echo htmlspecialchars($currency_symbol); ?>) - Optional</label>
                                    <input type="number" name="original_price" step="0.01" min="0" value="<?php echo !empty($book['original_price']) ? htmlspecialchars($book['original_price']) : ''; ?>" class="shadow-none with-border w-full p-3 border rounded" placeholder="e.g. 5000">
                                    <p class="text-xs text-gray-500 mt-1">Must be higher than current price to show a strike-through.</p>
                                </div>

                                <!-- VAT TAX CLASSIFICATION -->
                                <div class="col-span-2 bg-gray-50 dark:bg-gray-800 p-4 rounded-lg border border-gray-200 dark:border-gray-700">
                                    <label class="font-bold text-sm block mb-1">VAT Tax Treatment (Accountant Classification)</label>
                                    <?php $curr_tax = $book['tax_status'] ?? 'exempt'; ?>
                                    <select name="tax_status" class="shadow-none with-border w-full p-2.5 border rounded bg-white dark:bg-gray-900 text-sm">
                                        <option value="exempt" <?php echo ($curr_tax === 'exempt') ? 'selected' : ''; ?>>Exempt (Educational Material / Book) — 0%</option>
                                        <option value="zero_rated" <?php echo ($curr_tax === 'zero_rated') ? 'selected' : ''; ?>>Zero-Rated Product — 0%</option>
                                        <option value="standard" <?php echo ($curr_tax === 'standard') ? 'selected' : ''; ?>>Standard-Rated (Subject to 7.5% VAT when VAT is enabled)</option>
                                        <option value="non_taxable" <?php echo ($curr_tax === 'non_taxable') ? 'selected' : ''; ?>>Non-Taxable / Outside VAT Scope</option>
                                    </select>
                                    <p class="text-xs text-gray-500 mt-1">If VAT collection is disabled in Payment Settings, 0% is charged regardless of this setting.</p>
                                </div>

								<div>
                                    <label class="font-medium mb-1 block">Status</label>
                                    <select name="status" class="shadow-none with-border w-full p-3 border rounded bg-white">
                                        <?php if($_SESSION['role'] === 'Admin' || $book['status'] === 'Active'): ?>
                                            <option value="Active" <?php echo ($book['status'] == 'Active') ? 'selected' : ''; ?>>Active</option>
                                        <?php endif; ?>
                                        <option value="Pending" <?php echo ($book['status'] == 'Pending') ? 'selected' : ''; ?>>Pending (Awaiting Approval)</option>
                                        <option value="Disabled" <?php echo ($book['status'] == 'Disabled') ? 'selected' : ''; ?>>Disabled / Hidden</option>
                                    </select>
                                </div>

                                <div>
                                    <label class="font-medium mb-1 block">Cover Image</label>
                                    <div class="flex items-center gap-4 border p-2 rounded">
                                        <?php if(!empty($book['thumbnail'])): ?>
                                            <img src="../<?php echo $book['thumbnail']; ?>" class="w-16 h-20 object-cover rounded border">
                                        <?php endif; ?>
                                        <input type="file" name="thumbnail" class="text-sm">
                                    </div>
                                    <p class="text-xs text-gray-500 mt-1">Leave empty to keep current image.</p>
                                </div>

                                <div>
                                    <label class="font-medium mb-1 block">Document File</label>
                                    <div class="border p-3 rounded bg-white">
                                        <?php if(!empty($book['file_path'])): ?>
                                            <div class="mb-3 flex items-center bg-gray-50 p-2 rounded border border-gray-200">
                                                <div class="min-w-0 flex-1">
                                                    <p class="text-xs text-gray-500 font-bold uppercase mb-0.5">Current File:</p>
                                                    <div class="text-sm text-gray-700 truncate" title="<?php echo basename($book['file_path']); ?>">
                                                        <ion-icon name="document-text" class="mr-1 align-middle text-blue-600"></ion-icon> 
                                                        <?php echo basename($book['file_path']); ?>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                        <input type="file" name="book_file" class="w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100">
                                    </div>
                                    <p class="text-xs text-gray-500 mt-1">Leave empty to keep current file.</p>
                                </div>

                            </div>
                            <div class="mt-8 border-t pt-4 text-right">
                                <button type="submit" name="update_book" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition">Update Resource</button>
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