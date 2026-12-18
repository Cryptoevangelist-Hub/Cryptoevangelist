<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';
require_once 'includes/AudienceBuilder.php';

// 1. SECURITY: Admin Only (Must be at the very top!)
if ($_SESSION['role'] !== 'Admin') {
    die("Unauthorized access.");
}

// 2. INITIALIZE MESSAGE VARIABLE (Before any actions use it)
$message = "";

// --- PART 3: AJAX LIVE COUNT ENDPOINT ---
if (isset($_GET['ajax_count_segment']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    ob_clean(); // Clear any hidden HTML or blank spaces from other files
    header('Content-Type: application/json');
    
    try {
        $json_rules = isset($_POST['rules_json']) ? $_POST['rules_json'] : '[]';
        
        // Use our Phase 4 Engine to translate the live JSON into SQL
        $where_clause = AudienceBuilder::buildQuery($json_rules, $conn);
        
        $count_res = $conn->query("SELECT COUNT(*) FROM users WHERE $where_clause");
        $total = $count_res ? $count_res->fetch_row()[0] : 0;
        
        echo json_encode(['count' => number_format($total)]);
    } catch (Exception $e) {
        // If SQL fails, return 0 instead of crashing the page
        echo json_encode(['count' => "0", 'error' => $e->getMessage()]);
    }
    exit;
}

// --- PART 3: HANDLE SAVE AUDIENCE ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_audience'])) {
    $name = $conn->real_escape_string($_POST['name']);
    $desc = $conn->real_escape_string($_POST['description']);
    $rules_json = $conn->real_escape_string($_POST['rules_json']);
    $aud_id = intval($_POST['audience_id']);

    if ($aud_id > 0) {
        $conn->query("UPDATE saved_audiences SET name='$name', description='$desc', rules_json='$rules_json' WHERE id=$aud_id");
        $message = "<div class='bg-green-100 border border-green-200 text-green-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='checkmark-circle' class='text-xl'></ion-icon> Segment updated successfully!</div>";
    } else {
        $conn->query("INSERT INTO saved_audiences (name, description, rules_json) VALUES ('$name', '$desc', '$rules_json')");
        $message = "<div class='bg-green-100 border border-green-200 text-green-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='checkmark-circle' class='text-xl'></ion-icon> Segment created successfully!</div>";
    }
}
// ----------------------------------------

// 3. HANDLE DELETE AUDIENCE
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    // Check if this audience is currently tied to any scheduled campaigns to prevent breaking them
    $check_camp = $conn->query("SELECT id FROM campaigns WHERE audience_id = $del_id AND status IN ('draft', 'scheduled')");
    if ($check_camp && $check_camp->num_rows > 0) {
        $message = "<div class='bg-orange-100 border border-orange-200 text-orange-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='warning-outline' class='text-xl'></ion-icon> Cannot delete: This audience is currently attached to a scheduled or draft campaign.</div>";
    } else {
        $conn->query("DELETE FROM saved_audiences WHERE id = $del_id");
        $message = "<div class='bg-red-100 border border-red-200 text-red-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='trash-outline' class='text-xl'></ion-icon> Audience segment deleted.</div>";
    }
}

// 4. FETCH SAVED AUDIENCES
$audiences = $conn->query("SELECT * FROM saved_audiences ORDER BY created_at DESC");

// 5. PRE-FETCH DATA FOR THE BUILDER (Used in Part 2/3)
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
    <title>Audience Builder - Admin Panel</title>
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
        .panel-card:hover { transform: translateY(-4px); border-color: #e2e8f0; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.05); }
        
        .input-base { width: 100%; border-radius: 0.75rem; border: 1px solid #e5e7eb; padding: 0.75rem 1rem; font-size: 0.875rem; outline: none; transition: 0.2s; background: #f8fafc; }
        .input-base:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1); background: #ffffff; }

        /* Full Screen Builder Modal */
        .uk-modal-full .uk-modal-dialog { height: 100vh; display: flex; flex-direction: column; background-color: #f8fafc; }

        /* Night Mode Support */
        html.night-mode body, html.night-mode .main_content { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .panel-card { background-color: #111318 !important; border-color: #1f2937 !important; box-shadow: none; }
        html.night-mode .panel-card:hover { border-color: #374151 !important; }
        html.night-mode .input-base, html.night-mode select { background-color: #0f1115 !important; border-color: #374151 !important; color: #fff !important; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-800 { color: #d1d5db !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .bg-gray-50 { background-color: #1a222c !important; }
        html.night-mode .border-gray-100, html.night-mode .border-gray-200 { border-color: #1f2937 !important; }
        html.night-mode .uk-modal-full .uk-modal-dialog { background-color: #0b0f1a !important; }
    </style>
    
    <script>
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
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
                            <ion-icon name="funnel" class="text-blue-600"></ion-icon> Saved Audiences
                        </h2>
                        <p class="text-sm text-gray-500 mt-1">Create dynamic segments for automated workflows and email campaigns.</p>
                    </div>
                    <button onclick="openBuilderModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition flex items-center gap-2">
                        <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> Create New Segment
                    </button>
                </div>

                <?php echo $message; ?>

                <!-- AUDIENCE LIBRARY GRID -->
                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <?php if($audiences && $audiences->num_rows > 0): ?>
                        <?php while($aud = $audiences->fetch_assoc()): 
                            // Decode rules to show a summary
                            $rules = json_decode($aud['rules_json'], true);
                            $rule_count = is_array($rules) ? count($rules) : 0;
                            
                            // On-the-fly calculation of matching users using our Engine
                            $where_clause = AudienceBuilder::buildQuery($aud['rules_json'], $conn);
                            $user_count = $conn->query("SELECT COUNT(*) FROM users WHERE $where_clause")->fetch_row()[0];
                        ?>
                        <div class="panel-card p-6 flex flex-col relative">
                            
                            <div class="flex justify-between items-start mb-4">
                                <div class="w-12 h-12 rounded-xl flex items-center justify-center text-2xl shrink-0 bg-blue-50 text-blue-600 dark:bg-blue-900/20 dark:text-blue-400">
                                    <ion-icon name="people"></ion-icon>
                                </div>
                                <div class="bg-green-100 text-green-700 dark:bg-green-500/20 dark:text-green-400 text-[10px] font-black uppercase tracking-widest px-2.5 py-1 rounded-md flex items-center gap-1">
                                    <?php echo number_format($user_count); ?> Users
                                </div>
                            </div>

                            <h3 class="text-lg font-bold text-gray-900 mb-1 leading-tight line-clamp-1"><?php echo htmlspecialchars($aud['name']); ?></h3>
                            <p class="text-xs text-gray-500 mb-4 line-clamp-2 min-h-[32px]"><?php echo htmlspecialchars($aud['description']); ?></p>
                            
                            <!-- Tags Summary -->
                            <div class="flex flex-wrap gap-2 mb-6">
                                <span class="bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400 text-[9px] px-2 py-1 rounded uppercase font-bold tracking-wider">
                                    <?php echo $rule_count; ?> Conditions
                                </span>
                                <span class="bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400 text-[9px] px-2 py-1 rounded uppercase font-bold tracking-wider">
                                    Dynamic
                                </span>
                            </div>

                            <!-- Actions -->
                            <div class="mt-auto flex gap-3 pt-4 border-t border-gray-100 dark:border-gray-800">
                                <button onclick="editAudience(<?php echo htmlspecialchars(json_encode($aud)); ?>)" class="flex-1 bg-gray-50 hover:bg-blue-50 text-gray-700 hover:text-blue-700 dark:bg-gray-800 dark:hover:bg-blue-900/30 dark:text-gray-300 dark:hover:text-blue-400 py-2 rounded-lg text-xs font-bold transition border border-gray-200 dark:border-gray-700 flex items-center justify-center gap-1">
                                    <ion-icon name="create-outline"></ion-icon> Edit Rules
                                </button>
                                <a href="?delete_id=<?php echo $aud['id']; ?>" onclick="return confirm('Are you sure you want to delete this segment?')" class="w-10 h-10 flex items-center justify-center bg-red-50 text-red-500 hover:bg-red-500 hover:text-white dark:bg-red-500/10 dark:hover:bg-red-500 rounded-lg transition border border-red-100 dark:border-red-500/20">
                                    <ion-icon name="trash-outline" class="text-lg"></ion-icon>
                                </a>
                            </div>

                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-full panel-card p-16 text-center border-2 border-dashed border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-[#111318]/50">
                            <div class="w-20 h-20 bg-blue-50 dark:bg-blue-900/20 rounded-full flex items-center justify-center text-4xl text-blue-500 mx-auto mb-4">
                                <ion-icon name="funnel-outline"></ion-icon>
                            </div>
                            <h3 class="text-xl font-black text-gray-900 mb-2">No Segments Created</h3>
                            <p class="text-sm text-gray-500 mb-6 max-w-md mx-auto">Build dynamic user segments like "Inactive for 14 Days" to power your automations and campaigns.</p>
                            <button onclick="openBuilderModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg hover:bg-blue-700 transition inline-flex items-center gap-2">
                                <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> Build First Segment
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- FULL SCREEN AUDIENCE BUILDER MODAL (Shell for Part 2) -->
    <div id="modal-audience-builder" class="uk-modal-full" uk-modal>
        <div class="uk-modal-dialog">
            <!-- Modal Header -->
            <div class="bg-white dark:bg-[#0f1115] border-b border-gray-200 dark:border-gray-800 p-4 shadow-sm z-10 flex items-center justify-between">
                <div class="flex items-center gap-4 pl-4">
                    <button class="uk-modal-close bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white w-10 h-10 rounded-full flex items-center justify-center transition" type="button"><ion-icon name="close" class="text-xl"></ion-icon></button>
                    <h2 class="text-lg font-black text-gray-900 dark:text-white m-0" id="builder-title">Create Segment</h2>
                </div>
                
                <div class="flex items-center gap-4 pr-4">
                    <div class="text-right hidden md:block">
                        <div class="text-[10px] font-black uppercase text-gray-400 tracking-widest">Matching Users</div>
                        <div class="text-lg font-black text-green-600" id="live-match-count">0</div>
                    </div>
                    <button type="button" onclick="saveAudience()" class="bg-blue-600 text-white px-8 py-2.5 rounded-xl font-black text-sm shadow-lg hover:bg-blue-700 transition flex items-center gap-2">
                        <ion-icon name="save-outline" class="text-lg"></ion-icon> Save Segment
                    </button>
                </div>
            </div>
            
           <!-- Builder Workspace -->
            <div class="flex-1 overflow-y-auto p-4 md:p-8 flex justify-center bg-gray-50 dark:bg-[#0b0f1a]">
                <div class="w-full max-w-4xl">
                   
				   <form id="audienceBuilderForm" method="POST" action="">
                        <!-- THE FIX: Hardcoded hidden input ensures PHP always catches the save request -->
                        <input type="hidden" name="save_audience" value="1">
                        
                        <input type="hidden" name="audience_id" id="form_audience_id" value="0">
                        <input type="hidden" name="rules_json" id="form_rules_json" value="">
                        <button type="submit" id="hidden_submit_btn" class="hidden"></button>
						
                        <!-- 1. Meta Information -->
                        <div class="grid md:grid-cols-2 gap-6 mb-8">
                            <div class="md:col-span-2">
                                <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-2">Segment Name</label>
                                <input type="text" id="form_audience_name" name="name" class="input-base py-3.5 bg-white dark:bg-[#111318]" placeholder="e.g. Inactive Data Analytics Students" required>
                            </div>
                            <div class="md:col-span-2">
                                <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-2">Description (Optional)</label>
                                <textarea id="form_audience_desc" name="description" class="input-base py-3 bg-white dark:bg-[#111318]" rows="2" placeholder="Briefly describe who falls into this segment..."></textarea>
                            </div>
                        </div>

                        <!-- 2. Rule Builder Container -->
                        <div class="bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 rounded-2xl p-6 md:p-8 shadow-sm">
                            <div class="flex justify-between items-center mb-6">
                                <div>
                                    <h3 class="font-bold text-gray-900 dark:text-white text-lg">Segment Conditions</h3>
                                    <p class="text-xs text-gray-500 mt-1">Users must match <strong class="text-blue-600 dark:text-blue-400">ALL</strong> conditions below to be included in this segment.</p>
                                </div>
                            </div>

                            <!-- The wrapper where JS will inject the dropdown rows -->
                            <div id="rules-container" class="space-y-4 mb-6">
                                <!-- Rules go here -->
                            </div>

                            <!-- Add Condition Button -->
                            <button type="button" onclick="addRuleRow()" class="w-full bg-gray-50 hover:bg-blue-50 text-gray-600 hover:text-blue-600 dark:bg-[#0f1115] dark:hover:bg-blue-900/20 dark:text-gray-400 dark:hover:text-blue-400 font-bold py-3.5 px-6 rounded-xl text-sm transition border-2 border-dashed border-gray-200 dark:border-gray-800 hover:border-blue-300 dark:hover:border-blue-800 flex items-center justify-center gap-2">
                                <ion-icon name="add-circle" class="text-lg"></ion-icon> Add New Condition
                            </button>
                        </div>
                    </form>

                </div>
            </div>

            <!-- Pass PHP Data to JavaScript securely -->
    <script>
        const platformCourses = <?php echo json_encode($courses_array); ?>;
        const platformPaths = <?php echo json_encode($paths_array); ?>;
    </script>

    <?php include 'includes/footer.php'; ?>
    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>

    <!-- THE MASTER JAVASCRIPT ENGINE -->
    <script>
        let ruleCounter = 0;

        // Configuration with Upgraded Rolling Dates
        const fieldConfig = {
            'country': { type: 'text', label: 'Country (Text)' },
            'user_goal': { type: 'text', label: 'User Goal (Text)' },
            'interest_area': { type: 'text', label: 'Interest Area (Text)' },
            'acquisition_source': { type: 'text', label: 'Acquisition Source (Text)' },
            'registered_last_x_days': { type: 'select_timeframe', label: 'Registered in the last...' },
            'registered_older_than_x_days': { type: 'select_timeframe', label: 'Registered BEFORE the last...' },
            'learning_path': { type: 'select_path', label: 'Assigned Learning Path' },
            'inactive_days': { type: 'number', label: 'Inactive for (X days)' },
            'course_started': { type: 'select_course', label: 'Started Course' },
            'course_not_started': { type: 'select_course', label: 'Not Started Course' },
            'course_completed': { type: 'select_course', label: 'Completed Course' },
            'course_abandoned': { type: 'select_course', label: 'Abandoned Course' },
            'has_certificate': { type: 'select_yes_no', label: 'Has Any Certificate' }
        };

        function openBuilderModal() {
            document.getElementById('builder-title').innerText = "Create Segment";
            document.getElementById('form_audience_id').value = "0";
            document.getElementById('form_audience_name').value = "";
            document.getElementById('form_audience_desc').value = "";
            document.getElementById('rules-container').innerHTML = "";
            
            addRuleRow(); // Add one blank rule by default
            calculateLiveCount();
            UIkit.modal('#modal-audience-builder').show();
        }

        function editAudience(data) {
            document.getElementById('builder-title').innerText = "Edit: " + data.name;
            document.getElementById('form_audience_id').value = data.id;
            document.getElementById('form_audience_name').value = data.name;
            document.getElementById('form_audience_desc').value = data.description;
            document.getElementById('rules-container').innerHTML = "";
            
            try {
                let rules = JSON.parse(data.rules_json);
                if (rules && rules.length > 0) {
                    rules.forEach(rule => addRuleRow(rule));
                } else {
                    addRuleRow();
                }
            } catch(e) {
                addRuleRow();
            }
            
            calculateLiveCount();
            UIkit.modal('#modal-audience-builder').show();
        }

        function addRuleRow(existingData = null) {
            ruleCounter++;
            let rowId = 'rule_row_' + ruleCounter;
            
            let fieldOptions = '<option value="">-- Select Field --</option>';
            for (const [key, config] of Object.entries(fieldConfig)) {
                let selected = (existingData && existingData.field === key) ? 'selected' : '';
                fieldOptions += `<option value="${key}" ${selected}>${config.label}</option>`;
            }

            let html = `
                <div id="${rowId}" class="flex flex-col md:flex-row gap-4 items-center bg-gray-50 dark:bg-[#0f1115] p-4 rounded-xl border border-gray-100 dark:border-gray-800 transition">
                    <div class="w-full md:w-1/3">
                        <select class="input-base rule-field bg-white dark:bg-[#111318]" onchange="handleFieldChange('${rowId}')">
                            ${fieldOptions}
                        </select>
                    </div>
                    
                    <div class="w-full md:w-1/4">
                        <select class="input-base rule-op bg-white dark:bg-[#111318]" onchange="calculateLiveCount()">
                            <option value="=" ${existingData && existingData.operator === '=' ? 'selected' : ''}>Is / Equals</option>
                            <option value="!=" ${existingData && existingData.operator === '!=' ? 'selected' : ''}>Is Not</option>
                            <option value="LIKE" ${existingData && existingData.operator === 'LIKE' ? 'selected' : ''}>Contains</option>
                        </select>
                    </div>
                    
                    <div class="w-full md:w-1/3" id="val_container_${rowId}">
                        <!-- Value input injected dynamically -->
                    </div>
                    
                    <div class="flex-shrink-0 text-right w-full md:w-auto mt-2 md:mt-0">
                        <button type="button" onclick="removeRuleRow('${rowId}')" class="text-red-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-500/10 p-2.5 rounded-lg transition border border-transparent hover:border-red-100 dark:hover:border-red-500/20 flex items-center justify-center">
                            <ion-icon name="trash-outline" class="text-lg"></ion-icon>
                        </button>
                    </div>
                </div>
            `;
            
            document.getElementById('rules-container').insertAdjacentHTML('beforeend', html);
            
            if (existingData) {
                handleFieldChange(rowId, existingData.value);
            }
        }

        function handleFieldChange(rowId, prefillValue = '') {
            let row = document.getElementById(rowId);
            let fieldSelect = row.querySelector('.rule-field');
            let valContainer = document.getElementById('val_container_' + rowId);
            let field = fieldSelect.value;
            
            if (field === '') { valContainer.innerHTML = ''; return; }
            
            let config = fieldConfig[field];
            let inputHtml = '';
            
            if (config.type === 'select_course') {
                inputHtml = `<select class="input-base rule-val bg-white dark:bg-[#111318]" onchange="calculateLiveCount()">
                    <option value="">-- Select Course --</option>`;
                platformCourses.forEach(c => {
                    let sel = (prefillValue == c.id) ? 'selected' : '';
                    inputHtml += `<option value="${c.id}" ${sel}>${c.title}</option>`;
                });
                inputHtml += `</select>`;
            } 
            else if (config.type === 'select_path') {
                inputHtml = `<select class="input-base rule-val bg-white dark:bg-[#111318]" onchange="calculateLiveCount()">
                    <option value="">-- Select Path --</option>`;
                platformPaths.forEach(p => {
                    let sel = (prefillValue == p.id) ? 'selected' : '';
                    inputHtml += `<option value="${p.id}" ${sel}>${p.title}</option>`;
                });
                inputHtml += `</select>`;
            }
            else if (config.type === 'select_yes_no') {
                inputHtml = `<select class="input-base rule-val bg-white dark:bg-[#111318]" onchange="calculateLiveCount()">
                    <option value="yes" ${prefillValue === 'yes' ? 'selected' : ''}>Yes</option>
                    <option value="no" ${prefillValue === 'no' ? 'selected' : ''}>No</option>
                </select>`;
            }
            else if (config.type === 'select_timeframe') {
                inputHtml = `<select class="input-base rule-val bg-white dark:bg-[#111318]" onchange="calculateLiveCount()">
                    <option value="" ${prefillValue === '' ? 'selected' : ''}>-- Select Timeframe --</option>
                    <option value="7" ${prefillValue === '7' ? 'selected' : ''}>7 Days</option>
                    <option value="14" ${prefillValue === '14' ? 'selected' : ''}>14 Days</option>
                    <option value="30" ${prefillValue === '30' ? 'selected' : ''}>30 Days (1 Month)</option>
                    <option value="90" ${prefillValue === '90' ? 'selected' : ''}>90 Days (3 Months)</option>
                    <option value="180" ${prefillValue === '180' ? 'selected' : ''}>180 Days (6 Months)</option>
                    <option value="365" ${prefillValue === '365' ? 'selected' : ''}>365 Days (1 Year)</option>
                </select>`;
            }
            else if (config.type === 'number') {
                inputHtml = `<input type="number" class="input-base rule-val bg-white dark:bg-[#111318]" value="${prefillValue}" placeholder="e.g. 14" onkeyup="debounceCalculate()" onchange="calculateLiveCount()">`;
            }
            else {
                inputHtml = `<input type="text" class="input-base rule-val bg-white dark:bg-[#111318]" value="${prefillValue}" placeholder="Enter text..." onkeyup="debounceCalculate()" onchange="calculateLiveCount()">`;
            }
            
            valContainer.innerHTML = inputHtml;
            calculateLiveCount();
        }

        function removeRuleRow(rowId) {
            document.getElementById(rowId).remove();
            calculateLiveCount();
        }

        function gatherRules() {
            let rules = [];
            let container = document.getElementById('rules-container');
            let rows = container.querySelectorAll('.flex.flex-col'); 
            
            rows.forEach(row => {
                let field = row.querySelector('.rule-field').value;
                let op = row.querySelector('.rule-op').value;
                let valInput = row.querySelector('.rule-val');
                let value = valInput ? valInput.value : '';
                
                if (field !== '' && value !== '') {
                    rules.push({ field: field, operator: op, value: value });
                }
            });
            return JSON.stringify(rules);
        }

        let calcTimeout;
        function debounceCalculate() {
            clearTimeout(calcTimeout);
            calcTimeout = setTimeout(calculateLiveCount, 800); 
        }

        // Upgraded Safe HTTP Fetch
        function calculateLiveCount() {
            let jsonRules = gatherRules();
            let countDisplay = document.getElementById('live-match-count');
            countDisplay.innerHTML = '<ion-icon name="sync" class="animate-spin text-gray-400"></ion-icon>';

            let formData = new FormData();
            formData.append('rules_json', jsonRules);

            const baseUrl = window.location.href.split('?')[0]; 
            const targetUrl = baseUrl + '?ajax_count_segment=1';
            
            fetch(targetUrl, {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                countDisplay.innerText = data.count;
            })
            .catch(err => {
                console.error("Count Error:", err);
                countDisplay.innerText = "Error";
            });
        }

        // Upgraded Safe Save
        function saveAudience() {
            const form = document.getElementById('audienceBuilderForm');
            const nameInput = document.getElementById('form_audience_name');
            
            if (!form.reportValidity()) {
                nameInput.classList.add('border-red-500', 'bg-red-50', 'dark:bg-red-500/10');
                setTimeout(() => nameInput.classList.remove('border-red-500', 'bg-red-50', 'dark:bg-red-500/10'), 3000);
                return;
            }

            document.getElementById('form_rules_json').value = gatherRules();
            form.submit();
        }
    </script>
</body>
</html>