<?php
// admin/cron_campaign_sender.php
// The Background Engine that processes scheduled omnichannel campaigns.

// 1. CONFIG & SECURITY
require_once '../db.php';
require_once '../includes/send_mail.php';
require_once 'includes/AudienceBuilder.php';
require_once 'includes/WhatsAppGateway.php';

// Security: Only allow execution if a secret key matches (Set this in your Server Cron Job)
// Example: https://cryptoevangelist.ai/admin/cron_campaign_sender.php?key=CE_CRON_SECURE_2026
$secret_key = "CE_CRON_SECURE_2026"; 
if (!isset($_GET['key']) || $_GET['key'] !== $secret_key) {
    // Also allow CLI execution (if run directly from server terminal)
    if (php_sapi_name() !== 'cli') {
        die("Unauthorized Access.");
    }
}

// Disable time limits for large audience batches
set_time_limit(0);
ignore_user_abort(true);

echo "<h2>Starting Campaign Queue Processor...</h2>\n";

// Fetch Global Site Name for tags
$site_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_name' LIMIT 1");
$site_name = ($site_res && $site_res->num_rows > 0) ? $site_res->fetch_assoc()['setting_value'] : 'Crypto Evangelist Hub';

// Fetch the base URL for the tracking pixel
$url_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_url' LIMIT 1");
$base_url = ($url_res && $url_res->num_rows > 0) ? rtrim($url_res->fetch_assoc()['setting_value'], '/') : 'https://cryptoevangelist.ai';

// Force the script to calculate time based on your specific Admin Settings
$tz_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'timezone'");
$system_timezone = ($tz_res && $tz_res->num_rows > 0) ? $tz_res->fetch_row()[0] : 'Africa/Lagos';
date_default_timezone_set($system_timezone);

// Generate the exact current local time
$current_time = date('Y-m-d H:i:s');
// ------------------------------

// 2. FIND PENDING CAMPAIGNS
// Look for scheduled campaigns where the localized time has arrived or passed
$camp_sql = "SELECT c.*, a.rules_json, t.subject, t.body_html 
             FROM campaigns c
             JOIN saved_audiences a ON c.audience_id = a.id
             JOIN email_templates t ON c.template_id = t.id
             WHERE c.status = 'scheduled' AND c.scheduled_at <= '$current_time'";
$campaigns = $conn->query($camp_sql);

if (!$campaigns || $campaigns->num_rows == 0) {
    die("No scheduled campaigns pending at this time.\n");
}

echo "Found " . $campaigns->num_rows . " campaign(s) ready to send.<br><br>\n";

// 3. PROCESS EACH CAMPAIGN
while ($camp = $campaigns->fetch_assoc()) {
    $camp_id = $camp['id'];
    $channel = $camp['channel']; // 'email' or 'whatsapp'
    
    echo "<strong>Processing Campaign #$camp_id: {$camp['name']} ($channel)</strong><br>\n";

    // A. Lock the campaign to prevent duplicate processing if cron overlaps
    $conn->query("UPDATE campaigns SET status = 'sending' WHERE id = $camp_id");

    // B. Build the dynamic SQL query for the audience
    $where_clause = AudienceBuilder::buildQuery($camp['rules_json'], $conn);
    
    // C. Fetch Target Users
    $users_res = $conn->query("SELECT id, email, phone_number, username, first_name FROM users WHERE $where_clause");
    
    if (!$users_res || $users_res->num_rows == 0) {
        echo "- No users matched the audience criteria. Marking as completed.<br>\n";
        $conn->query("UPDATE campaigns SET status = 'completed' WHERE id = $camp_id");
        continue;
    }

    $success_count = 0;
    $fail_count = 0;

    // D. The Sending Loop
    while ($user = $users_res->fetch_assoc()) {
        $user_id = $user['id'];
        
        // 1. Create a "Queued" Log entry first (This is crucial because we need the Log ID for the tracking pixel!)
        $log_stmt = $conn->prepare("INSERT INTO communication_logs (user_id, campaign_id, channel, status) VALUES (?, ?, ?, 'queued')");
        $log_stmt->bind_param("iis", $user_id, $camp_id, $channel);
        $log_stmt->execute();
        $log_id = $conn->insert_id;

        // 2. Personalize Tags
        $tags = [
            '{first_name}' => !empty($user['first_name']) ? $user['first_name'] : $user['username'],
            '{username}'   => $user['username'],
            '{site_name}'  => $site_name,
            '{date}'       => date('F j, Y')
        ];

        $personal_subject = str_replace(array_keys($tags), array_values($tags), $camp['subject']);
        $personal_body    = str_replace(array_keys($tags), array_values($tags), $camp['body_html']);

        // 3. Channel Routing
        $sent = false;

        // 3. Channel Routing
        $sent = false;

        if ($channel === 'email') {
            
            // --- LINK WRAPPER ENGINE (Tracks Clicks) Safely ---
            $personal_body = preg_replace_callback('/(<a\s+[^>]*href=["\'])([^"\']+)(["\'][^>]*>)/i', function($matches) use ($conn, $log_id, $base_url) {
                $prefix = $matches[1];
                $original_url = $matches[2];
                $suffix = $matches[3];
                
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

            // --- INJECT TRACKING PIXEL (Tracks Opens) ---
            $tracking_pixel = '<img src="' . $base_url . '/track.php?action=open&log_id=' . $log_id . '" width="1" height="1" style="display:none;" alt="" />';
            if (stripos($personal_body, '</body>') !== false) {
                $personal_body = str_ireplace('</body>', $tracking_pixel . '</body>', $personal_body);
            } else {
                $personal_body .= $tracking_pixel;
            }
            
            $sent = send_system_email($user['email'], $personal_subject, $personal_body);
        
        } elseif ($channel === 'whatsapp') {
            // WHATSAPP API ROUTING (Native Meta Integration)
            // Pass the $log_id so the Gateway can save the Meta Webhook Tracking ID
            $sent = WhatsAppGateway::sendMessage($conn, $user['phone_number'], $personal_body, $log_id);
        }

        // 4. Update Log Status
        $final_status = $sent ? 'sent' : 'failed';
        $conn->query("UPDATE communication_logs SET status = '$final_status' WHERE id = $log_id");

        if ($sent) $success_count++; else $fail_count++;
    }

    // E. Finalize Campaign
    $camp_status = ($success_count > 0 || $fail_count == 0) ? 'completed' : 'failed';
    $conn->query("UPDATE campaigns SET status = '$camp_status' WHERE id = $camp_id");
    
    echo "- Finished. Delivered: $success_count | Failed: $fail_count.<br><br>\n";
}

echo "<h3>Queue processing complete.</h3>\n";
?>