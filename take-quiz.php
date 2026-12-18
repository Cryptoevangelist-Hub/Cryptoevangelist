<?php
session_start();
require_once 'db.php';

// 1. SECURITY
if (!isset($_SESSION['user_id']) || !isset($_GET['id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$lesson_id = intval($_GET['id']);

// 2. FETCH LESSON & SETTINGS (Updated to get sort_order)
$l_sql = "SELECT l.id, l.title, l.course_id, l.sort_order, l.quiz_time_limit, l.quiz_pass_mark, c.title as course_title 
          FROM lessons l 
          JOIN courses c ON l.course_id = c.id 
          WHERE l.id = ?";
$stmt = $conn->prepare($l_sql);
$stmt->bind_param("i", $lesson_id);
$stmt->execute();
$lesson = $stmt->get_result()->fetch_assoc();

if (!$lesson) die("Lesson not found.");

// --- FIND THE NEXT LESSON ID (Module-Aware Logic) ---
$flat_lessons = [];
$c_id = $lesson['course_id'];

// 1. Fetch all modules and their lessons in exact order
$m_res = $conn->query("SELECT id FROM course_modules WHERE course_id = $c_id ORDER BY sort_order ASC");
if ($m_res) {
    while ($m = $m_res->fetch_assoc()) {
        $l_res = $conn->query("SELECT id FROM lessons WHERE module_id = " . $m['id'] . " ORDER BY sort_order ASC");
        while ($l = $l_res->fetch_assoc()) {
            $flat_lessons[] = $l['id'];
        }
    }
}

// 2. Fetch uncategorized lessons (just in case they don't have a module)
$u_res = $conn->query("SELECT id FROM lessons WHERE course_id = $c_id AND (module_id = 0 OR module_id IS NULL) ORDER BY sort_order ASC");
if ($u_res) {
    while ($u = $u_res->fetch_assoc()) {
        $flat_lessons[] = $u['id'];
    }
}

// 3. Find where we are in the flat list, and grab the next one
$next_lesson_id = 0;
$current_index = array_search($lesson_id, $flat_lessons);

// If the current lesson exists in the array AND there is another lesson after it
if ($current_index !== false && isset($flat_lessons[$current_index + 1])) {
    $next_lesson_id = $flat_lessons[$current_index + 1];
}

// Defaults
$time_limit = $lesson['quiz_time_limit'] > 0 ? $lesson['quiz_time_limit'] : 0;
$pass_mark = $lesson['quiz_pass_mark'] > 0 ? $lesson['quiz_pass_mark'] : 75;

// 3. FETCH QUESTIONS & OPTIONS
$questions = [];
// Randomize question order for anti-cheat
$q_res = $conn->query("SELECT * FROM lesson_questions WHERE lesson_id = $lesson_id ORDER BY RAND()");

if ($q_res->num_rows == 0) {
    // No quiz? Auto-pass.
    $conn->query("INSERT IGNORE INTO course_progress (user_id, course_id, lesson_id, completed_at) VALUES ($user_id, {$lesson['course_id']}, $lesson_id, NOW())");
    header("Location: course-watch.php?id=" . $lesson['course_id']);
    exit;
}

while($q = $q_res->fetch_assoc()) {
    // Randomize options order too
    $o_res = $conn->query("SELECT id, option_text, is_correct FROM question_options WHERE question_id = " . $q['id'] . " ORDER BY RAND()");
    $q['options'] = $o_res->fetch_all(MYSQLI_ASSOC);
    $questions[] = $q;
}

// 4. HANDLE SUBMISSION
$result_view = false;
$user_score = 0;
$is_passed = false;
$user_answers = []; // To store what user clicked for Review Mode

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_quiz'])) {
    $correct_count = 0;
    $total_q = count($questions);
    
    foreach ($questions as $q) {
        $qid = $q['id'];
        $type = $q['question_type']; // 'single' or 'multi'
        
        // Fetch correct option IDs from DB array for this question
        $correct_option_ids = [];
        foreach($q['options'] as $opt) {
            if($opt['is_correct'] == 1) $correct_option_ids[] = $opt['id'];
        }

        // Check User Submission
        if ($type == 'single') {
            $selected = isset($_POST['q_' . $qid]) ? intval($_POST['q_' . $qid]) : 0;
            $user_answers[$qid] = $selected; // Store for review
            
            // Grading
            if (in_array($selected, $correct_option_ids)) {
                $correct_count++;
            }
        } 
        elseif ($type == 'multi') {
            $selected_arr = isset($_POST['q_' . $qid]) ? $_POST['q_' . $qid] : [];
            // Sanitize to integers
            $selected_arr = array_map('intval', $selected_arr);
            $user_answers[$qid] = $selected_arr; // Store for review
            
            // Grading: Must match exact set of correct IDs (No extra, no missing)
            // 1. Check if all selected are correct
            // 2. Check if all correct are selected
            // array_diff returns values in array1 that are not in array2
            if (!empty($selected_arr) && empty(array_diff($selected_arr, $correct_option_ids)) && empty(array_diff($correct_option_ids, $selected_arr))) {
                $correct_count++;
            }
        }
    }
    
    // Calculate Result
    $user_score = round(($correct_count / $total_q) * 100);
    $is_passed = ($user_score >= $pass_mark);
    $pass_int = $is_passed ? 1 : 0;
    
    // Save Attempt
    $stmt = $conn->prepare("INSERT INTO quiz_attempts (user_id, lesson_id, score, passed, created_at) VALUES (?, ?, ?, ?, NOW())");
    $stmt->bind_param("iiii", $user_id, $lesson_id, $user_score, $pass_int);
    $stmt->execute();
    
    // Unlock Progress if Passed
    if ($is_passed) {
        $conn->query("INSERT IGNORE INTO course_progress (user_id, course_id, lesson_id, completed_at) VALUES ($user_id, {$lesson['course_id']}, $lesson_id, NOW())");
    }
    
    $result_view = true;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Quiz: <?php echo htmlspecialchars($lesson['title']); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Modern Quiz Styles */
        body { background-color: #f3f4f6; font-family: 'Inter', sans-serif; }
        .quiz-wrapper { max-width: 800px; margin: 0 auto; min-height: 100vh; display: flex; flex-direction: column; }
        
        .timer-sticky {
            position: sticky; top: 10px; z-index: 50;
            background: #1f2937; color: white;
            padding: 10px 20px; border-radius: 50px;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
            display: inline-flex; align-items: center; gap: 10px;
            font-family: monospace; font-size: 1.1rem;
        }

        .question-card {
            background: white; border-radius: 12px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            padding: 30px; margin-bottom: 25px;
            border: 1px solid #e5e7eb;
        }

        /* --- FIXED OPTION STYLING --- */
        .opt-label {
            display: flex; 
            align-items: center; /* Vertically center */
            gap: 15px;           /* Space between box and text */
            padding: 15px 20px; 
            border: 2px solid #e5e7eb;
            border-radius: 8px; 
            cursor: pointer; 
            transition: all 0.2s;
            background: white;
            width: 100%;
        }
        .opt-label:hover { border-color: #3b82f6; background: #eff6ff; }
        
        /* Force Hide Default Input */
        .opt-label input { display: none !important; }

        /* Custom Box/Circle */
        .opt-ring {
            width: 24px; height: 24px; 
            border: 2px solid #9ca3af;
            border-radius: 50%; /* Default Radio Round */
            flex-shrink: 0;     /* Prevent squishing */
            position: relative;
            background: white;
            transition: all 0.2s;
        }
        
        /* Checkbox Square Style */
        .opt-square { border-radius: 6px; }

        /* Selected State - Box Color */
        input:checked + .opt-ring {
            border-color: #2563eb; 
            background: #2563eb;
        }

        /* Selected State - Inner Checkmark/Dot */
        input:checked + .opt-ring::after {
            content: ''; position: absolute;
            top: 50%; left: 50%; transform: translate(-50%, -50%);
        }
        /* Radio Dot */
        input:checked + .opt-ring:not(.opt-square)::after {
            width: 10px; height: 10px; background: white; border-radius: 50%;
        }
        /* Checkbox Tick */
        input:checked + .opt-square::after {
            width: 6px; height: 12px;
            border: solid white; border-width: 0 2px 2px 0;
            transform: translate(-50%, -65%) rotate(45deg);
        }

        /* Text Styling */
        .opt-content { font-size: 1rem; color: #4b5563; font-weight: 500; }
        input:checked ~ .opt-content { color: #2563eb; font-weight: 600; }

        /* Night Mode */
        html.night-mode body { background-color: #111827; }
        html.night-mode .question-card { background-color: #1f2937; border-color: #374151; color: white; }
        html.night-mode .opt-label { border-color: #374151; background-color: #1f2937; }
        html.night-mode .opt-label:hover { background-color: #374151; border-color: #60a5fa; }
        html.night-mode .opt-content { color: #d1d5db; }
        html.night-mode input:checked ~ .opt-content { color: #60a5fa; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div class="quiz-wrapper p-4">
        
        <!-- Header -->
        <div class="flex justify-between items-center mb-8">
            <div>
                <a href="course-watch.php?id=<?php echo $lesson['course_id']; ?>" class="text-sm text-gray-500 hover:text-blue-600 flex items-center">
                    <ion-icon name="arrow-back" class="mr-1"></ion-icon> Back to Course
                </a>
                <h1 class="text-2xl font-bold mt-1"><?php echo htmlspecialchars($lesson['title']); ?></h1>
            </div>
            
            <?php if (!$result_view && $time_limit > 0): ?>
                <div class="timer-sticky" id="quiz-timer">
                    <ion-icon name="timer-outline"></ion-icon> 
                    <span id="time-display">00:00</span>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($result_view): ?>
            
            <!-- ========================= -->
            <!-- RESULT SCREEN -->
            <!-- ========================= -->
            <div class="text-center py-10 bg-white rounded-xl shadow-lg mb-8">
                <?php if ($is_passed): ?>
                    <div class="w-24 h-24 bg-green-100 text-green-600 rounded-full flex items-center justify-center mx-auto mb-4 text-5xl">🏆</div>
                    <h2 class="text-3xl font-extrabold text-green-600 mb-2">Quiz Passed!</h2>
                    <p class="text-gray-600">You scored <strong class="text-green-600 text-xl"><?php echo $user_score; ?>%</strong></p>
                    <div class="mt-8">
    <?php if ($next_lesson_id > 0): ?>
        <!-- Take user directly to the NEXT lesson -->
        <a href="course-watch.php?id=<?php echo $lesson['course_id']; ?>&lesson_id=<?php echo $next_lesson_id; ?>" 
           class="bg-blue-600 text-white px-10 py-4 rounded-full font-bold shadow-lg hover:bg-blue-700 transition">
            Continue to Next Lesson
        </a>
    <?php else: ?>
        <!-- No more lessons? Take them to the course completion page -->
        <a href="course-watch.php?id=<?php echo $lesson['course_id']; ?>" 
           class="bg-green-600 text-white px-10 py-4 rounded-full font-bold shadow-lg hover:bg-green-700 transition">
            Finish Course
        </a>
    <?php endif; ?>
</div>
                <?php else: ?>
                    <div class="w-24 h-24 bg-red-100 text-red-600 rounded-full flex items-center justify-center mx-auto mb-4 text-5xl">⚠️</div>
                    <h2 class="text-3xl font-extrabold text-red-600 mb-2">Quiz Failed</h2>
                    <p class="text-gray-600">You scored <strong><?php echo $user_score; ?>%</strong>. Required: <?php echo $pass_mark; ?>%</p>
                    <div class="mt-8">
                        <a href="take-quiz.php?id=<?php echo $lesson_id; ?>" class="bg-gray-800 text-white px-8 py-3 rounded-full font-bold hover:bg-gray-900 shadow-lg transition">Retake Quiz</a>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Detailed Review -->
            <?php foreach($questions as $i => $q): 
                $qid = $q['id'];
                $u_ans = $user_answers[$qid] ?? null;
                // Simple correctness check for display logic (simplified vs array diff)
                $is_correct_q = false; 
                // (Logic reused from POST handler for display color could be complex, 
                // instead we show correct answers visually below)
            ?>
            <div class="question-card">
                <h3 class="font-bold text-lg mb-4 text-gray-800"><span class="text-gray-400 mr-2">Q<?php echo $i+1; ?>.</span> <?php echo strip_tags($q['question_text']); ?></h3>
                
                <div class="space-y-2">
                    <?php foreach($q['options'] as $opt): 
                        $is_opt_correct = ($opt['is_correct'] == 1);
                        
                        // Check if user selected this option
                        $is_selected = false;
                        if (is_array($u_ans)) {
                            if (in_array($opt['id'], $u_ans)) $is_selected = true; // Multi
                        } else {
                            if ($u_ans == $opt['id']) $is_selected = true; // Single
                        }

                        // Determine Visual Class
                        $row_class = "border-gray-200";
                        $icon = "";
                        
                        if ($is_selected && $is_opt_correct) {
                            $row_class = "review-correct text-green-700"; // User picked Right
                            $icon = "<ion-icon name='checkmark-circle' class='ml-auto text-xl'></ion-icon>";
                        } elseif ($is_selected && !$is_opt_correct) {
                            $row_class = "review-wrong text-red-700"; // User picked Wrong
                            $icon = "<ion-icon name='close-circle' class='ml-auto text-xl'></ion-icon>";
                        } elseif ($is_opt_correct) {
                            $row_class = "border-green-300 bg-green-50 text-green-700"; // The correct answer user missed
                            $icon = "<span class='ml-auto text-xs font-bold uppercase'>Correct Answer</span>";
                        }
                    ?>
                    <div class="p-3 border rounded-md flex items-center <?php echo $row_class; ?>">
                        <?php echo htmlspecialchars($opt['option_text']); ?>
                        <?php echo $icon; ?>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php if(!empty($q['explanation'])): ?>
                <div class="explanation-box">
                    <strong><ion-icon name="bulb-outline" class="align-middle text-yellow-500 mr-1"></ion-icon> Explanation:</strong>
                    <div class="mt-1"><?php echo nl2br(htmlspecialchars($q['explanation'])); ?></div>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>


        <?php else: ?>
            
            <!-- ========================= -->
            <!-- QUIZ FORM -->
            <!-- ========================= -->
            <form method="POST" id="quizForm">
                
                <?php foreach($questions as $i => $q): ?>
                <div class="question-card">
                    <h3 class="font-bold text-lg mb-4 text-gray-800">
                        <span class="text-blue-600 mr-2">Q<?php echo $i+1; ?></span> 
                        <?php echo strip_tags($q['question_text']); ?> 
                        <?php if($q['question_type'] == 'multi'): ?>
                            <span class="text-xs font-normal text-gray-400 ml-2">(Select all that apply)</span>
                        <?php endif; ?>
                    </h3>

                    <div class="space-y-3">
                        <?php foreach($q['options'] as $opt): 
                            $inputType = ($q['question_type'] == 'multi') ? 'checkbox' : 'radio';
                            $inputName = ($q['question_type'] == 'multi') ? "q_{$q['id']}[]" : "q_{$q['id']}";
                            $squareClass = ($q['question_type'] == 'multi') ? 'opt-square' : '';
                        ?>
                        <label class="opt-label">
                            <!-- Input is now strictly hidden via CSS -->
                            <input type="<?php echo $inputType; ?>" name="<?php echo $inputName; ?>" value="<?php echo $opt['id']; ?>">
                            
                            <!-- Custom Visual Indicator -->
                            <div class="opt-ring <?php echo $squareClass; ?>"></div>
                            
                            <!-- Text -->
                            <span class="opt-content"><?php echo htmlspecialchars($opt['option_text']); ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>

                <div class="mt-8 text-right pb-20">
                    <button type="submit" name="submit_quiz" class="bg-blue-600 text-white px-10 py-4 rounded-full font-bold shadow-lg hover:bg-blue-700 transition transform hover:-translate-y-1 w-full md:w-auto">
                        Submit Answers
                    </button>
                </div>
            </form>

            <!-- Countdown Script -->
            <?php if ($time_limit > 0): ?>
            <script>
                let timeLimit = <?php echo $time_limit; ?> * 60; // seconds
                const display = document.getElementById('time-display');
                
                const timer = setInterval(() => {
                    const m = Math.floor(timeLimit / 60);
                    const s = timeLimit % 60;
                    display.innerText = `${m}:${s < 10 ? '0' : ''}${s}`;
                    
                    if (timeLimit <= 0) {
                        clearInterval(timer);
                        alert("Time's up! Submitting quiz...");
                        document.getElementById('quizForm').submit();
                    }
                    timeLimit--;
                }, 1000);
            </script>
            <?php endif; ?>

        <?php endif; ?>

    </div>
    
    <script src="https://unpkg.com/ionicons@5.2.3/dist/ionicons.js"></script>
</body>
</html>