<?php
/**
 * Bachs.io Payment Gateway Integration Engine
 * Crypto Evangelist Hub / Ezyswap Solutions Limited
 */

if (!defined('BACHS_LOADED')) {
    define('BACHS_LOADED', true);
}

class BachsClient {
    private $conn;
    private $env;
    private $secretKey;
    private $publicKey;
    private $webhookSecret;
    private $baseUrl;

    public function __construct($dbConnection) {
        $this->conn = $dbConnection;
        $this->loadSettings();
    }

    /**
     * Load settings from system_settings table
     */
    private function loadSettings() {
        $settings = [];
        $stmt = $this->conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'bachs_%' OR setting_key = 'payment_environment'");
        if ($stmt) {
            while ($row = $stmt->fetch_assoc()) {
                $settings[$row['setting_key']] = $row['setting_value'];
            }
        }

        $this->env = $settings['payment_environment'] ?? 'test';

        if ($this->env === 'live') {
            $this->secretKey = trim($settings['bachs_live_secret'] ?? '');
            $this->publicKey = trim($settings['bachs_live_public'] ?? '');
            $this->baseUrl   = 'https://api.bachs.io/v1';
        } else {
            $this->secretKey = trim($settings['bachs_sandbox_secret'] ?? '');
            $this->publicKey = trim($settings['bachs_sandbox_public'] ?? '');
            $this->baseUrl   = 'https://sandbox-api.bachs.io/v1';
        }

        $this->webhookSecret = trim($settings['bachs_webhook_secret'] ?? '');
    }

    public function getEnvironment() {
        return $this->env;
    }

    public function isConfigured() {
        return !empty($this->secretKey);
    }

    /**
     * Send HTTP requests to Bachs API
     */
    private function request($endpoint, $method = 'GET', $data = []) {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'Bachs Secret Key is not configured for ' . strtoupper($this->env) . ' environment.'
            ];
        }

        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($endpoint, '/');
        $ch = curl_init($url);

        $headers = [
            'Authorization: Bearer ' . $this->secretKey,
            'Content-Type: application/json',
            'Accept: application/json'
        ];

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if (!empty($data)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            return [
                'success' => false,
                'message' => 'cURL Error: ' . $curlError
            ];
        }

        $decoded = json_decode($response, true);

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'success' => true,
                'data'    => $decoded
            ];
        }

        return [
            'success'   => false,
            'http_code' => $httpCode,
            'message'   => $decoded['message'] ?? $decoded['detail'] ?? 'Bachs API Error (' . $httpCode . ')',
            'raw'       => $decoded
        ];
    }

    /**
     * Generate unique Order Reference (e.g. CEH-84920)
     */
    public static function generateOrderRef($prefix = 'CEH-') {
        return $prefix . strtoupper(bin2hex(random_bytes(3))) . mt_rand(100, 999);
    }

    /**
     * Create a Bachs Checkout Session
     */
    public function createCheckoutSession(array $params) {
        // Bachs requires pricing as an object for dynamic checkout amounts
        $payload = [
            'customer' => [
                'email' => $params['email'],
                'name'  => $params['name'] ?? ''
            ],
            'pricing' => [
                'currency' => strtoupper($params['currency'] ?? 'NGN'),
                'amount'   => strval(number_format((float)$params['amount'], 2, '.', ''))
            ],
            'reference'   => $params['reference'],
            'success_url' => $params['success_url'],
            'cancel_url'  => $params['cancel_url'],
            'metadata'    => array_merge([
                'platform'  => 'Crypto Evangelist Hub',
                'order_ref' => $params['reference']
            ], $params['metadata'] ?? [])
        ];

        // Specific payment methods if supplied (e.g. ['bank_transfer', 'card'])
        if (!empty($params['payment_methods'])) {
            $payload['payment_methods'] = $params['payment_methods'];
        }

        return $this->request('checkout-sessions', 'POST', $payload);
    }

    /**
     * Verify Payment status by Reference or Payment ID
     */
    public function verifyPayment($referenceOrId) {
        return $this->request('payments/' . urlencode($referenceOrId), 'GET');
    }

    /**
     * Webhook Signature Verification
     */
    public function verifyWebhookSignature($rawPayload, $signatureHeader) {
        if (empty($this->webhookSecret) || empty($signatureHeader)) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawPayload, $this->webhookSecret);
        return hash_equals($expected, $signatureHeader);
    }
}