<?php
session_start();
require_once '../db.php';
require_once '../includes/fcm_engine.php';

if (!isset($_SESSION['user_id'])) { header("Location: ../login.php"); exit; }

$message = "";

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['send_broadcast'])) {
    $title = trim($_POST['title']);
    $body = trim($_POST['body']);
    $url = trim($_POST['url']);
    
    if (empty($url)) $url = "https://" . $_SERVER['HTTP_HOST'];
    
    // --- IMAGE UPLOAD LOGIC ---
    $image_full_url = null;
    
    if (isset($_FILES['push_image']) && $_FILES['push_image']['error'] == 0) {
        $target_dir = "../assets/images/uploads/";
        if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
        
        $filename = time() . "_push_" . basename($_FILES["push_image"]["name"]);
        $target_file = $target_dir . $filename;
        
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        
        if (in_array($ext, $allowed)) {
            if (move_uploaded_file($_FILES["push_image"]["tmp_name"], $target_file)) {
                // Generate Absolute URL (Required for Firebase)
                $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
                $image_full_url = $protocol . "://" . $_SERVER['HTTP_HOST'] . "/assets/images/uploads/" . $filename;
            } else {
                $message = "<div class='bg-red-100 p-4 mb-4 text-red-700'>Failed to upload image. Permission error?</div>";
            }
        } else {
            $message = "<div class='bg-red-100 p-4 mb-4 text-red-700'>Invalid image format. Use JPG, PNG, or WEBP.</div>";
        }
    }
    // --------------------------
    
    if (empty($message)) { // Only proceed if no upload errors
        // Fetch Tokens
        $t_res = $conn->query("SELECT DISTINCT token FROM user_fcm_tokens");
        $tokens = [];
        while($r = $t_res->fetch_assoc()) {
            if(!empty($r['token'])) $tokens[] = $r['token'];
        }
        
        $total_devices = count($tokens);
        
        if ($total_devices > 0) {
            // Send Broadcast (Now passing $image_full_url)
            $sent_count = send_broadcast_to_tokens($tokens, $title, $body, $url, $image_full_url);
            
            $failed_count = $total_devices - $sent_count;
            
            $message = "<div class='bg-blue-50 border-l-4 border-blue-500 text-blue-700 p-4 mb-4'>
                            <p class='font-bold'>Broadcast Report:</p>
                            <ul class='list-disc ml-5 mt-1'>
                                <li>Targeted Devices: <strong>$total_devices</strong></li>
                                <li class='text-green-600'>Successfully Delivered: <strong>$sent_count</strong></li>
                                <li class='text-red-500'>Invalid/Dead Tokens Removed: <strong>$failed_count</strong></li>
                                " . ($image_full_url ? "<li>Image Attached: Yes</li>" : "") . "
                            </ul>
                        </div>";
        } else {
            $message = "<div class='bg-yellow-100 border-l-4 border-yellow-500 text-yellow-700 p-4 mb-4'>
                            <strong>No Subscribers:</strong> Database is empty.
                        </div>";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Push Broadcast - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode textarea { background-color: #111827 !important; border-color: #374151 !important; color: white !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">
                <div class="max-w-2xl mx-auto">
                    
                    <div class="flex items-center mb-6">
                        <div class="bg-blue-600 text-white p-2 rounded-md mr-3">
                            <ion-icon name="paper-plane" class="text-2xl"></ion-icon>
                        </div>
                        <div>
                            <h2 class="text-2xl font-bold">Push Broadcast</h2>
                            <p class="text-sm text-gray-500">Send rich notifications with images to all users.</p>
                        </div>
                    </div>

                    <?php echo $message; ?>

                    <div class="bg-white rounded-md shadow p-6">
                        <form method="POST" enctype="multipart/form-data">
                            
                            <div class="mb-4">
                                <label class="block font-medium mb-1">Notification Title</label>
                                <input type="text" name="title" class="w-full border rounded p-3 shadow-sm" placeholder="e.g. New Course Alert!" required>
                            </div>

                            <div class="mb-4">
                                <label class="block font-medium mb-1">Message Body</label>
                                <textarea name="body" rows="3" class="w-full border rounded p-3 shadow-sm" placeholder="e.g. Bitcoin Masterclass is now live." required></textarea>
                            </div>

                            <!-- Image Upload -->
                            <div class="mb-4">
                                <label class="block font-medium mb-1">Cover Image (Optional)</label>
                                <div class="border-2 border-dashed border-gray-300 rounded-md p-4 text-center hover:bg-gray-50 transition cursor-pointer relative">
                                    <ion-icon name="image-outline" class="text-2xl text-gray-400"></ion-icon>
                                    <p class="text-xs text-gray-500 mt-1">Click to upload (JPG/PNG)</p>
                                    <input type="file" name="push_image" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer">
                                </div>
                                <p class="text-xs text-gray-400 mt-1">Recommended ratio: 2:1 (e.g. 1000x500px)</p>
                            </div>

                            <div class="mb-6">
                                <label class="block font-medium mb-1">Target Link (Optional)</label>
                                <input type="text" name="url" class="w-full border rounded p-3 shadow-sm" placeholder="https://..." value="https://<?php echo $_SERVER['HTTP_HOST']; ?>">
                            </div>

                            <div class="flex justify-end">
                                <button type="submit" name="send_broadcast" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition flex items-center">
                                    <ion-icon name="send" class="mr-2"></ion-icon> Send Broadcast
                                </button>
                            </div>

                        </form>
                    </div>

                    <div class="mt-6 bg-gray-50 p-4 rounded border text-sm text-gray-600">
                        <strong>Note:</strong> Images may not appear on all devices depending on OS version (Windows and Android support Rich Images).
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