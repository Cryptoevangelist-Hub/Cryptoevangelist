<?php
// 1. SESSION & IMMEDIATE LOCK RELEASE PREPARATION
session_start();
require_once '../db.php';
require_once 'includes/security.php';
require_once '../includes/send_mail.php';
require_once 'includes/WhatsAppGateway.php';
require_once 'includes/audience_helpers.php'; // build_audience_query(), PHONE_PRESENT

// Security Check
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'Admin') {
    die(json_encode(['status' => 'error', 'message' => 'Unauthorized access.']));
}

// ============================================================
// AJAX BATCH WORKER (Sends chunks of 20-25 without freezing)
// ============================================================
if (isset($_GET['action']) && $_GET['action'] === 'process_chunk') {
    // Release PHP session lock so the site remains fast and responsive!
    session_write_close();
    set_time_limit(60); // Allow safe window per batch

    header('Content-Type: application/json');

    $campaign_id = (int)($_POST['campaign_id'] ?? 0);
    $batch_size  = max(1, min(100, (int)($_POST['batch_size'] ?? 25)));

    if ($campaign_id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid Campaign ID']);
        exit;
    }

    // 1. Fetch Campaign and Template Data
    $camp_stmt = $conn->prepare("
        SELECT c.*, t.name as template_name, t.subject, t.body_html, t.channel
        FROM campaigns c
        JOIN email_templates t ON c.template_id = t.id
        WHERE c.id = ? LIMIT 1
    ");
    $camp_stmt->bind_param("i", $campaign_id);
    $camp_stmt->execute();
    $campaign = $camp_stmt->get_result()->fetch_assoc();

    if (!$campaign) {
        echo json_encode(['status' => 'error', 'message' => 'Campaign or Template not found']);
        exit;
    }

    $channel = $campaign['channel'] ?? 'email';

    // Global Settings
    $site_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_name' LIMIT 1");
    $site_name = ($site_res && $site_res->num_rows > 0) ? $site_res->fetch_assoc()['setting_value'] : 'Crypto Evangelist Hub';

    $url_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_url' LIMIT 1");
    $base_url = ($url_res && $url_res->num_rows > 0) ? rtrim($url_res->fetch_assoc()['setting_value'], '/') : 'https://cryptoevangelist.ai';

    // 2. Fetch the next batch of queued recipients
    $queue_sql = "
        SELECT cl.id as log_id, u.id as user_id, u.email, u.phone_number, u.username, u.first_name
        FROM communication_logs cl
        JOIN users u ON cl.user_id = u.id
        WHERE cl.campaign_id = ? AND cl.status = 'queued'
        LIMIT ?
    ";
    $q_stmt = $conn->prepare($queue_sql);
    $q_stmt->bind_param("ii", $campaign_id, $batch_size);
    $q_stmt->execute();
    $batch_res = $q_stmt->get_result();

    $processed_count = 0;
    $batch_success   = 0;
    $batch_failed    = 0;

    while ($user = $batch_res->fetch_assoc()) {
        $log_id   = (int)$user['log_id'];
        $user_id  = (int)$user['user_id'];
        $to_email = $user['email'];

        $tags = [
            '{first_name}' => !empty($user['first_name']) ? $user['first_name'] : $user['username'],
            '{username}'   => $user['username'],
            '{site_name}'  => $site_name,
            '{date}'       => date('F j, Y')
        ];

        $personal_subject = str_replace(array_keys($tags), array_values($tags), $campaign['subject']);
        $personal_body    = str_replace(array_keys($tags), array_values($tags), $campaign['body_html']);

        $sent = false;

        // Route by channel
        if ($channel === 'whatsapp') {
            $sent = WhatsAppGateway::sendMessage($conn, $user['phone_number'], $personal_body, $log_id);
        } else {
            // Track Clicks
            $personal_body = preg_replace_callback('/(<a\s+[^>]*href=["\'])([^"\']+)(["\'][^>]*>)/i', function($matches) use ($conn, $log_id, $base_url) {
                $prefix       = $matches[1];
                $original_url = $matches[2];
                $suffix       = $matches[3];

                if (strpos($original_url, 'mailto:') === 0 || strpos($original_url, 'tel:') === 0 || strpos($original_url, '#') === 0 || strpos($original_url, 'track.php') !== false) {
                    return $matches[0];
                }

                $stmt = $conn->prepare("INSERT INTO tracked_links (log_id, original_url) VALUES (?, ?)");
                $stmt->bind_param("is", $log_id, $original_url);
                $stmt->execute();
                $link_id = $conn->insert_id;

                $tracking_url = $base_url . '/track.php?action=click&link_id=' . $link_id;
                return $prefix . $tracking_url . $suffix;
            }, $personal_body);

            // Track Opens (Pixel)
            $tracking_pixel = '<img src="' . $base_url . '/track.php?action=open&log_id=' . $log_id . '" width="1" height="1" style="display:none;" alt="" />';
            if (stripos($personal_body, '</body>') !== false) {
                $personal_body = str_ireplace('</body>', $tracking_pixel . '</body>', $personal_body);
            } else {
                $personal_body .= $tracking_pixel;
            }

            $sent = send_system_email($to_email, $personal_subject, $personal_body);
        }

        // Update Log Status
        $final_status = $sent ? 'sent' : 'failed';
        $conn->query("UPDATE communication_logs SET status = '$final_status' WHERE id = $log_id");

        if ($sent) $batch_success++; else $batch_failed++;
        $processed_count++;

        // Small 50ms pause to keep CPU and SMTP provider happy
        usleep(50000);
    }

    // Check remaining in queue
    $rem_stmt = $conn->prepare("SELECT COUNT(*) FROM communication_logs WHERE campaign_id = ? AND status = 'queued'");
    $rem_stmt->bind_param("i", $campaign_id);
    $rem_stmt->execute();
    $remaining_count = (int)$rem_stmt->get_result()->fetch_row()[0];

    // If queue is completely finished, mark campaign as completed
    if ($remaining_count === 0) {
        $conn->query("UPDATE campaigns SET status = 'completed' WHERE id = $campaign_id");
    }

    echo json_encode([
        'status'          => 'success',
        'processed_batch' => $processed_count,
        'success'         => $batch_success,
        'failed'          => $batch_failed,
        'remaining'       => $remaining_count
    ]);
    exit;
}

// ============================================================
// STEP A: CREATE + QUEUE A NEW CAMPAIGN (POST from Campaign Builder)
//         The audience is rebuilt here from the filters, so no SQL is ever trusted from the browser.
//         After queueing we redirect, so refreshing the progress page can't create a duplicate blast.
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['template_id'])) {
    $template_id = intval($_POST['template_id']);

    parse_str($_POST['filters'] ?? '', $filters);
    $where_clause = build_audience_query($filters, $conn);

    // Fetch template
    $tpl_stmt = $conn->prepare("SELECT * FROM email_templates WHERE id = ? LIMIT 1");
    $tpl_stmt->bind_param("i", $template_id);
    $tpl_stmt->execute();
    $template = $tpl_stmt->get_result()->fetch_assoc();
    if (!$template) die("Template not found.");
    $channel = $template['channel'] ?? 'email';

    // WhatsApp can only reach students with a phone number
    if ($channel === 'whatsapp') {
        $where_clause .= " AND " . PHONE_PRESENT;
    }

    // Fetch all target user IDs
    $recipients_res = $conn->query("SELECT id FROM users WHERE $where_clause");
    $total_recipients = $recipients_res ? $recipients_res->num_rows : 0;

    if ($total_recipients === 0) {
        die("No active students found matching this audience" . ($channel === 'whatsapp' ? " (with a phone number)." : "."));
    }

    // Create campaign
    $camp_name = "Quick Blast - " . $template['name'];
    $zero = 0;
    $camp_stmt = $conn->prepare("INSERT INTO campaigns (name, channel, audience_id, template_id, status) VALUES (?, ?, ?, ?, 'completed')");
    $camp_stmt->bind_param("ssii", $camp_name, $channel, $zero, $template_id);
    $camp_stmt->execute();
    $campaign_id = (int)$conn->insert_id;

    // Fast multi-row queue insertion
    $queue_values = [];
    while ($row = $recipients_res->fetch_assoc()) {
        $uid = (int)$row['id'];
        $queue_values[] = "($uid, $campaign_id, '" . $conn->real_escape_string($channel) . "', 'queued')";
    }
    foreach (array_chunk($queue_values, 500) as $chunk) {
        $conn->query("INSERT INTO communication_logs (user_id, campaign_id, channel, status) VALUES " . implode(',', $chunk));
    }

    header("Location: process_campaign.php?run=" . $campaign_id);
    exit;
}

// ============================================================
// STEP B: PROGRESS PAGE (GET ?run=ID) - safe to refresh, resumes where it stopped
// ============================================================
$campaign_id = (int)($_GET['run'] ?? 0);
if ($campaign_id <= 0) {
    header("Location: email-campaigns.php");
    exit;
}

$info_stmt = $conn->prepare("
    SELECT c.id, c.name, c.channel,
           COUNT(cl.id) AS total,
           SUM(cl.status = 'sent')   AS sent,
           SUM(cl.status = 'failed') AS failed,
           SUM(cl.status = 'queued') AS queued
    FROM campaigns c
    LEFT JOIN communication_logs cl ON cl.campaign_id = c.id
    WHERE c.id = ?
    GROUP BY c.id
");
$info_stmt->bind_param("i", $campaign_id);
$info_stmt->execute();
$info = $info_stmt->get_result()->fetch_assoc();
if (!$info) die("Campaign not found.");

$total_recipients = (int)$info['total'];
$already_sent     = (int)$info['sent'];
$already_failed   = (int)$info['failed'];
$still_queued     = (int)$info['queued'];
$channel          = $info['channel'] ?: 'email';
$channel_label    = $channel === 'whatsapp' ? 'WhatsApp' : 'email';

// Close session now so user can browse anywhere freely!
session_write_close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Dispatching Broadcast — Admin Panel</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">

    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">

    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f3f4f6; }
        .panel-card { background: #ffffff; border-radius: 1.5rem; border: 1px solid #e5e7eb; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); }
        .progress-bar { height: 12px; border-radius: 99px; background: #e5e7eb; overflow: hidden; }
        .progress-fill { height: 100%; border-radius: 99px; background: linear-gradient(90deg, #3b82f6, #10b981); transition: width 0.3s ease; }

        html.night-mode body { background-color: #0b0f1a !important; color: #f1f5f9 !important; }
        html.night-mode .panel-card { background-color: #111827 !important; border-color: #1f2937 !important; }
        html.night-mode .progress-bar { background: #1f2937; }
        html.night-mode .bg-gray-50 { background-color: #182234 !important; }
    </style>
    <script>if (localStorage.getItem('gmtNightMode')) document.documentElement.classList.add('night-mode');</script>
</head>
<body class="min-h-screen flex flex-col justify-between">

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container max-w-3xl mx-auto p-4 md:p-8 flex flex-col items-center justify-center min-h-[75vh]">

                <div class="panel-card p-8 md:p-12 w-full text-center relative overflow-hidden">

                    <!-- Sending Header -->
                    <div id="sending-state">
                        <div class="w-20 h-20 bg-blue-100 text-blue-600 rounded-full flex items-center justify-center mx-auto mb-6 shadow-inner animate-pulse">
                            <ion-icon name="<?php echo $channel === 'whatsapp' ? 'logo-whatsapp' : 'paper-plane'; ?>" class="text-4xl"></ion-icon>
                        </div>

                        <span class="text-[10px] font-black uppercase tracking-widest text-blue-600 bg-blue-50 px-3 py-1 rounded-full mb-3 inline-block">
                            Batch Engine Active
                        </span>

                        <h1 class="text-2xl md:text-3xl font-black text-gray-900 mb-2">Sending <?php echo htmlspecialchars($channel_label); ?> broadcast...</h1>
                        <p class="text-gray-500 text-sm mb-8">
                            Processing in safe batches of <strong>25</strong> to protect server health and eliminate timeouts. You can refresh this page; it will pick up where it stopped.
                        </p>

                        <!-- Progress Bar -->
                        <div class="mb-4">
                            <div class="progress-bar">
                                <div id="progress-fill" class="progress-fill" style="width: 0%;"></div>
                            </div>
                        </div>

                        <div class="flex justify-between items-center text-xs font-bold text-gray-400 mb-8">
                            <span>Processed: <strong id="sent-count" class="text-gray-900 font-extrabold">0</strong> / <?php echo number_format($total_recipients); ?></span>
                            <span id="percent-label" class="text-blue-600 font-extrabold">0%</span>
                        </div>
                    </div>

                    <!-- Completed State (Hidden initially) -->
                    <div id="completed-state" style="display: none;">
                        <div class="w-20 h-20 bg-green-100 text-green-600 rounded-full flex items-center justify-center mx-auto mb-6 shadow-inner">
                            <ion-icon name="checkmark-done-circle" class="text-5xl"></ion-icon>
                        </div>

                        <span class="text-[10px] font-black uppercase tracking-widest text-green-700 bg-green-100 px-3 py-1 rounded-full mb-3 inline-block">
                            Campaign Completed
                        </span>

                        <h1 class="text-3xl font-black text-gray-900 mb-2">All Messages Dispatched!</h1>
                        <p class="text-gray-500 text-sm mb-8">The broadcast has finished sending with zero server interruptions.</p>

                        <div class="grid grid-cols-3 gap-4 mb-8">
                            <div class="bg-gray-50 p-4 rounded-xl border border-gray-100">
                                <div class="text-[10px] font-bold text-gray-400 uppercase">Total</div>
                                <div class="text-2xl font-black text-gray-900"><?php echo number_format($total_recipients); ?></div>
                            </div>
                            <div class="bg-green-50 p-4 rounded-xl border border-green-100">
                                <div class="text-[10px] font-bold text-green-600 uppercase">Delivered</div>
                                <div class="text-2xl font-black text-green-600" id="final-success">0</div>
                            </div>
                            <div class="bg-red-50 p-4 rounded-xl border border-red-100">
                                <div class="text-[10px] font-bold text-red-500 uppercase">Failed</div>
                                <div class="text-2xl font-black text-red-500" id="final-failed">0</div>
                            </div>
                        </div>

                        <div class="flex flex-col sm:flex-row gap-3 justify-center">
                            <a href="email-campaigns.php" class="bg-blue-600 text-white px-8 py-3 rounded-xl font-bold hover:bg-blue-700 transition">
                                New Campaign
                            </a>
                            <a href="dashboard.php" class="bg-gray-100 text-gray-700 px-8 py-3 rounded-xl font-bold hover:bg-gray-200 transition">
                                Back to Dashboard
                            </a>
                        </div>
                    </div>

                    <!-- Mini Live Indicator -->
                    <div class="p-3 bg-gray-50 rounded-xl border border-gray-100 text-xs text-gray-400 flex items-center justify-center gap-2 mt-4" id="engine-status">
                        <span class="w-2 h-2 rounded-full bg-green-500 animate-ping"></span>
                        <span id="status-text">Connecting to <?php echo htmlspecialchars($channel_label); ?> gateway...</span>
                    </div>

                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>

    <script>
    const campaignId      = <?php echo $campaign_id; ?>;
    const totalRecipients = <?php echo $total_recipients; ?>;
    const batchSize       = 25; // Safe batch size per tick

    // Resume support: start from whatever was already processed
    let totalSuccess = <?php echo $already_sent; ?>;
    let totalFailed  = <?php echo $already_failed; ?>;
    let totalDone    = totalSuccess + totalFailed;
    let retries      = 0;

    function renderProgress() {
        const percent = totalRecipients > 0 ? Math.min(100, Math.round((totalDone / totalRecipients) * 100)) : 100;
        document.getElementById('progress-fill').style.width = percent + '%';
        document.getElementById('percent-label').innerText = percent + '%';
        document.getElementById('sent-count').innerText = totalDone;
    }

    function showCompleted() {
        document.getElementById('sending-state').style.display = 'none';
        document.getElementById('engine-status').style.display = 'none';
        document.getElementById('final-success').innerText = totalSuccess;
        document.getElementById('final-failed').innerText  = totalFailed;
        document.getElementById('completed-state').style.display = 'block';
    }

    function processNextBatch() {
        const formData = new FormData();
        formData.append('campaign_id', campaignId);
        formData.append('batch_size', batchSize);

        fetch('process_campaign.php?action=process_chunk', {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            retries = 0;
            if (data.status === 'success') {
                totalSuccess += data.success;
                totalFailed  += data.failed;
                totalDone    += data.processed_batch;

                renderProgress();
                document.getElementById('status-text').innerText = `Sent batch of ${data.processed_batch} (${data.remaining} remaining)...`;

                if (data.remaining > 0) {
                    setTimeout(processNextBatch, 200);
                } else {
                    showCompleted();
                }
            } else {
                document.getElementById('status-text').innerText = 'Error: ' + data.message;
            }
        })
        .catch(err => {
            console.error(err);
            retries++;
            if (retries > 10) {
                document.getElementById('status-text').innerText = 'Connection lost. Refresh this page to resume the broadcast.';
                return;
            }
            document.getElementById('status-text').innerText = 'Network hiccup, retrying batch in 3 seconds...';
            setTimeout(processNextBatch, 3000);
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        renderProgress();
        <?php if ($still_queued === 0): ?>
        showCompleted(); // nothing left to send (e.g. page refreshed after finishing)
        <?php else: ?>
        setTimeout(processNextBatch, 500);
        <?php endif; ?>
    });
    </script>
</body>
</html>