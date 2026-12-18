<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

if (!isset($_GET['lesson_id'])) {
    header("Location: courses.php");
    exit;
}

$lesson_id = intval($_GET['lesson_id']);
$message = "";

// 1. HANDLE QUIZ SETTINGS UPDATE
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_settings'])) {
    $pass_mark = intval($_POST['quiz_pass_mark']);
    $time_limit = intval($_POST['quiz_time_limit']);
    
    $stmt = $conn->prepare("UPDATE lessons SET quiz_pass_mark = ?, quiz_time_limit = ? WHERE id = ?");
    $stmt->bind_param("iii", $pass_mark, $time_limit, $lesson_id);
    $stmt->execute();
    $message = '<div class="bg-blue-100 border-l-4 border-blue-500 text-blue-700 p-4 mb-6">Quiz Settings Updated!</div>';
}

// 2. HANDLE ADD QUESTION
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['add_question'])) {
    $q_text = $conn->real_escape_string($_POST['question_text']);
    $q_type = $_POST['question_type']; 
    $explanation = $conn->real_escape_string($_POST['explanation']);
    
    $stmt = $conn->prepare("INSERT INTO lesson_questions (lesson_id, question_text, question_type, explanation, created_at) VALUES (?, ?, ?, ?, NOW())");
    $stmt->bind_param("isss", $lesson_id, $q_text, $q_type, $explanation);
    
    if ($stmt->execute()) {
        $q_id = $stmt->insert_id;
        // Insert Options
        $options = $_POST['option_text'] ?? [];
        // Correct logic remains the same as before
        foreach ($options as $key => $val) {
            if (trim($val) != "") {
                $is_correct = 0;
                if ($q_type == 'single' && isset($_POST['correct_radio']) && $_POST['correct_radio'] == $key) $is_correct = 1;
                elseif ($q_type == 'multi' && isset($_POST['correct_check']) && in_array($key, $_POST['correct_check'])) $is_correct = 1;

                $opt_insert = $conn->prepare("INSERT INTO question_options (question_id, option_text, is_correct) VALUES (?, ?, ?)");
                $val_clean = $conn->real_escape_string($val);
                $opt_insert->bind_param("isi", $q_id, $val_clean, $is_correct);
                $opt_insert->execute();
            }
        }
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-6">Question Added Successfully!</div>';
    }
}

// 3. HANDLE UPDATE QUESTION
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_question'])) {
    $qid = intval($_POST['question_id']);
    $q_text = $conn->real_escape_string($_POST['question_text']);
    $explanation = $conn->real_escape_string($_POST['explanation']);
    
    // Update Question Text
    $stmt = $conn->prepare("UPDATE lesson_questions SET question_text = ?, explanation = ? WHERE id = ?");
    $stmt->bind_param("ssi", $q_text, $explanation, $qid);
    $stmt->execute();
    
    // Handle Options (Update Existing + Add New)
    // First, reset correctness for all options of this question
    $conn->query("UPDATE question_options SET is_correct = 0 WHERE question_id = $qid");

    $options = $_POST['edit_option_text'] ?? [];
    $new_options = $_POST['new_option_text'] ?? [];
    
    // Loop Existing Options
    foreach ($options as $oid => $val) {
        $is_correct = 0;
        // Check if marked correct
        if (isset($_POST['edit_correct']) && (
            $_POST['edit_correct'] == $oid || // Radio returns value=ID
            (is_array($_POST['edit_correct']) && in_array($oid, $_POST['edit_correct'])) // Checkbox returns array of IDs
        )) {
            $is_correct = 1;
        }
        
        $opt_up = $conn->prepare("UPDATE question_options SET option_text = ?, is_correct = ? WHERE id = ?");
        $val_clean = $conn->real_escape_string($val);
        $opt_up->bind_param("sii", $val_clean, $is_correct, $oid);
        $opt_up->execute();
    }

    // Add New Options
    foreach ($new_options as $key => $val) {
        if (trim($val) != "") {
             // Logic for new options correctness is tricky in Edit mode because IDs don't exist yet. 
             // Simplified: Just add them as incorrect first, user can edit again to mark correct if needed.
             // OR: Use a separate "new_correct" array logic (Complex).
             // Decision: Insert as Incorrect by default for simplicity in this edit flow.
             $conn->query("INSERT INTO question_options (question_id, option_text, is_correct) VALUES ($qid, '".$conn->real_escape_string($val)."', 0)");
        }
    }
    $message = '<div class="bg-blue-100 border-l-4 border-blue-500 text-blue-700 p-4 mb-6">Question Updated!</div>';
}

// 4. HANDLE DELETE QUESTION
if (isset($_GET['delete_q'])) {
    $dqid = intval($_GET['delete_q']);
    $conn->query("DELETE FROM question_options WHERE question_id = $dqid");
    $conn->query("DELETE FROM lesson_questions WHERE id = $dqid");
    header("Location: manage-quiz.php?lesson_id=$lesson_id&msg=deleted");
    exit;
}

// 5. HANDLE DELETE OPTION (Single Option Removal)
if (isset($_GET['delete_opt'])) {
    $doid = intval($_GET['delete_opt']);
    $conn->query("DELETE FROM question_options WHERE id = $doid");
    header("Location: manage-quiz.php?lesson_id=$lesson_id&msg=opt_deleted");
    exit;
}

// 6. FETCH DATA
$l_sql = "SELECT l.*, c.title as course_title FROM lessons l JOIN courses c ON l.course_id = c.id WHERE l.id = $lesson_id";
$lesson = $conn->query($l_sql)->fetch_assoc();

$questions = [];
$q_res = $conn->query("SELECT * FROM lesson_questions WHERE lesson_id = $lesson_id ORDER BY id ASC");
while ($q = $q_res->fetch_assoc()) {
    $q['options'] = $conn->query("SELECT * FROM question_options WHERE question_id = " . $q['id'])->fetch_all(MYSQLI_ASSOC);
    $questions[] = $q;
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Quiz Builder - <?php echo htmlspecialchars($lesson['title']); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js"></script>
    <script>
        var isNight = localStorage.getItem('gmtNightMode');
        
        function initTinyMCE(selector) {
            tinymce.init({ 
                selector: selector, height: 150, menubar: false, 
                skin: isNight ? 'oxide-dark' : 'oxide', content_css: isNight ? 'dark' : 'default',
                toolbar: 'bold italic code',
                setup: function (editor) { editor.on('change', function () { editor.save(); }); }
            });
        }
        initTinyMCE('.tiny-editor');
        if (isNight) document.documentElement.className += ' night-mode';
    </script>

    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode input, html.night-mode select, html.night-mode textarea { background-color: #111827 !important; border-color: #374151; color: white; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">
                
                <div class="flex justify-between items-end mb-6">
                    <div>
                        <div class="text-sm text-blue-500 font-bold uppercase tracking-wide mb-1">
                            <?php echo htmlspecialchars($lesson['course_title']); ?>
                        </div>
                        <h2 class="text-3xl font-bold"> <?php echo htmlspecialchars($lesson['title']); ?> </h2>
                    </div>
                    <div class="flex gap-2">
                        <button class="bg-gray-100 text-gray-700 px-4 py-2 rounded-md font-medium hover:bg-gray-200" uk-toggle="target: #settings-modal">
                            <ion-icon name="settings-outline" class="mr-1"></ion-icon> Settings
                        </button>
                        <a href="add-lesson.php?course_id=<?php echo $lesson['course_id']; ?>" class="bg-blue-600 text-white px-4 py-2 rounded-md font-medium hover:bg-blue-700">Done</a>
                    </div>
                </div>

                <?php echo $message; ?>

                <div class="grid lg:grid-cols-3 gap-8">
                    
                    <!-- LEFT: ADD NEW -->
                    <div class="lg:col-span-2">
                        <div class="bg-white rounded-lg shadow-md border border-gray-200 p-6">
                            <h3 class="text-xl font-bold mb-4 border-b pb-2">Add New Question</h3>
                            <form method="POST">
                                <div class="mb-4">
                                    <label class="font-bold text-sm block mb-1">Question Type</label>
                                    <select name="question_type" id="q_type" class="border rounded p-2 w-full" onchange="toggleOptionType()">
                                        <option value="single">Single Choice (Radio)</option>
                                        <option value="multi">Multiple Choice (Checkbox)</option>
                                    </select>
                                </div>
                                <div class="mb-4">
                                    <label class="font-bold text-sm block mb-1">Question</label>
                                    <textarea name="question_text" class="tiny-editor"></textarea>
                                </div>
                                <div class="mb-4">
                                    <label class="font-bold text-sm block mb-2">Answer Options</label>
                                    <div id="options_wrapper" class="space-y-2"></div>
                                    <button type="button" onclick="addOption()" class="mt-3 text-sm text-blue-600 font-bold hover:underline flex items-center">
                                        <ion-icon name="add" class="mr-1"></ion-icon> Add Option
                                    </button>
                                </div>
                                <div class="mb-6">
                                    <label class="font-bold text-sm block mb-1">Explanation</label>
                                    <textarea name="explanation" rows="2" class="border rounded p-2 w-full text-sm"></textarea>
                                </div>
                                <button type="submit" name="add_question" class="bg-green-600 text-white w-full py-3 rounded-md font-bold hover:bg-green-700 shadow-md">
                                    Save Question
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- RIGHT: LIST -->
                    <div class="lg:col-span-1">
                        <div class="bg-gray-50 rounded-lg border border-gray-200 p-4 sticky top-24">
                            <h4 class="font-bold text-gray-700 mb-4 flex justify-between items-center">
                                Overview <span class="bg-blue-100 text-blue-800 text-xs px-2 py-1 rounded-full"><?php echo count($questions); ?> Qs</span>
                            </h4>
                            <!-- RIGHT: LIST -->
<ul uk-accordion="multiple: true" class="space-y-2">
    <?php foreach($questions as $i => $q): ?>
    <li class="bg-white rounded border border-gray-200">
        <a class="uk-accordion-title text-sm font-semibold px-3 py-2 flex items-start" href="#">
            <span class="mr-2 text-blue-500"><?php echo $i+1; ?>.</span> 
            <span class="line-clamp-1"><?php echo strip_tags($q['question_text']); ?></span>
        </a>
        <div class="uk-accordion-content px-3 pb-3 pt-0 border-t border-gray-100 mt-0">
            <div class="mt-2 space-y-1">
                <?php foreach($q['options'] as $opt): 
                    $color = $opt['is_correct'] ? 'text-green-600 font-bold' : 'text-gray-500';
                ?>
                <div class="flex items-center text-xs <?php echo $color; ?>">
                    <ion-icon name="<?php echo $opt['is_correct'] ? 'checkmark-circle' : 'ellipse-outline'; ?>" class="mr-2"></ion-icon> 
                    <?php echo htmlspecialchars($opt['option_text']); ?>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="mt-3 pt-2 border-t flex justify-end gap-2">
                <!-- EDIT BUTTON (Targeting the modal that is now at the bottom) -->
                <button uk-toggle="target: #edit-q-<?php echo $q['id']; ?>" class="text-blue-500 text-xs hover:underline flex items-center">
                    <ion-icon name="create" class="mr-1"></ion-icon> Edit
                </button>
                <a href="?lesson_id=<?php echo $lesson_id; ?>&delete_q=<?php echo $q['id']; ?>" onclick="return confirm('Delete?')" class="text-red-500 text-xs hover:underline flex items-center">
                    <ion-icon name="trash" class="mr-1"></ion-icon> Delete
                </a>
            </div>
        </div>
    </li>
    <?php endforeach; ?>
</ul>
                        </div>
                    </div>
                </div>
            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>

    <!-- SETTINGS MODAL -->
    <div id="settings-modal" uk-modal>
        <div class="uk-modal-dialog rounded-md shadow-xl">
            <button class="uk-modal-close-default m-3" type="button" uk-close></button>
            <div class="uk-modal-header rounded-t-md"><h3 class="text-lg font-bold">Quiz Configuration</h3></div>
            <form method="POST" class="p-6 space-y-4">
                <div>
                    <label class="block font-bold text-sm mb-1">Pass Mark (%)</label>
                    <input type="number" name="quiz_pass_mark" value="<?php echo $lesson['quiz_pass_mark']; ?>" class="border rounded p-2 w-full" min="1" max="100">
                </div>
                <div>
                    <label class="block font-bold text-sm mb-1">Time Limit (Minutes)</label>
                    <input type="number" name="quiz_time_limit" value="<?php echo $lesson['quiz_time_limit']; ?>" class="border rounded p-2 w-full" min="0">
                </div>
                <div class="text-right">
                    <button type="submit" name="update_settings" class="bg-blue-600 text-white px-6 py-2 rounded font-bold">Save</button>
                </div>
            </form>
        </div>
    </div>
    <!-- MODALS CONTAINER (Placed outside the main layout to prevent conflicts) -->
<?php foreach($questions as $i => $q): ?>
<div id="edit-q-<?php echo $q['id']; ?>" uk-modal>
    <div class="uk-modal-dialog rounded-md shadow-xl w-full md:w-2/3">
        <button class="uk-modal-close-default m-3" type="button" uk-close></button>
        <div class="uk-modal-header rounded-t-md"><h3 class="text-lg font-bold">Edit Question <?php echo $i+1; ?></h3></div>
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="question_id" value="<?php echo $q['id']; ?>">
            
            <!-- Question -->
            <div>
                <label class="block font-bold text-sm mb-1">Question</label>
                <!-- Unique ID for TinyMCE inside loop -->
                <textarea name="question_text" id="edit-editor-<?php echo $q['id']; ?>" class="tiny-modal-editor"><?php echo htmlspecialchars($q['question_text']); ?></textarea>
            </div>

            <!-- Options -->
            <div>
                <label class="block font-bold text-sm mb-2">Options</label>
                <?php foreach($q['options'] as $opt): 
                    $inputType = ($q['question_type'] == 'multi') ? 'checkbox' : 'radio';
                    $inputName = ($q['question_type'] == 'multi') ? 'edit_correct[]' : 'edit_correct';
                    $checked = $opt['is_correct'] ? 'checked' : '';
                ?>
                <div class="flex items-center gap-2 mb-2">
                    <input type="<?php echo $inputType; ?>" name="<?php echo $inputName; ?>" value="<?php echo $opt['id']; ?>" <?php echo $checked; ?> class="h-4 w-4 text-blue-600">
                    <input type="text" name="edit_option_text[<?php echo $opt['id']; ?>]" value="<?php echo htmlspecialchars($opt['option_text']); ?>" class="w-full border rounded p-2 text-sm">
                    <a href="?lesson_id=<?php echo $lesson_id; ?>&delete_opt=<?php echo $opt['id']; ?>" class="text-red-500" onclick="return confirm('Remove option?')"><ion-icon name="close-circle"></ion-icon></a>
                </div>
                <?php endforeach; ?>
                
                <div id="new_opts_<?php echo $q['id']; ?>"></div>
                <button type="button" onclick="addNewOptionInput(<?php echo $q['id']; ?>)" class="text-xs text-blue-600 font-bold mt-2">+ Add New Option</button>
            </div>

            <div>
                <label class="block font-bold text-sm mb-1">Explanation</label>
                <textarea name="explanation" rows="2" class="border rounded p-2 w-full"><?php echo htmlspecialchars($q['explanation']); ?></textarea>
            </div>

            <div class="text-right">
                <button type="submit" name="update_question" class="bg-blue-600 text-white px-6 py-2 rounded font-bold">Update</button>
            </div>
        </form>
    </div>
</div>
<?php endforeach; ?>

    <?php include 'includes/footer.php'; ?>

    <!-- JS -->
    <script>
        let optionCount = 0;

        function addOption() {
            optionCount++;
            const type = document.getElementById('q_type').value;
            const inputType = (type === 'single') ? 'radio' : 'checkbox';
            const inputName = (type === 'single') ? 'correct_radio' : 'correct_check[]';
            
            const html = `
                <div class="flex items-center gap-2 option-row" id="opt_row_${optionCount}">
                    <input type="${inputType}" name="${inputName}" value="${optionCount-1}" class="h-5 w-5 cursor-pointer">
                    <input type="text" name="option_text[]" class="w-full border rounded p-2 text-sm" placeholder="Option Answer" required>
                    <button type="button" onclick="document.getElementById('opt_row_${optionCount}').remove()" class="text-red-400"><ion-icon name="close-circle"></ion-icon></button>
                </div>`;
            document.getElementById('options_wrapper').insertAdjacentHTML('beforeend', html);
        }

        function toggleOptionType() {
            document.getElementById('options_wrapper').innerHTML = '';
            optionCount = 0;
            addOption(); addOption(); addOption(); addOption();
        }
        toggleOptionType(); // Init

        // Add Option in Edit Modal
        function addNewOptionInput(qid) {
            const html = `<input type="text" name="new_option_text[]" class="w-full border rounded p-2 text-sm mt-2" placeholder="New Option (Will be incorrect initially)">`;
            document.getElementById('new_opts_' + qid).insertAdjacentHTML('beforeend', html);
        }

        // Robust TinyMCE Init for Modals
    UIkit.util.on(document, 'beforeshow', '.uk-modal', function () {
        var modal = this;
        var textarea = modal.querySelector('textarea.tiny-modal-editor');
        if (textarea && !tinymce.get(textarea.id)) {
            initTinyMCE('#' + textarea.id);
        }
    });

    // Destroy instance on close to prevent duplicates
    UIkit.util.on(document, 'hide', '.uk-modal', function () {
        var modal = this;
        var textarea = modal.querySelector('textarea.tiny-modal-editor');
        if (textarea && tinymce.get(textarea.id)) {
            tinymce.get(textarea.id).remove();
        }
    });
    </script>

</body>
</html>