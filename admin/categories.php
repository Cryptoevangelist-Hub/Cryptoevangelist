<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$message = "";

// 2. Handle Adding New Category
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_category'])) {
    $title = trim($conn->real_escape_string($_POST['title']));
    $type  = $_POST['type']; // 'Course', 'Book', 'Forum', 'Job', etc.
    
    // Generate Slug
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title)));

    if (!empty($title)) {
        if ($type == 'Forum') {
            // --- FORUM CATEGORY LOGIC ---
            $desc = $conn->real_escape_string($_POST['description']);
            $icon = $conn->real_escape_string($_POST['icon']);
            $color = $conn->real_escape_string($_POST['color']);
            
            $stmt = $conn->prepare("INSERT INTO forum_categories (title, slug, description, icon, color) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssss", $title, $slug, $desc, $icon, $color);
        } else {
            // --- GENERAL CATEGORY LOGIC (Course, Book, Job, Article) ---
            $stmt = $conn->prepare("INSERT INTO categories (title, type, slug) VALUES (?, ?, ?)");
            $stmt->bind_param("sss", $title, $type, $slug);
        }
        
        if ($stmt->execute()) {
            $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4 rounded shadow-sm">Category Added Successfully!</div>';
        } else {
            $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4 rounded shadow-sm">Error: ' . $conn->error . '</div>';
        }
    }
}

// 3. Handle Delete Category
if (isset($_GET['delete_id']) && isset($_GET['source'])) {
    $del_id = intval($_GET['delete_id']);
    $source = $_GET['source']; // 'general' or 'forum'
    
    if ($source == 'forum') {
        $conn->query("DELETE FROM forum_categories WHERE id = $del_id");
    } else {
        $conn->query("DELETE FROM categories WHERE id = $del_id");
    }
    
    header("Location: categories.php?msg=deleted");
    exit;
}

// 4. Fetch All Categories & Group Them
$grouped_cats = [];

// A. Fetch General Categories
$sql_gen = "SELECT id, title, type FROM categories ORDER BY type, title";
$res_gen = $conn->query($sql_gen);
while($row = $res_gen->fetch_assoc()) {
    $type = !empty($row['type']) ? $row['type'] : 'Other';
    // Grouping
    if($type == 'Job') { $grouped_cats['Job Board'][] = $row; }
    elseif($type == 'Course') { $grouped_cats['Courses'][] = $row; }
    elseif($type == 'Book') { $grouped_cats['Library / Books'][] = $row; }
    elseif($type == 'Article') { $grouped_cats['Articles / News'][] = $row; }
    else { $grouped_cats['Other'][] = $row; }
}

// B. Fetch Forum Categories
$sql_forum = "SELECT id, title, color, icon FROM forum_categories ORDER BY title";
$res_forum = $conn->query($sql_forum);
while($row = $res_forum->fetch_assoc()) {
    $row['is_forum'] = true;
    $grouped_cats['Community Forum'][] = $row;
}

// Sort keys so they appear nicely
ksort($grouped_cats);
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Categories Manager - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Card & Header Styles */
        .cat-card-header { padding: 12px 20px; border-bottom: 1px solid #f3f4f6; background: #fafafa; display: flex; align-items: center; justify-content: space-between; }
        .cat-icon { font-size: 1.2rem; margin-right: 8px; }
        
        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .bg-gray-50, html.night-mode .cat-card-header { background-color: #111827 !important; border-color: #374151 !important; }
        html.night-mode input, html.night-mode select, html.night-mode textarea { background-color: #1f2937 !important; color: white !important; border-color: #374151 !important; }
    </style>

    <script>
        function toggleForumFields() {
            var type = document.getElementById('cat_type').value;
            var forumFields = document.getElementById('forum_fields');
            if (type === 'Forum') {
                forumFields.style.display = 'block';
            } else {
                forumFields.style.display = 'none';
            }
        }
    </script>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
 
            <div class="container">

                <div class="flex justify-between items-center mb-8">
                    <div>
                        <h1 class="font-bold text-2xl text-gray-800"> Categories Manager</h1>
                        <p class="text-sm text-gray-500">Organize your content structure.</p>
                    </div>
                    <!-- Trigger Modal -->
                    <a href="#create_category" uk-toggle class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2.5 rounded-md flex items-center shadow-lg transition transform hover:-translate-y-0.5"> 
                        <ion-icon name="add-circle-outline" class="mr-2 text-xl"></ion-icon> <span class="font-semibold">Create New</span> 
                    </a>
                </div>

                <?php echo $message; ?>

                <!-- Masonry Grid -->
                <div class="uk-child-width-1-2@s uk-child-width-1-3@m uk-grid-small" uk-grid="masonry: true">

                    <?php if (!empty($grouped_cats)): ?>
                        <?php foreach ($grouped_cats as $type => $categories): 
                            // Customize Header Appearance
                            $icon = "folder-outline"; $color = "text-gray-600";
                            
                            if(strpos($type, 'Course') !== false) { $icon="play-circle-outline"; $color="text-blue-600"; }
                            if(strpos($type, 'Book') !== false) { $icon="book-outline"; $color="text-green-600"; }
                            if(strpos($type, 'Job') !== false) { $icon="briefcase-outline"; $color="text-orange-600"; }
                            if(strpos($type, 'Article') !== false) { $icon="newspaper-outline"; $color="text-pink-600"; }
                            if(strpos($type, 'Forum') !== false) { $icon="chatbubbles-outline"; $color="text-purple-600"; }
                        ?>
                            
                            <!-- Category Group Card -->
                            <div>
                                <div class="bg-white shadow-sm rounded-lg overflow-hidden border border-gray-200 h-full">
                                    <div class="cat-card-header">
                                        <h4 class="font-bold text-base <?php echo $color; ?> flex items-center">
                                            <ion-icon name="<?php echo $icon; ?>" class="cat-icon"></ion-icon> <?php echo htmlspecialchars($type); ?>
                                        </h4>
                                        <span class="text-xs font-semibold bg-gray-200 text-gray-600 px-2 py-0.5 rounded-full"><?php echo count($categories); ?></span>
                                    </div>
                                    
                                    <!-- List -->
                                    <div class="p-3 space-y-2">
                                        <?php foreach ($categories as $cat): 
                                            $source = isset($cat['is_forum']) ? 'forum' : 'general';
                                            $item_bg = isset($cat['is_forum']) ? "bg-purple-50 text-purple-700 border-purple-100" : "bg-white hover:bg-gray-50 border-gray-100 text-gray-700";
                                        ?>
                                            <div class="<?php echo $item_bg; ?> border flex items-center justify-between rounded-md p-2.5 transition">
                                                <span class="font-medium text-sm truncate pr-2"> <?php echo htmlspecialchars($cat['title']); ?> </span>
                                                
                                                <a href="?delete_id=<?php echo $cat['id']; ?>&source=<?php echo $source; ?>" class="text-gray-400 hover:text-red-500 p-1 rounded hover:bg-red-50 transition" onclick="return confirm('Delete this category? Items inside might lose their categorization.');">
                                                    <ion-icon name="trash-outline"></ion-icon>
                                                </a>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>

                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="col-span-3 w-full">
                            <div class="bg-gray-50 p-12 text-center rounded-lg border-2 border-dashed border-gray-300">
                                <ion-icon name="file-tray-outline" class="text-4xl text-gray-300 mb-2"></ion-icon>
                                <h3 class="text-lg text-gray-500 font-medium">No categories found.</h3>
                            </div>
                        </div>
                    <?php endif; ?>

                </div>
 
            </div>
           
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- Create Category Modal -->
        <div id="create_category" uk-modal>
            <div class="uk-modal-dialog uk-modal-body rounded-lg shadow-2xl p-6">
               <button class="uk-modal-close-default hover:bg-gray-100 p-2 rounded-full m-2" type="button" uk-close></button>
               
               <div class="mb-6 border-b pb-4">
                   <h2 class="uk-modal-title font-bold text-xl text-gray-800">Add New Category</h2>
                   <p class="text-sm text-gray-500">Create a category to organize your content.</p>
               </div>

               <form method="POST" action="">
                   <div class="space-y-5">
                       
                       <div>
                           <label class="font-bold text-sm text-gray-700 mb-1 block">Title</label>
                           <input type="text" name="title" placeholder="e.g. Trading Strategies" class="border border-gray-300 rounded-md w-full p-2.5 focus:ring-2 focus:ring-blue-500 outline-none transition" required>
                       </div>
                       
                       <div>
                           <label class="font-bold text-sm text-gray-700 mb-1 block">Section Type</label>
                           <select name="type" id="cat_type" class="border border-gray-300 rounded-md w-full p-2.5 bg-white focus:ring-2 focus:ring-blue-500 outline-none transition" onchange="toggleForumFields()">
                               <option value="Course">Course Category</option>
                               <option value="Job">Job Category (New)</option>
                               <option value="Book">Library / Book Category</option>
                               <option value="Article">Article / News Category</option>
                               <option value="Forum">Community Forum</option> 
                           </select> 
                       </div>

                       <!-- EXTRA FIELDS FOR FORUM -->
                       <div id="forum_fields" style="display: none;" class="p-4 bg-purple-50 rounded border border-purple-100 space-y-4 animate-fade">
                           <h4 class="text-xs font-bold text-purple-800 uppercase tracking-wide">Forum Specifics</h4>
                           
                           <div>
                               <label class="text-xs font-bold mb-1 block text-purple-700">Description</label>
                               <textarea name="description" rows="2" class="w-full border rounded p-2 text-sm" placeholder="What is this forum section about?"></textarea>
                           </div>

                           <div class="grid grid-cols-2 gap-4">
                               <div>
                                   <label class="text-xs font-bold mb-1 block text-purple-700">Icon Name</label>
                                   <input type="text" name="icon" class="w-full border rounded p-2 text-sm" placeholder="e.g. bitcoin">
                                   <p class="text-[10px] text-gray-500 mt-1">Use Ionicons names</p>
                               </div>
                               <div>
                                   <label class="text-xs font-bold mb-1 block text-purple-700">Badge Color</label>
                                   <select name="color" class="w-full border rounded p-2 text-sm bg-white">
                                       <option value="blue">Blue</option>
                                       <option value="green">Green</option>
                                       <option value="red">Red</option>
                                       <option value="yellow">Yellow</option>
                                       <option value="purple">Purple</option>
                                   </select>
                               </div>
                           </div>
                       </div>
                       
                       <div class="pt-4">
                           <button type="submit" name="add_category" class="bg-blue-600 w-full py-3 rounded-md text-white font-bold hover:bg-blue-700 transition shadow-lg transform hover:-translate-y-0.5">
                               Create Category
                           </button>
                       </div>
                   </div>
               </form>

            </div>
        </div>

        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <?php include 'includes/footer.php'; ?>
 
</body>
</html>