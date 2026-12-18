<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id'])) { header("Location: login.php"); exit; }
$user_id = (int)$_SESSION['user_id'];
$return_id = isset($_GET['return_id']) ? intval($_GET['return_id']) : 0;

// Fetch user data
$u_stmt = $conn->prepare("SELECT phone_number, assigned_learning_path_id, onboarding_completed FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$user_data = $u_stmt->get_result()->fetch_assoc();

// If they already have a phone number AND an assigned path, send them to their roadmap
if (!empty($user_data['phone_number']) && !empty($user_data['assigned_learning_path_id']) && $return_id === 0) {
    header("Location: learning-path.php"); exit;
}

// Fetch Site Logo
$res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_logo' LIMIT 1");
$site_logo = ($res && $res->num_rows > 0) ? str_replace("../", "", $res->fetch_assoc()['setting_value']) : 'assets/images/logo.png';

// 1. FETCH DYNAMIC GOALS FROM SETTINGS
$goals_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'available_user_goals'");
$available_goals = json_decode($goals_res->fetch_assoc()['setting_value'] ?? '[]', true);
if (!is_array($available_goals) || empty($available_goals)) {
    $available_goals = ["Get my first tech / remote job", "Learn Data Analytics", "Learn AI & Automation", "Learn Web3 / Crypto", "Become a Digital Creator", "Start Freelancing"];
}

// 2. FETCH MATCHMAKER RULES (Goal -> Interest -> Path ID)
$rules_res = $conn->query("
    SELECT oi.*, lp.title as path_name 
    FROM onboarding_interests oi 
    JOIN learning_paths lp ON oi.learning_path_id = lp.id 
    WHERE oi.is_active = 1 AND lp.is_active = 1
    ORDER BY oi.sort_order ASC, oi.id ASC
");
$matchmaker_rules = [];
while ($r = $rules_res->fetch_assoc()) {
    $matchmaker_rules[] = $r;
}

// 3. HANDLE FORM SUBMISSION
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $goal     = $conn->real_escape_string($_POST['user_goal'] ?? '');
    $interest = $conn->real_escape_string($_POST['interest_area'] ?? '');
    $phone    = $conn->real_escape_string(trim($_POST['phone_number'] ?? ''));
    $path_id  = intval($_POST['assigned_path_id'] ?? 0);

    // If a specific return_id was passed from all-paths.php, prioritize it
    if ($return_id > 0) {
        $path_id = $return_id;
    }

    // Failsafe: if no path was matched, fallback to first active path
    if ($path_id <= 0) {
        $first_p = $conn->query("SELECT id FROM learning_paths WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
        $path_id = ($first_p && $first_p->num_rows > 0) ? (int)$first_p->fetch_row()[0] : 1;
    }

    $update_sql = "UPDATE users SET 
        user_goal = '$goal', 
        interest_area = '$interest', 
        phone_number = '$phone', 
        assigned_learning_path_id = $path_id, 
        onboarding_completed = 1 
        WHERE id = $user_id";
    
    if ($conn->query($update_sql)) {
        // Record in active user learning paths table
        $conn->query("INSERT INTO user_learning_paths (user_id, path_id, status, enrolled_at, last_accessed) 
                      VALUES ($user_id, $path_id, 'Active', NOW(), NOW()) 
                      ON DUPLICATE KEY UPDATE status = 'Active', last_accessed = NOW()");

        header("Location: learning-path.php?onboarding=success"); 
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Set Up Your Career Roadmap — Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <link rel="stylesheet" href="assets/css/icons.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800;900&display=swap" rel="stylesheet">

    <style>
        body { background-color: #0b0f1a; font-family: 'Inter', sans-serif; color: white; min-height: 100vh; }
        .glass-card { background: rgba(17, 24, 39, 0.85); border: 1px solid rgba(255,255,255,0.08); backdrop-filter: blur(20px); border-radius: 2rem; }

        /* Step Dots */
        .step-dot { width: 10px; height: 10px; border-radius: 50%; background: #374151; transition: 0.3s; }
        .step-dot.active { background: #10b981; box-shadow: 0 0 12px #10b981; }
        .step-line { height: 2px; background: #374151; flex: 1; transition: 0.3s; }
        .step-line.active { background: #10b981; }

        /* Option Cards */
        .opt-card {
            background: #1f2937; border: 2px solid transparent; border-radius: 14px;
            padding: 18px 20px; cursor: pointer; transition: all 0.2s; position: relative;
        }
        .opt-card:hover { background: #262f3f; border-color: #3b82f655; }
        .opt-card.selected { border-color: #10b981; background: rgba(16, 185, 129, 0.12); }
        .opt-card.selected .check-mark { display: flex; }

        .check-mark {
            display: none; position: absolute; top: -8px; right: -8px;
            background: #10b981; color: #000; border-radius: 50%;
            width: 20px; height: 20px; align-items: center; justify-content: center; font-size: 13px; font-weight: 900;
        }

        .btn-continue {
            background: #10b981; color: #000; font-weight: 900;
            padding: 16px 28px; border-radius: 14px; transition: all 0.2s;
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        }
        .btn-continue:hover { background: #34d399; transform: translateY(-2px); }

        .hidden-step { display: none; }
        .animate-fade { animation: fadeIn 0.3s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body class="flex flex-col justify-between p-4 md:p-8">

    <!-- Top Bar -->
    <header class="max-w-6xl mx-auto w-full flex justify-between items-center mb-8">
        <img src="<?php echo htmlspecialchars($site_logo); ?>" class="h-8" alt="Logo">
        <div class="text-xs font-bold text-gray-500 uppercase tracking-widest flex items-center gap-3">
            <span>Roadmap Setup</span>
            <a href="student-dashboard.php" class="text-gray-400 hover:text-white border border-gray-700 px-3 py-1 rounded-lg transition">Back to Dashboard</a>
        </div>
    </header>

    <!-- Stepper (3 Clear Steps) -->
    <div class="max-w-md mx-auto w-full flex items-center mb-10 px-6">
        <div class="step-dot active" id="dot-1"></div>
        <div class="step-line" id="line-1"></div>
        <div class="step-dot" id="dot-2"></div>
        <div class="step-line" id="line-2"></div>
        <div class="step-dot" id="dot-3"></div>
    </div>

    <!-- Main Container -->
    <main class="max-w-4xl mx-auto w-full mb-auto">
        <div class="glass-card p-8 md:p-14">
            <form id="setupForm" method="POST">

                <!-- ── STEP 1: CHOOSE GOAL ──────────────────────────────── -->
                <div class="step-box animate-fade" id="step-1">
                    <span class="text-[11px] font-black uppercase text-teal-400 tracking-widest block mb-2">Step 1 of 3</span>
                    <h2 class="text-3xl md:text-4xl font-black text-white mb-3">What is your primary career goal?</h2>
                    <p class="text-gray-400 text-sm mb-8">Select your primary objective. Your past course completions will automatically sync with this roadmap.</p>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <?php foreach ($available_goals as $g): ?>
                        <div class="opt-card flex items-center justify-between" onclick="chooseGoal('<?php echo htmlspecialchars(addslashes($g)); ?>', this)">
                            <span class="font-bold text-sm text-gray-200"><?php echo htmlspecialchars($g); ?></span>
                            <div class="check-mark"><ion-icon name="checkmark"></ion-icon></div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" name="user_goal" id="user_goal" required>
                </div>

                <!-- ── STEP 2: CHOOSE INTEREST (Dynamically Filtered) ────── -->
                <div class="step-box hidden-step animate-fade" id="step-2">
                    <span class="text-[11px] font-black uppercase text-teal-400 tracking-widest block mb-2">Step 2 of 3</span>
                    <h2 class="text-3xl md:text-4xl font-black text-white mb-3">Which specialization interests you?</h2>
                    <p class="text-gray-400 text-sm mb-8">Choose your specific focus area under <strong class="text-teal-400" id="goal-label">your goal</strong>.</p>

                    <div id="interests-container" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <!-- Populated dynamically by JavaScript -->
                    </div>
                    <input type="hidden" name="interest_area" id="interest_area" required>
                    <input type="hidden" name="assigned_path_id" id="assigned_path_id" required>
                </div>

                <!-- ── STEP 3: WHATSAPP NUMBER & FINISH ──────────────────── -->
                <div class="step-box hidden-step animate-fade" id="step-3">
                    <span class="text-[11px] font-black uppercase text-teal-400 tracking-widest block mb-2">Step 3 of 3</span>
                    <h2 class="text-3xl md:text-4xl font-black text-white mb-3">Stay Connected on WhatsApp</h2>
                    <p class="text-gray-400 text-sm mb-8">Get scholarship alerts, job opportunities, and direct mentor updates for your career track.</p>

                    <div class="max-w-md space-y-4">
                        <div>
                            <label class="block text-xs font-black uppercase tracking-widest text-gray-400 mb-2">WhatsApp Phone Number</label>
                            <input type="text" name="phone_number" value="<?php echo htmlspecialchars($user_data['phone_number'] ?? ''); ?>"
                                   class="w-full bg-gray-800 border border-gray-700 rounded-xl p-4 text-white text-base focus:border-teal-400 outline-none transition" 
                                   placeholder="+234 801 234 5678" required>
                        </div>
                        <div class="p-4 bg-teal-500/10 border border-teal-500/20 rounded-xl flex items-center gap-3 text-xs text-gray-300">
                            <ion-icon name="shield-checkmark" class="text-teal-400 text-xl flex-shrink-0"></ion-icon>
                            <span>Your contact details are encrypted and only used for your learning updates.</span>
                        </div>
                    </div>

                    <div class="mt-8">
                        <button type="submit" class="btn-continue w-full md:w-auto">
                            Launch My Career Roadmap &rarr;
                        </button>
                    </div>
                </div>

                <!-- Nav Controls -->
                <div class="mt-10 pt-6 border-t border-gray-800 flex justify-between items-center" id="nav-bar">
                    <button type="button" id="backBtn" onclick="goStep(-1)" class="text-xs font-bold text-gray-500 hover:text-white transition opacity-0 pointer-events-none">
                        &larr; Back
                    </button>
                    <span class="text-xs text-gray-600 font-semibold" id="indicator-text">Select your goal to continue</span>
                </div>

            </form>
        </div>
    </main>

    <footer class="text-center text-xs text-gray-600 py-4">
        &copy; <?php echo date('Y'); ?> Crypto Evangelist Hub. All completed course certificates remain saved on your profile.
    </footer>

    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
    <script>
        const rules = <?php echo json_encode($matchmaker_rules); ?>;
        let currentStep = 1;

        function chooseGoal(goalName, el) {
            document.getElementById('user_goal').value = goalName;
            document.getElementById('goal-label').textContent = goalName;

            // Highlight card
            el.parentElement.querySelectorAll('.opt-card').forEach(c => c.classList.remove('selected'));
            el.classList.add('selected');

            // Filter Step 2 Interests by this goal
            const container = document.getElementById('interests-container');
            container.innerHTML = '';
            const filtered = rules.filter(r => r.goal_name === goalName);

            if (filtered.length > 0) {
                filtered.forEach(rule => {
                    container.innerHTML += `
                        <div class="opt-card flex items-center justify-between" onclick="chooseInterest('${rule.interest_name.replace(/'/g, "\\'")}', ${rule.learning_path_id}, this)">
                            <div>
                                <div class="font-bold text-sm text-gray-100">${rule.interest_name}</div>
                                <div class="text-[11px] text-teal-400 mt-0.5">Roadmap: ${rule.path_name}</div>
                            </div>
                            <div class="check-mark"><ion-icon name="checkmark"></ion-icon></div>
                        </div>
                    `;
                });
            } else {
                container.innerHTML = `
                    <div class="col-span-2 p-6 bg-gray-800/50 border border-gray-700 rounded-xl text-center text-gray-400 text-sm">
                        No specific sub-tracks mapped yet. We'll assign you the core roadmap for this goal.
                    </div>
                `;
            }

            // Auto-advance to Step 2
            setTimeout(() => goStep(1), 250);
        }

        function chooseInterest(interestName, pathId, el) {
            document.getElementById('interest_area').value = interestName;
            document.getElementById('assigned_path_id').value = pathId;

            el.parentElement.querySelectorAll('.opt-card').forEach(c => c.classList.remove('selected'));
            el.classList.add('selected');

            // Auto-advance to Step 3
            setTimeout(() => goStep(1), 250);
        }

        function goStep(dir) {
            if (currentStep + dir < 1 || currentStep + dir > 3) return;

            document.getElementById('step-' + currentStep).classList.add('hidden-step');
            currentStep += dir;
            document.getElementById('step-' + currentStep).classList.remove('hidden-step');

            // Back button visibility
            const backBtn = document.getElementById('backBtn');
            backBtn.style.opacity = (currentStep === 1) ? '0' : '1';
            backBtn.style.pointerEvents = (currentStep === 1) ? 'none' : 'auto';

            // Step dots
            for (let i = 1; i <= 3; i++) {
                document.getElementById('dot-' + i).classList.toggle('active', i <= currentStep);
                if (i < 3) document.getElementById('line-' + i).classList.toggle('active', i < currentStep);
            }

            // Hint text
            const indicator = document.getElementById('indicator-text');
            if (currentStep === 1) indicator.textContent = 'Select your goal to continue';
            else if (currentStep === 2) indicator.textContent = 'Select your specialization to continue';
            else indicator.textContent = 'Enter your WhatsApp to finish';
        }
    </script>
</body>
</html>