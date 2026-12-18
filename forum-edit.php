<?php
session_start();
require_once 'db.php';

// 1. Security
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'Student';
$is_admin = ($user_role === 'Admin');

$type = $_GET['type'] ?? ''; // 'thread' or 'reply'
$id = intval($_GET['id'] ?? 0);
$content = "";
$title = ""; // Only for threads
$message = "";

// 2. Fetch Data & Check Permission
if ($type == 'thread') {
    $stmt = $conn->prepare("SELECT title, content, user_id, slug FROM forum_threads WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $data = $stmt->get_result()->fetch_assoc();
    
    if (!$data || (!$is_admin && $data['user_id'] != $user_id)) {
        die("Permission Denied or Content Not Found.");
    }
    $content = $data['content'];
    $title = $data['title'];
    $return_url = "forum-thread.php?slug=" . $data['slug'];

} elseif ($type == 'reply') {
    $stmt = $conn->prepare("SELECT content, user_id, thread_id FROM forum_replies WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $data = $stmt->get_result()->fetch_assoc();
    
    if (!$data || (!$is_admin && $data['user_id'] != $user_id)) {
        die("Permission Denied.");
    }
    $content = $data['content'];
    
    // Get slug for return redirect
    $t_res = $conn->query("SELECT slug FROM forum_threads WHERE id = " . $data['thread_id']);
    $t_slug = $t_res->fetch_assoc()['slug'];
    $return_url = "forum-thread.php?slug=" . $t_slug;

} else {
    header("Location: forum.php"); exit;
}

// 3. Handle Update
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $new_content = $_POST['content'];
    
    if ($type == 'thread') {
        $new_title = trim($_POST['title']);
        $up_stmt = $conn->prepare("UPDATE forum_threads SET title = ?, content = ? WHERE id = ?");
        $up_stmt->bind_param("ssi", $new_title, $new_content, $id);
        if($up_stmt->execute()) {
            header("Location: " . $return_url); exit;
        }
    } else {
        $up_stmt = $conn->prepare("UPDATE forum_replies SET content = ? WHERE id = ?");
        $up_stmt->bind_param("si", $new_content, $id);
        if($up_stmt->execute()) {
            header("Location: " . $return_url); exit;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Edit Post - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js"></script>
    <script>
        var isNight = localStorage.getItem('gmtNightMode');
        tinymce.init({
            selector: '#editor',
            height: 300,
            skin: isNight ? 'oxide-dark' : 'oxide',
            content_css: isNight ? 'dark' : 'default',
            plugins: 'link image lists codesample',
            toolbar: 'bold italic | bullist numlist | link image codesample',
            menubar: false
        });
        if (isNight) { document.documentElement.className += ' night-mode'; }
    </script>
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input { background-color: #111827 !important; color: white !important; border-color: #374151 !important; }
    </style>
</head>
<body>
    <div id="wrapper" class="is-verticle">
        <?php include 'includes/header.php'; ?>
        <div class="main_content">
            <div class="container max-w-3xl">
                <div class="bg-white rounded-md shadow p-6">
                    <h2 class="text-xl font-bold mb-4">Edit <?php echo ucfirst($type); ?></h2>
                    <form method="POST">
                        <?php if($type == 'thread'): ?>
                        <div class="mb-4">
                            <label class="block font-medium mb-1">Title</label>
                            <input type="text" name="title" value="<?php echo htmlspecialchars($title); ?>" class="w-full border rounded p-2 shadow-sm" required>
                        </div>
                        <?php endif; ?>
                        <div class="mb-4">
                            <label class="block font-medium mb-1">Content</label>
                            <textarea id="editor" name="content"><?php echo htmlspecialchars($content); ?></textarea>
                        </div>
                        <div class="flex justify-end space-x-3">
                            <a href="<?php echo $return_url; ?>" class="px-4 py-2 rounded bg-gray-200 text-gray-700">Cancel</a>
                            <button type="submit" class="px-4 py-2 rounded bg-blue-600 text-white font-bold">Save Changes</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>
</body>
</html>