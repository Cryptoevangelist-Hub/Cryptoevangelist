<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// 1. SECURITY: Admin Only
if ($_SESSION['role'] !== 'Admin') {
    die("Unauthorized access.");
}

$message = "";

// 2. HANDLE DELETE RULE
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    $conn->query("DELETE FROM course_recommendation_rules WHERE id = $del_id");
    $message = "<div class='bg-red-100 border border-red-200 text-red-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='trash-outline' class='text-xl'></ion-icon> Recommendation rule removed.</div>";
}

// 2.5 HANDLE SAVE RULE (Part 2)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_rule'])) {
    $trigger_course_id = intval($_POST['trigger_course_id']);
    $rec_type = $_POST['rec_type']; // 'course' or 'path'
    $priority = intval($_POST['priority_order']);

    $rec_course_id = ($rec_type === 'course') ? intval($_POST['rec_item_id']) : "NULL";
    $rec_path_id = ($rec_type === 'path') ? intval($_POST['rec_item_id']) : "NULL";

    // Validate we have a trigger and at least one recommendation
    if ($trigger_course_id > 0 && ($rec_course_id !== "NULL" || $rec_path_id !== "NULL")) {
        $conn->query("INSERT INTO course_recommendation_rules (trigger_course_id, recommended_course_id, recommended_path_id, priority_order) 
                      VALUES ($trigger_course_id, $rec_course_id, $rec_path_id, $priority)");
        $message = "<div class='bg-green-100 border border-green-200 text-green-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='checkmark-circle' class='text-xl'></ion-icon> Recommendation rule mapped successfully!</div>";
    }
}

// 3. FETCH & GROUP RECOMMENDATIONS
// We use JOINs to get the real titles of the courses and paths.
$rules_sql = "
    SELECT r.id as rule_id, r.trigger_course_id, r.recommended_course_id, r.recommended_path_id, r.priority_order,
           c1.title as trigger_title, 
           c2.title as rec_course_title, 
           lp.title as rec_path_title
    FROM course_recommendation_rules r
    JOIN courses c1 ON r.trigger_course_id = c1.id
    LEFT JOIN courses c2 ON r.recommended_course_id = c2.id
    LEFT JOIN learning_paths lp ON r.recommended_path_id = lp.id
    ORDER BY c1.title ASC, r.priority_order ASC
";
$rules_res = $conn->query($rules_sql);

// Smart Grouping Engine
// Groups multiple recommendations under their single Trigger Course
$grouped_rules = [];
if ($rules_res && $rules_res->num_rows > 0) {
    while ($r = $rules_res->fetch_assoc()) {
        $tid = $r['trigger_course_id'];
        
        if (!isset($grouped_rules[$tid])) {
            $grouped_rules[$tid] = [
                'trigger_id' => $tid,
                'trigger_title' => $r['trigger_title'],
                'recommendations' => []
            ];
        }
        
        $grouped_rules[$tid]['recommendations'][] = $r;
    }
}

// 4. PRE-FETCH DATA FOR THE MODAL (Used in Part 2)
$courses_res = $conn->query("SELECT id, title FROM courses WHERE status = 'Active' ORDER BY title ASC");
$courses_array = [];
while($c = $courses_res->fetch_assoc()) { $courses_array[] = $c; }

$paths_res = $conn->query("SELECT id, title FROM learning_paths WHERE is_active = 1 ORDER BY title ASC");
$paths_array = [];
while($p = $paths_res->fetch_assoc()) { $paths_array[] = $p; }
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Recommendation Engine - Admin Panel</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    <style>
        body { font-family: 'Inter', sans-serif; }
        .panel-card { background: #ffffff; border-radius: 1.5rem; border: 1px solid #f3f4f6; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05); transition: 0.3s; }
        .panel-card:hover { border-color: #e2e8f0; box-shadow: 0 10px 15px -3px rgba(0,0,0,0.04); }
        .input-base { width: 100%; border-radius: 0.75rem; border: 1px solid #e5e7eb; padding: 0.75rem 1rem; font-size: 0.875rem; outline: none; transition: 0.2s; background: #f8fafc; }
        .input-base:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1); background: #ffffff; }

        /* Night Mode Support */
        html.night-mode body, html.night-mode .main_content { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .panel-card { background-color: #111318 !important; border-color: #1f2937 !important; box-shadow: none; }
        html.night-mode .input-base, html.night-mode select { background-color: #0f1115 !important; border-color: #374151 !important; color: #fff !important; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-800 { color: #d1d5db !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .bg-gray-50 { background-color: #1a222c !important; }
        html.night-mode .border-gray-100, html.night-mode .border-gray-200 { border-color: #1f2937 !important; }
        html.night-mode .uk-modal-dialog { background-color: #111318 !important; }
    </style>
    
    <script>if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }</script>
</head>
<body class="bg-gray-50">

    <div id="wrapper" class="is-verticle admin-panel">
        
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container max-w-7xl mx-auto p-4 md:p-8">
                
                <!-- HEADER -->
                <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-8 gap-4">
                    <div>
                        <h2 class="text-2xl md:text-3xl font-black text-gray-900 tracking-tight flex items-center gap-2">
                            <ion-icon name="git-compare" class="text-blue-600"></ion-icon> Recommendation Engine
                        </h2>
                        <p class="text-sm text-gray-500 mt-1">Map what courses and paths to suggest when a student finishes a course.</p>
                    </div>
                    <button onclick="openRuleModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition flex items-center gap-2">
                        <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> Add Mapping Rule
                    </button>
                </div>

                <?php echo $message; ?>

                <!-- RULES GRID -->
                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <?php if (!empty($grouped_rules)): ?>
                        <?php foreach ($grouped_rules as $group): ?>
                        <div class="panel-card p-6 flex flex-col relative h-full">
                            
                            <!-- The Trigger -->
                            <div class="mb-4 pb-4 border-b border-gray-100 dark:border-gray-800">
                                <div class="text-[10px] font-black uppercase tracking-widest text-gray-400 mb-2 flex items-center gap-1">
                                    <ion-icon name="play-circle" class="text-blue-500 text-sm"></ion-icon> When student finishes:
                                </div>
                                <h3 class="text-base font-bold text-gray-900 leading-tight"><?php echo htmlspecialchars($group['trigger_title']); ?></h3>
                            </div>

                            <!-- The Recommendations -->
                            <div class="flex-1 space-y-3">
                                <div class="text-[10px] font-black uppercase tracking-widest text-green-600 dark:text-green-500 mb-2 flex items-center gap-1">
                                    <ion-icon name="arrow-redo" class="text-sm"></ion-icon> Suggest Next:
                                </div>
                                
                                <?php foreach ($group['recommendations'] as $rec): 
                                    $is_path = !empty($rec['recommended_path_id']);
                                    $icon = $is_path ? 'map' : 'document-text';
                                    $bg = $is_path ? 'bg-purple-50 text-purple-600 dark:bg-purple-900/20 dark:text-purple-400' : 'bg-blue-50 text-blue-600 dark:bg-blue-900/20 dark:text-blue-400';
                                    $title = $is_path ? $rec['rec_path_title'] : $rec['rec_course_title'];
                                    $type_lbl = $is_path ? 'Roadmap' : 'Course';
                                ?>
                                <div class="flex items-center gap-3 bg-gray-50 dark:bg-[#0f1115] border border-gray-100 dark:border-gray-800 p-2.5 rounded-lg group">
                                    <div class="w-8 h-8 rounded-md flex items-center justify-center text-lg shrink-0 <?php echo $bg; ?>">
                                        <ion-icon name="<?php echo $icon; ?>"></ion-icon>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="text-[9px] font-bold text-gray-400 uppercase tracking-widest leading-none mb-1">
                                            Priority <?php echo $rec['priority_order']; ?> • <?php echo $type_lbl; ?>
                                        </div>
                                        <div class="text-xs font-bold text-gray-800 dark:text-gray-300 truncate" title="<?php echo htmlspecialchars($title); ?>">
                                            <?php echo htmlspecialchars($title); ?>
                                        </div>
                                    </div>
                                    <a href="?delete_id=<?php echo $rec['rule_id']; ?>" onclick="return confirm('Remove this recommendation?')" class="w-8 h-8 flex items-center justify-center text-red-300 hover:text-red-500 hover:bg-red-50 dark:hover:bg-red-500/10 rounded-md transition shrink-0 opacity-0 group-hover:opacity-100">
                                        <ion-icon name="trash-outline"></ion-icon>
                                    </a>
                                </div>
                                <?php endforeach; ?>
                            </div>

                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="col-span-full panel-card p-16 text-center border-2 border-dashed border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-[#111318]/50">
                            <div class="w-20 h-20 bg-blue-50 dark:bg-blue-900/20 rounded-full flex items-center justify-center text-4xl text-blue-500 mx-auto mb-4">
                                <ion-icon name="git-compare-outline"></ion-icon>
                            </div>
                            <h3 class="text-xl font-black text-gray-900 mb-2">No Recommendations Mapped</h3>
                            <p class="text-sm text-gray-500 mb-6 max-w-md mx-auto">Create rules to automatically suggest the best next courses or learning paths when a student finishes a specific course.</p>
                            <button onclick="openRuleModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg hover:bg-blue-700 transition inline-flex items-center gap-2">
                                <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> Create First Mapping
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
        
    </div>

   <!-- RECOMMENDATION BUILDER MODAL -->
    <div id="modal-recommendation" class="uk-flex-top" uk-modal>
        <div class="uk-modal-dialog rounded-2xl shadow-2xl overflow-hidden bg-white dark:bg-[#111318] border border-gray-100 dark:border-gray-800 w-full max-w-lg">
            <button class="uk-modal-close-default p-2 bg-gray-100 dark:bg-gray-800 text-gray-500 hover:text-gray-900 dark:hover:text-white rounded-full m-3 transition" type="button" uk-close></button>

            <form method="POST" class="p-6 md:p-8">
                <h2 class="text-xl font-black text-gray-900 dark:text-white mb-6 flex items-center gap-2">
                    <ion-icon name="git-compare" class="text-blue-600"></ion-icon> New Mapping Rule
                </h2>

                <!-- 1. Trigger Source -->
                <div class="mb-6 bg-blue-50 dark:bg-blue-900/10 p-5 rounded-xl border border-blue-100 dark:border-blue-900/30">
                    <label class="text-[10px] font-black uppercase text-blue-600 dark:text-blue-400 tracking-widest block mb-2">When a student finishes...</label>
                    <select name="trigger_course_id" class="input-base bg-white dark:bg-[#0f1115]" required>
                        <option value="">-- Select Trigger Course --</option>
                        <?php foreach($courses_array as $c): ?>
                            <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['title']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="text-center text-gray-300 dark:text-gray-600 mb-6 -mt-2">
                    <ion-icon name="arrow-down-circle" class="text-3xl"></ion-icon>
                </div>

                <!-- 2. The Recommendation -->
                <div class="mb-6">
                    <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-3">Suggest this next...</label>
                    
                    <!-- Type Toggle -->
                    <div class="flex gap-6 mb-3 p-3 bg-gray-50 dark:bg-[#0f1115] rounded-xl border border-gray-100 dark:border-gray-800">
                        <label class="flex items-center gap-2 cursor-pointer group">
                            <input type="radio" name="rec_type" value="course" checked onclick="toggleRecType('course')" class="w-4 h-4 text-blue-600 bg-white border-gray-300 focus:ring-blue-500">
                            <span class="text-sm font-bold text-gray-700 dark:text-gray-300 group-hover:text-blue-600 transition">A Course</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer group">
                            <input type="radio" name="rec_type" value="path" onclick="toggleRecType('path')" class="w-4 h-4 text-purple-600 bg-white border-gray-300 focus:ring-purple-500">
                            <span class="text-sm font-bold text-gray-700 dark:text-gray-300 group-hover:text-purple-600 transition">A Roadmap</span>
                        </label>
                    </div>

                    <!-- Dynamic Dropdown -->
                    <select name="rec_item_id" id="rec_item_id" class="input-base bg-white dark:bg-[#0f1115]" required>
                        <!-- Options injected by JS -->
                    </select>
                </div>

                <!-- 3. Priority -->
                <div class="mb-8">
                    <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-1 flex justify-between">
                        Priority Order <span class="text-blue-500">1 = Highest</span>
                    </label>
                    <p class="text-[10px] text-gray-500 mb-2">If multiple rules exist for the same course, which recommendation shows up first?</p>
                    <input type="number" name="priority_order" value="1" min="1" class="input-base bg-white dark:bg-[#0f1115] w-32 font-bold text-center" required>
                </div>

                <div class="pt-5 border-t border-gray-100 dark:border-gray-800">
                    <button type="submit" name="save_rule" class="bg-blue-600 text-white w-full py-3.5 rounded-xl font-black text-sm shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition">
                        Save Mapping Rule
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- PASS PHP DATA TO JS -->
    <script>
        const allCourses = <?php echo json_encode($courses_array); ?>;
        const allPaths = <?php echo json_encode($paths_array); ?>;
        
        // Dynamically populates the second dropdown based on the radio button choice
        function toggleRecType(type) {
            const select = document.getElementById('rec_item_id');
            select.innerHTML = '<option value="">-- Select an Option --</option>';

            if (type === 'course') {
                allCourses.forEach(c => {
                    select.innerHTML += `<option value="${c.id}">${c.title}</option>`;
                });
            } else if (type === 'path') {
                allPaths.forEach(p => {
                    select.innerHTML += `<option value="${p.id}">${p.title}</option>`;
                });
            }
        }

        function openRuleModal() {
            // Reset modal to default "course" view
            document.querySelector('input[name="rec_type"][value="course"]').checked = true;
            toggleRecType('course');
            UIkit.modal('#modal-recommendation').show();
        }

        // Initialize the dropdown on page load so it's not empty
        document.addEventListener('DOMContentLoaded', () => {
            toggleRecType('course');
        });
    </script>

    <?php include 'includes/footer.php'; ?>
    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>