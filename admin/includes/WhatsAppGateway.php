<?php
// admin/includes/WhatsAppGateway.php
// Handles native communication with Meta's WhatsApp Cloud API

class WhatsAppGateway {

    /**
     * Formats a phone number for the WhatsApp API.
     * Meta requires numbers to be in international format WITHOUT the '+' sign.
     * Specifically handles Nigerian formatting dynamically based on context.
     * 
     * @param string $phone The raw phone number from the database
     * @return string The formatted phone number (e.g., 2348095878020)
     */
    public static function formatPhoneNumber($phone) {
        // 1. Strip all non-numeric characters (spaces, dashes, plus signs, brackets)
        $clean_phone = preg_replace('/[^0-9]/', '', $phone);

        // 2. Nigerian Number Smart Formatting
        // If it starts with '0' and is exactly 11 digits long (e.g., 08095878020)
        if (substr($clean_phone, 0, 1) === '0' && strlen($clean_phone) == 11) {
            // Replace the leading '0' with '234'
            $clean_phone = '234' . substr($clean_phone, 1);
        }

        // If for some reason a user typed a 10-digit number without the 0 or 234 (e.g. 8095878020)
        if (strlen($clean_phone) == 10 && substr($clean_phone, 0, 1) !== '0') {
            $clean_phone = '234' . $clean_phone;
        }

        return $clean_phone;
    }

   /**
     * Sends a message via Meta WhatsApp Cloud API and logs the Meta Message ID
     * 
     * @param mysqli $conn Database connection
     * @param string $to_phone The recipient's raw phone number
     * @param string $message The formatted text message
     * @param int $log_id The ID of the communication_log (so we can attach the Meta ID)
     * @return bool True on success, False on failure
     */
    public static function sendMessage($conn, $to_phone, $message, $log_id = 0) {
        
        $settings = [];
        $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('wa_phone_number_id', 'wa_access_token')");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $settings[$row['setting_key']] = $row['setting_value'];
            }
        }

        $phone_number_id = $settings['wa_phone_number_id'] ?? '';
        $access_token = $settings['wa_access_token'] ?? '';

        if (empty($phone_number_id) || empty($access_token)) {
            error_log("WhatsApp API Error: Missing Credentials.");
            return false;
        }

        $formatted_phone = self::formatPhoneNumber($to_phone);
        if (empty($formatted_phone)) return false;

        $url = "https://graph.facebook.com/v18.0/{$phone_number_id}/messages";

        $payload = [
            "messaging_product" => "whatsapp",
            "recipient_type" => "individual",
            "to" => $formatted_phone,
            "type" => "text",
            "text" => [
                "preview_url" => true,
                "body" => $message
            ]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer {$access_token}",
            "Content-Type: application/json"
        ]);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http_code == 200) {
            // SUCCESS: Parse Meta's response to get the exact Message ID (wamid)
            $res_data = json_decode($response, true);
            if (isset($res_data['messages'][0]['id']) && $log_id > 0) {
                $wamid = $conn->real_escape_string($res_data['messages'][0]['id']);
                // Save the wamid to our database log!
                $conn->query("UPDATE communication_logs SET meta_message_id = '$wamid' WHERE id = $log_id");
            }
            return true;
        } else {
            error_log("WhatsApp API Error: $response");
            return false;
        }
    }
}
?>