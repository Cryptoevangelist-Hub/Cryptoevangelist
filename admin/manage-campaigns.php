<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

require_once 'includes/AudienceBuilder.php'; 

// --- AJAX LIVE AUDIENCE COUNTER ---
if (isset($_GET['ajax_audience_count']) && isset($_GET['aud_id'])) {
    // FORCE CLEAN BUFFER: Prevents hidden spaces from corrupting the JSON
    if (ob_get_length()) ob_clean(); 
    header('Content-Type: application/json');
    
    try {
        $aud_id = intval($_GET['aud_id']);
        
        if ($aud_id > 0) {
            $aud_res = $conn->query("SELECT rules_json FROM saved_audiences WHERE id = $aud_id");
            if ($aud_res && $aud_res->num_rows > 0) {
                $rules_json = $aud_res->fetch_assoc()['rules_json'];
                
                // Translate the JSON into SQL and count the users!
                $where_clause = AudienceBuilder::buildQuery($rules_json, $conn);
                $count_res = $conn->query("SELECT COUNT(*) FROM users WHERE $where_clause");
                $total = $count_res ? $count_res->fetch_row()[0] : 0;
                
                echo json_encode(['count' => number_format($total), 'raw' => $total]);
                exit;
            }
        }
        echo json_encode(['count' => 0, 'raw' => 0]);
    } catch (Exception $e) {
        echo json_encode(['count' => 0, 'raw' => 0, 'error' => $e->getMessage()]);
    }
    exit;
}
// --------------------------------------

// 1. SECURITY: Admin Only
if ($_SESSION['role'] !== 'Admin') {
    die("Unauthorized access.");
}

$message = "";

// 2. HANDLE CAMPAIGN CREATION & UPDATES
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_campaign'])) {
    $name = $conn->real_escape_string($_POST['name']);
    $channel = $conn->real_escape_string($_POST['channel']);
    $audience_id = intval($_POST['audience_id']);
    $template_id = intval($_POST['template_id']);
    $action = $_POST['campaign_action']; // 'draft' or 'scheduled'
    
    $scheduled_at = NULL;
    if ($action === 'scheduled' && !empty($_POST['scheduled_at'])) {
        $scheduled_at = $conn->real_escape_string($_POST['scheduled_at']);
    } else {
        $action = 'draft'; // Fallback to draft if no schedule time is provided
    }

    $camp_id = intval($_POST['campaign_id'] ?? 0);

    if ($camp_id > 0) {
        // Update existing campaign (only if it's still a draft or scheduled)
        $sql = "UPDATE campaigns SET name='$name', channel='$channel', audience_id=$audience_id, template_id=$template_id, status='$action', scheduled_at=" . ($scheduled_at ? "'$scheduled_at'" : "NULL") . " WHERE id=$camp_id AND status IN ('draft', 'scheduled')";
    } else {
        // Create new campaign
        $sql = "INSERT INTO campaigns (name, channel, audience_id, template_id, status, scheduled_at) VALUES ('$name', '$channel', $audience_id, $template_id, '$action', " . ($scheduled_at ? "'$scheduled_at'" : "NULL") . ")";
    }
    
    if ($conn->query($sql)) {
        $msg_text = ($action === 'scheduled') ? "Campaign scheduled successfully!" : "Campaign saved as draft.";
        $message = "<div class='bg-green-100 border border-green-200 text-green-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='checkmark-circle' class='text-xl'></ion-icon> $msg_text</div>";
    }
}

// 3. HANDLE DELETE
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    // Only allow deleting drafts or completed/failed campaigns. Don't delete actively sending ones.
    $conn->query("DELETE FROM campaigns WHERE id = $del_id AND status != 'sending'");
    $message = "<div class='bg-red-100 border border-red-200 text-red-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='trash-outline' class='text-xl'></ion-icon> Campaign deleted.</div>";
}

// --- 3.5 HANDLE DUPLICATE ---
if (isset($_GET['duplicate_id'])) {
    $dup_id = intval($_GET['duplicate_id']);
    // Instantly copy the campaign parameters, append "(Copy)" to the name, and force it to Draft status
    $conn->query("INSERT INTO campaigns (name, channel, audience_id, template_id, status)
                  SELECT CONCAT(name, ' (Copy)'), channel, audience_id, template_id, 'draft'
                  FROM campaigns WHERE id = $dup_id");
    $message = "<div class='bg-blue-100 border border-blue-200 text-blue-700 p-4 mb-6 rounded-xl font-bold flex items-center gap-2'><ion-icon name='copy-outline' class='text-xl'></ion-icon> Campaign duplicated and saved to drafts!</div>";
}
// -----------------------------

// 4. FETCH DATA FOR UI
// Fetch Campaigns
$campaigns = $conn->query("
    SELECT c.*, a.name as audience_name, t.name as template_name 
    FROM campaigns c 
    LEFT JOIN saved_audiences a ON c.audience_id = a.id 
    LEFT JOIN email_templates t ON c.template_id = t.id 
    ORDER BY c.created_at DESC
");

// Fetch Audiences & Templates for the Form
$audiences_res = $conn->query("SELECT id, name FROM saved_audiences ORDER BY name ASC");
$audiences = [];
while($a = $audiences_res->fetch_assoc()) { $audiences[] = $a; }

$templates_res = $conn->query("SELECT id, name, channel FROM email_templates ORDER BY name ASC");
$templates = [];
while($t = $templates_res->fetch_assoc()) { $templates[] = $t; }
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title>Campaign Manager - Admin Panel</title>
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
        .panel-card:hover { transform: translateY(-2px); border-color: #e2e8f0; box-shadow: 0 10px 15px -3px rgba(0,0,0,0.04); }
        .input-base { width: 100%; border-radius: 0.75rem; border: 1px solid #e5e7eb; padding: 0.75rem 1rem; font-size: 0.875rem; outline: none; transition: 0.2s; background: #f8fafc; }
        .input-base:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1); background: #ffffff; }

        /* Night Mode Support */
        html.night-mode body, html.night-mode .main_content { background-color: #0f1115 !important; color: #f3f4f6 !important; }
        html.night-mode .panel-card { background-color: #111318 !important; border-color: #1f2937 !important; box-shadow: none; }
        html.night-mode .panel-card:hover { border-color: #374151 !important; }
        html.night-mode .input-base, html.night-mode select, html.night-mode input[type="datetime-local"] { background-color: #0f1115 !important; border-color: #374151 !important; color: #fff !important; color-scheme: dark; }
        html.night-mode .text-gray-900 { color: #f3f4f6 !important; }
        html.night-mode .text-gray-800 { color: #d1d5db !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
        html.night-mode .bg-gray-50 { background-color: #1a222c !important; }
        html.night-mode .border-gray-100, html.night-mode .border-gray-200 { border-color: #1f2937 !important; }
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
                        <h2 class="text-2xl md:text-3xl font-black text-gray-900 tracking-tight flex items-center gap-2">
                            <ion-icon name="megaphone" class="text-blue-600"></ion-icon> Campaign Manager
                        </h2>
                        <p class="text-sm text-gray-500 mt-1">Schedule and manage your Omnichannel broadcasts.</p>
                    </div>
                    <button onclick="openCampaignModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition flex items-center gap-2">
                        <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> Create Campaign
                    </button>
                </div>

                <?php echo $message; ?>

                <!-- CAMPAIGNS GRID -->
                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <?php if($campaigns && $campaigns->num_rows > 0): ?>
                        <?php while($c = $campaigns->fetch_assoc()): 
                            // Channel Styling
                            $is_wa = ($c['channel'] == 'whatsapp');
                            $chan_icon = $is_wa ? 'logo-whatsapp' : 'mail';
                            $chan_color = $is_wa ? 'text-green-500 bg-green-50 dark:bg-green-500/10' : 'text-blue-500 bg-blue-50 dark:bg-blue-500/10';

                            // Status Styling
                            $stat_bg = 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400';
                            $stat_icon = 'document-text';
                            if ($c['status'] == 'scheduled') { $stat_bg = 'bg-yellow-100 text-yellow-700 dark:bg-yellow-500/20 dark:text-yellow-500'; $stat_icon = 'time'; }
                            if ($c['status'] == 'sending') { $stat_bg = 'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-400'; $stat_icon = 'sync'; }
                            if ($c['status'] == 'completed') { $stat_bg = 'bg-green-100 text-green-700 dark:bg-green-500/20 dark:text-green-400'; $stat_icon = 'checkmark-done'; }
                            if ($c['status'] == 'failed') { $stat_bg = 'bg-red-100 text-red-700 dark:bg-red-500/20 dark:text-red-400'; $stat_icon = 'warning'; }
                        ?>
                        <div class="panel-card p-6 flex flex-col relative">
                            
                            <div class="flex justify-between items-start mb-4">
                                <div class="w-10 h-10 rounded-xl flex items-center justify-center text-xl shrink-0 <?php echo $chan_color; ?>">
                                    <ion-icon name="<?php echo $chan_icon; ?>"></ion-icon>
                                </div>
                                <div class="<?php echo $stat_bg; ?> text-[9px] font-black uppercase tracking-widest px-2.5 py-1 rounded-md flex items-center gap-1">
                                    <ion-icon name="<?php echo $stat_icon; ?>"></ion-icon> <?php echo htmlspecialchars($c['status']); ?>
                                </div>
                            </div>

                            <h3 class="text-lg font-bold text-gray-900 mb-4 leading-tight line-clamp-1"><?php echo htmlspecialchars($c['name']); ?></h3>
                            
                            <div class="space-y-3 flex-1">
                                <div class="flex items-center gap-3 text-xs text-gray-600 dark:text-gray-400">
                                    <ion-icon name="people" class="text-gray-400 shrink-0"></ion-icon>
                                    <span class="truncate">Audience: <strong class="text-gray-900 dark:text-gray-300">
    <?php 
    if ($c['audience_id'] == 0) echo 'Manual Quick Blast';
    else echo htmlspecialchars($c['audience_name'] ?? 'Deleted Audience'); 
    ?>
</strong></span>
                                </div>
                                <div class="flex items-center gap-3 text-xs text-gray-600 dark:text-gray-400">
                                    <ion-icon name="color-wand" class="text-gray-400 shrink-0"></ion-icon>
                                    <span class="truncate">Template: <strong class="text-gray-900 dark:text-gray-300"><?php echo htmlspecialchars($c['template_name'] ?? 'Deleted Template'); ?></strong></span>
                                </div>
                                <?php if($c['status'] == 'scheduled' && !empty($c['scheduled_at'])): ?>
                                <div class="flex items-center gap-3 text-xs text-yellow-600 dark:text-yellow-500 font-bold mt-2 bg-yellow-50 dark:bg-yellow-500/10 p-2 rounded-lg">
                                    <ion-icon name="calendar" class="shrink-0"></ion-icon>
                                    <span>Scheduled: <?php echo date("M d, Y - h:i A", strtotime($c['scheduled_at'])); ?></span>
                                </div>
                                <?php endif; ?>
                            </div>

                            <!-- Actions -->
                            <div class="mt-6 flex gap-2 pt-4 border-t border-gray-100 dark:border-gray-800">
                                <?php if($c['status'] == 'draft' || $c['status'] == 'scheduled'): ?>
                                    <button onclick="editCampaign(<?php echo htmlspecialchars(json_encode($c)); ?>)" class="flex-1 bg-gray-50 hover:bg-blue-50 text-gray-700 hover:text-blue-700 dark:bg-gray-800 dark:hover:bg-blue-900/30 dark:text-gray-300 dark:hover:text-blue-400 py-2 rounded-lg text-xs font-bold transition border border-gray-200 dark:border-gray-700 flex items-center justify-center gap-1">
                                        <ion-icon name="create-outline"></ion-icon> Edit
                                    </button>
                                <?php else: ?>
                                    <button disabled class="flex-1 bg-gray-50 dark:bg-gray-800/50 text-gray-400 py-2 rounded-lg text-xs font-bold cursor-not-allowed border border-gray-200 dark:border-gray-800 flex items-center justify-center gap-1">
                                        <ion-icon name="lock-closed"></ion-icon> Locked
                                    </button>
                                <?php endif; ?>
                                
                                <!-- Duplicate Button -->
                                <a href="?duplicate_id=<?php echo $c['id']; ?>" class="w-10 h-10 flex items-center justify-center bg-gray-50 text-gray-600 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 rounded-lg transition border border-gray-200 dark:border-gray-700 shrink-0" title="Duplicate Campaign">
                                    <ion-icon name="copy-outline" class="text-lg"></ion-icon>
                                </a>

                                <!-- Intelligent Cancel / Delete Button -->
                                <?php if($c['status'] == 'scheduled'): ?>
                                    <a href="?cancel_id=<?php echo $c['id']; ?>" onclick="return confirm('Cancel this scheduled campaign? It will be moved to drafts.')" class="w-10 h-10 flex items-center justify-center bg-yellow-50 text-yellow-600 hover:bg-yellow-500 hover:text-white dark:bg-yellow-500/10 dark:hover:bg-yellow-500 rounded-lg transition border border-yellow-100 dark:border-yellow-500/20 shrink-0" title="Cancel Scheduled Send">
                                        <ion-icon name="close-circle-outline" class="text-lg"></ion-icon>
                                    </a>
                                <?php else: ?>
                                    <a href="?delete_id=<?php echo $c['id']; ?>" onclick="return confirm('Are you sure you want to delete this campaign?')" class="w-10 h-10 flex items-center justify-center bg-red-50 text-red-500 hover:bg-red-500 hover:text-white dark:bg-red-500/10 dark:hover:bg-red-500 rounded-lg transition border border-red-100 dark:border-red-500/20 shrink-0" title="Delete Campaign">
                                        <ion-icon name="trash-outline" class="text-lg"></ion-icon>
                                    </a>
                                <?php endif; ?>
                            </div>

                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-full panel-card p-16 text-center border-2 border-dashed border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-[#111318]/50">
                            <div class="w-20 h-20 bg-blue-50 dark:bg-blue-900/20 rounded-full flex items-center justify-center text-4xl text-blue-500 mx-auto mb-4">
                                <ion-icon name="megaphone-outline"></ion-icon>
                            </div>
                            <h3 class="text-xl font-black text-gray-900 mb-2">No Campaigns Found</h3>
                            <p class="text-sm text-gray-500 mb-6 max-w-md mx-auto">Create an omnichannel broadcast using your saved audiences and templates.</p>
                            <button onclick="openCampaignModal()" class="bg-blue-600 text-white px-6 py-3 rounded-xl font-bold shadow-lg hover:bg-blue-700 transition inline-flex items-center gap-2">
                                <ion-icon name="add-circle-outline" class="text-xl"></ion-icon> Create First Campaign
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>

    <!-- CAMPAIGN BUILDER MODAL -->
    <div id="modal-campaign" class="uk-flex-top" uk-modal>
        <div class="uk-modal-dialog rounded-2xl shadow-2xl overflow-hidden bg-white dark:bg-[#111318] border border-gray-100 dark:border-gray-800 w-full max-w-2xl">
            <button class="uk-modal-close-default p-2 bg-gray-100 dark:bg-gray-800 text-gray-500 hover:text-gray-900 dark:hover:text-white rounded-full m-3 transition" type="button" uk-close></button>
            
            <div class="p-6 md:p-8">
                <h2 class="text-2xl font-black text-gray-900 dark:text-white mb-6 flex items-center gap-2">
                    <ion-icon name="rocket" class="text-blue-600"></ion-icon> <span id="modal-title">New Campaign</span>
                </h2>

                <form method="POST" class="space-y-5">
                    <input type="hidden" name="campaign_id" id="form_id" value="0">
                    
                    <!-- Basic Info -->
                    <div>
                        <label class="text-[10px] font-black text-gray-400 uppercase tracking-widest block mb-1">Campaign Name</label>
                        <input type="text" name="name" id="form_name" class="input-base" placeholder="e.g. October Web3 Bootcamp Launch" required>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <!-- Channel Toggle -->
                        <div>
                            <label class="text-[10px] font-black text-gray-400 uppercase tracking-widest block mb-1">Channel</label>
                            <select name="channel" id="form_channel" class="input-base cursor-pointer" onchange="filterTemplates()" required>
                                <option value="email">Email Blast</option>
                                <option value="whatsapp">WhatsApp Broadcast</option>
                            </select>
                        </div>
                        
                        <!-- Target Audience (With Live Counter) -->
                        <div>
                            <div class="flex justify-between items-center mb-1">
                                <label class="text-[10px] font-black text-gray-400 uppercase tracking-widest block">Target Audience</label>
                                <span id="live-aud-count" class="text-[10px] font-bold text-blue-600 bg-blue-50 dark:bg-blue-500/10 dark:text-blue-400 px-2 py-0.5 rounded hidden">
                                    0 Users
                                </span>
                            </div>
                            <select name="audience_id" id="form_audience" class="input-base cursor-pointer" onchange="fetchAudienceCount(this.value)" required>
                                <option value="">-- Select Saved Segment --</option>
                                <?php foreach($audiences as $a): ?>
                                    <option value="<?php echo $a['id']; ?>"><?php echo htmlspecialchars($a['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <!-- Template Selection -->
                    <div>
                        <label class="text-[10px] font-black text-gray-400 uppercase tracking-widest block mb-1">Message Template</label>
                        <select name="template_id" id="form_template" class="input-base cursor-pointer" required>
                            <option value="">-- Select Template --</option>
                            <!-- Options injected by JS based on Channel -->
                        </select>
                    </div>

                    <!-- Scheduling -->
                    <div class="bg-blue-50 dark:bg-blue-900/10 border border-blue-100 dark:border-blue-900/30 p-5 rounded-xl mt-4">
                        <label class="text-[10px] font-black text-blue-600 dark:text-blue-400 uppercase tracking-widest block mb-2 flex items-center gap-1">
                            <ion-icon name="time"></ion-icon> Schedule Send (Optional)
                        </label>
                        <p class="text-xs text-gray-500 mb-3">Leave blank to save as draft. Select a future date to schedule.</p>
                        <input type="datetime-local" name="scheduled_at" id="form_schedule" class="input-base bg-white dark:bg-[#0f1115]">
                    </div>

                    <!-- Actions -->
                    <input type="hidden" name="campaign_action" id="campaign_action_input" value="scheduled">
                    
                    <div class="pt-6 border-t border-gray-100 dark:border-gray-800 flex flex-col sm:flex-row gap-3">
                        <button type="submit" name="save_campaign" onclick="document.getElementById('campaign_action_input').value='draft';" class="w-full sm:flex-1 bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300 py-3.5 rounded-xl font-bold text-sm transition hover:bg-gray-200 dark:hover:bg-gray-700">
                            Save as Draft
                        </button>
                        <button type="submit" name="save_campaign" onclick="document.getElementById('campaign_action_input').value='scheduled';" class="w-full sm:flex-1 bg-blue-600 text-white py-3.5 rounded-xl font-black text-sm shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition">
                            Schedule Campaign
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php include 'includes/footer.php'; ?>

    <!-- JAVASCRIPT LOGIC -->
    <script>
        // Pass PHP templates to JS securely
        const templatesData = <?php echo json_encode($templates); ?>;

        function filterTemplates(preselectId = null) {
            const channel = document.getElementById('form_channel').value;
            const select = document.getElementById('form_template');
            
            // Clear current options
            select.innerHTML = '<option value="">-- Select Template --</option>';
            
            // Filter and append
            templatesData.forEach(t => {
                if (t.channel === channel) {
                    let isSelected = (preselectId == t.id) ? 'selected' : '';
                    select.innerHTML += `<option value="${t.id}" ${isSelected}>${t.name}</option>`;
                }
            });
        }

        function openCampaignModal() {
            document.getElementById('modal-title').innerText = "New Campaign";
            document.getElementById('form_id').value = "0";
            document.getElementById('form_name').value = "";
            document.getElementById('form_channel').value = "email";
            document.getElementById('form_audience').value = "";
            document.getElementById('form_schedule').value = "";
            
            filterTemplates(); // Load email templates by default
            UIkit.modal('#modal-campaign').show();
        }

        function editCampaign(data) {
            document.getElementById('modal-title').innerText = "Edit Campaign";
            document.getElementById('form_id').value = data.id;
            document.getElementById('form_name').value = data.name;
            document.getElementById('form_channel').value = data.channel;
            document.getElementById('form_audience').value = data.audience_id;
            
            // Format datetime-local string (Remove seconds and Z)
            if (data.scheduled_at) {
                let d = new Date(data.scheduled_at);
                // Adjust for local timezone offset for the input
                d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
                document.getElementById('form_schedule').value = d.toISOString().slice(0, 16);
            } else {
                document.getElementById('form_schedule').value = "";
            }
            
            filterTemplates(data.template_id); // Load specific templates and pre-select
            UIkit.modal('#modal-campaign').show();
        }

        // Initialize template list on page load just in case
        document.addEventListener('DOMContentLoaded', () => filterTemplates());
		
		function fetchAudienceCount(audienceId) {
            const badge = document.getElementById('live-aud-count');
            
            if (!audienceId || audienceId == 0) {
                badge.classList.add('hidden');
                return;
            }

            badge.classList.remove('hidden');
            badge.innerHTML = '<ion-icon name="sync" class="animate-spin"></ion-icon> Calculating...';
            const baseUrl = window.location.href.split('?')[0];
            const targetUrl = baseUrl + '?ajax_audience_count=1&aud_id=' + audienceId;

            fetch(targetUrl)
                .then(res => res.json())
                .then(data => {
                    if (data.raw > 0) {
                        badge.innerHTML = `<ion-icon name="people"></ion-icon> ${data.count} Users`;
                        badge.classList.replace('text-red-500', 'text-blue-600');
                        badge.classList.replace('bg-red-50', 'bg-blue-50');
                    } else {
                        badge.innerHTML = `<ion-icon name="warning"></ion-icon> 0 Users Found`;
                        badge.classList.replace('text-blue-600', 'text-red-500');
                        badge.classList.replace('bg-blue-50', 'bg-red-50');
                    }
                })
                .catch(err => {
                    console.error("Fetch Error:", err);
                    badge.innerHTML = "Error calculating";
                });
        }
    </script>

    <script src="https://unpkg.com/ionicons@5.5.2/dist/ionicons/ionicons.js"></script>
</body>
</html>