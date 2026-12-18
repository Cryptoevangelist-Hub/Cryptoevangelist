<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// 1. SECURITY: Admin Only
if ($_SESSION['role'] !== 'Admin') {
    die("Unauthorized access.");
}

$message = "";

// 2. HANDLE SAVE (CREATE / UPDATE)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_automation'])) {
    $title = $conn->real_escape_string($_POST['title']);
    $trigger_event = $conn->real_escape_string($_POST['trigger_event']);
    $delay_days = intval($_POST['delay_days']);
    $template_id = intval($_POST['template_id']);
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    $auto_id = intval($_POST['auto_id'] ?? 0);

    if ($auto_id > 0) {
        $sql = "UPDATE email_automations SET title='$title', trigger_event='$trigger_event', delay_days=$delay_days, template_id=$template_id, is_active=$is_active WHERE id=$auto_id";
    } else {
        $sql = "INSERT INTO email_automations (title, trigger_event, delay_days, template_id, is_active) VALUES ('$title', '$trigger_event', $delay_days, $template_id, $is_active)";
    }
    
    if ($conn->query($sql)) {
        $message = "<div class='bg-green-100 border border-green-200 text-green-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'>
                        <ion-icon name='checkmark-circle' class='text-xl'></ion-icon> Automation rule saved successfully!
                    </div>";
    }
}

// 3. HANDLE DELETE
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    $conn->query("DELETE FROM email_automations WHERE id = $del_id");
    // Also clean up logs associated with this automation so they don't get orphaned
    $conn->query("DELETE FROM email_logs WHERE automation_id = $del_id");
    $message = "<div class='bg-red-100 border border-red-200 text-red-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'>
                    <ion-icon name='trash-outline' class='text-xl'></ion-icon> Automation rule deleted.
                </div>";
}

// 4. TOGGLE STATUS
if (isset($_GET['toggle_id'])) {
    $t_id = intval($_GET['toggle_id']);
    $conn->query("UPDATE email_automations SET is_active = NOT is_active WHERE id = $t_id");
    header("Location: manage-automations.php");
    exit;
}

// 5. FETCH DATA
$templates = $conn->query("SELECT id, name FROM email_templates WHERE type = 'Automation' OR type = 'Marketing'");
$automations = $conn->query("
    SELECT a.*, t.name as template_name 
    FROM email_automations a 
    LEFT JOIN email_templates t ON a.template_id = t.id 
    ORDER BY a.id DESC
");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Automation Manager - Admin</title>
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
        .panel-card:hover { border-color: #e2e8f0; box-shadow: 0 10px 15px -3px rgba(0,0,0,0.04); transform: translateY(-3px); }
        .input-base { width: 100%; border-radius: 0.75rem; border: 1px solid #e5e7eb; padding: 0.75rem 1rem; font-size: 0.875rem; outline: none; transition: 0.2s; background: #f8fafc; }
        .input-base:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1); background: #ffffff; }

        /* Night Mode Support */
        html.night-mode body, html.night-mode .main_content { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .panel-card { background-color: #111318 !important; border-color: #1f2937 !important; box-shadow: none; }
        html.night-mode .panel-card:hover { border-color: #374151 !important; }
        html.night-mode .input-base, html.night-mode select { background-color: #0f1115 !important; border-color: #374151 !important; color: #fff !important; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-800 { color: #d1d5db !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .bg-gray-50 { background-color: #1a222c !important; }
        html.night-mode .border-gray-100 { border-color: #1f2937 !important; }
        
        /* Modal Night Mode */
        html.night-mode .uk-modal-dialog { background-color: #111318 !important; }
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
                
                <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-8 gap-4">
                    <div>
                        <h2 class="text-2xl md:text-3xl font-black text-gray-900 tracking-tight">Email Automations</h2>
                        <p class="text-sm text-gray-500 mt-1">Configure automated email rules triggered by student activity.</p>
                    </div>
                    <button onclick="openModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition flex items-center gap-2">
                        <ion-icon name="flash" class="text-xl"></ion-icon> Create Automation
                    </button>
                </div>

                <?php echo $message; ?>

                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <?php if($automations && $automations->num_rows > 0): ?>
                        <?php while($a = $automations->fetch_assoc()): 
                            $is_active = $a['is_active'] == 1;
                            $status_color = $is_active ? 'bg-green-100 text-green-700 dark:bg-green-500/20 dark:text-green-400' : 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400';
                            $status_text = $is_active ? 'Running' : 'Paused';
                            
                            // Map Trigger to nice text
                            $triggers = [
                                'signup_no_course' => 'Signed up, no enrollments',
                                'course_reminder' => 'Enrolled, not completed',
                                'course_abandoned' => 'Enrolled, inactive',
                                'inactivity' => 'Platform inactivity'
                            ];
                            $trigger_text = $triggers[$a['trigger_event']] ?? $a['trigger_event'];
                        ?>
                        <div class="panel-card p-6 flex flex-col relative <?php echo !$is_active ? 'opacity-75 grayscale-[20%]' : ''; ?>">
                            
                            <div class="flex justify-between items-start mb-4">
                                <div class="w-12 h-12 rounded-xl flex items-center justify-center text-2xl shrink-0 <?php echo $is_active ? 'bg-blue-50 text-blue-600 dark:bg-blue-900/20 dark:text-blue-400' : 'bg-gray-50 text-gray-400 dark:bg-gray-800'; ?>">
                                    <ion-icon name="paper-plane"></ion-icon>
                                </div>
                                <a href="?toggle_id=<?php echo $a['id']; ?>" class="text-[10px] font-black uppercase tracking-widest px-2.5 py-1 rounded-md <?php echo $status_color; ?> hover:opacity-80 transition" title="Click to toggle status">
                                    <?php echo $status_text; ?>
                                </a>
                            </div>

                            <h3 class="text-lg font-bold text-gray-900 mb-1 leading-tight line-clamp-1"><?php echo htmlspecialchars($a['title']); ?></h3>
                            
                            <div class="mt-4 space-y-3 flex-1 border-t border-gray-100 dark:border-gray-800 pt-4">
                                <div class="flex justify-between text-xs border-b border-gray-50 dark:border-gray-800/50 pb-2">
                                    <span class="text-gray-500 font-medium">Trigger Event:</span>
                                    <span class="font-bold text-gray-900 dark:text-gray-300 text-right w-1/2 line-clamp-1"><?php echo $trigger_text; ?></span>
                                </div>
                                <div class="flex justify-between text-xs border-b border-gray-50 dark:border-gray-800/50 pb-2">
                                    <span class="text-gray-500 font-medium">Time Delay:</span>
                                    <span class="font-bold text-gray-900 dark:text-gray-300"><?php echo $a['delay_days']; ?> Days</span>
                                </div>
                                <div class="flex justify-between text-xs pb-1">
                                    <span class="text-gray-500 font-medium">Email Template:</span>
                                    <span class="font-bold text-blue-600 dark:text-blue-400 text-right w-1/2 line-clamp-1 truncate" title="<?php echo htmlspecialchars($a['template_name']); ?>"><?php echo htmlspecialchars($a['template_name']); ?></span>
                                </div>
                            </div>
                            
                            <div class="mt-5 flex gap-3 pt-4 border-t border-gray-100 dark:border-gray-800">
                                <button onclick="editAutomation(<?php echo htmlspecialchars(json_encode($a)); ?>)" class="flex-1 bg-gray-50 hover:bg-blue-50 text-gray-700 hover:text-blue-700 dark:bg-gray-800 dark:hover:bg-blue-900/30 dark:text-gray-300 dark:hover:text-blue-400 py-2 rounded-lg text-xs font-bold transition border border-gray-200 dark:border-gray-700 flex items-center justify-center gap-1">
                                    <ion-icon name="create-outline"></ion-icon> Edit Rule
                                </button>
                                <a href="?delete_id=<?php echo $a['id']; ?>" onclick="return confirm('Delete this automation rule?')" class="w-10 h-10 flex items-center justify-center bg-red-50 text-red-500 hover:bg-red-500 hover:text-white dark:bg-red-500/10 dark:hover:bg-red-500 rounded-lg transition border border-red-100 dark:border-red-500/20">
                                    <ion-icon name="trash-outline" class="text-lg"></ion-icon>
                                </a>
                            </div>

                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-full panel-card p-16 text-center border-2 border-dashed border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-[#111318]/50">
                            <div class="w-20 h-20 bg-blue-50 dark:bg-blue-900/20 rounded-full flex items-center justify-center text-4xl text-blue-500 mx-auto mb-4">
                                <ion-icon name="flash-outline"></ion-icon>
                            </div>
                            <h3 class="text-xl font-black text-gray-900 mb-2">No Automations Running</h3>
                            <p class="text-sm text-gray-500 mb-6 max-w-md mx-auto">Set up automated sequences to engage your students and bring inactive users back to the platform.</p>
                            <button onclick="openModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg hover:bg-blue-700 transition inline-flex items-center gap-2">
                                Create First Rule
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- CRON JOB INSTRUCTION PANEL -->
                <div class="mt-12 bg-blue-50 dark:bg-blue-900/10 border border-blue-200 dark:border-blue-900/30 rounded-2xl p-6 md:p-8 flex flex-col md:flex-row items-center gap-6 shadow-sm">
                    <div class="w-16 h-16 bg-blue-600 text-white rounded-2xl flex items-center justify-center text-3xl flex-shrink-0 shadow-lg">
                        <ion-icon name="server"></ion-icon>
                    </div>
                    <div class="flex-1">
                        <h3 class="text-lg font-black text-blue-900 dark:text-blue-400 mb-2">Server Cron Job Required</h3>
                        <p class="text-sm text-blue-700 dark:text-blue-300 leading-relaxed mb-4">
                            For these automations to fire accurately, your server must hit the automation engine daily. Add this exact command to your cPanel/Server Cron Jobs to run once every day:
                        </p>
                        <code class="block bg-gray-900 text-green-400 p-3 rounded-lg text-xs font-mono select-all overflow-x-auto">
                            wget -q -O - "https://yourwebsite.com/admin/automation_engine.php?key=CE_AUTOMATION_2026_SECURE" >/dev/null 2>&1
                        </code>
                    </div>
                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <?php include 'includes/footer.php'; ?>

    <!-- AUTOMATION MODAL -->
    <div id="modal-automation" uk-modal>
        <div class="uk-modal-dialog rounded-2xl shadow-2xl overflow-hidden bg-white dark:bg-[#111318]">
            <button class="uk-modal-close-default p-2 bg-gray-100 dark:bg-gray-800 text-gray-500 hover:text-gray-900 dark:hover:text-white rounded-full m-3 transition" type="button" uk-close></button>
            
            <div class="p-8">
                <h2 class="text-2xl font-black text-gray-900 dark:text-white mb-6 flex items-center gap-2">
                    <ion-icon name="flash" class="text-blue-600"></ion-icon> <span id="modal-title">Create Rule</span>
                </h2>

                <form method="POST" class="space-y-5">
                    <input type="hidden" name="auto_id" id="form_id" value="0">
                    
                    <div>
                        <label class="text-[10px] font-black text-gray-400 uppercase tracking-widest block mb-1">Internal Name</label>
                        <input type="text" name="title" id="form_title" class="input-base" placeholder="e.g. 7-Day Inactive Win-back" required>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="text-[10px] font-black text-gray-400 uppercase tracking-widest block mb-1">Trigger Event</label>
                            <select name="trigger_event" id="form_trigger" class="input-base cursor-pointer" required>
                                <option value="signup_no_course">Signed up, no enrollments</option>
                                <option value="course_reminder">Enrolled, not completed</option>
                                <option value="course_abandoned">Enrolled, inactive (abandoned)</option>
                                <option value="inactivity">Platform Inactivity</option>
                            </select>
                        </div>
                        <div>
                            <label class="text-[10px] font-black text-gray-400 uppercase tracking-widest block mb-1">Time Delay (Days)</label>
                            <input type="number" name="delay_days" id="form_delay" class="input-base" min="0" placeholder="e.g. 7" required>
                        </div>
                    </div>

                    <div>
                        <label class="text-[10px] font-black text-gray-400 uppercase tracking-widest block mb-1">Action: Send Template</label>
                        <select name="template_id" id="form_template" class="input-base cursor-pointer" required>
                            <option value="">Select an Email Template...</option>
                            <?php 
                            $templates->data_seek(0);
                            while($t = $templates->fetch_assoc()): ?>
                                <option value="<?php echo $t['id']; ?>"><?php echo htmlspecialchars($t['name']); ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>

                    <div class="pt-4 border-t border-gray-100 dark:border-gray-800 flex items-center justify-between">
                        <label class="flex items-center gap-2 cursor-pointer group">
                            <input type="checkbox" name="is_active" id="form_active" value="1" checked class="w-5 h-5 rounded border-gray-300 text-blue-600 focus:ring-blue-500 cursor-pointer">
                            <span class="text-sm font-bold text-gray-700 dark:text-gray-300 group-hover:text-blue-600 transition">Enable Automation</span>
                        </label>
                        
                        <button type="submit" name="save_automation" class="bg-blue-600 text-white px-8 py-3 rounded-xl font-black text-sm shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition">
                            Save Rule
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function openModal() {
            document.getElementById('modal-title').innerText = "Create Rule";
            document.getElementById('form_id').value = "0";
            document.getElementById('form_title').value = "";
            document.getElementById('form_trigger').value = "signup_no_course";
            document.getElementById('form_delay').value = "";
            document.getElementById('form_template').value = "";
            document.getElementById('form_active').checked = true;
            UIkit.modal('#modal-automation').show();
        }

        function editAutomation(data) {
            document.getElementById('modal-title').innerText = "Edit Rule";
            document.getElementById('form_id').value = data.id;
            document.getElementById('form_title').value = data.title;
            document.getElementById('form_trigger').value = data.trigger_event;
            document.getElementById('form_delay').value = data.delay_days;
            document.getElementById('form_template').value = data.template_id;
            document.getElementById('form_active').checked = (data.is_active == 1);
            UIkit.modal('#modal-automation').show();
        }
    </script>

    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>