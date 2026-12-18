<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$message = "";

// 2. Handle Add Badge
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['add_badge'])) {
    $name = $conn->real_escape_string($_POST['name']);
    $desc = $conn->real_escape_string($_POST['description']);
    $icon = $conn->real_escape_string($_POST['icon']);
    $color = $conn->real_escape_string($_POST['color']);
    $type = $conn->real_escape_string($_POST['criteria_type']);
    $value = intval($_POST['criteria_value']);

    $stmt = $conn->prepare("INSERT INTO badges (name, description, icon, color, criteria_type, criteria_value) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("sssssi", $name, $desc, $icon, $color, $type, $value);
    
    if ($stmt->execute()) {
        $message = '<div class="bg-green-100 text-green-700 p-4 rounded mb-4">Badge Created Successfully!</div>';
    } else {
        $message = '<div class="bg-red-100 text-red-700 p-4 rounded mb-4">Error: ' . $conn->error . '</div>';
    }
}

// 3. Handle Delete Badge
if (isset($_GET['delete'])) {
    $id = intval($_GET['delete']);
    $conn->query("DELETE FROM badges WHERE id = $id");
    // Also remove from users to keep DB clean
    $conn->query("DELETE FROM user_badges WHERE badge_id = $id");
    $message = '<div class="bg-blue-100 text-blue-700 p-4 rounded mb-4">Badge Deleted.</div>';
}

// 4. Fetch Badges
$badges = $conn->query("SELECT * FROM badges ORDER BY criteria_value ASC");
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage Badges - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .bg-gray-50 { background-color: #111827 !important; border-color: #374151; }
        html.night-mode input, html.night-mode select { background-color: #111827 !important; color: white !important; border-color: #374151 !important; }
    </style>
</head>
<body>

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">
                
                <div class="flex justify-between items-center mb-6">
                    <h3 class="text-2xl font-bold"> Gamification Badges </h3>
                    <button class="bg-blue-600 text-white px-4 py-2 rounded-md font-semibold hover:bg-blue-700" uk-toggle="target: #add-badge-modal">
                        <ion-icon name="add-circle" class="mr-1"></ion-icon> Add New Badge
                    </button>
                </div>

                <?php echo $message; ?>

                <div class="grid md:grid-cols-3 gap-6">
                    <?php while($row = $badges->fetch_assoc()): 
                        $bg = "bg-" . $row['color'] . "-100";
                        $txt = "text-" . $row['color'] . "-600";
                    ?>
                    <div class="bg-white rounded-md shadow p-5 border border-gray-100 relative group">
                        <div class="flex items-center space-x-4">
                            <div class="w-14 h-14 rounded-full <?php echo $bg; ?> <?php echo $txt; ?> flex items-center justify-center text-3xl">
                                <ion-icon name="<?php echo htmlspecialchars($row['icon']); ?>"></ion-icon>
                            </div>
                            <div>
                                <h4 class="font-bold text-lg"><?php echo htmlspecialchars($row['name']); ?></h4>
                                <div class="text-xs text-gray-500 uppercase font-semibold mt-1">
                                    <?php echo htmlspecialchars($row['criteria_type']); ?>: <?php echo $row['criteria_value']; ?>
                                </div>
                            </div>
                        </div>
                        <p class="text-gray-600 text-sm mt-3"><?php echo htmlspecialchars($row['description']); ?></p>
                        
                        <!-- Delete Action -->
                        <a href="?delete=<?php echo $row['id']; ?>" onclick="return confirm('Delete this badge? Users who earned it will lose it.');" class="absolute top-4 right-4 text-gray-400 hover:text-red-500 opacity-0 group-hover:opacity-100 transition">
                            <ion-icon name="trash-outline" class="text-xl"></ion-icon>
                        </a>
                    </div>
                    <?php endwhile; ?>
                </div>

                <!-- ADD MODAL -->
                <div id="add-badge-modal" uk-modal>
                    <div class="uk-modal-dialog rounded-md shadow-2xl">
                        <button class="uk-modal-close-default m-3" type="button" uk-close></button>
                        <div class="uk-modal-header rounded-t-md">
                            <h2 class="uk-modal-title font-bold">Create Badge</h2>
                        </div>
                        <form method="POST" class="p-6 space-y-4">
                            <div>
                                <label class="block font-medium mb-1">Badge Name</label>
                                <input type="text" name="name" class="w-full border p-2 rounded" placeholder="e.g. Crypto Expert" required>
                            </div>
                            <div>
                                <label class="block font-medium mb-1">Description</label>
                                <input type="text" name="description" class="w-full border p-2 rounded" placeholder="e.g. Completed 10 Courses" required>
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block font-medium mb-1">Icon (Ionicons name)</label>
                                    <input type="text" name="icon" class="w-full border p-2 rounded" placeholder="e.g. trophy-outline" value="medal-outline" required>
                                    <a href="https://ionicons.com/" target="_blank" class="text-xs text-blue-500">Find Icons</a>
                                </div>
                                <div>
                                    <label class="block font-medium mb-1">Color</label>
                                    <select name="color" class="w-full border p-2 rounded">
                                        <option value="blue">Blue</option>
                                        <option value="green">Green</option>
                                        <option value="yellow">Yellow / Gold</option>
                                        <option value="red">Red</option>
                                        <option value="purple">Purple</option>
                                        <option value="pink">Pink</option>
                                    </select>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block font-medium mb-1">Criteria Type</label>
                                    <select name="criteria_type" class="w-full border p-2 rounded bg-white">
                                        <optgroup label="Learning">
                                            <option value="courses">Courses Completed</option>
                                            <option value="signup">Sign Up (Instant)</option>
                                        </optgroup>
                                        <optgroup label="Forum & Community">
                                            <option value="threads">Threads Created</option>
                                            <option value="comments">Total Replies Posted</option>
                                            <option value="reputation">Reputation Score / Upvotes</option>
                                            <option value="solutions">Best Answers (Solutions)</option>
                                        </optgroup>
                                        <optgroup label="Other">
                                            <option value="special">Manual / Special</option>
                                        </optgroup>
                                    </select>
                                </div>
                                <div>
                                    <label class="block font-medium mb-1">Target Value</label>
                                    <input type="number" name="criteria_value" class="w-full border p-2 rounded" value="1" required>
                                </div>
                            </div>
                            <div class="text-right pt-4">
                                <button type="submit" name="add_badge" class="bg-blue-600 text-white px-6 py-2 rounded-md font-bold">Create</button>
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