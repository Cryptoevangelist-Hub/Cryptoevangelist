<?php
require_once 'db.php';
header('Content-Type: application/manifest+json');

$s = [];
$res = $conn->query("SELECT * FROM system_settings WHERE setting_key LIKE 'pwa_%'");
while ($row = $res->fetch_assoc()) $s[$row['setting_key']] = $row['setting_value'];

$manifest = [
    "name" => $s['pwa_name'] ?? 'Crypto Hub',
    "short_name" => $s['pwa_short_name'] ?? 'Hub',
    "start_url" => "/student-dashboard.php",
    "display" => "standalone",
    "background_color" => $s['pwa_bg_color'] ?? '#ffffff',
    "theme_color" => $s['pwa_theme_color'] ?? '#1e40af',
    "orientation" => "portrait",
    "icons" => [
        [
            "src" => $s['pwa_icon_192'] ?? 'assets/images/logo.png',
            "sizes" => "192x192",
            "type" => "image/png"
        ],
        [
            "src" => $s['pwa_icon_512'] ?? 'assets/images/logo.png',
            "sizes" => "512x512",
            "type" => "image/png"
        ]
    ]
];
echo json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
?>