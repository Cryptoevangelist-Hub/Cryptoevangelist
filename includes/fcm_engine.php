<?php
// includes/fcm_engine.php

/**
 * 2025 COMPLIANT FIREBASE HTTP v1 SENDER
 * Uses raw PHP OpenSSL to sign JWTs (No Composer required)
 */

function get_google_access_token($jsonKey) {
    $data = json_decode($jsonKey, true);
    if (!$data) return false;

    $header = json_encode(['alg' => 'RS256', 'typ' => 'JWT']);
    $now = time();
    $claim = json_encode([
        'iss' => $data['client_email'],
        'sub' => $data['client_email'],
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging'
    ]);

    // Base64 Url Encode
    $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
    $base64UrlClaim = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($claim));

    // Sign
    $signature = '';
    openssl_sign($base64UrlHeader . "." . $base64UrlClaim, $signature, $data['private_key'], "SHA256");
    $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
    
    $jwt = $base64UrlHeader . "." . $base64UrlClaim . "." . $base64UrlSignature;

    // Exchange JWT for Access Token
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, 'https://oauth2.googleapis.com/token');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $jwt
    ]));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    
    $response = curl_exec($ch);
    curl_close($ch);
    
    $json = json_decode($response, true);
    return $json['access_token'] ?? false;
}

// MAIN FUNCTION: Send to a list of raw tokens (With Image & Link Support)
function send_broadcast_to_tokens($tokens, $title, $body, $url = null, $image_url = null) {
    global $conn;

    // 1. Fetch Service JSON & Get Access Token
    $res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'firebase_service_json'");
    $service_json = $res->fetch_row()[0] ?? '';
    
    $access_token = get_google_access_token($service_json);
    
    if (!$access_token) {
        // Log error silently or echo if debugging
        // echo "CRITICAL FAILURE: Could not generate Google Access Token.";
        return 0;
    }

    // 2. Get Project ID
    $json_data = json_decode($service_json, true);
    $project_id = $json_data['project_id'];
    
    $endpoint = "https://fcm.googleapis.com/v1/projects/$project_id/messages:send";
    
    // Ensure URL is absolute
    $url = $url ?? 'https://' . $_SERVER['HTTP_HOST'];
    $icon_url = 'https://' . $_SERVER['HTTP_HOST'] . '/assets/images/favicon.png';
    
    // 3. Loop and Send
    $ch = curl_init();
    $success_count = 0;
    $deleted_count = 0;
    $debug_errors = [];

    foreach ($tokens as $device_token) {
        
        // Base Notification Structure
        $notificationPayload = [
            'title' => $title,
            'body'  => $body
        ];

        // Add Image if provided
        if (!empty($image_url)) {
            $notificationPayload['image'] = $image_url;
        }

        // Construct Payload with REDUNDANT URLS to ensure click works
        $payload = [
            'message' => [
                'token' => $device_token,
                
                // 1. Visible Notification Part
                'notification' => $notificationPayload,
                
                // 2. Invisible Data Part (CRITICAL FOR CLICKS)
                // Note: All values here MUST be strings
                'data' => [
                    'url' => (string)$url,
                    'click_action' => (string)$url,
                    'image' => (string)$image_url
                ],

                // 3. Android Specifics
                'android' => [
                    'priority' => 'high',
                    'ttl' => '2419200s', // 28 Days retention
                    'notification' => [
                        'default_sound' => true,
                        'channel_id' => 'fcm_default_channel',
                        'click_action' => $url // Native Android handler
                    ]
                ],

                // 4. Web Push Specifics
                'webpush' => [
                    'headers' => [
                        'Urgency' => 'high',
                        'TTL' => '2419200'
                    ],
                    'fcm_options' => [
                        'link' => $url // Native Browser handler
                    ],
                    'notification' => [
                        'icon' => $icon_url,
                        'requireInteraction' => true,
                        'image' => !empty($image_url) ? $image_url : null
                    ]
                ]
            ]
        ];

        curl_setopt($ch, CURLOPT_URL, $endpoint);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $access_token,
            'Content-Type: application/json'
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $response_json = json_decode($response, true);
        
        if ($http_code == 200) {
            $success_count++;
        } 
        elseif ($http_code == 404 || $http_code == 400 || $http_code == 410) {
            // Check specific error codes for dead tokens
            $firebase_error = $response_json['error']['details'][0]['errorCode'] ?? '';
            $status = $response_json['error']['status'] ?? '';
            
            if ($firebase_error === 'UNREGISTERED' || $status === 'NOT_FOUND') {
                $del = $conn->prepare("DELETE FROM user_fcm_tokens WHERE token = ?");
                $del->bind_param("s", $device_token);
                $del->execute();
                $deleted_count++;
            } else {
                 if (count($debug_errors) < 3) $debug_errors[] = "HTTP $http_code: " . ($response_json['error']['message'] ?? 'Unknown');
            }
        }
    }
    
    curl_close($ch);
    
    // Output Errors if any (Only for manual broadcasts page)
    if ($success_count == 0 && !empty($debug_errors) && strpos($_SERVER['PHP_SELF'], 'admin/') !== false) {
        echo "<div class='bg-red-50 border-l-4 border-red-500 text-red-700 p-4 mb-4'>";
        echo "<p class='font-bold'>Broadcast Failed. Details:</p><ul class='list-disc ml-5'>";
        foreach ($debug_errors as $err) echo "<li>$err</li>";
        echo "</ul></div>";
    }

    return $success_count;
}

// Wrapper for single user send (compatibility)
function send_push_notification($user_ids, $title, $body, $url = null, $image_url = null) {
    global $conn;
    if (!is_array($user_ids)) $user_ids = [$user_ids];
    
    $ids_string = implode(',', array_map('intval', $user_ids));
    $tokens = [];
    
    if(!empty($ids_string)) {
        $token_res = $conn->query("SELECT token FROM user_fcm_tokens WHERE user_id IN ($ids_string)");
        while ($row = $token_res->fetch_assoc()) $tokens[] = $row['token'];
    }

    if (empty($tokens)) return 0;
    
    return send_broadcast_to_tokens($tokens, $title, $body, $url, $image_url);
}
?>