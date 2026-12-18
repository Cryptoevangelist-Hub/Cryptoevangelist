<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$message = "";
$course_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// 2. Verify Course Exists
if ($course_id > 0) {
    $c_stmt = $conn->prepare("SELECT title FROM courses WHERE id = ?");
    $c_stmt->bind_param("i", $course_id);
    $c_stmt->execute();
    $course_res = $c_stmt->get_result();
    
    if ($course_res->num_rows > 0) {
        $course_title = $course_res->fetch_assoc()['title'];
    } else {
        header("Location: courses.php"); 
        exit;
    }
} else {
    header("Location: courses.php");
    exit;
}

// 3. Handle Add Announcement
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_announcement'])) {
    $ann_title = trim($_POST['title']);
    $ann_message = trim($_POST['message']); // HTML Content
    
    if (!empty($ann_title) && !empty($ann_message)) {
        $stmt = $conn->prepare("INSERT INTO course_announcements (course_id, user_id, title, message, created_at) VALUES (?, ?, ?, ?, NOW())");
        $stmt->bind_param("isss", $course_id, $user_id, $ann_title, $ann_message);
        
        if ($stmt->execute()) {
            $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Announcement Posted!</div>';
        } else {
            $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Error: ' . $conn->error . '</div>';
        }
    }
}

// 4. Handle Edit Announcement
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_announcement'])) {
    $ann_id = intval($_POST['announcement_id']);
    $ann_title = trim($_POST['title']);
    $ann_message = trim($_POST['message']);
    
    if (!empty($ann_title) && !empty($ann_message)) {
        $stmt = $conn->prepare("UPDATE course_announcements SET title=?, message=? WHERE id=? AND course_id=?");
        $stmt->bind_param("ssii", $ann_title, $ann_message, $ann_id, $course_id);
        
        if ($stmt->execute()) {
            $message = '<div class="bg-blue-100 border-l-4 border-blue-500 text-blue-700 p-4 mb-4">Announcement Updated!</div>';
        }
    }
}

// 5. Handle Delete Announcement
if (isset($_GET['delete_announcement'])) {
    $ann_id = intval($_GET['delete_announcement']);
    $del_stmt = $conn->prepare("DELETE FROM course_announcements WHERE id = ? AND course_id = ?");
    $del_stmt->bind_param("ii", $ann_id, $course_id);
    
    if ($del_stmt->execute()) {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Announcement Deleted.</div>';
    }
}

// 6. Fetch Existing Announcements
$announcements_sql = "SELECT ca.*, u.username, u.avatar FROM course_announcements ca JOIN users u ON ca.user_id = u.id WHERE ca.course_id = $course_id ORDER BY ca.created_at DESC";
$announcements_result = $conn->query($announcements_sql);
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage Announcements - Courseplus Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- TinyMCE -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js"></script>
    
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input { background-color: #111827 !important; color: #fff !important; border-color: #374151 !important; }
        html.night-mode .border-gray-200 { border-color: #374151 !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">
                <div class="lg:w-10/12 mx-auto">

                    <div class="flex items-center mb-10">
                        <a href="courses.php" class="-ml-2 inline-flex p-1.5 text-xl hover:bg-gray-100 rounded-full transition">
                            <ion-icon name="chevron-back-outline"></ion-icon>
                        </a>
                        <h3 class="font-semibold md:text-xl text-lg ml-2"> 
                            Announcements: <span class="text-blue-600"><?php echo htmlspecialchars($course_title); ?></span> 
                        </h3>
                    </div>

                    <?php echo $message; ?>

                    <!-- Add Form -->
                    <div class="bg-white rounded-md shadow p-6 mb-8">
                        <h4 class="text-lg font-semibold mb-4">Post New Announcement</h4>
                        <form method="POST" action="">
                            <div class="grid sm:grid-cols-2 gap-6">
                                <div class="col-span-2">
                                    <label class="font-medium mb-1 block">Title</label>
                                    <input type="text" name="title" class="shadow-none with-border w-full p-3 border rounded" required>
                                </div>
                                <div class="col-span-2">
                                    <label class="font-medium mb-1 block">Message</label>
                                    <!-- Main Editor -->
                                    <textarea name="message" id="main-editor" class="tiny-editor"></textarea>
                                </div>
                            </div>
                            <div class="mt-6 text-right">
                                <button type="submit" name="add_announcement" class="bg-blue-600 text-white px-8 py-3 rounded-md font-medium hover:bg-blue-700 transition flex items-center shadow-md">
                                    <ion-icon name="paper-plane-outline" class="mr-2"></ion-icon> Post
                                </button>
                            </div>
                        </form>
                    </div>
                    
                    <!-- List -->
                    <div>
                        <h4 class="text-lg font-semibold mb-4">History</h4>
                        <?php if($announcements_result->num_rows > 0): ?>
                            <div class="space-y-4">
                                <?php while($ann = $announcements_result->fetch_assoc()): 
                                    $ann_avatar = !empty($ann['avatar']) ? $ann['avatar'] : '../assets/images/avatars/placeholder.png';
                                    
                                    // FIXED AVATAR LOGIC (Google Compatible)
                                    if (!filter_var($ann_avatar, FILTER_VALIDATE_URL) && strpos($ann_avatar, '../') === false) {
                                        $ann_avatar = "../" . $ann_avatar;
                                    }
                                ?>
                                <div class="bg-white rounded-md shadow p-5 border border-gray-100 hover:shadow-md transition group relative">
                                    
                                    <!-- Edit/Delete Actions (Top Right) -->
                                    <div class="absolute top-4 right-4 flex space-x-2 opacity-0 group-hover:opacity-100 transition">
                                        <button uk-toggle="target: #edit-ann-<?php echo $ann['id']; ?>" class="text-blue-500 hover:bg-blue-50 p-2 rounded-full"><ion-icon name="create-outline"></ion-icon></button>
                                        <a href="?id=<?php echo $course_id; ?>&delete_announcement=<?php echo $ann['id']; ?>" onclick="return confirm('Delete this announcement?');" class="text-red-500 hover:bg-red-50 p-2 rounded-full"><ion-icon name="trash-outline"></ion-icon></a>
                                    </div>

                                    <div class="flex items-start space-x-4">
                                        <img src="<?php echo htmlspecialchars($ann_avatar); ?>" class="w-12 h-12 rounded-full object-cover border">
                                        <div class="flex-1 min-w-0">
                                            <h5 class="font-bold text-gray-800 text-lg"> <?php echo htmlspecialchars($ann['title']); ?> </h5>
                                            <div class="text-xs text-gray-500 mb-3"> 
                                                By <?php echo htmlspecialchars($ann['username']); ?> • <?php echo date("F j, Y", strtotime($ann['created_at'])); ?> 
                                            </div>
                                            
                                            <!-- Message Content (HTML Allowed) -->
                                            <div class="text-sm text-gray-600 leading-relaxed prose">
                                                <?php echo html_entity_decode($ann['message']); ?>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- EDIT MODAL -->
                                    <div id="edit-ann-<?php echo $ann['id']; ?>" uk-modal>
                                        <div class="uk-modal-dialog rounded-md shadow-xl">
                                            <button class="uk-modal-close-default m-3" type="button" uk-close></button>
                                            <div class="uk-modal-header rounded-t-md"><h3 class="text-lg font-bold">Edit Announcement</h3></div>
                                            <form method="POST" class="p-6 space-y-4">
                                                <input type="hidden" name="announcement_id" value="<?php echo $ann['id']; ?>">
                                                <div>
                                                    <label class="block font-bold text-sm mb-1">Title</label>
                                                    <input type="text" name="title" value="<?php echo htmlspecialchars($ann['title']); ?>" class="border rounded p-2 w-full">
                                                </div>
                                                <div>
                                                    <label class="block font-bold text-sm mb-1">Message</label>
                                                    <!-- Unique ID for each editor -->
                                                    <textarea name="message" id="editor-<?php echo $ann['id']; ?>" class="tiny-modal-editor"><?php echo htmlspecialchars($ann['message']); ?></textarea>
                                                </div>
                                                <div class="text-right">
                                                    <button type="submit" name="update_announcement" class="bg-blue-600 text-white px-6 py-2 rounded font-bold">Save Changes</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>

                                </div>
                                <?php endwhile; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-center p-10 bg-gray-50 border border-dashed rounded-md text-gray-500">
                                <ion-icon name="megaphone-outline" class="text-4xl mb-2 opacity-50"></ion-icon>
                                <p>No announcements yet.</p>
                            </div>
                        <?php endif; ?>
                    </div>

                </div>
            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>

    <!-- JAVASCRIPT FIXES -->
    <script>
        var isNight = localStorage.getItem('gmtNightMode');

        // 1. Initialize Main Editor
        tinymce.init({ 
            selector: '#main-editor', height: 200, menubar: false,
            skin: isNight ? 'oxide-dark' : 'oxide', content_css: isNight ? 'dark' : 'default',
            plugins: 'link lists code', toolbar: 'bold italic underline | bullist numlist | link | code'
        });

        // 2. Re-Initialize Modal Editors on Click
        document.addEventListener('click', function(e) {
            // Find if a modal toggle was clicked
            var toggle = e.target.closest('[uk-toggle]');
            if (toggle) {
                var targetId = toggle.getAttribute('target'); // e.g. #edit-ann-5
                
                // Wait for modal to open
                setTimeout(function() {
                    // Find the textarea inside that specific modal
                    var textArea = document.querySelector(targetId + ' textarea.tiny-modal-editor');
                    if (textArea) {
                        // Remove existing instance if any
                        if (tinymce.get(textArea.id)) {
                            tinymce.get(textArea.id).remove();
                        }
                        
                        // Re-initialize
                        tinymce.init({ 
                            target: textArea, 
                            height: 200, 
                            menubar: false,
                            skin: isNight ? 'oxide-dark' : 'oxide', 
                            content_css: isNight ? 'dark' : 'default',
                            plugins: 'link lists code', 
                            toolbar: 'bold italic underline | bullist numlist | link | code',
                            setup: function(editor) {
                                editor.on('change', function() {
                                    editor.save(); // Ensure value is synced
                                });
                            }
                        });
                    }
                }, 100);
            }
        });
    </script>
</body>
</html>