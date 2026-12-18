<?php
// admin/automation_engine.php
// The Master Cron Engine for Multi-Step Workflows & Automations.

// 1. CONFIG & SECURITY
require_once '../db.php';
require_once '../includes/send_mail.php';
require_once 'includes/WorkflowEngine.php';
require_once 'includes/WhatsAppGateway.php';

// Security: Match this key in your Server Cron Job
$secret_key = "CE_AUTOMATION_2026_SECURE"; 
if (!isset($_GET['key']) || $_GET['key'] !== $secret_key) {
    if (php_sapi_name() !== 'cli') die("Unauthorized Access.");
}

// Allow background execution
set_time_limit(180);
ignore_user_abort(true);

echo "<h2>Starting Advanced Workflow Engine...</h2>\n";

$site_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_name' LIMIT 1");
$site_name = ($site_res && $site_res->num_rows > 0) ? $site_res->fetch_assoc()['setting_value'] : 'Crypto Evangelist Hub';

$url_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_url' LIMIT 1");
$base_url = ($url_res && $url_res->num_rows > 0) ? rtrim($url_res->fetch_assoc()['setting_value'], '/') : 'https://cryptoevangelist.ai';

// =========================================================================
// PART 1: THE HARVESTER (Find users who trigger new workflows)
// =========================================================================
echo "<h3>1. Harvesting New Entries...</h3>\n";

$active_workflows = $conn->query("SELECT id, trigger_type, trigger_target_id FROM workflows WHERE is_active = 1");

if ($active_workflows && $active_workflows->num_rows > 0) {
    while ($wf = $active_workflows->fetch_assoc()) {
        $wid = (int)$wf['id'];
        $type = $wf['trigger_type'];
        $target = intval($wf['trigger_target_id']);
        
        $sql = "";
        
        $exclude_sql = "AND id NOT IN (SELECT user_id FROM user_workflow_states WHERE workflow_id = $wid)";
        $exclude_sql_uid = "AND user_id NOT IN (SELECT user_id FROM user_workflow_states WHERE workflow_id = $wid)";

        switch ($type) {
            case 'user_registered':
                $sql = "SELECT id FROM users WHERE role = 'Student' $exclude_sql";
                break;

            case 'course_started':
                $sql = "SELECT DISTINCT user_id as id FROM enrollments WHERE course_id = $target $exclude_sql_uid";
                break;

            case 'course_completed':
                $sql = "SELECT DISTINCT user_id as id FROM certificates WHERE course_id = $target $exclude_sql_uid";
                break;

            case 'course_not_started':
                // Registered > 24 hours ago, but NO enrollment record for target course
                $sql = "SELECT id FROM users 
                        WHERE role = 'Student' 
                        AND created_at <= (NOW() - INTERVAL 1 DAY) 
                        AND id NOT IN (SELECT user_id FROM enrollments WHERE course_id = $target) 
                        $exclude_sql";
                break;

            case 'course_abandoned':
                // Enrolled, no certificate, and hasn't logged in for 14 days
                $sql = "SELECT DISTINCT user_id as id FROM enrollments 
                        WHERE course_id = $target 
                        AND user_id NOT IN (SELECT user_id FROM certificates WHERE course_id = $target)
                        AND user_id IN (SELECT id FROM users WHERE last_login <= (NOW() - INTERVAL 14 DAY))
                        $exclude_sql_uid";
                break;

            case 'inactivity':
                // Hasn't logged in for 7 days
                $sql = "SELECT id FROM users WHERE role = 'Student' AND last_login <= (NOW() - INTERVAL 7 DAY) $exclude_sql";
                break;
        }

        if (!empty($sql)) {
            $candidates = $conn->query($sql);
            $added = 0;
            if ($candidates) {
                while ($u = $candidates->fetch_assoc()) {
                    WorkflowEngine::enrollUserInWorkflow((int)$u['id'], $wid, $conn);
                    $added += $conn->affected_rows;
                }
            }
            if ($added > 0) echo "- Added $added users to Workflow #$wid ($type)<br>\n";
        }
    }
}

// =========================================================================
// PART 2: THE PROCESSOR (Batch of 50 per cron execution)
// =========================================================================
echo "<h3>2. Processing Pending Steps...</h3>\n";

// BATCH SAFETY: Pull a maximum of 50 actions per cron run to protect SMTP
$pending_query = "
    SELECT uws.id as state_id, uws.user_id, uws.workflow_id, uws.current_step_id, 
           w.trigger_type, w.trigger_target_id, 
           ws.step_order, ws.action_type, ws.template_id, 
           u.email, u.phone_number, u.username, u.first_name, u.marketing_email_opt_in, u.whatsapp_opt_in
    FROM user_workflow_states uws
    JOIN workflows w ON uws.workflow_id = w.id
    JOIN workflow_steps ws ON uws.current_step_id = ws.id
    JOIN users u ON uws.user_id = u.id
    WHERE uws.status = 'active' AND w.is_active = 1 AND uws.next_action_time <= NOW()
    ORDER BY uws.next_action_time ASC
    LIMIT 50
";

$pending_actions = $conn->query($pending_query);

if (!$pending_actions || $pending_actions->num_rows == 0) {
    echo "No pending actions at this time.<br>\n";
} else {
    $processed = 0;
    while ($task = $pending_actions->fetch_assoc()) {
        $uid      = (int)$task['user_id'];
        $wid      = (int)$task['workflow_id'];
        $state_id = (int)$task['state_id'];
        
        echo "Evaluating User #$uid in Workflow #$wid... ";

        // --- A. CHECK EARLY EXIT CRITERIA ---
        $should_exit = WorkflowEngine::shouldExitEarly($uid, $task['trigger_type'], $task['trigger_target_id'], $conn);
        
        if ($should_exit) {
            $conn->query("UPDATE user_workflow_states SET status = 'exited_early' WHERE id = $state_id");
            echo "<span style='color:orange;'>Goal Achieved! Exited Early.</span><br>\n";
            continue;
        }

        // --- B. PREPARE & SEND MESSAGE ---
        $action_type = $task['action_type']; // 'email' or 'whatsapp'
        $template_id = (int)$task['template_id'];
        $sent        = false;
        
        // Consent Check
        if (($action_type == 'email' && $task['marketing_email_opt_in'] == 0) || 
            ($action_type == 'whatsapp' && $task['whatsapp_opt_in'] == 0)) {
            echo "<span style='color:red;'>Skipped (User Opted Out).</span> ";
        } else {
            $tpl_res = $conn->query("SELECT subject, body_html FROM email_templates WHERE id = $template_id");
            if ($tpl_res && $tpl_res->num_rows > 0) {
                $tpl = $tpl_res->fetch_assoc();
                
                $tags = [
                    '{first_name}' => !empty($task['first_name']) ? $task['first_name'] : $task['username'],
                    '{username}'   => $task['username'],
                    '{site_name}'  => $site_name,
                    '{date}'       => date('F j, Y')
                ];
                
                $personal_subject = str_replace(array_keys($tags), array_values($tags), $tpl['subject']);
                $personal_body    = str_replace(array_keys($tags), array_values($tags), $tpl['body_html']);

                // Create Communication Log First
                $conn->query("INSERT INTO communication_logs (user_id, workflow_step_id, channel, status) VALUES ($uid, {$task['current_step_id']}, '$action_type', 'queued')");
                $log_id = $conn->insert_id;

                if ($action_type == 'email') {
                    // Click Tracking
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

                        return $prefix . $base_url . '/track.php?action=click&link_id=' . $link_id . $suffix;
                    }, $personal_body);

                    // Open Tracking Pixel
                    $tracking_pixel = '<img src="' . $base_url . '/track.php?action=open&log_id=' . $log_id . '" width="1" height="1" style="display:none;" alt="" />';
                    $personal_body .= $tracking_pixel;
                    
                    $sent = send_system_email($task['email'], $personal_subject, $personal_body);
                } else {
                    // WhatsApp Gateway
                    $sent = WhatsAppGateway::sendMessage($conn, $task['phone_number'], $personal_body, $log_id);
                }

                // Update Communication Log Status
                $conn->query("UPDATE communication_logs SET status = '" . ($sent ? 'sent' : 'failed') . "' WHERE id = $log_id");
                
                if ($sent) echo "<span style='color:green;'>Sent $action_type.</span> ";
                else echo "<span style='color:red;'>Failed $action_type.</span> ";
            }
        }

        // --- C. ADVANCE TO NEXT STEP OR COMPLETE WORKFLOW ---
        $curr_order = (int)$task['step_order'];
        $next_step_res = $conn->query("
            SELECT id, delay_value, delay_unit 
            FROM workflow_steps 
            WHERE workflow_id = $wid AND step_order > $curr_order 
            ORDER BY step_order ASC LIMIT 1
        ");
        
        if ($next_step_res && $next_step_res->num_rows > 0) {
            $next = $next_step_res->fetch_assoc();
            $next_id = (int)$next['id'];
            
            $safe_unit = rtrim(strtoupper($next['delay_unit']), 'S');
            $delay_sql = "DATE_ADD(NOW(), INTERVAL " . intval($next['delay_value']) . " $safe_unit)";
            
            $conn->query("UPDATE user_workflow_states SET current_step_id = $next_id, next_action_time = $delay_sql WHERE id = $state_id");
            echo "Moved to next step.<br>\n";
        } else {
            $conn->query("UPDATE user_workflow_states SET status = 'completed' WHERE id = $state_id");
            echo "<span style='color:blue;'>Workflow Completed!</span><br>\n";
        }

        $processed++;
        // 50ms pause between sends to prevent server/SMTP exhaustion
        usleep(50000);
    }
    echo "<br>Batch complete. Processed $processed pending action(s).<br>\n";
}

echo "<br><strong>Done.</strong>";
?>