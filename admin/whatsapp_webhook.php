<?php
// whatsapp_webhook.php - Root Directory
// Listens to Meta's WhatsApp Cloud API for message statuses (Delivered, Read, Failed).

require_once 'db.php';

// The secure token Meta uses to verify this endpoint belongs to you.
$verify_token = "CE_WA_WEBHOOK_2026"; 

// =========================================================================
// 1. META ENDPOINT VERIFICATION (GET)
// When you add this URL to the Meta Developer Portal, Meta sends a GET request.
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode = $_GET['hub_mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? '';
    $challenge = $_GET['hub_challenge'] ?? '';

    if ($mode === 'subscribe' && $token === $verify_token) {
        // Meta requires us to reply with the exact challenge code and a 200 OK
        http_response_code(200);
        echo $challenge;
        exit;
    } else {
        http_response_code(403);
        exit;
    }
}

// =========================================================================
// 2. MESSAGE STATUS PROCESSING (POST)
// Meta sends a POST request every time a message status changes.
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // Meta expects a 200 OK immediately, so we capture data quickly.
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (isset($data['object']) && $data['object'] === 'whatsapp_business_account') {
        
        foreach ($data['entry'] as $entry) {
            foreach ($entry['changes'] as $change) {
                $value = $change['value'];
                
                // We only care about Status Updates (Delivered, Read, Failed)
                if (isset($value['statuses'])) {
                    foreach ($value['statuses'] as $status) {
                        
                        $wamid = $conn->real_escape_string($status['id']); // The unique Meta ID we saved in Phase 1
                        $state = $status['status']; // 'sent', 'delivered', 'read', 'failed'
                        $timestamp = intval($status['timestamp']); // Unix timestamp
                        
                        // --- SMART DATABASE UPDATING ---
                        
                        if ($state === 'read') {
                            // If read, update status and set opened_at to the exact second they read it.
                            $conn->query("UPDATE communication_logs SET status = 'read', opened_at = FROM_UNIXTIME($timestamp) WHERE meta_message_id = '$wamid' AND status != 'read'");
                        
                        } elseif ($state === 'delivered') {
                            // Only update to delivered if they haven't already read it (to prevent backwards overwriting)
                            $conn->query("UPDATE communication_logs SET status = 'delivered' WHERE meta_message_id = '$wamid' AND status NOT IN ('read', 'delivered')");
                        
                        } elseif ($state === 'failed') {
                            $conn->query("UPDATE communication_logs SET status = 'failed' WHERE meta_message_id = '$wamid'");
                        }
                    }
                }
            }
        }
    }

    // Always respond 200 OK so Meta doesn't think the server is dead and disable the webhook.
    http_response_code(200);
    exit;
}
?>