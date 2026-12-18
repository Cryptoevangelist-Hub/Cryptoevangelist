<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// 1. SECURITY: Admin Only
if ($_SESSION['role'] !== 'Admin') {
    die("Unauthorized access.");
}

$message = "";

$message = "";

// 2. HANDLE SAVE WORKFLOW (Phase 9 Part 2)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_workflow'])) {
    $name = $conn->real_escape_string($_POST['name']);
    $trigger_type = $conn->real_escape_string($_POST['trigger_type']);
    $trigger_target_id = intval($_POST['trigger_target_id']);
    $is_active = 1; // Default to active when clicking "Save & Activate"
    $wid = intval($_POST['workflow_id'] ?? 0);

    // Save Workflow Master Record
    if ($wid > 0) {
        $conn->query("UPDATE workflows SET name='$name', trigger_type='$trigger_type', trigger_target_id=$trigger_target_id, is_active=$is_active WHERE id=$wid");
    } else {
        $conn->query("INSERT INTO workflows (name, trigger_type, trigger_target_id, is_active) VALUES ('$name', '$trigger_type', $trigger_target_id, $is_active)");
        $wid = $conn->insert_id;
    }

    // Clear old steps and rebuild them flawlessly
    $conn->query("DELETE FROM workflow_steps WHERE workflow_id = $wid");

    $steps = json_decode($_POST['steps_json'], true);
    if (is_array($steps)) {
        foreach ($steps as $index => $step) {
            $order = $index + 1;
            $delay_val = intval($step['delay_value']);
            $delay_unit = $conn->real_escape_string($step['delay_unit']);
            $action_type = $conn->real_escape_string($step['action_type']);
            $template_id = intval($step['template_id']);

            $conn->query("INSERT INTO workflow_steps (workflow_id, step_order, delay_value, delay_unit, action_type, template_id) VALUES ($wid, $order, $delay_val, '$delay_unit', '$action_type', $template_id)");
        }
    }
    $message = "<div class='bg-green-100 border border-green-200 text-green-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='checkmark-circle' class='text-xl'></ion-icon> Workflow saved and activated successfully!</div>";
}

// 3. HANDLE DELETE WORKFLOW
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    $conn->query("DELETE FROM workflows WHERE id = $del_id");
    // Note: Because of our ON DELETE CASCADE database rule, deleting the workflow automatically deletes all its steps and user states!
    $message = "<div class='bg-red-100 border border-red-200 text-red-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='trash-outline' class='text-xl'></ion-icon> Workflow deleted permanently.</div>";
}

// 4. TOGGLE WORKFLOW STATUS
if (isset($_GET['toggle_id'])) {
    $t_id = intval($_GET['toggle_id']);
    $conn->query("UPDATE workflows SET is_active = NOT is_active WHERE id = $t_id");
    header("Location: manage-workflows.php");
    exit;
}

// 5. FETCH DATA
// Fetch Workflows
$workflows_sql = "
    SELECT w.*, 
    (SELECT COUNT(*) FROM workflow_steps WHERE workflow_id = w.id) as step_count,
    (SELECT COUNT(*) FROM user_workflow_states WHERE workflow_id = w.id AND status = 'active') as active_users
    FROM workflows w 
    ORDER BY w.created_at DESC";
$workflows = $conn->query($workflows_sql);

// Pre-fetch Data for the JS Builder
$courses_res = $conn->query("SELECT id, title FROM courses WHERE status = 'Active' ORDER BY title ASC");
$courses_array = [];
while($c = $courses_res->fetch_assoc()) { $courses_array[] = $c; }

$templates_res = $conn->query("SELECT id, name, channel, type FROM email_templates ORDER BY name ASC");
$templates_array = [];
while($t = $templates_res->fetch_assoc()) { $templates_array[] = $t; }

// Trigger Labels Mapper
$trigger_labels = [
    'user_registered' => 'Student Registers',
    'course_started' => 'Course Started',
    'course_completed' => 'Course Completed',
    'course_not_started' => 'Enrolled, Not Started',
    'inactivity' => 'Platform Inactivity'
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Workflow Builder - Admin Panel</title>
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
        
        /* Custom Scrollbar for Builder */
        .builder-scroll { scrollbar-width: thin; scrollbar-color: #cbd5e1 transparent; }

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
                            <ion-icon name="git-network" class="text-blue-600"></ion-icon> Automations & Workflows
                        </h2>
                        <p class="text-sm text-gray-500 mt-1">Build multi-step lifecycle sequences to engage students.</p>
                    </div>
                    <button onclick="openBuilderModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition flex items-center gap-2">
                        <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> Create Workflow
                    </button>
                </div>

                <?php echo $message; ?>

                <!-- WORKFLOW LIBRARY GRID -->
                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <?php if($workflows && $workflows->num_rows > 0): ?>
                        <?php while($w = $workflows->fetch_assoc()): 
                            // Fetch steps for JavaScript Edit Mode
                            $w_id = $w['id'];
                            $steps_res = $conn->query("SELECT * FROM workflow_steps WHERE workflow_id = $w_id ORDER BY step_order ASC");
                            $w['steps'] = [];
                            if ($steps_res) { while($st = $steps_res->fetch_assoc()) { $w['steps'][] = $st; } }
                            
                            $is_active = $w['is_active'] == 1;
                            $status_bg = $is_active ? 'bg-green-100 text-green-700 dark:bg-green-500/20 dark:text-green-400' : 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400';
                            $status_text = $is_active ? 'Active' : 'Draft';
                            $trig_lbl = $trigger_labels[$w['trigger_type']] ?? $w['trigger_type'];
                        ?>
                        <div class="panel-card p-6 flex flex-col relative <?php echo !$is_active ? 'opacity-80 grayscale-[20%]' : ''; ?>">
                            
                            <div class="flex justify-between items-start mb-4">
                                <div class="w-12 h-12 rounded-xl flex items-center justify-center text-2xl shrink-0 <?php echo $is_active ? 'bg-blue-50 text-blue-600 dark:bg-blue-900/20 dark:text-blue-400' : 'bg-gray-50 text-gray-400 dark:bg-gray-800'; ?>">
                                    <ion-icon name="git-merge"></ion-icon>
                                </div>
                                <a href="?toggle_id=<?php echo $w['id']; ?>" class="text-[10px] font-black uppercase tracking-widest px-2.5 py-1 rounded-md <?php echo $status_bg; ?> hover:opacity-80 transition" title="Toggle Status">
                                    <?php echo $status_text; ?>
                                </a>
                            </div>

                            <h3 class="text-lg font-bold text-gray-900 mb-1 leading-tight line-clamp-1"><?php echo htmlspecialchars($w['name']); ?></h3>
                            <p class="text-xs font-bold text-blue-600 dark:text-blue-400 mb-4 flex items-center gap-1">
                                <ion-icon name="flash"></ion-icon> <?php echo $trig_lbl; ?>
                            </p>
                            
                            <!-- Stats -->
                            <div class="flex flex-wrap gap-2 mb-6">
                                <span class="bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400 text-[10px] px-2 py-1 rounded uppercase font-bold tracking-wider">
                                    <?php echo $w['step_count']; ?> Steps
                                </span>
                                <?php if($is_active): ?>
                                <span class="bg-indigo-50 text-indigo-600 dark:bg-indigo-500/10 dark:text-indigo-400 text-[10px] px-2 py-1 rounded uppercase font-bold tracking-wider">
                                    <?php echo number_format($w['active_users']); ?> Active Users
                                </span>
                                <?php endif; ?>
                            </div>

                            <!-- Actions -->
                            <div class="mt-auto flex gap-3 pt-4 border-t border-gray-100 dark:border-gray-800">
                                <button onclick="editWorkflow(<?php echo htmlspecialchars(json_encode($w)); ?>)" class="flex-1 bg-gray-50 hover:bg-blue-50 text-gray-700 hover:text-blue-700 dark:bg-gray-800 dark:hover:bg-blue-900/30 dark:text-gray-300 dark:hover:text-blue-400 py-2 rounded-lg text-xs font-bold transition border border-gray-200 dark:border-gray-700 flex items-center justify-center gap-1">
                                    <ion-icon name="create-outline"></ion-icon> Edit Sequence
                                </button>
                                <a href="?delete_id=<?php echo $w['id']; ?>" onclick="return confirm('Are you sure you want to delete this workflow? All active students in it will be stopped.')" class="w-10 h-10 flex items-center justify-center bg-red-50 text-red-500 hover:bg-red-500 hover:text-white dark:bg-red-500/10 dark:hover:bg-red-500 rounded-lg transition border border-red-100 dark:border-red-500/20">
                                    <ion-icon name="trash-outline" class="text-lg"></ion-icon>
                                </a>
                            </div>

                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-full panel-card p-16 text-center border-2 border-dashed border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-[#111318]/50">
                            <div class="w-20 h-20 bg-blue-50 dark:bg-blue-900/20 rounded-full flex items-center justify-center text-4xl text-blue-500 mx-auto mb-4">
                                <ion-icon name="hardware-chip-outline"></ion-icon>
                            </div>
                            <h3 class="text-xl font-black text-gray-900 mb-2">No Workflows Built</h3>
                            <p class="text-sm text-gray-500 mb-6 max-w-md mx-auto">Create multi-step sequences to automatically engage students throughout their lifecycle.</p>
                            <button onclick="openBuilderModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg hover:bg-blue-700 transition inline-flex items-center gap-2">
                                <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> Build First Workflow
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>

    <!-- FULL SCREEN WORKFLOW BUILDER MODAL -->
    <div id="modal-workflow-builder" class="uk-modal-full" uk-modal>
        <form id="workflowForm" method="POST" class="uk-modal-dialog h-full flex flex-col m-0 p-0">
            <!-- Hidden inputs for backend processing -->
            <input type="hidden" name="workflow_id" id="form_workflow_id" value="0">
            <input type="hidden" name="trigger_type" id="form_trigger_type" value="">
            <input type="hidden" name="trigger_target_id" id="form_trigger_target_id" value="0">
            <input type="hidden" name="steps_json" id="form_steps_json" value="">
            <input type="hidden" name="save_workflow" value="1">
            
            <!-- Modal Header -->
            <div class="bg-white dark:bg-[#0f1115] border-b border-gray-200 dark:border-gray-800 p-4 shadow-sm z-20 flex items-center justify-between">
                <div class="flex items-center gap-4 pl-4 w-1/3">
                    <button class="uk-modal-close bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white w-10 h-10 rounded-full flex items-center justify-center transition" type="button"><ion-icon name="close" class="text-xl"></ion-icon></button>
                    <input type="text" name="name" id="builder_name" class="input-base border-transparent hover:border-gray-200 focus:border-blue-500 bg-transparent text-lg font-black text-gray-900 dark:text-white w-full" placeholder="Name your workflow..." required>
                </div>
                
                <div class="flex items-center gap-4 pr-4">
                    <button type="button" onclick="saveWorkflow()" class="bg-blue-600 text-white px-8 py-2.5 rounded-xl font-black text-sm shadow-lg hover:bg-blue-700 transition flex items-center gap-2">
                        <ion-icon name="save-outline" class="text-lg"></ion-icon> Save & Activate
                    </button>
                </div>
            </div>
            
            <!-- Builder Workspace (Split Layout) -->
            <div class="flex-1 flex overflow-hidden">
                
                <!-- LEFT COLUMN: The Trigger Settings -->
                <div class="w-1/3 bg-gray-50 dark:bg-[#0f1115] border-r border-gray-200 dark:border-gray-800 p-8 builder-scroll overflow-y-auto z-10 shadow-[4px_0_15px_-3px_rgba(0,0,0,0.05)]">
                    <h3 class="text-lg font-black text-gray-900 dark:text-white mb-2 flex items-center gap-2">
                        <ion-icon name="flash" class="text-yellow-500"></ion-icon> Enrollment Trigger
                    </h3>
                    <p class="text-xs text-gray-500 mb-8">When should a student be added to this sequence?</p>
                    
                    <div class="space-y-6">
                        <div>
                            <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-2">Trigger Event</label>
                            <select id="builder_trigger" class="input-base bg-white dark:bg-[#111318]" onchange="toggleTriggerTarget()">
                                <option value="user_registered">Student Registers (Welcome Sequence)</option>
                                <option value="course_started">Course Started (Reminders)</option>
                                <option value="course_not_started">Enrolled but Not Started (Activation)</option>
                                <option value="course_completed">Course Completed (Upsell/Cert)</option>
                                <option value="inactivity">Platform Inactivity (Win-back)</option>
                            </select>
                        </div>

                        <!-- Target ID (Only shows if a specific course is needed) -->
                        <div id="trigger_target_box" style="display: none;">
                            <label class="text-[10px] font-black uppercase text-gray-400 tracking-widest block mb-2">Which Course? <span class="text-red-500">*</span></label>
                            <select id="builder_target_id" class="input-base bg-white dark:bg-[#111318] transition-colors duration-200">
                                <option value="0">-- Select Specific Course --</option>
                                <?php foreach($courses_array as $c): ?>
                                    <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['title']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- RIGHT COLUMN: The Sequence Timeline (Part 2 Placeholder) -->
                <div class="w-2/3 bg-[#f8fafc] dark:bg-[#0b0f1a] p-10 builder-scroll overflow-y-auto flex flex-col items-center">
                    
                    <div class="w-full max-w-2xl relative">
                        <!-- Connecting Line -->
                        <div class="absolute left-1/2 top-0 bottom-0 w-1 bg-gray-200 dark:bg-gray-800 -translate-x-1/2 z-0"></div>

                        <!-- Sequence Start Node -->
                        <div class="relative z-10 flex flex-col items-center mb-8">
                            <div class="w-12 h-12 bg-white dark:bg-[#111318] border-4 border-gray-200 dark:border-gray-800 rounded-full flex items-center justify-center text-xl shadow-sm text-gray-400">
                                <ion-icon name="play"></ion-icon>
                            </div>
                            <span class="bg-gray-800 text-white text-[10px] font-bold px-3 py-1 rounded-full mt-2 tracking-widest uppercase">Sequence Starts</span>
                        </div>

                        <!-- The Container where JS will inject Steps in Part 2 -->
                        <div id="sequence-container" class="space-y-6 relative z-10 w-full">
                            <!-- Visual Steps load here -->
                            <div class="text-center py-20 text-gray-400 italic bg-white dark:bg-[#111318] rounded-2xl border border-gray-200 dark:border-gray-800 shadow-sm relative z-10">
                                Visual Timeline Engine loading in Part 2...
                            </div>
                        </div>

                        <!-- Add Action Button -->
                        <div class="relative z-10 flex justify-center mt-8">
                            <button type="button" onclick="addStep()" class="bg-white dark:bg-[#111318] text-blue-600 dark:text-blue-400 border border-gray-200 dark:border-gray-800 shadow-lg px-6 py-3 rounded-full font-bold text-sm flex items-center gap-2 hover:bg-gray-50 dark:hover:bg-gray-800 transition transform hover:scale-105">
                                <ion-icon name="add-circle" class="text-xl"></ion-icon> Add Action Step
                            </button>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- Data passing for JS -->
    <script>
        const platformTemplates = <?php echo json_encode($templates_array); ?>;
        let sequenceSteps = [];

        function openBuilderModal() {
            document.getElementById('form_workflow_id').value = "0";
            document.getElementById('builder_name').value = "";
            document.getElementById('builder_trigger').value = "user_registered";
            document.getElementById('builder_target_id').value = "0";
            
            sequenceSteps = [];
            addStep(); // Start with one default step
            
            toggleTriggerTarget();
            UIkit.modal('#modal-workflow-builder').show();
        }

        function editWorkflow(data) {
            document.getElementById('form_workflow_id').value = data.id;
            document.getElementById('builder_name').value = data.name;
            document.getElementById('builder_trigger').value = data.trigger_type;
            document.getElementById('builder_target_id').value = data.trigger_target_id;
            
            sequenceSteps = [];
            if (data.steps && data.steps.length > 0) {
                // Map DB steps into our JS array
                data.steps.forEach(st => {
                    sequenceSteps.push({
                        delay_value: st.delay_value,
                        delay_unit: st.delay_unit,
                        action_type: st.action_type,
                        template_id: st.template_id
                    });
                });
            } else {
                addStep();
            }
            
            renderSteps();
            toggleTriggerTarget();
            UIkit.modal('#modal-workflow-builder').show();
        }

        function toggleTriggerTarget() {
            const trigger = document.getElementById('builder_trigger').value;
            const targetBox = document.getElementById('trigger_target_box');
            if(trigger.includes('course_')) {
                targetBox.style.display = 'block';
            } else {
                targetBox.style.display = 'none';
            }
        }

        function addStep() {
            sequenceSteps.push({
                delay_value: 1,
                delay_unit: 'days',
                action_type: 'email',
                template_id: ''
            });
            renderSteps();
        }

        function removeStep(index) {
            sequenceSteps.splice(index, 1);
            renderSteps();
        }

        function updateStep(index, field, value) {
            sequenceSteps[index][field] = value;
            // If changing channel, reset the template so we don't accidentally send HTML to WhatsApp
            if (field === 'action_type') {
                sequenceSteps[index].template_id = '';
                renderSteps(); // Re-render to update the template dropdown options
            }
        }

        function renderSteps() {
            const container = document.getElementById('sequence-container');
            container.innerHTML = '';

            if (sequenceSteps.length === 0) {
                container.innerHTML = `
                    <div class="text-center py-10 text-gray-400 italic bg-white dark:bg-[#111318] rounded-2xl border border-dashed border-gray-200 dark:border-gray-800 shadow-sm relative z-10 w-full max-w-xl mx-auto">
                        No actions in this sequence. Click "Add Action Step" below.
                    </div>`;
                return;
            }

            sequenceSteps.forEach((step, index) => {
                // Filter templates based on selected channel (email or whatsapp)
                let templateOptions = '<option value="">-- Select Template --</option>';
                platformTemplates.forEach(t => {
                    if (t.channel === step.action_type) {
                        let isSelected = (step.template_id == t.id) ? 'selected' : '';
                        templateOptions += `<option value="${t.id}" ${isSelected}>${t.name} (${t.type})</option>`;
                    }
                });

                // Icon logic
                let channelIcon = step.action_type === 'whatsapp' ? '<ion-icon name="logo-whatsapp" class="text-green-500 text-xl"></ion-icon>' : '<ion-icon name="mail" class="text-blue-500 text-xl"></ion-icon>';

                let stepHTML = `
                    <div class="relative z-10 w-full max-w-2xl mx-auto bg-white dark:bg-[#111318] border border-gray-200 dark:border-gray-800 rounded-2xl p-6 shadow-lg shadow-gray-200/50 dark:shadow-none transition-transform hover:-translate-y-1 mb-8">
                        
                        <!-- Step Counter Badge -->
                        <div class="absolute -left-4 -top-4 w-8 h-8 bg-blue-600 text-white rounded-full flex items-center justify-center font-black border-4 border-[#f8fafc] dark:border-[#0b0f1a] z-20">
                            ${index + 1}
                        </div>

                        <!-- Delete Button -->
                        <button type="button" onclick="removeStep(${index})" class="absolute right-4 top-4 text-gray-400 hover:text-red-500 hover:bg-red-50 dark:hover:bg-red-500/10 p-2 rounded-full transition">
                            <ion-icon name="trash-outline" class="text-lg"></ion-icon>
                        </button>

                        <!-- 1. TIME DELAY LOGIC -->
                        <div class="flex items-center gap-3 border-b border-gray-100 dark:border-gray-800 pb-5 mb-5">
                            <ion-icon name="time-outline" class="text-gray-400 text-xl"></ion-icon>
                            <span class="text-xs font-bold text-gray-600 dark:text-gray-400 uppercase tracking-widest shrink-0">Wait For</span>
                            <input type="number" min="0" value="${step.delay_value}" onchange="updateStep(${index}, 'delay_value', this.value)" class="input-base w-24 py-1.5 text-center font-bold">
                            <select onchange="updateStep(${index}, 'delay_unit', this.value)" class="input-base w-32 py-1.5 font-bold cursor-pointer">
                                <option value="minutes" ${step.delay_unit === 'minutes' ? 'selected' : ''}>Minutes</option>
                                <option value="hours" ${step.delay_unit === 'hours' ? 'selected' : ''}>Hours</option>
                                <option value="days" ${step.delay_unit === 'days' ? 'selected' : ''}>Days</option>
                            </select>
                        </div>

                        <!-- 2. ACTION LOGIC -->
                        <div class="flex flex-col sm:flex-row items-start sm:items-center gap-4">
                            <div class="w-10 h-10 bg-gray-50 dark:bg-gray-800 rounded-xl flex items-center justify-center shrink-0 border border-gray-100 dark:border-gray-700">
                                ${channelIcon}
                            </div>
                            
                            <div class="flex-1 w-full grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label class="text-[9px] font-black text-gray-400 uppercase tracking-widest block mb-1">Action Type</label>
                                    <select onchange="updateStep(${index}, 'action_type', this.value)" class="input-base py-2 cursor-pointer bg-gray-50">
                                        <option value="email" ${step.action_type === 'email' ? 'selected' : ''}>Send Email</option>
                                        <option value="whatsapp" ${step.action_type === 'whatsapp' ? 'selected' : ''}>Send WhatsApp</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="text-[9px] font-black text-gray-400 uppercase tracking-widest block mb-1">Select Template</label>
                                    <select onchange="updateStep(${index}, 'template_id', this.value)" class="input-base py-2 cursor-pointer bg-gray-50">
                                        ${templateOptions}
                                    </select>
                                </div>
                            </div>
                        </div>

                    </div>
                `;
                container.innerHTML += stepHTML;
            });
        }

        function saveWorkflow() {
            // Basic Validation
            const form = document.getElementById('workflowForm');
            const nameInput = document.getElementById('builder_name');
            
            if (!form.reportValidity()) {
                nameInput.classList.add('border-red-500', 'bg-red-50', 'dark:bg-red-500/10');
                setTimeout(() => nameInput.classList.remove('border-red-500', 'bg-red-50', 'dark:bg-red-500/10'), 3000);
                return;
            }
            const triggerVal = document.getElementById('builder_trigger').value;
            const targetVal = document.getElementById('builder_target_id').value;

            // If it's a course trigger, but they left it on ID 0, block the save!
            if (triggerVal.includes('course_') && (targetVal === '0' || targetVal === '')) {
                UIkit.notification({message: 'Please select a specific course for this trigger.', status: 'danger'});
                const targetEl = document.getElementById('builder_target_id');
                targetEl.classList.add('border-red-500', 'bg-red-50', 'dark:bg-red-500/10');
                setTimeout(() => targetEl.classList.remove('border-red-500', 'bg-red-50', 'dark:bg-red-500/10'), 3000);
                return;
            }
            // -----------------------------------

            // Check if all templates are selected
            let isValid = true;
            sequenceSteps.forEach(st => {
                if(st.template_id === '' || st.template_id == 0) isValid = false;
            });

            if(!isValid) {
                alert("⚠️ Cannot Save:\nPlease select an Email or WhatsApp template for every action step in your sequence before saving.");
                return;
            }

            // 3. Inject the data into hidden fields
            document.getElementById('form_trigger_type').value = document.getElementById('builder_trigger').value;
            document.getElementById('form_trigger_target_id').value = document.getElementById('builder_target_id').value;
            document.getElementById('form_steps_json').value = JSON.stringify(sequenceSteps);

            // 4. Submit the form
            form.submit();
        }
    </script>

    <?php include 'includes/footer.php'; ?>
    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>