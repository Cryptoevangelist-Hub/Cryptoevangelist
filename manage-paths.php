<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// Handle Delete
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    $conn->query("DELETE FROM learning_paths WHERE id = $del_id");
    $conn->query("DELETE FROM learning_path_courses WHERE learning_path_id = $del_id");
    header("Location: manage-paths.php?msg=deleted");
    exit;
}

// Fetch Paths with student counts
$sql = "SELECT lp.*, 
        (SELECT COUNT(*) FROM users WHERE assigned_learning_path_id = lp.id) as student_count,
        (SELECT COUNT(*) FROM learning_path_courses WHERE learning_path_id = lp.id) as course_count
        FROM learning_paths lp ORDER BY lp.created_at DESC";
$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Manage Learning Paths - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
</head>
<body>
    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>
        <div class="main_content">
            <div class="container">
                <div class="flex justify-between items-center mb-8">
                    <div>
                        <h2 class="text-2xl font-bold">Learning Roadmaps</h2>
                        <p class="text-gray-500">Create and manage structured career paths.</p>
                    </div>
                    <a href="edit-path.php" class="bg-blue-600 text-white px-6 py-2 rounded-md font-bold hover:bg-blue-700 transition">
                        + Create New Path
                    </a>
                </div>

                <div class="bg-white shadow rounded-md overflow-hidden">
                    <table class="w-full text-left">
                        <thead>
                            <tr class="bg-gray-50 border-b text-sm font-bold text-gray-600">
                                <th class="p-4">Path Title</th>
                                <th class="p-4">Goal Type</th>
                                <th class="p-4">Level</th>
                                <th class="p-4 text-center">Courses</th>
                                <th class="p-4 text-center">Students</th>
                                <th class="p-4 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <?php while($path = $result->fetch_assoc()): ?>
                            <tr class="hover:bg-gray-50">
                                <td class="p-4">
                                    <div class="font-bold text-blue-600"><?php echo htmlspecialchars($path['title']); ?></div>
                                    <div class="text-xs text-gray-400"><?php echo $path['estimated_duration']; ?></div>
                                </td>
                                <td class="p-4 text-sm"><?php echo htmlspecialchars($path['goal_type']); ?></td>
                                <td class="p-4">
                                    <span class="px-2 py-1 rounded text-[10px] font-bold uppercase bg-green-100 text-green-600">
                                        <?php echo $path['level']; ?>
                                    </span>
                                </td>
                                <td class="p-4 text-center font-bold"><?php echo $path['course_count']; ?></td>
                                <td class="p-4 text-center font-bold"><?php echo $path['student_count']; ?></td>
                                <td class="p-4 text-right space-x-2">
                                    <a href="edit-path.php?id=<?php echo $path['id']; ?>" class="text-blue-500 hover:underline text-sm font-bold">Edit Path</a>
                                    <a href="?delete_id=<?php echo $path['id']; ?>" onclick="return confirm('Delete this path?')" class="text-red-500 hover:underline text-sm font-bold">Delete</a>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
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