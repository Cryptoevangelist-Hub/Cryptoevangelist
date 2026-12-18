<?php
session_start();
require_once '../db.php';

// -----------------------------------------------------------------------------
// 1. SECURITY & AUTHORIZATION
// -----------------------------------------------------------------------------
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$role_stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
$role_stmt->bind_param("i", $user_id);
$role_stmt->execute();
$user_role = $role_stmt->get_result()->fetch_assoc()['role'];

if ($user_role !== 'Admin') {
    die("Access Denied. You do not have permission.");
}

$message = "";

// -----------------------------------------------------------------------------
// 2. HANDLE ACTIONS (ADD, EDIT, DELETE, TOGGLE FEATURED)
// -----------------------------------------------------------------------------

// Helper to upload avatar
function uploadTestimonialAvatar($fileInput) {
    if (isset($_FILES[$fileInput]) && $_FILES[$fileInput]['error'] == 0) {
        $target_dir = "../assets/images/testimonials/";
        if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
        
        $ext = strtolower(pathinfo($_FILES[$fileInput]["name"], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
            $filename = "testimony_" . time() . "_" . rand(1000,9999) . "." . $ext;
            if (move_uploaded_file($_FILES[$fileInput]["tmp_name"], $target_dir . $filename)) {
                return "assets/images/testimonials/" . $filename;
            }
        }
    }
    return false;
}

// A. ADD TESTIMONIAL
if (isset($_POST['add_testimonial'])) {
    $name = trim($_POST['name']);
    $handle_role = trim($_POST['handle_role']);
    $content = trim($_POST['content']);
    $platform = $_POST['platform'];
    $date_posted = trim($_POST['date_posted']); // YYYY-MM-DD
    $is_featured = isset($_POST['is_featured']) ? 1 : 0;
    
    $avatar = uploadTestimonialAvatar('avatar') ?: 'assets/images/avatars/placeholder.png';

    $stmt = $conn->prepare("INSERT INTO testimonials (name, handle_role, content, avatar, platform, date_posted, is_featured) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssssssi", $name, $handle_role, $content, $avatar, $platform, $date_posted, $is_featured);
    
    if ($stmt->execute()) {
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Testimonial added successfully!</div>';
    }
}

// B. EDIT TESTIMONIAL
if (isset($_POST['edit_testimonial'])) {
    $id = (int)$_POST['id'];
    $name = trim($_POST['name']);
    $handle_role = trim($_POST['handle_role']);
    $content = trim($_POST['content']);
    $platform = $_POST['platform'];
    $date_posted = trim($_POST['date_posted']);
    
    // Check if new avatar uploaded
    $new_avatar = uploadTestimonialAvatar('edit_avatar');
    
    if ($new_avatar) {
        $stmt = $conn->prepare("UPDATE testimonials SET name=?, handle_role=?, content=?, platform=?, date_posted=?, avatar=? WHERE id=?");
        $stmt->bind_param("ssssssi", $name, $handle_role, $content, $platform, $date_posted, $new_avatar, $id);
    } else {
        $stmt = $conn->prepare("UPDATE testimonials SET name=?, handle_role=?, content=?, platform=?, date_posted=? WHERE id=?");
        $stmt->bind_param("sssssi", $name, $handle_role, $content, $platform, $date_posted, $id);
    }
    
    if ($stmt->execute()) {
        $message = '<div class="bg-blue-100 border-l-4 border-blue-500 text-blue-700 p-4 mb-4">Testimonial updated successfully!</div>';
    }
}

// C. DELETE TESTIMONIAL
if (isset($_POST['delete_testimonial'])) {
    $id = (int)$_POST['delete_id'];
    $conn->query("DELETE FROM testimonials WHERE id = $id");
    $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Testimonial deleted!</div>';
}

// D. TOGGLE FEATURED
if (isset($_POST['toggle_featured'])) {
    $id = (int)$_POST['toggle_id'];
    $current_status = (int)$_POST['current_status'];
    $new_status = $current_status === 1 ? 0 : 1;
    
    $conn->query("UPDATE testimonials SET is_featured = $new_status WHERE id = $id");
    $message = '<div class="bg-yellow-100 border-l-4 border-yellow-500 text-yellow-800 p-4 mb-4">Featured status updated!</div>';
}

// Fetch all testimonials
$testimonials = [];
$res = $conn->query("SELECT * FROM testimonials ORDER BY is_featured DESC, created_at DESC");
while ($row = $res->fetch_assoc()) {
    $testimonials[] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage Testimonials - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        html.night-mode body, html.night-mode .bg-white, html.night-mode .main_content { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode select, html.night-mode textarea, html.night-mode .shadow-sm { background-color: #111827 !important; color: #ffffff !important; border-color: #374151 !important; }
        html.night-mode th { background-color: #111827 !important; color: #d1d5db !important; }
        html.night-mode td, html.night-mode border { border-color: #374151 !important; }
        html.night-mode .uk-modal-dialog { background-color: #1f2937 !important; color: #f3f4f6 !important; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <div class="flex justify-between items-center mb-6">
                    <div>
                        <h3 class="text-2xl font-bold">Manage Testimonials</h3>
                        <p class="text-gray-500 text-sm">Add social proof that will appear on the homepage.</p>
                    </div>
                    <button class="bg-blue-600 text-white px-5 py-2.5 rounded-md font-bold shadow hover:bg-blue-700 transition" uk-toggle="target: #add-modal">
                        <ion-icon name="add-circle-outline" class="mr-1 text-lg align-middle"></ion-icon> Add New
                    </button>
                </div>

                <?php echo $message; ?>

                <div class="bg-white rounded-md shadow-sm border border-gray-100 overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="bg-gray-50 text-gray-700 text-sm border-b">
                                    <th class="p-4 font-bold">Reviewer</th>
                                    <th class="p-4 font-bold">Platform</th>
                                    <th class="p-4 font-bold w-1/3">Content Excerpt</th>
                                    <th class="p-4 font-bold text-center">Featured</th>
                                    <th class="p-4 font-bold text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="text-sm">
                                <?php if (empty($testimonials)): ?>
                                    <tr><td colspan="5" class="p-8 text-center text-gray-500">No testimonials found. Add your first one!</td></tr>
                                <?php else: ?>
                                    <?php foreach ($testimonials as $t): ?>
                                    <tr class="border-b hover:bg-gray-50 transition">
                                        <td class="p-4 flex items-center gap-3">
                                            <img src="../<?php echo htmlspecialchars($t['avatar']); ?>" class="w-10 h-10 rounded-full object-cover border border-gray-200">
                                            <div>
                                                <div class="font-bold text-gray-900"><?php echo htmlspecialchars($t['name']); ?></div>
                                                <div class="text-xs text-gray-500"><?php echo htmlspecialchars($t['handle_role']); ?></div>
                                            </div>
                                        </td>
                                        <td class="p-4">
    <?php if ($t['platform'] == 'X'): ?>
        <span class="bg-black text-white text-[10px] px-2 py-1 rounded font-bold tracking-wide">X (Twitter)</span>
    <?php elseif ($t['platform'] == 'LinkedIn'): ?>
        <span class="bg-blue-600 text-white text-[10px] px-2 py-1 rounded font-bold tracking-wide">LinkedIn</span>
    <?php elseif ($t['platform'] == 'Facebook'): ?>
        <span class="bg-blue-800 text-white text-[10px] px-2 py-1 rounded font-bold tracking-wide">Facebook</span>
    <?php elseif ($t['platform'] == 'Instagram'): ?>
        <span class="bg-pink-600 text-white text-[10px] px-2 py-1 rounded font-bold tracking-wide">Instagram</span>
    <?php elseif ($t['platform'] == 'TikTok'): ?>
        <span class="bg-gray-800 text-white text-[10px] px-2 py-1 rounded font-bold tracking-wide">TikTok</span>
    <?php endif; ?>
</td>
                                        <td class="p-4 text-gray-600 italic">
                                            "<?php echo htmlspecialchars(substr($t['content'], 0, 50)) . '...'; ?>"
                                        </td>
                                        <td class="p-4 text-center">
                                            <!-- Toggle Featured Form -->
                                            <form method="POST">
                                                <input type="hidden" name="toggle_id" value="<?php echo $t['id']; ?>">
                                                <input type="hidden" name="current_status" value="<?php echo $t['is_featured']; ?>">
                                                <button type="submit" name="toggle_featured" class="text-2xl <?php echo $t['is_featured'] ? 'text-yellow-500' : 'text-gray-300 hover:text-yellow-400'; ?>" title="Toggle Featured">
                                                    <ion-icon name="<?php echo $t['is_featured'] ? 'star' : 'star-outline'; ?>"></ion-icon>
                                                </button>
                                            </form>
                                        </td>
                                        <td class="p-4 text-right space-x-2">
                                            <button type="button" class="text-blue-500 hover:text-blue-700 bg-blue-50 p-2 rounded" 
                                                    onclick="openEditModal(<?php echo htmlspecialchars(json_encode($t)); ?>)">
                                                <ion-icon name="create-outline"></ion-icon>
                                            </button>
                                            
                                            <form method="POST" class="inline-block" onsubmit="return confirm('Are you sure you want to delete this testimonial?');">
                                                <input type="hidden" name="delete_id" value="<?php echo $t['id']; ?>">
                                                <button type="submit" name="delete_testimonial" class="text-red-500 hover:text-red-700 bg-red-50 p-2 rounded">
                                                    <ion-icon name="trash-outline"></ion-icon>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- ================= ADD MODAL ================= -->
    <div id="add-modal" uk-modal>
        <div class="uk-modal-dialog uk-modal-body rounded-lg shadow-2xl">
            <h2 class="uk-modal-title text-xl font-bold mb-4">Add Testimonial</h2>
            <form method="POST" enctype="multipart/form-data">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="font-bold text-sm">Reviewer Name <span class="text-red-500">*</span></label>
                        <input type="text" name="name" class="border rounded p-2 w-full mt-1" required placeholder="e.g. John Doe">
                    </div>
                    <div>
                        <label class="font-bold text-sm">Handle / Role <span class="text-red-500">*</span></label>
                        <input type="text" name="handle_role" class="border rounded p-2 w-full mt-1" required placeholder="e.g. @johndoe or Product Designer">
                    </div>
                    <div>
                        <label class="font-bold text-sm">Platform</label>
<select name="platform" class="border rounded p-2 w-full mt-1">
    <option value="X">X (Twitter)</option>
    <option value="LinkedIn">LinkedIn</option>
    <option value="Facebook">Facebook</option>
    <option value="Instagram">Instagram</option>
    <option value="TikTok">TikTok</option>
</select>
                    </div>
                    <div>
                        <label class="font-bold text-sm">Date Posted</label>
                        <input type="date" name="date_posted" class="border rounded p-2 w-full mt-1" required>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="font-bold text-sm">Review Content <span class="text-red-500">*</span></label>
                    <textarea name="content" rows="4" class="border rounded p-2 w-full mt-1" required placeholder="Write the testimony here..."></textarea>
                </div>

                <div class="mb-4">
                    <label class="font-bold text-sm block mb-1">Avatar Image (Optional)</label>
                    <input type="file" name="avatar" class="border rounded p-1 w-full text-sm">
                </div>

                <div class="mb-6 flex items-center">
                    <input type="checkbox" name="is_featured" id="feat_chk" class="w-4 h-4 mr-2" checked>
                    <label for="feat_chk" class="font-bold text-sm text-yellow-600">Mark as Featured (Shows first on homepage)</label>
                </div>

                <div class="text-right border-t pt-4">
                    <button class="uk-modal-close bg-gray-200 text-gray-700 px-4 py-2 rounded mr-2" type="button">Cancel</button>
                    <button type="submit" name="add_testimonial" class="bg-blue-600 text-white px-6 py-2 rounded font-bold hover:bg-blue-700">Save Testimonial</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ================= EDIT MODAL ================= -->
    <div id="edit-modal" uk-modal>
        <div class="uk-modal-dialog uk-modal-body rounded-lg shadow-2xl">
            <h2 class="uk-modal-title text-xl font-bold mb-4">Edit Testimonial</h2>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="id" id="edit_id">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="font-bold text-sm">Reviewer Name</label>
                        <input type="text" name="name" id="edit_name" class="border rounded p-2 w-full mt-1" required>
                    </div>
                    <div>
                        <label class="font-bold text-sm">Handle / Role</label>
                        <input type="text" name="handle_role" id="edit_handle" class="border rounded p-2 w-full mt-1" required>
                    </div>
                    <div>
                        <label class="font-bold text-sm">Platform</label>
                        <select name="platform" id="edit_platform" class="border rounded p-2 w-full mt-1">
    <option value="X">X (Twitter)</option>
    <option value="LinkedIn">LinkedIn</option>
    <option value="Facebook">Facebook</option>
    <option value="Instagram">Instagram</option>
    <option value="TikTok">TikTok</option>
</select>
                    </div>
                    <div>
                        <label class="font-bold text-sm">Date Posted</label>
                        <input type="date" name="date_posted" id="edit_date" class="border rounded p-2 w-full mt-1" required>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="font-bold text-sm">Review Content</label>
                    <textarea name="content" id="edit_content" rows="4" class="border rounded p-2 w-full mt-1" required></textarea>
                </div>

                <div class="mb-4">
                    <label class="font-bold text-sm block mb-1">Update Avatar (Leave empty to keep current)</label>
                    <input type="file" name="edit_avatar" class="border rounded p-1 w-full text-sm">
                </div>

                <div class="text-right border-t pt-4">
                    <button class="uk-modal-close bg-gray-200 text-gray-700 px-4 py-2 rounded mr-2" type="button">Cancel</button>
                    <button type="submit" name="edit_testimonial" class="bg-blue-600 text-white px-6 py-2 rounded font-bold hover:bg-blue-700">Update Testimonial</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Scripts -->
    <?php include 'includes/footer.php'; ?>
    <script>
        // Check for night mode layout
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }

        // Function to populate and open Edit Modal
        function openEditModal(data) {
            document.getElementById('edit_id').value = data.id;
            document.getElementById('edit_name').value = data.name;
            document.getElementById('edit_handle').value = data.handle_role;
            document.getElementById('edit_platform').value = data.platform;
            document.getElementById('edit_date').value = data.date_posted;
            document.getElementById('edit_content').value = data.content;
            
            UIkit.modal('#edit-modal').show();
        }
    </script>
</body>
</html>