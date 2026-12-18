<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// FETCH SYSTEM SETTINGS (For Title)
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
while($row = $set_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';

$message = "";
$course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;

// --- RESOURCE HELPER FUNCTION (Phase 2) ---
function formatBytes($bytes, $precision = 1) {
    $units = array('B', 'KB', 'MB', 'GB', 'TB');
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}
// ------------------------------------------

// 2. Fetch Course Info
if ($course_id) {
    $c_sql = "SELECT title FROM courses WHERE id = ?";
    $c_stmt = $conn->prepare($c_sql);
    $c_stmt->bind_param("i", $course_id);
    $c_stmt->execute();
    $course_title = $c_stmt->get_result()->fetch_assoc()['title'] ?? 'Unknown Course';
} else {
    die("No Course Selected");
}

// -------------------------------------------------------------
// 3. HANDLE MODULE ACTIONS
// -------------------------------------------------------------
if ($_SERVER["REQUEST_METHOD"] == "POST") {

    // A. ADD MODULE
    if (isset($_POST['add_module'])) {
        $mod_title = trim($_POST['module_title']);
        if (!empty($mod_title)) {
            // Auto-Sort: End of list
            $ord_q = $conn->query("SELECT MAX(sort_order) as max_o FROM course_modules WHERE course_id = $course_id");
            $next = ($ord_q->fetch_assoc()['max_o'] ?? 0) + 1;
            
            $stmt = $conn->prepare("INSERT INTO course_modules (course_id, title, sort_order) VALUES (?, ?, ?)");
            $stmt->bind_param("isi", $course_id, $mod_title, $next);
            $stmt->execute();
            $message = '<div class="bg-blue-100 text-blue-700 p-3 rounded mb-4">Module Created!</div>';
        }
    }

    // B. DELETE MODULE
    if (isset($_POST['delete_module'])) {
        $mod_id = intval($_POST['module_id']);
        // Delete module
        $conn->query("DELETE FROM course_modules WHERE id = $mod_id AND course_id = $course_id");
        // Move lessons to "Uncategorized" (0) or Delete them? 
        // Logic: Delete lessons too to keep clean, or update to 0. Let's delete for now to match Udemy style delete.
        $conn->query("DELETE FROM lessons WHERE module_id = $mod_id");
        $message = '<div class="bg-red-100 text-red-700 p-3 rounded mb-4">Module and its lessons deleted.</div>';
    }

    // C. UPDATE MODULE TITLE
    if (isset($_POST['update_module'])) {
        $mod_id = intval($_POST['module_id']);
        $new_title = trim($_POST['module_title']);
        $stmt = $conn->prepare("UPDATE course_modules SET title = ? WHERE id = ?");
        $stmt->bind_param("si", $new_title, $mod_id);
        $stmt->execute();
    }

    // -------------------------------------------------------------
    // 4. HANDLE LESSON ACTIONS
    // -------------------------------------------------------------

    // D. ADD LESSON
    if (isset($_POST['add_lesson'])) {
        $title = $_POST['title'];
        $video_url = $_POST['video_url'];
        $duration = $_POST['duration'];
        $module_id = intval($_POST['module_id']); // Required now
        
        // Auto-Sort inside Module
        $l_ord = $conn->query("SELECT MAX(sort_order) as max_o FROM lessons WHERE module_id = $module_id");
        $l_next = ($l_ord->fetch_assoc()['max_o'] ?? 0) + 1;
        
        $stmt = $conn->prepare("INSERT INTO lessons (course_id, module_id, title, video_url, duration, sort_order) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("iisssi", $course_id, $module_id, $title, $video_url, $duration, $l_next);

        if ($stmt->execute()) {
            $message = '<div class="bg-green-100 text-green-700 p-3 rounded mb-4">Lesson Added!</div>';
        }
    }

    // E. UPDATE LESSON
    if (isset($_POST['update_lesson'])) {
        $lid = intval($_POST['lesson_id']);
        $title = $_POST['title'];
        $video = $_POST['video_url'];
        $dur = $_POST['duration'];
        $mod_id = intval($_POST['module_id']);
        
        $up_stmt = $conn->prepare("UPDATE lessons SET title=?, video_url=?, duration=?, module_id=? WHERE id=?");
        $up_stmt->bind_param("sssii", $title, $video, $dur, $mod_id, $lid);
        $up_stmt->execute();
        $message = '<div class="bg-blue-100 text-blue-700 p-3 rounded mb-4">Lesson Updated!</div>';
    }

    // F. DELETE LESSON
    if (isset($_POST['delete_lesson_id'])) {
        $del_id = intval($_POST['delete_lesson_id']);
        $conn->query("DELETE FROM lessons WHERE id = $del_id");
        $message = '<div class="bg-red-100 text-red-700 p-3 rounded mb-4">Lesson Deleted.</div>';
    }
	
	// G. ADD RESOURCE (Supports Files, Links, and Paid Products)
    if (isset($_POST['add_resource'])) {
        $r_lesson_id = intval($_POST['lesson_id']);
        $r_type = in_array($_POST['resource_type'], ['file', 'link', 'product']) ? $_POST['resource_type'] : 'file';
        $r_title = $conn->real_escape_string(trim($_POST['title']));
        
        $r_ord_query = $conn->query("SELECT MAX(sort_order) as max_o FROM lesson_resources WHERE lesson_id = $r_lesson_id");
        $r_next = ($r_ord_query->fetch_assoc()['max_o'] ?? 0) + 1;
        
        if ($r_type === 'product') {
            // Attach Paid Digital Product from Library
            $r_prod_id = intval($_POST['product_id'] ?? 0);
            if ($r_prod_id <= 0) {
                $message = '<div class="bg-yellow-100 text-yellow-700 p-3 rounded-lg mb-4 border border-yellow-200 font-bold">Please select a product from the library.</div>';
            } else {
                $p_info = $conn->query("SELECT title FROM books WHERE id = $r_prod_id")->fetch_assoc();
                $r_title_clean = trim($_POST['title'] ?? '');
                if ($r_title_clean === '' && $p_info) {
                    $r_title_clean = $p_info['title'];
                }

                $stmt = $conn->prepare("INSERT INTO lesson_resources (lesson_id, resource_type, product_id, title, file_path_or_url, sort_order) VALUES (?, 'product', ?, ?, '', ?)");
                $stmt->bind_param("iisi", $r_lesson_id, $r_prod_id, $r_title_clean, $r_next);
                if ($stmt->execute()) {
                    $message = '<div class="bg-purple-100 text-purple-700 p-3 rounded-lg mb-4 shadow-sm border border-purple-200 font-bold flex items-center gap-2"><ion-icon name="bag-handle-outline" class="text-xl"></ion-icon> Paid product attached to lesson!</div>';
                }
            }
        } elseif ($r_type === 'link') {
            $r_url = $conn->real_escape_string($_POST['link_url']);
            $stmt = $conn->prepare("INSERT INTO lesson_resources (lesson_id, resource_type, title, file_path_or_url, sort_order) VALUES (?, 'link', ?, ?, ?)");
            $stmt->bind_param("issi", $r_lesson_id, $r_title, $r_url, $r_next);
            if ($stmt->execute()) {
                $message = '<div class="bg-green-100 text-green-700 p-3 rounded-lg mb-4 shadow-sm border border-green-200 font-bold flex items-center gap-2"><ion-icon name="link-outline" class="text-xl"></ion-icon> Link resource added successfully!</div>';
            }
        } elseif ($r_type === 'file') {
            if (isset($_FILES['resource_file']) && $_FILES['resource_file']['error'] == 0) {
                $target_dir = "../assets/resources/";
                if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
                
                $raw_name = basename($_FILES["resource_file"]["name"]);
                $ext = strtolower(pathinfo($raw_name, PATHINFO_EXTENSION));
                $filename = time() . "_" . preg_replace('/[^a-zA-Z0-9.-]/', '_', $raw_name);
                $target_file = $target_dir . $filename;
                
                $raw_size = $_FILES["resource_file"]["size"];
                $formatted_size = formatBytes($raw_size);
                
                if (move_uploaded_file($_FILES["resource_file"]["tmp_name"], $target_file)) {
                    $db_path = "assets/resources/" . $filename;
                    $stmt = $conn->prepare("INSERT INTO lesson_resources (lesson_id, resource_type, title, file_path_or_url, file_size, file_extension, sort_order) VALUES (?, 'file', ?, ?, ?, ?, ?)");
                    $stmt->bind_param("issssi", $r_lesson_id, $r_title, $db_path, $formatted_size, $ext, $r_next);
                    if ($stmt->execute()) {
                        $message = '<div class="bg-blue-100 text-blue-700 p-3 rounded-lg mb-4 shadow-sm border border-blue-200 font-bold flex items-center gap-2"><ion-icon name="cloud-upload-outline" class="text-xl"></ion-icon> File resource uploaded successfully!</div>';
                    }
                }
            }
        }
    }

    // H. DELETE RESOURCE (Phase 2)
    if (isset($_POST['delete_resource_id'])) {
        $del_res_id = intval($_POST['delete_resource_id']);
        
        // Fetch to check if it's a file so we can delete it from the server
        $res_check = $conn->query("SELECT resource_type, file_path_or_url FROM lesson_resources WHERE id = $del_res_id");
        
        if ($res_check && $res_check->num_rows > 0) {
            $r_data = $res_check->fetch_assoc();
            
            // Server Space Saver: Delete the physical file!
            if ($r_data['resource_type'] == 'file') {
                $file_to_delete = "../" . $r_data['file_path_or_url'];
                if (file_exists($file_to_delete)) {
                    unlink($file_to_delete); 
                }
            }
            
            $conn->query("DELETE FROM lesson_resources WHERE id = $del_res_id");
            $message = '<div class="bg-gray-100 text-gray-600 p-3 rounded-lg mb-4 border border-gray-200 font-bold flex items-center gap-2"><ion-icon name="trash-outline" class="text-xl"></ion-icon> Resource removed permanently.</div>';
        }
    }
}

// 5. FETCH DATA & ATTACH RESOURCES (Phase 3 Part 1)
// Fetch Modules
$modules = [];
$mod_sql = "SELECT * FROM course_modules WHERE course_id = $course_id ORDER BY sort_order ASC";
$mod_res = $conn->query($mod_sql);

if ($mod_res) {
    while($m = $mod_res->fetch_assoc()) {
        // Fetch Lessons for this Module
        $l_sql = "SELECT * FROM lessons WHERE module_id = " . $m['id'] . " ORDER BY sort_order ASC";
        $l_res = $conn->query($l_sql);
        
        $lessons = [];
        if ($l_res) {
            while($l = $l_res->fetch_assoc()) {
                $lid = $l['id'];
                // Fetch Resources specific to this lesson
                $r_sql = "SELECT * FROM lesson_resources WHERE lesson_id = $lid ORDER BY sort_order ASC, created_at ASC";
                $l['resources'] = $conn->query($r_sql)->fetch_all(MYSQLI_ASSOC);
                $lessons[] = $l;
            }
        }
        $m['lessons'] = $lessons;
        $modules[] = $m;
    }
}

// Fetch "Uncategorized" Lessons (Legacy Support)
$legacy_lessons = [];
$leg_res = $conn->query("SELECT * FROM lessons WHERE course_id = $course_id AND module_id = 0 ORDER BY sort_order ASC");
if ($leg_res) {
    while($l = $leg_res->fetch_assoc()) {
        $lid = $l['id'];
        $r_sql = "SELECT * FROM lesson_resources WHERE lesson_id = $lid ORDER BY sort_order ASC, created_at ASC";
        $l['resources'] = $conn->query($r_sql)->fetch_all(MYSQLI_ASSOC);
        $legacy_lessons[] = $l;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage Content - <?php echo htmlspecialchars($site_name); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- SortableJS (Drag & Drop) -->
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@latest/Sortable.min.js"></script>

    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode input, html.night-mode select { background-color: #111827 !important; border-color: #374151; color: white; }
        
        .drag-handle { cursor: move; color: #9ca3af; }
        .drag-handle:hover { color: #4b5563; }
        
        .module-card { border: 1px solid #e5e7eb; border-radius: 8px; margin-bottom: 20px; background: #fff; overflow: hidden; }
        .module-header { background: #f9fafb; padding: 12px 15px; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e5e7eb; }
        .module-body { padding: 0; }
        
        .lesson-item { padding: 12px 15px; border-bottom: 1px solid #f3f4f6; display: flex; align-items: center; background: white; }
        .lesson-item:last-child { border-bottom: none; }
        .lesson-item:hover { background: #f9fafb; }
        
        /* Highlight drop area */
        .sortable-ghost { opacity: 0.4; background: #e0f2fe; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container max-w-5xl">
                
                <!-- Breadcrumb -->
                <div class="flex items-center mb-8">
                    <a href="courses.php" class="mr-4 bg-gray-100 p-2 rounded-full hover:bg-gray-200 transition"><ion-icon name="arrow-back" class="text-xl"></ion-icon></a>
                    <div>
                        <h3 class="text-2xl font-bold"> Curriculum </h3>
                        <p class="text-sm text-gray-500">Editing: <span class="text-blue-600 font-bold"><?php echo htmlspecialchars($course_title); ?></span></p>
                    </div>
                </div>

                <?php echo $message; ?>

                <div class="grid lg:grid-cols-3 gap-8">
                    
                    <!-- LEFT: CONTENT BUILDER (Drag & Drop Area) -->
                    <div class="lg:col-span-2 space-y-6" id="modules-container">
                        
                        <!-- 1. UNCATEGORIZED (If Any) -->
                        <?php if(!empty($legacy_lessons)): ?>
                        <div class="module-card border-red-200">
                            <div class="module-header bg-red-50">
                                <h4 class="font-bold text-red-600 text-sm">Uncategorized Lessons</h4>
                                <span class="text-xs text-red-500">Please move these to a module</span>
                            </div>
                            <div class="module-body" id="legacy-list">
                                <?php foreach($legacy_lessons as $l): ?>
                                    <!-- Reusing lesson Item Layout -->
                                    <div class="lesson-item group" data-id="<?php echo $l['id']; ?>">
                                        <div class="drag-handle mr-3"><ion-icon name="grid-outline"></ion-icon></div>
                                        <div class="flex-1">
                                            <div class="font-medium text-sm"><?php echo htmlspecialchars($l['title']); ?></div>
                                        </div>
                                        <button uk-toggle="target: #edit-lesson-<?php echo $l['id']; ?>" class="text-gray-400 hover:text-blue-600"><ion-icon name="create-outline"></ion-icon></button>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- 2. MODULES LOOP -->
                        <?php foreach($modules as $mod): ?>
                        <div class="module-card" data-mod-id="<?php echo $mod['id']; ?>">
                            <div class="module-header group">
                                <div class="flex items-center gap-3">
                                    <span class="drag-handle-mod cursor-move text-gray-400"><ion-icon name="reorder-two-outline" class="text-xl"></ion-icon></span>
                                    <h4 class="font-bold text-gray-800 text-base">Module: <?php echo htmlspecialchars($mod['title']); ?></h4>
                                </div>
                                <div class="flex items-center gap-2 opacity-0 group-hover:opacity-100 transition">
                                    <button uk-toggle="target: #edit-mod-<?php echo $mod['id']; ?>" class="text-gray-400 hover:text-blue-600"><ion-icon name="pencil"></ion-icon></button>
                                    <form method="POST" onsubmit="return confirm('Delete Module? All lessons inside will be deleted!');" style="display:inline;">
                                        <input type="hidden" name="delete_module" value="1">
                                        <input type="hidden" name="module_id" value="<?php echo $mod['id']; ?>">
                                        <button class="text-gray-400 hover:text-red-600"><ion-icon name="trash"></ion-icon></button>
                                    </form>
                                </div>
                            </div>

                            <!-- LESSONS LIST -->
                            <div class="module-body lesson-sortable" data-module-id="<?php echo $mod['id']; ?>">
                                <?php foreach($mod['lessons'] as $l): ?>
                                <div class="lesson-item group" data-id="<?php echo $l['id']; ?>">
                                    <div class="drag-handle mr-3"><ion-icon name="grid-outline"></ion-icon></div>
                                    <div class="flex-1">
                                        <div class="flex items-center gap-2">
                                            <ion-icon name="play-circle" class="text-gray-400 text-lg"></ion-icon>
                                            <span class="font-medium text-sm text-gray-800"><?php echo htmlspecialchars($l['title']); ?></span>
                                        </div>
                                        <div class="text-xs text-gray-400 ml-6 mt-0.5"><?php echo htmlspecialchars($l['duration']); ?></div>
                                    </div>
                                    <div class="flex items-center gap-2 opacity-0 group-hover:opacity-100 transition">
                                        <a href="manage-quiz.php?lesson_id=<?php echo $l['id']; ?>" class="text-xs bg-purple-50 text-purple-600 px-2 py-1 rounded font-bold">Quiz</a>
                                        
                                        <!-- NEW RESOURCE BUTTON -->
                                        <button type="button" onclick='openResourceModal(<?php echo htmlspecialchars(json_encode($l), ENT_QUOTES, "UTF-8"); ?>)' class="bg-indigo-50 hover:bg-indigo-100 text-indigo-600 px-2 py-1 rounded text-xs font-bold transition flex items-center gap-1 shadow-sm border border-indigo-100 dark:bg-indigo-500/10 dark:border-indigo-500/20 dark:text-indigo-400 dark:hover:bg-indigo-500/20">
                                            <ion-icon name="folder-open"></ion-icon> 
                                            Resources <span class="bg-indigo-200 dark:bg-indigo-500/30 px-1 rounded text-[9px]"><?php echo count($l['resources'] ?? []); ?></span>
                                        </button>

                                        <button uk-toggle="target: #edit-lesson-<?php echo $l['id']; ?>" class="text-gray-400 hover:text-blue-600"><ion-icon name="create-outline"></ion-icon></button>
                                        <form method="POST" onsubmit="return confirm('Delete Lesson?');" style="display:inline;">
                                            <input type="hidden" name="delete_lesson_id" value="<?php echo $l['id']; ?>">
                                            <button class="text-gray-400 hover:text-red-600"><ion-icon name="trash-outline"></ion-icon></button>
                                        </form>
                                    </div>
                                </div>

                                <!-- EDIT LESSON MODAL -->
                                <div id="edit-lesson-<?php echo $l['id']; ?>" uk-modal>
                                    <div class="uk-modal-dialog rounded-md shadow-lg">
                                        <button class="uk-modal-close-default m-3" type="button" uk-close></button>
                                        <div class="uk-modal-header rounded-t-md"><h3 class="text-lg font-bold">Edit Lesson</h3></div>
                                        <form method="POST" class="p-6 space-y-4">
                                            <input type="hidden" name="lesson_id" value="<?php echo $l['id']; ?>">
                                            <div>
                                                <label class="block text-sm font-bold mb-1">Move to Module</label>
                                                <select name="module_id" class="border p-2 rounded w-full">
                                                    <?php foreach($modules as $m_opt): ?>
                                                        <option value="<?php echo $m_opt['id']; ?>" <?php if($m_opt['id'] == $mod['id']) echo 'selected'; ?>>
                                                            <?php echo htmlspecialchars($m_opt['title']); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div><label class="block text-sm font-bold mb-1">Title</label><input type="text" name="title" value="<?php echo htmlspecialchars($l['title']); ?>" class="border p-2 w-full"></div>
                                            <div><label class="block text-sm font-bold mb-1">Video URL</label><input type="text" name="video_url" value="<?php echo htmlspecialchars($l['video_url']); ?>" class="border p-2 w-full"></div>
                                            <div><label class="block text-sm font-bold mb-1">Duration</label><input type="text" name="duration" value="<?php echo htmlspecialchars($l['duration']); ?>" class="border p-2 w-full"></div>
                                            <div class="text-right"><button type="submit" name="update_lesson" class="bg-blue-600 text-white px-6 py-2 rounded font-bold">Save</button></div>
                                        </form>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                                
                                <?php if(empty($mod['lessons'])): ?>
                                    <div class="p-4 text-center text-xs text-gray-400 italic bg-gray-50">Drop lessons here</div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- EDIT MODULE MODAL -->
                        <div id="edit-mod-<?php echo $mod['id']; ?>" uk-modal>
                            <div class="uk-modal-dialog rounded-md">
                                <div class="uk-modal-header"><h3 class="text-lg font-bold">Rename Module</h3></div>
                                <form method="POST" class="p-6">
                                    <input type="hidden" name="module_id" value="<?php echo $mod['id']; ?>">
                                    <input type="text" name="module_title" value="<?php echo htmlspecialchars($mod['title']); ?>" class="border p-2 w-full mb-4" required>
                                    <button type="submit" name="update_module" class="bg-blue-600 text-white px-4 py-2 rounded">Save</button>
                                </form>
                            </div>
                        </div>
                        <?php endforeach; ?>

                        <!-- Empty State -->
                        <?php if(empty($modules)): ?>
                            <div class="p-10 border-2 border-dashed border-gray-300 rounded text-center text-gray-500">
                                <ion-icon name="albums-outline" class="text-4xl mb-2"></ion-icon>
                                <p>No modules created yet. Start by adding a module on the right.</p>
                            </div>
                        <?php endif; ?>

                    </div>

                    <!-- RIGHT: TOOLS PANEL -->
                    <div class="lg:col-span-1 space-y-6">
                        
                        <!-- 1. Create Module -->
                        <div class="bg-white p-5 rounded-md shadow border border-gray-200">
                            <h4 class="font-bold text-gray-800 mb-3">Create Module</h4>
                            <form method="POST">
                                <div class="flex gap-2">
                                    <input type="text" name="module_title" class="border rounded px-3 py-2 w-full text-sm" placeholder="e.g. Intro to Web3" required>
                                    <button type="submit" name="add_module" class="bg-blue-600 text-white px-3 py-2 rounded hover:bg-blue-700">
                                        <ion-icon name="add"></ion-icon>
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- 2. Add Lesson -->
                        <div class="bg-white p-5 rounded-md shadow border border-gray-200 sticky top-24">
                            <h4 class="font-bold text-gray-800 mb-3">Add Lesson</h4>
                            <form method="POST">
                                <div class="space-y-3">
                                    <div>
                                        <label class="text-xs font-bold text-gray-500 uppercase block mb-1">Lesson Title</label>
                                        <input type="text" name="title" class="border rounded p-2 w-full text-sm" required>
                                    </div>
                                    
                                    <div>
                                        <label class="text-xs font-bold text-gray-500 uppercase block mb-1">Add to Module</label>
                                        <select name="module_id" class="border rounded p-2 w-full text-sm bg-gray-50" required>
                                            <?php foreach($modules as $m): ?>
                                                <option value="<?php echo $m['id']; ?>"><?php echo htmlspecialchars($m['title']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div>
                                        <label class="text-xs font-bold text-gray-500 uppercase block mb-1">Video URL</label>
                                        <input type="text" name="video_url" class="border rounded p-2 w-full text-sm" placeholder="Embed Link">
                                    </div>

                                    <div>
                                        <label class="text-xs font-bold text-gray-500 uppercase block mb-1">Duration</label>
                                        <input type="text" name="duration" class="border rounded p-2 w-full text-sm" placeholder="10 min">
                                    </div>

                                    <button type="submit" name="add_lesson" class="bg-green-600 text-white w-full py-2.5 rounded font-bold hover:bg-green-700 shadow-sm mt-2">
                                        Add to Course
                                    </button>
                                </div>
                            </form>
                        </div>

                    </div>

                </div>
            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        
        <?php include 'includes/sidebar.php'; ?>
		
		<!-- RESOURCES MODAL -->
    <div id="modal-resources" class="uk-flex-top" uk-modal>
        <div class="uk-modal-dialog rounded-2xl shadow-2xl overflow-hidden bg-white dark:bg-[#111318] border border-gray-100 dark:border-gray-800 w-full max-w-2xl">
            <button class="uk-modal-close-default p-2 bg-gray-100 dark:bg-gray-800 text-gray-500 hover:text-gray-900 dark:hover:text-white rounded-full m-3 transition" type="button" uk-close></button>
            
            <div class="p-6 md:p-8">
                <h2 class="text-xl font-black text-gray-900 dark:text-white mb-1 flex items-center gap-2">
                    <ion-icon name="folder-open" class="text-indigo-600"></ion-icon> Manage Lesson Resources
                </h2>
                <p class="text-xs text-gray-500 mb-6">Attach files, external links, or paid products to: <strong id="res_lesson_title" class="text-blue-600"></strong></p>

                <!-- ADD NEW RESOURCE FORM -->
                <form method="POST" enctype="multipart/form-data" class="bg-gray-50 dark:bg-[#0f1115] border border-gray-200 dark:border-gray-800 p-5 rounded-xl mb-8">
                    <input type="hidden" name="lesson_id" id="res_lesson_id" value="">
                    
                    <div class="flex flex-wrap gap-4 mb-4">
                        <label class="flex items-center gap-2 cursor-pointer group">
                            <input type="radio" name="resource_type" value="file" checked onclick="toggleResourceType('file')" class="w-4 h-4 text-blue-600">
                            <span class="text-xs font-bold text-gray-700 dark:text-gray-300 group-hover:text-blue-600 transition">Upload File</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer group">
                            <input type="radio" name="resource_type" value="link" onclick="toggleResourceType('link')" class="w-4 h-4 text-purple-600">
                            <span class="text-xs font-bold text-gray-700 dark:text-gray-300 group-hover:text-purple-600 transition">External Link</span>
                        </label>
                        <!-- NEW: Attach Paid Product Radio -->
                        <label class="flex items-center gap-2 cursor-pointer group">
                            <input type="radio" name="resource_type" value="product" onclick="toggleResourceType('product')" class="w-4 h-4 text-green-600">
                            <span class="text-xs font-bold text-green-700 dark:text-green-400 group-hover:text-green-800 transition">Attach Paid Product / Book</span>
                        </label>
                    </div>

                    <div class="space-y-4 mb-4">
                        <!-- Box for Paid Product Selection -->
                        <div id="box_product" style="display: none;">
                            <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-1">Select Digital Product From Library</label>
                            <select name="product_id" id="product_selector" class="w-full border rounded-lg p-2.5 text-xs bg-white dark:bg-[#111318]">
                                <option value="">-- Choose Product --</option>
                                <?php 
                                    $book_opts = $conn->query("SELECT id, title, price FROM books WHERE status = 'Active' ORDER BY title ASC");
                                    if ($book_opts) {
                                        while ($b_opt = $book_opts->fetch_assoc()) {
                                            $b_price = ($b_opt['price'] > 0) ? "₦" . number_format($b_opt['price'], 2) : "Free";
                                            echo '<option value="' . $b_opt['id'] . '" data-title="' . htmlspecialchars($b_opt['title'], ENT_QUOTES) . '">' . htmlspecialchars($b_opt['title']) . ' (' . $b_price . ')</option>';
                                        }
                                    }
                                ?>
                            </select>
                            <p class="text-[10px] text-gray-400 mt-1">Reuses the existing product. Students who purchase it can download it directly.</p>
                        </div>

                        <div>
                            <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-1">Display Title</label>
                            <input type="text" name="title" id="res_input_title" class="w-full border border-gray-200 dark:border-gray-700 rounded-lg p-2.5 text-sm bg-white dark:bg-[#111318]" placeholder="e.g. DeFi Yield Farming Cheat Sheet" required>
                        </div>
                        
                        <div id="box_file">
                            <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-1">Select File (PDF, DOCX, XLSX)</label>
                            <input type="file" name="resource_file" class="w-full text-xs text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-xs file:font-bold file:bg-blue-50 file:text-blue-700">
                        </div>

                        <div id="box_link" style="display: none;">
                            <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-1">URL / Link</label>
                            <input type="url" name="link_url" class="w-full border border-gray-200 dark:border-gray-700 rounded-lg p-2.5 text-sm bg-white dark:bg-[#111318]" placeholder="https://...">
                        </div>
                    </div>

                    <button type="submit" name="add_resource" class="bg-indigo-600 text-white px-6 py-2.5 rounded-lg font-bold text-sm shadow-md hover:bg-indigo-700 transition w-full">
                        + Attach to Lesson
                    </button>
                </form>

                <!-- EXISTING RESOURCES LIST -->
                <h4 class="text-[10px] font-black uppercase text-gray-400 tracking-widest mb-3">Currently Attached</h4>
                <div id="existing-resources-list" class="space-y-3 max-h-48 overflow-y-auto pr-2"></div>
            </div>
        </div>
    </div>

    </div>
    <?php include 'includes/footer.php'; ?>

    <!-- JAVASCRIPT: DRAG & DROP LOGIC -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            
            // 1. Sort Modules (Vertical)
            var modContainer = document.getElementById('modules-container');
            if (modContainer) {
                new Sortable(modContainer, {
                    handle: '.drag-handle-mod',
                    animation: 150,
                    ghostClass: 'sortable-ghost',
                    onEnd: function() {
                        saveModuleOrder();
                    }
                });
            }

            // 2. Sort Lessons (Inside Modules + Cross-Module)
            var lessonLists = document.querySelectorAll('.lesson-sortable');
            lessonLists.forEach(function(list) {
                new Sortable(list, {
                    group: 'lessons', // Allow dragging between modules
                    handle: '.drag-handle',
                    animation: 150,
                    ghostClass: 'sortable-ghost',
                    onEnd: function(evt) {
                        saveLessonOrder(evt.item);
                    }
                });
            });

            function saveModuleOrder() {
                var order = [];
                document.querySelectorAll('.module-card').forEach(function(item) {
                    order.push(item.getAttribute('data-mod-id'));
                });
                
                let fd = new FormData();
                fd.append('action', 'reorder_modules');
                fd.append('order', JSON.stringify(order));
                fetch('includes/ajax_actions.php', { method: 'POST', body: fd });
            }

            function saveLessonOrder(item) {
                // We need to save the order for the module where the item LANDED
                var newModuleId = item.closest('.lesson-sortable').getAttribute('data-module-id');
                
                var targetList = item.closest('.lesson-sortable');
                var order = [];
                targetList.querySelectorAll('.lesson-item').forEach(function(li) {
                    order.push(li.getAttribute('data-id'));
                });

                let fd = new FormData();
                fd.append('action', 'reorder_lessons_v2'); 
                fd.append('module_id', newModuleId);
                fd.append('lesson_ids', JSON.stringify(order));
                
                fetch('includes/ajax_actions.php', { method: 'POST', body: fd });
            }
			
			// 3. Sort Resources (Inside Modal)
            var resContainer = document.getElementById('existing-resources-list');
            if (resContainer) {
                new Sortable(resContainer, {
                    handle: '.drag-handle-res',
                    animation: 150,
                    ghostClass: 'sortable-ghost',
                    onEnd: function() {
                        saveResourceOrder();
                    }
                });
            }

            function saveResourceOrder() {
                var order = [];
                document.querySelectorAll('#existing-resources-list .resource-item').forEach(function(item) {
                    order.push(item.getAttribute('data-res-id'));
                });
                
                let fd = new FormData();
                fd.append('action', 'reorder_resources');
                fd.append('order', JSON.stringify(order));
                
                fetch('includes/ajax_actions.php', { method: 'POST', body: fd })
                .then(res => res.json())
                .then(data => {
                    if(data.status === 'success') {
                        UIkit.notification({message: 'Resource order updated!', status: 'success', pos: 'bottom-right', timeout: 2000});
                    }
                });
            }
            
        });
		
		function toggleResourceType(type) {
            document.getElementById('box_file').style.display = (type === 'file') ? 'block' : 'none';
            document.getElementById('box_link').style.display = (type === 'link') ? 'block' : 'none';
            document.getElementById('box_product').style.display = (type === 'product') ? 'block' : 'none';
        }

        // Auto-fill title when a product is selected
        document.getElementById('product_selector')?.addEventListener('change', function() {
            var selectedOpt = this.options[this.selectedIndex];
            var title = selectedOpt.getAttribute('data-title');
            if (title) {
                document.getElementById('res_input_title').value = title;
            }
        });

        function openResourceModal(lesson) {
            document.getElementById('res_lesson_id').value = lesson.id;
            document.getElementById('res_lesson_title').innerText = lesson.title;
            
            const listContainer = document.getElementById('existing-resources-list');
            listContainer.innerHTML = '';

            if (!lesson.resources || lesson.resources.length === 0) {
                listContainer.innerHTML = '<div class="text-center text-xs text-gray-400 italic py-4">No resources attached to this lesson yet.</div>';
            } else {
                lesson.resources.forEach(r => {
                    let icon = 'document-text';
                    let meta = `${r.file_extension ? r.file_extension.toUpperCase() : 'FILE'} • ${r.file_size || ''}`;
                    if (r.resource_type === 'link') {
                        icon = 'link';
                        meta = 'External Link';
                    } else if (r.resource_type === 'product') {
                        icon = 'bag-handle';
                        meta = 'PAID PRODUCT / ATTACHMENT';
                    }
                    
                    let html = `
                        <div class="resource-item flex items-center justify-between p-3 border border-gray-100 dark:border-gray-800 rounded-lg bg-white dark:bg-[#111318]" data-res-id="${r.id}">
                            <div class="flex items-center gap-3 w-full">
                                <div class="w-8 h-8 rounded bg-gray-50 dark:bg-[#0f1115] text-gray-500 flex items-center justify-center text-lg shrink-0 border border-gray-100 dark:border-gray-700">
                                    <ion-icon name="${icon}"></ion-icon>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <div class="text-xs font-bold text-gray-900 dark:text-white truncate">${r.title}</div>
                                    <div class="text-[9px] font-bold text-indigo-500 uppercase tracking-widest mt-0.5">${meta}</div>
                                </div>
                            </div>
                            <form method="POST" class="m-0 flex-shrink-0 ml-2" onsubmit="return confirm('Remove this resource?');">
                                <input type="hidden" name="delete_resource_id" value="${r.id}">
                                <button type="submit" class="text-red-400 hover:text-red-600 p-2 hover:bg-red-50 rounded transition">
                                    <ion-icon name="trash-outline" class="text-base"></ion-icon>
                                </button>
                            </form>
                        </div>
                    `;
                    listContainer.insertAdjacentHTML('beforeend', html);
                });
            }

            document.querySelector('input[name="resource_type"][value="file"]').checked = true;
            toggleResourceType('file');
            UIkit.modal('#modal-resources').show();
        }

        function openResourceModal(lesson) {
            // Set Hidden ID and Title
            document.getElementById('res_lesson_id').value = lesson.id;
            document.getElementById('res_lesson_title').innerText = lesson.title;
            
            // Render existing resources
            const listContainer = document.getElementById('existing-resources-list');
            listContainer.innerHTML = '';

            if (!lesson.resources || lesson.resources.length === 0) {
                listContainer.innerHTML = '<div class="text-center text-xs text-gray-400 italic py-4">No resources attached to this lesson yet.</div>';
            } else {
                lesson.resources.forEach(r => {
                    let icon = r.resource_type === 'link' ? 'link' : 'document-text';
                    let meta = r.resource_type === 'link' ? 'External Link' : `${r.file_extension ? r.file_extension.toUpperCase() : 'FILE'} • ${r.file_size}`;
                    
                    let html = `
                        <!-- Added .resource-item class and data-res-id for tracking -->
                        <div class="resource-item flex items-center justify-between p-3 border border-gray-100 dark:border-gray-800 rounded-lg bg-white dark:bg-[#111318]" data-res-id="${r.id}">
                            <div class="flex items-center gap-3 w-full">
                                <!-- NEW: The Drag Handle -->
                                <div class="drag-handle-res cursor-move text-gray-400 hover:text-gray-600 dark:hover:text-gray-300 transition text-lg flex-shrink-0">
                                    <ion-icon name="grid-outline"></ion-icon>
                                </div>

                                <div class="w-8 h-8 rounded bg-gray-50 dark:bg-[#0f1115] text-gray-500 flex items-center justify-center text-lg shrink-0 border border-gray-100 dark:border-gray-700">
                                    <ion-icon name="${icon}"></ion-icon>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <div class="text-xs font-bold text-gray-900 dark:text-white truncate">${r.title}</div>
                                    <div class="text-[9px] font-bold text-gray-400 uppercase tracking-widest mt-0.5">${meta}</div>
                                </div>
                            </div>
                            <form method="POST" class="m-0 flex-shrink-0 ml-2" onsubmit="return confirm('Remove this resource?');">
                                <input type="hidden" name="delete_resource_id" value="${r.id}">
                                <button type="submit" class="text-red-400 hover:text-red-600 p-2 hover:bg-red-50 dark:hover:bg-red-500/10 rounded transition flex items-center justify-center">
                                    <ion-icon name="trash-outline" class="text-base"></ion-icon>
                                </button>
                            </form>
                        </div>
                    `;
                    listContainer.insertAdjacentHTML('beforeend', html);
                });
            }

            // Reset form to default file view
            document.querySelector('input[name="resource_type"][value="file"]').checked = true;
            toggleResourceType('file');

            // Open Modal
            UIkit.modal('#modal-resources').show();
        }
    </script>

</body>
</html>