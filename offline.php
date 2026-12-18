<?php
// offline.php
require_once 'db.php';

// Fetch the custom offline message from the database
// If DB fails or key is missing, fall back to a default message
$content = "<h1>No Internet Connection</h1><p>Please check your connection and try again to access your crypto hub.</p>";

if (isset($conn)) {
    $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'pwa_offline_content'");
    if ($stmt) {
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res->num_rows > 0) {
            $row = $res->fetch_assoc();
            if (!empty($row['setting_value'])) {
                $content = $row['setting_value'];
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>You are Offline</title>
    
    <!-- Favicon -->
    <link href="assets/images/favicon.png" rel="icon" type="image/png">

    <!-- CSS (These are cached by the Service Worker) -->
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">

    <style>
        body {
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            text-align: center;
            background-color: #f3f4f6;
            margin: 0;
            font-family: 'Inter', sans-serif;
        }
        .offline-card {
            background: white;
            padding: 40px;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
            max-width: 400px;
            width: 90%;
        }
        .icon-wrapper {
            background: #eff6ff;
            color: #2563eb;
            width: 80px;
            height: 80px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 20px auto;
            font-size: 32px;
        }
        /* Handle Night Mode Preference automatically if OS is dark */
        @media (prefers-color-scheme: dark) {
            body { background-color: #111827; }
            .offline-card { background-color: #1f2937; color: #f3f4f6; }
            .icon-wrapper { background-color: #374151; color: #60a5fa; }
        }
    </style>
</head>
<body>

    <div class="offline-card">
        <div class="icon-wrapper">
            <!-- Simple SVG for Wifi Off -->
            <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="1" y1="1" x2="23" y2="23"></line>
                <path d="M16.72 11.06A10.94 10.94 0 0 1 19 12.55"></path>
                <path d="M5 12.55a10.94 10.94 0 0 1 5.17-2.39"></path>
                <path d="M10.71 5.05A16 16 0 0 1 22.58 9"></path>
                <path d="M1.42 9a15.91 15.91 0 0 1 4.7-2.88"></path>
                <path d="M8.53 16.11a6 6 0 0 1 6.95 0"></path>
                <line x1="12" y1="20" x2="12.01" y2="20"></line>
            </svg>
        </div>

        <div class="prose prose-sm mx-auto mb-6 text-gray-600 dark:text-gray-300">
            <!-- Dynamic Content from Admin Settings -->
            <?php echo $content; ?>
        </div>

        <button onclick="window.location.reload()" class="bg-blue-600 text-white px-8 py-3 rounded-full font-bold shadow-lg hover:bg-blue-700 transition transform hover:-translate-y-0.5 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 w-full">
            Try Again
        </button>
    </div>

</body>
</html>