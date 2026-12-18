<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

$message = "";
$course_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// 2. Verify Course Exists & Fetch Title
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

// 3. Handle Add FAQ
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_faq'])) {
    $question = trim($_POST['question']);
    $answer = trim($_POST['answer']);

    if (!empty($question) && !empty($answer)) {
        $stmt = $conn->prepare("INSERT INTO course_faqs (course_id, question, answer, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->bind_param("iss", $course_id, $question, $answer);
        
        if ($stmt->execute()) {
            $message = '<div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-4">FAQ Added Successfully!</div>';
        } else {
            $message = '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-4">Error: ' . $conn->error . '</div>';
        }
    }
}

// 4. Handle Update FAQ
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_faq'])) {
    $faq_id = intval($_POST['faq_id']);
    $question = trim($_POST['question']);
    $answer = trim($_POST['answer']);

    if (!empty($question) && !empty($answer)) {
        $stmt = $conn->prepare("UPDATE course_faqs SET question = ?, answer = ? WHERE id = ? AND course_id = ?");
        $stmt->bind_param("ssii", $question, $answer, $faq_id, $course_id);
        
        if ($stmt->execute()) {
            $message = '<div class="bg-blue-100 border border-blue-400 text-blue-700 px-4 py-3 rounded relative mb-4">FAQ Updated!</div>';
        }
    }
}

// 5. Handle Delete FAQ
if (isset($_GET['delete_faq'])) {
    $faq_id = intval($_GET['delete_faq']);
    $stmt = $conn->prepare("DELETE FROM course_faqs WHERE id = ? AND course_id = ?");
    $stmt->bind_param("ii", $faq_id, $course_id);
    
    if ($stmt->execute()) {
        $message = '<div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-4">FAQ Deleted.</div>';
    }
}

// 6. Fetch Existing FAQs
$faqs_sql = "SELECT * FROM course_faqs WHERE course_id = $course_id ORDER BY created_at ASC";
$faqs_result = $conn->query($faqs_sql);

// Helper for Links
function auto_link($text) {
    return preg_replace(
        '~[[:alpha:]]+://[^<>[:space:]]+[[:alnum:]/]~',
        '<a href="\\0" target="_blank" class="text-blue-600 underline">\\0</a>', 
        $text
    );
}
// FETCH SETTINGS
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
while($row = $set_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$site_name = $settings['site_name'] ?? 'Crypto Evangelist Hub';
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage FAQs - <?php echo htmlspecialchars($site_name); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode textarea { background-color: #111827 !important; color: #fff !important; border-color: #374151 !important; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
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
                            Manage FAQs: <span class="text-blue-600"><?php echo htmlspecialchars($course_title); ?></span> 
                        </h3>
                    </div>

                    <?php echo $message; ?>

                    <!-- Add FAQ Form -->
                    <div class="bg-white rounded-md shadow p-6 mb-8">
                        <h4 class="text-lg font-semibold mb-4">Add New Question</h4>
                        <form method="POST" action="">
                            <div class="grid gap-4">
                                <div>
                                    <label class="font-medium mb-1 block">Question</label>
                                    <input type="text" name="question" class="shadow-none with-border w-full p-3 border rounded" placeholder="e.g. Do I get a certificate?" required>
                                </div>
                                <div>
                                    <label class="font-medium mb-1 block">Answer</label>
                                    <textarea name="answer" rows="3" class="shadow-none with-border w-full p-3 border rounded" placeholder="e.g. Yes, upon completion..." required></textarea>
                                </div>
                            </div>
                            <div class="mt-4 text-right">
                                <button type="submit" name="add_faq" class="bg-blue-600 text-white px-6 py-2.5 rounded-md font-medium hover:bg-blue-700 transition shadow-md">
                                    Add FAQ
                                </button>
                            </div>
                        </form>
                    </div>
                    
                    <!-- Existing FAQs List -->
                    <div>
                        <h4 class="text-lg font-semibold mb-4">Existing FAQs</h4>
                        
                        <?php if($faqs_result->num_rows > 0): ?>
                            <div class="bg-white rounded-md shadow divide-y border border-gray-100">
                                <?php while($faq = $faqs_result->fetch_assoc()): ?>
                                <div class="p-5 hover:bg-gray-50 transition group relative">
                                    <div class="flex justify-between items-start">
                                        <div class="flex-1 pr-12">
                                            <h5 class="font-bold text-gray-800 mb-1 flex items-start gap-2">
                                                <ion-icon name="help-circle" class="text-blue-500 text-xl flex-shrink-0 mt-0.5"></ion-icon> 
                                                <?php echo htmlspecialchars($faq['question']); ?>
                                            </h5>
                                            <!-- Answer with Clickable Links -->
                                            <div class="text-gray-600 text-sm pl-7 leading-relaxed">
                                                <?php echo nl2br(auto_link(htmlspecialchars($faq['answer']))); ?>
                                            </div>
                                        </div>
                                        
                                        <!-- Actions -->
                                        <div class="absolute top-4 right-4 flex space-x-2 opacity-0 group-hover:opacity-100 transition">
                                            <button uk-toggle="target: #edit-faq-<?php echo $faq['id']; ?>" class="text-gray-400 hover:text-blue-600 p-2 rounded-full hover:bg-blue-50 transition"><ion-icon name="create-outline" class="text-xl"></ion-icon></button>
                                            <a href="?id=<?php echo $course_id; ?>&delete_faq=<?php echo $faq['id']; ?>" onclick="return confirm('Delete this FAQ?');" class="text-gray-400 hover:text-red-600 p-2 rounded-full hover:bg-red-50 transition">
                                                <ion-icon name="trash-outline" class="text-xl"></ion-icon>
                                            </a>
                                        </div>
                                    </div>
                                    
                                    <!-- EDIT MODAL -->
                                    <div id="edit-faq-<?php echo $faq['id']; ?>" uk-modal>
                                        <div class="uk-modal-dialog rounded-md shadow-xl">
                                            <button class="uk-modal-close-default m-3" type="button" uk-close></button>
                                            <div class="uk-modal-header rounded-t-md"><h3 class="text-lg font-bold">Edit FAQ</h3></div>
                                            <form method="POST" class="p-6 space-y-4">
                                                <input type="hidden" name="faq_id" value="<?php echo $faq['id']; ?>">
                                                <div>
                                                    <label class="block font-bold text-sm mb-1">Question</label>
                                                    <input type="text" name="question" value="<?php echo htmlspecialchars($faq['question']); ?>" class="border rounded p-2 w-full">
                                                </div>
                                                <div>
                                                    <label class="block font-bold text-sm mb-1">Answer</label>
                                                    <textarea name="answer" rows="4" class="border rounded p-2 w-full"><?php echo htmlspecialchars($faq['answer']); ?></textarea>
                                                </div>
                                                <div class="text-right">
                                                    <button type="submit" name="update_faq" class="bg-blue-600 text-white px-6 py-2 rounded font-bold">Save Changes</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>

                                </div>
                                <?php endwhile; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-center p-10 bg-gray-50 border border-dashed rounded-md text-gray-500">
                                <ion-icon name="help-buoy-outline" class="text-4xl mb-2 opacity-50"></ion-icon>
                                <p>No FAQs added yet.</p>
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
</body>
</html>