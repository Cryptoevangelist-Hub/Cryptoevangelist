<?php
session_start();
require_once '../db.php';

// -----------------------------------------------------------------------------
// 1. SECURITY & AUTHORIZATION
// -----------------------------------------------------------------------------
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// Ensure only Admin or Instructor can access (Strictly speaking, usually only Admin)
// We fetch role to be sure
$user_id = $_SESSION['user_id'];
$role_stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
$role_stmt->bind_param("i", $user_id);
$role_stmt->execute();
$user_role = $role_stmt->get_result()->fetch_assoc()['role'];

if ($user_role !== 'Admin') {
    die("Access Denied. You do not have permission to access system settings.");
}

$message = "";

// -----------------------------------------------------------------------------
// 2. HELPER FUNCTION: UPDATE SETTING
// -----------------------------------------------------------------------------
// Uses INSERT ... ON DUPLICATE KEY UPDATE to handle both new and existing settings
function updateSetting($conn, $key, $value) {
    // Sanitize
    $value = trim($value); 
    $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?");
    $stmt->bind_param("sss", $key, $value, $value);
    return $stmt->execute();
}

// -----------------------------------------------------------------------------
// 3. HANDLE FORM SUBMISSIONS
// -----------------------------------------------------------------------------
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // --- PARTNERS/SPONSORS HANDLER ---
    if (isset($_POST['save_partners'])) {
        
        // Loop through 8 possible slots
        for ($i = 1; $i <= 8; $i++) {
            $inputName = "partner_logo_" . $i;
            
            if (isset($_FILES[$inputName]) && $_FILES[$inputName]['error'] == 0) {
                $target_dir = "../assets/images/partners/";
                if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
                
                // Rename to partner_1.png, partner_2.png etc to keep it clean
                $ext = strtolower(pathinfo($_FILES[$inputName]["name"], PATHINFO_EXTENSION));
                $filename = "partner_" . $i . "_" . time() . "." . $ext;
                $target_file = $target_dir . $filename;
                
                $allowed = ['jpg', 'jpeg', 'png', 'webp', 'svg'];
                
                if(in_array($ext, $allowed)) {
                    if (move_uploaded_file($_FILES[$inputName]["tmp_name"], $target_file)) {
                        updateSetting($conn, $inputName, "assets/images/partners/" . $filename);
                    }
                }
            }
            
            // Allow deleting (if checkbox checked)
            if (isset($_POST['delete_partner_' . $i])) {
                updateSetting($conn, $inputName, '');
            }
        }
        
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Partners Updated!</div>';
    }
    
    // --- TEAM MEMBERS HANDLER (Added Feature) ---
    if (isset($_POST['save_team'])) {
        
        for ($i = 1; $i <= 5; $i++) {
            $nameKey = "team_name_" . $i;
            $roleKey = "team_role_" . $i;
            $imgKey  = "team_image_" . $i;
            
            // 1. Save Text Fields
            updateSetting($conn, $nameKey, $_POST[$nameKey]);
            updateSetting($conn, $roleKey, $_POST[$roleKey]);

            // 2. Handle Image Upload
            if (isset($_FILES[$imgKey]) && $_FILES[$imgKey]['error'] == 0) {
                $target_dir = "../assets/images/team/";
                if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
                
                // Rename file to team_1.jpg, team_2.jpg etc.
                $ext = strtolower(pathinfo($_FILES[$imgKey]["name"], PATHINFO_EXTENSION));
                $filename = "member_" . $i . "_" . time() . "." . $ext;
                $target_file = $target_dir . $filename;
                
                $allowed = ['jpg', 'jpeg', 'png', 'webp'];
                
                if(in_array($ext, $allowed)) {
                    if (move_uploaded_file($_FILES[$imgKey]["tmp_name"], $target_file)) {
                        updateSetting($conn, $imgKey, "assets/images/team/" . $filename);
                    }
                }
            }

            // 3. Delete Image Logic
            if (isset($_POST['delete_team_img_' . $i])) {
                updateSetting($conn, $imgKey, '');
            }
        }
        
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Team Members Updated Successfully!</div>';
    }
	
	// --- ABOUT US PAGE VISUALS HANDLER ---
    if (isset($_POST['save_about_visuals'])) {
        function uploadAboutImage($inputName, $dbKey) {
            global $conn;
            if (isset($_FILES[$inputName]) && $_FILES[$inputName]['error'] == 0) {
                $target_dir = "../assets/images/about/";
                if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
                
                $filename = time() . "_" . $inputName . "_" . basename($_FILES[$inputName]["name"]);
                $target_file = $target_dir . $filename;
                
                $ext = strtolower(pathinfo($target_file, PATHINFO_EXTENSION));
                if(in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                    if (move_uploaded_file($_FILES[$inputName]["tmp_name"], $target_file)) {
                        $db_path = "assets/images/about/" . $filename;
                        updateSetting($conn, $dbKey, $db_path);
                    }
                }
            }
        }

        uploadAboutImage('about_hero_image', 'about_hero_image');
        uploadAboutImage('about_team_image', 'about_team_image');
        uploadAboutImage('about_drive_image_1', 'about_drive_image_1');
        uploadAboutImage('about_drive_image_2', 'about_drive_image_2');
        
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">About Us Images Updated Successfully!</div>';
    }

    // --- A. GENERAL SETTINGS ---
    if (isset($_POST['save_general'])) {
        $logo_upload_err = false;

        // Handle Logo Upload
        if (isset($_FILES['site_logo']) && $_FILES['site_logo']['error'] == 0) {
            $allowed = ['jpg', 'jpeg', 'png', 'svg', 'webp'];
            $ext = strtolower(pathinfo($_FILES['site_logo']['name'], PATHINFO_EXTENSION));
            
            if (in_array($ext, $allowed)) {
                $target_dir = "../assets/images/";
                if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
                
                // Unique name to avoid caching issues
                $filename = "logo_" . time() . "." . $ext;
                $target_file = $target_dir . $filename;
                
                if (move_uploaded_file($_FILES['site_logo']['tmp_name'], $target_file)) {
                    // Save relative path for DB
                    updateSetting($conn, 'site_logo', "assets/images/" . $filename);
                } else {
                    $logo_upload_err = true;
                }
            } else {
                $logo_upload_err = true;
            }
        }

        updateSetting($conn, 'site_title', $_POST['site_title']);
        updateSetting($conn, 'site_name', $_POST['site_name']);
        updateSetting($conn, 'site_description', $_POST['site_description']);
        updateSetting($conn, 'site_keywords', $_POST['site_keywords']);
        updateSetting($conn, 'verify_email', $_POST['verify_email']);

        if ($logo_upload_err) {
            $message = '<div class="bg-yellow-100 border-l-4 border-yellow-500 text-yellow-700 p-4 mb-4">Settings saved, but Logo upload failed (Invalid format or permission error).</div>';
        } else {
            $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">General Settings Updated Successfully!</div>';
        }
    }

    // --- B. SYSTEM CONFIGURATION ---
    if (isset($_POST['save_config'])) {
        // Checkboxes return 'on' if checked, or nothing if unchecked. We store 1 or 0.
        $maintenance = isset($_POST['maintenance_mode']) ? '1' : '0';
        $comments_global = isset($_POST['comments_enabled']) ? '1' : '0';
        $registration = isset($_POST['allow_registrations']) ? '1' : '0';

        updateSetting($conn, 'maintenance_mode', $maintenance);
        updateSetting($conn, 'comments_enabled', $comments_global);
        updateSetting($conn, 'allow_registrations', $registration);
        updateSetting($conn, 'default_language', $_POST['default_language']);
        updateSetting($conn, 'contact_email', $_POST['contact_email']);
        updateSetting($conn, 'timezone', $_POST['timezone']);
		updateSetting($conn, 'linkedin_share_caption', $_POST['linkedin_share_caption']);

        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">System Configuration Updated!</div>';
    }

   // --- C. NEWS & AUTOMATION ---
    if (isset($_POST['save_news'])) {
        updateSetting($conn, 'rss_feed_urls', trim($_POST['rss_feed_urls']));
        updateSetting($conn, 'news_import_limit', intval($_POST['news_import_limit']));
        updateSetting($conn, 'show_news_source', isset($_POST['show_news_source']) ? '1' : '0');
        
        // NEW AUTOMATION SETTINGS
        updateSetting($conn, 'rss_auto_enabled', isset($_POST['rss_auto_enabled']) ? '1' : '0');
        updateSetting($conn, 'rss_fetch_interval', intval($_POST['rss_fetch_interval']));
        updateSetting($conn, 'rss_default_category', $_POST['rss_default_category']);
        updateSetting($conn, 'rss_smart_category', isset($_POST['rss_smart_category']) ? '1' : '0');

        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">News Automation Settings Saved!</div>';
    }

    // --- D. SOCIAL LOGIN KEYS ---
    if (isset($_POST['save_social'])) {
        updateSetting($conn, 'fb_app_id', $_POST['fb_app_id']);
        updateSetting($conn, 'fb_app_secret', $_POST['fb_app_secret']);
        updateSetting($conn, 'google_client_id', $_POST['google_client_id']);
        updateSetting($conn, 'google_client_secret', $_POST['google_client_secret']);
        
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Social API Keys Updated!</div>';
    }
    
    // --- FIREBASE SETTINGS HANDLER ---
    if (isset($_POST['save_firebase'])) {
        // Backend (Service Account) - Keep as one block
        updateSetting($conn, 'firebase_service_json', trim($_POST['firebase_service_json']));
        
        // Frontend (Client Config) - Split into fields
        updateSetting($conn, 'fb_api_key', trim($_POST['fb_api_key']));
        updateSetting($conn, 'fb_auth_domain', trim($_POST['fb_auth_domain']));
        updateSetting($conn, 'fb_project_id', trim($_POST['fb_project_id']));
        updateSetting($conn, 'fb_storage_bucket', trim($_POST['fb_storage_bucket']));
        updateSetting($conn, 'fb_messaging_sender_id', trim($_POST['fb_messaging_sender_id']));
        updateSetting($conn, 'fb_app_id', trim($_POST['fb_app_id']));
        updateSetting($conn, 'fb_vapid_key', trim($_POST['fb_vapid_key']));
        
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Firebase Configuration Saved!</div>';
    }
	
	// --- WHATSAPP API HANDLER ---
    if (isset($_POST['save_whatsapp'])) {
        updateSetting($conn, 'wa_phone_number_id', trim($_POST['wa_phone_number_id']));
        updateSetting($conn, 'wa_access_token', trim($_POST['wa_access_token']));
        
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">WhatsApp API Credentials Saved Successfully!</div>';
    }
	
	// --- LIVE CHAT HANDLER (Phase 1) ---
    if (isset($_POST['save_livechat'])) {
        updateSetting($conn, 'chat_provider', $_POST['chat_provider']);
        updateSetting($conn, 'chat_site_id', trim($_POST['chat_site_id']));
        
        $message = '<div class="bg-blue-100 border-l-4 border-blue-500 text-blue-700 p-4 mb-4 font-bold flex items-center gap-2"><ion-icon name="checkmark-circle"></ion-icon> Live Chat Configuration Saved!</div>';
    }

    // --- E. PAYMENT & CRYPTO ---
    if (isset($_POST['save_payment'])) {
        updateSetting($conn, 'currency', $_POST['currency']);
        updateSetting($conn, 'currency_symbol', $_POST['currency_symbol']);
        
        // Crypto
        updateSetting($conn, 'wallet_btc', $_POST['wallet_btc']);
        updateSetting($conn, 'wallet_eth', $_POST['wallet_eth']);
        updateSetting($conn, 'wallet_usdt', $_POST['wallet_usdt']);
        
        // Gateways
        updateSetting($conn, 'stripe_key', $_POST['stripe_key']);
        updateSetting($conn, 'stripe_secret', $_POST['stripe_secret']);
        updateSetting($conn, 'paypal_client_id', $_POST['paypal_client_id']);
        updateSetting($conn, 'paypal_secret', $_POST['paypal_secret']);

        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Payment & Wallet Addresses Updated!</div>';
    }
    
    if (isset($_POST['save_email'])) {
    updateSetting($conn, 'smtp_host', $_POST['smtp_host']);
    updateSetting($conn, 'smtp_port', $_POST['smtp_port']);
    updateSetting($conn, 'smtp_user', $_POST['smtp_user']);
    updateSetting($conn, 'smtp_pass', $_POST['smtp_pass']);
    updateSetting($conn, 'smtp_encryption', $_POST['smtp_encryption']);
    updateSetting($conn, 'email_from_name', $_POST['email_from_name']);
    updateSetting($conn, 'email_from_address', $_POST['email_from_address']);
    $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Email Settings Saved!</div>';
}
if (isset($_POST['save_templates'])) {
    updateSetting($conn, 'email_enroll_subject', $_POST['email_enroll_subject']);
    updateSetting($conn, 'email_enroll_body', $_POST['email_enroll_body']);
    updateSetting($conn, 'email_cert_subject', $_POST['email_cert_subject']);
    updateSetting($conn, 'email_cert_body', $_POST['email_cert_body']);
    
    // NEW: Welcome Email Settings
    updateSetting($conn, 'email_welcome_subject', $_POST['email_welcome_subject']);
    updateSetting($conn, 'email_welcome_body', $_POST['email_welcome_body']);
    updateSetting($conn, 'welcome_tutorial_link', $_POST['welcome_tutorial_link']);
    
    $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Email Templates Updated!</div>';
}
if (isset($_POST['save_pwa'])) {
    updateSetting($conn, 'pwa_name', $_POST['pwa_name']);
    updateSetting($conn, 'pwa_short_name', $_POST['pwa_short_name']);
    updateSetting($conn, 'pwa_theme_color', $_POST['pwa_theme_color']);
    updateSetting($conn, 'pwa_bg_color', $_POST['pwa_bg_color']);
    updateSetting($conn, 'pwa_offline_content', $_POST['pwa_offline_content']);
    updateSetting($conn, 'pwa_status', isset($_POST['pwa_status']) ? '1' : '0');
    updateSetting($conn, 'pwa_position', $_POST['pwa_position']);
    updateSetting($conn, 'pwa_install_text', $_POST['pwa_install_text']);
    updateSetting($conn, 'pwa_offline_page', $_POST['pwa_offline_page']);

    // Cache-Busting Upload Logic
    $uploadPwaIcon = function($fileInput, $targetPrefix) {
        if (isset($_FILES[$fileInput]) && $_FILES[$fileInput]['error'] == 0) {
            $target_dir = "../assets/images/pwa/";
            if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
            
            // Get correct extension (png, jpg, etc) and append timestamp to force browser update
            $ext = strtolower(pathinfo($_FILES[$fileInput]["name"], PATHINFO_EXTENSION));
            $filename = $targetPrefix . "_" . time() . "." . $ext;
            
            if (move_uploaded_file($_FILES[$fileInput]['tmp_name'], $target_dir . $filename)) {
                return "assets/images/pwa/" . $filename;
            }
        }
        return false;
    };

    if($path = $uploadPwaIcon('icon_192', 'icon-192')) updateSetting($conn, 'pwa_icon_192', $path);
    if($path = $uploadPwaIcon('icon_512', 'icon-512')) updateSetting($conn, 'pwa_icon_512', $path);
    if($path = $uploadPwaIcon('icon_apple', 'icon-apple')) updateSetting($conn, 'pwa_icon_apple', $path);
    
    $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">PWA Configuration Saved!</div>';
}

// --- SOCIAL MEDIA & UI LIMITS HANDLER ---
    if (isset($_POST['save_social_ui'])) {
        // We use trim() and ensure they are saved as strings
        updateSetting($conn, 'social_youtube', trim($_POST['social_youtube']));
        updateSetting($conn, 'social_tiktok', trim($_POST['social_tiktok']));
        updateSetting($conn, 'social_whatsapp', trim($_POST['social_whatsapp']));
        updateSetting($conn, 'social_instagram', trim($_POST['social_instagram']));
        updateSetting($conn, 'social_x', trim($_POST['social_x']));
        updateSetting($conn, 'social_linkedin', trim($_POST['social_linkedin']));
        updateSetting($conn, 'testimonial_limit', (int)$_POST['testimonial_limit']);
        
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Social Links & UI Settings Saved!</div>';
    }
// --- HOMEPAGE IMAGES HANDLER ---
    if (isset($_POST['save_home_visuals'])) {
        // Helper to upload
        function uploadHomeImage($inputName, $dbKey) {
            global $conn;
            if (isset($_FILES[$inputName]) && $_FILES[$inputName]['error'] == 0) {
                $target_dir = "../assets/images/hero/";
                if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
                
                $filename = time() . "_" . $inputName . "_" . basename($_FILES[$inputName]["name"]);
                $target_file = $target_dir . $filename;
                
                // Allow standard images
                $ext = strtolower(pathinfo($target_file, PATHINFO_EXTENSION));
                if(in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                    if (move_uploaded_file($_FILES[$inputName]["tmp_name"], $target_file)) {
                        $db_path = "assets/images/hero/" . $filename;
                        updateSetting($conn, $dbKey, $db_path);
                    }
                }
            }
        }

        uploadHomeImage('home_image_1', 'home_image_1');
        uploadHomeImage('home_image_2', 'home_image_2');
        uploadHomeImage('home_image_3', 'home_image_3');
        
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Homepage Images Updated!</div>';
    }
}

// -----------------------------------------------------------------------------
// 4. FETCH ALL SETTINGS
// -----------------------------------------------------------------------------
$settings = [];
$sql = "SELECT * FROM system_settings";
$result = $conn->query($sql);
while($row = $result->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

// Default fallbacks to prevent "Undefined index" notices
$s = function($key) use ($settings) {
    return isset($settings[$key]) ? htmlspecialchars($settings[$key]) : '';
};
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>System Settings - Courseplus Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <!-- Night Mode Custom CSS -->
    <style>
        /* 1. Base Backgrounds */
        html.night-mode body, 
        html.night-mode .bg-white, 
        html.night-mode .main_content {
            background-color: #1f2937 !important; /* Dark Slate */
            color: #f3f4f6 !important;
        }

        /* 2. Inputs & Forms */
        html.night-mode input, 
        html.night-mode select, 
        html.night-mode textarea,
        html.night-mode .shadow-sm {
            background-color: #111827 !important; /* Very Dark Blue */
            color: #ffffff !important;
            border-color: #374151 !important;
        }

        /* 3. Email Template Containers (The Gray Boxes) */
        html.night-mode .bg-gray-50, 
        html.night-mode .bg-gray-100 { 
            background-color: #111827 !important; 
            border-color: #374151 !important; 
        }

        /* 4. Shortcode Guide (The Yellow Box) */
        html.night-mode .bg-yellow-50 {
            background-color: #422006 !important; /* Dark Brown */
            border-color: #713f12 !important;
            color: #fde047 !important; /* Bright Yellow Text */
        }
        
        /* 5. Text Color Overrides */
        html.night-mode .text-gray-500, 
        html.night-mode .text-gray-600, 
        html.night-mode label {
            color: #9ca3af !important; /* Light Grey */
        }

        /* Headers */
        html.night-mode h3, 
        html.night-mode h4 { 
            color: #ffffff !important; 
        }
        
        /* Colored Titles (Blue/Green headers) */
        html.night-mode .text-blue-600 { color: #60a5fa !important; } /* Lighter Blue */
        html.night-mode .text-green-600 { color: #4ade80 !important; } /* Lighter Green */
        html.night-mode .text-yellow-800 { color: #fde047 !important; }
        
        /* Tabs Borders */
        html.night-mode .border-b { border-color: #374151 !important; }
		/* --- PREMIUM TABS STYLING --- */
        .hide-scrollbar::-webkit-scrollbar { display: none; }
        .hide-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
        
        .premium-tabs .uk-active a {
            background-color: #ffffff !important;
            color: #2563eb !important;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            border-color: #e5e7eb;
        }
        
        /* Night Mode Tabs */
        html.night-mode .premium-tabs .uk-active a {
            background-color: #1f2937 !important;
            color: #60a5fa !important;
            box-shadow: 0 1px 3px rgba(0,0,0,0.5);
            border-color: #374151;
        }
        
        html.night-mode .premium-tabs a:hover:not(.uk-active a) {
            background-color: #111827 !important;
            color: #d1d5db !important;
        }
    </style>

   <!-- TinyMCE Rich Text Editor -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js" referrerpolicy="origin"></script>
    <script>
        // Check for Night Mode
        var isNight = localStorage.getItem('gmtNightMode');
        
        // Initialize TinyMCE
        tinymce.init({
            selector: '.tiny-editor', 
            height: 300,
            menubar: false,
            skin: isNight ? 'oxide-dark' : 'oxide',
            content_css: isNight ? 'dark' : 'default',
            plugins: 'link lists image code',
            toolbar: 'undo redo | bold italic underline | bullist numlist | link code',
            setup: function (editor) {
                editor.on('change', function () {
                    editor.save(); 
                });
            }
        });
        
        if (isNight) { document.documentElement.className += ' night-mode'; }

        // --- FIXED TAB SWITCHER LOGIC ---
        document.addEventListener("DOMContentLoaded", function() {
            
            // 1. Define the switching function
            function activeTabFromHash() {
                var hash = window.location.hash; // e.g. "#2"
                if (hash) {
                    var index = parseInt(hash.replace('#', ''));
                    if (!isNaN(index)) {
                        // Target the specific ID we added
                        var element = document.getElementById('settings_nav');
                        if(element) {
                            UIkit.switcher(element).show(index);
                            
                            // Scroll to top so user sees the tab content
                            window.scrollTo(0, 0);
                        }
                    }
                }
            }

            // 2. Run it slightly delayed to ensure UIkit is ready
            setTimeout(activeTabFromHash, 100);

            // 3. Listen for sidebar clicks without reload
            window.addEventListener('hashchange', activeTabFromHash);
        });
    </script>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <!-- 1. Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <div class="flex justify-between items-center mb-6">
                    <h3 class="text-2xl font-bold"> System Settings </h3>
                </div>

                <?php echo $message; ?>

                <div class="bg-white rounded-md shadow-md">
                    
                    <!-- Tabs Navigation (Premium UI) -->
                    <div class="bg-gray-50 dark:bg-[#0b0f1a] border-b border-gray-200 dark:border-gray-800 rounded-t-md p-3">
                        <div class="overflow-x-auto hide-scrollbar">
                            <ul id="settings_nav" class="premium-tabs flex gap-2 min-w-max" uk-switcher="connect: #settings-tabs; animation: uk-animation-fade">
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="information-circle-outline" class="text-lg"></ion-icon> Website Info
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="options-outline" class="text-lg"></ion-icon> Configuration
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="newspaper-outline" class="text-lg"></ion-icon> News Automation
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="people-circle-outline" class="text-lg"></ion-icon> Social Login
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="mail-outline" class="text-lg"></ion-icon> Email & SMTP
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-green-600 hover:bg-green-50 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="logo-whatsapp" class="text-lg text-green-500"></ion-icon> WhatsApp API
                                </a></li>
								
			
								
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="color-palette-outline" class="text-lg"></ion-icon> Email Templates
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="notifications-outline" class="text-lg"></ion-icon> Push Notifications
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="wallet-outline" class="text-lg"></ion-icon> Payment & Crypto
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="phone-portrait-outline" class="text-lg"></ion-icon> PWA & Mobile
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="image-outline" class="text-lg"></ion-icon> Homepage Visuals
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="business-outline" class="text-lg"></ion-icon> Partners
                                </a></li>
                                
                                <li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
                                    <ion-icon name="people-outline" class="text-lg"></ion-icon> About Us Team
                                </a></li>
								
								<li><a href="#" class="flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 transition-all border border-transparent dark:text-gray-400">
								<ion-icon name="share-social-outline" class="text-lg"></ion-icon> Socials & Limits
								</a></li>
								
								<li><a href="#" class="lg:px-4 text-blue-600 font-bold"><ion-icon name="chatbubbles" class="mr-1"></ion-icon> Live Chat API</a></li>
                                
                            </ul>
                        </div>
                    </div>

                    <!-- Tabs Content -->
                    <ul id="settings-tabs" class="uk-switcher">
                        
                        <!-- TAB 1: WEBSITE INFO -->
                        <li>
                            <form method="POST" enctype="multipart/form-data" class="p-8">
                                <div class="grid sm:grid-cols-3 align-items-baseline sm:gap-6 gap-2">
                                    
                                    <label class="font-medium">Website Name <span class="text-red-500">*</span></label>
                                    <div class="col-span-2">
                                        <input type="text" name="site_name" value="<?php echo $s('site_name'); ?>" class="shadow-sm with-border w-full p-2 border rounded" required>
                                        <p class="text-xs text-gray-500 mt-1">Appears in emails and copyright footer.</p>
                                    </div>

                                    <label class="font-medium">Site Title</label>
                                    <div class="col-span-2">
                                        <input type="text" name="site_title" value="<?php echo $s('site_title'); ?>" class="shadow-sm with-border w-full p-2 border rounded">
                                        <p class="text-xs text-gray-500 mt-1">Appears in the browser tab.</p>
                                    </div>

                                    <label class="font-medium">Logo</label>
                                    <div class="col-span-2">
                                        <?php if($s('site_logo')): ?>
                                            <div class="mb-3 p-2 bg-gray-50 border rounded inline-block">
                                                <img src="../<?php echo $s('site_logo'); ?>" class="h-10">
                                            </div>
                                        <?php endif; ?>
                                        <input type="file" name="site_logo" class="border p-2 w-full rounded">
                                        <p class="text-xs text-gray-500 mt-1">Recommended size: 150x50px. PNG or SVG.</p>
                                    </div>

                                    <label class="font-medium self-start">Meta Description</label>
                                    <div class="col-span-2">
                                        <textarea name="site_description" rows="3" class="shadow-sm with-border w-full p-2 border rounded"><?php echo $s('site_description'); ?></textarea>
                                    </div>

                                    <label class="font-medium">Meta Keywords</label>
                                    <div class="col-span-2">
                                        <input type="text" name="site_keywords" value="<?php echo $s('site_keywords'); ?>" class="shadow-sm with-border w-full p-2 border rounded">
                                    </div>

                                    <label class="font-medium">Email Verification</label>
                                    <div class="col-span-2">
                                        <select name="verify_email" class="border rounded p-2 w-full shadow-sm">
                                            <option value="1" <?php echo ($s('verify_email') == '1') ? 'selected' : ''; ?>>Required</option>
                                            <option value="0" <?php echo ($s('verify_email') == '0') ? 'selected' : ''; ?>>Disabled (Auto-verify)</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="mt-8 text-right border-t pt-4">
                                    <button type="submit" name="save_general" class="bg-blue-600 text-white px-6 py-2.5 rounded font-medium shadow hover:bg-blue-700 transition">Save General Settings</button>
                                </div>
                            </form>
                        </li>

                        <!-- TAB 2: CONFIGURATION -->
                        <li>
                            <form method="POST" class="p-8">
                                <div class="space-y-8">
                                    
                                    <!-- Global Switches -->
                                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                        <div class="flex justify-between items-center border p-4 rounded bg-gray-50">
                                            <div>
                                                <h4 class="font-semibold text-gray-700">Maintenance Mode</h4>
                                                <div class="text-sm text-gray-500">Put site offline for students.</div>
                                            </div>
                                            <label class="switch">
                                                <input type="checkbox" name="maintenance_mode" <?php echo ($s('maintenance_mode') == '1') ? 'checked' : ''; ?>>
                                                <span class="switch-button"></span>
                                            </label>
                                        </div>

                                        <div class="flex justify-between items-center border p-4 rounded bg-gray-50">
                                            <div>
                                                <h4 class="font-semibold text-gray-700">Allow Registrations</h4>
                                                <div class="text-sm text-gray-500">New users can sign up.</div>
                                            </div>
                                            <label class="switch">
                                                <input type="checkbox" name="allow_registrations" <?php echo ($s('allow_registrations') == '1') ? 'checked' : ''; ?>>
                                                <span class="switch-button"></span>
                                            </label>
                                        </div>

                                        <div class="flex justify-between items-center border p-4 rounded bg-gray-50">
                                            <div>
                                                <h4 class="font-semibold text-gray-700">Global Comments</h4>
                                                <div class="text-sm text-gray-500">Enable discussion on articles/courses.</div>
                                            </div>
                                            <label class="switch">
                                                <input type="checkbox" name="comments_enabled" <?php echo ($s('comments_enabled') == '1') ? 'checked' : ''; ?>>
                                                <span class="switch-button"></span>
                                            </label>
                                        </div>
                                    </div>
                                    
                                    <hr>

                                    <div class="grid sm:grid-cols-3 gap-6 items-center">
                                        <label class="font-medium">System Language</label>
                                        <div class="col-span-2">
                                            <select name="default_language" class="border rounded p-2 w-full shadow-sm">
                                                <option value="English" <?php echo ($s('default_language') == 'English') ? 'selected' : ''; ?>>English</option>
                                                <option value="Spanish" <?php echo ($s('default_language') == 'Spanish') ? 'selected' : ''; ?>>Spanish</option>
                                                <option value="French" <?php echo ($s('default_language') == 'French') ? 'selected' : ''; ?>>French</option>
                                            </select>
                                        </div>
                                    </div>

                                    <div class="grid sm:grid-cols-3 gap-6 items-center">
                                        <label class="font-medium">Admin Contact Email</label>
                                        <div class="col-span-2">
                                            <input type="email" name="contact_email" value="<?php echo $s('contact_email'); ?>" class="border rounded p-2 w-full shadow-sm">
                                            <p class="text-xs text-gray-500 mt-1">Used for 'Contact Us' forms and system alerts.</p>
                                        </div>
                                    </div>

                                    <div class="grid sm:grid-cols-3 gap-6 items-center">
                                        <label class="font-medium">Timezone</label>
                                        <div class="col-span-2">
                                            <select name="timezone" class="border rounded p-2 w-full shadow-sm">
                                                <option value="UTC" <?php echo ($s('timezone') == 'UTC') ? 'selected' : ''; ?>>UTC</option>
                                                <option value="Africa/Lagos" <?php echo ($s('timezone') == 'Africa/Lagos') ? 'selected' : ''; ?>>Africa/Lagos (WAT)</option>
                                                <option value="America/New_York" <?php echo ($s('timezone') == 'America/New_York') ? 'selected' : ''; ?>>New York (EST)</option>
                                                <option value="Europe/London" <?php echo ($s('timezone') == 'Europe/London') ? 'selected' : ''; ?>>London (GMT)</option>
                                            </select>
                                        </div>
                                    </div>
									<hr class="my-6">
                                    <div class="grid sm:grid-cols-3 gap-6 items-start">
                                        <label class="font-medium mt-2">LinkedIn Share Caption</label>
                                        <div class="col-span-2">
                                            <?php 
                                                $def_linkedin = "I just completed the \"{course_title}\" course on Crypto Evangelist Hub.\n\nExcited to continue building practical Web3 and digital skills for the future.\n\nLearned through @cryptoevangelistai\n\n#Web3 #Blockchain #CryptoEducation #DigitalSkills #CryptoEvangelistHub"; 
                                            ?>
                                            <textarea name="linkedin_share_caption" rows="6" class="border rounded p-3 w-full shadow-sm"><?php echo !empty($s('linkedin_share_caption')) ? $s('linkedin_share_caption') : $def_linkedin; ?></textarea>
                                            <p class="text-xs text-gray-500 mt-2">Use <strong>{course_title}</strong> to automatically insert the name of the course. This text populates when a student clicks "Share on LinkedIn".</p>
                                        </div>
                                    </div>
								

                                </div>
                                
                                <div class="mt-8 text-right border-t pt-4">
                                    <button type="submit" name="save_config" class="bg-blue-600 text-white px-6 py-2.5 rounded font-medium shadow hover:bg-blue-700 transition">Save Configuration</button>
                                </div>
                            </form>
                        </li>

                       <!-- TAB 3: NEWS AUTOMATION -->
<li>
    <form method="POST" class="p-8">
        <div class="space-y-8">
            
            <!-- MASTER SWITCH -->
            <div class="bg-blue-50 border border-blue-200 p-5 rounded flex justify-between items-center">
                <div>
                    <h4 class="text-lg font-bold text-blue-900">Auto-Pilot Mode</h4>
                    <p class="text-sm text-blue-700">Allow the system to fetch news automatically in the background.</p>
                </div>
                <label class="switch">
                    <input type="checkbox" name="rss_auto_enabled" <?php echo ($s('rss_auto_enabled') == '1') ? 'checked' : ''; ?>>
                    <span class="switch-button"></span>
                </label>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                
                <!-- FREQUENCY -->
                <div>
                    <label class="font-bold text-gray-700 block mb-2">Fetch Frequency</label>
                    <select name="rss_fetch_interval" class="border rounded p-3 w-full shadow-sm">
                        <option value="5" <?php echo ($s('rss_fetch_interval') == 5) ? 'selected' : ''; ?>>Every 5 Minutes (High Load)</option>
                        <option value="15" <?php echo ($s('rss_fetch_interval') == 15) ? 'selected' : ''; ?>>Every 15 Minutes</option>
                        <option value="30" <?php echo ($s('rss_fetch_interval') == 30) ? 'selected' : ''; ?>>Every 30 Minutes</option>
                        <option value="60" <?php echo ($s('rss_fetch_interval') == 60) ? 'selected' : ''; ?>>Every Hour</option>
                        <option value="360" <?php echo ($s('rss_fetch_interval') == 360) ? 'selected' : ''; ?>>Every 6 Hours</option>
                        <option value="720" <?php echo ($s('rss_fetch_interval') == 720) ? 'selected' : ''; ?>>Every 12 Hours</option>
                        <option value="1440" <?php echo ($s('rss_fetch_interval') == 1440) ? 'selected' : ''; ?>>Once a Day</option>
                    </select>
                    <p class="text-xs text-gray-500 mt-1">Last Run: <?php echo ($s('rss_last_run') > 0) ? date("M d, H:i A", $s('rss_last_run')) : 'Never'; ?></p>
                </div>

                <!-- CATEGORY LOGIC -->
                <div class="bg-gray-50 p-4 rounded border border-gray-200">
                    <label class="font-bold text-gray-700 block mb-2">Smart Categorization</label>
                    
                    <div class="flex items-center mb-4">
                        <input type="checkbox" name="rss_smart_category" id="smart_cat" value="1" class="mr-2 h-4 w-4" <?php echo ($s('rss_smart_category') == '1') ? 'checked' : ''; ?>>
                        <label for="smart_cat" class="text-sm text-gray-800">Use Category from Source (Auto-Detect)</label>
                    </div>

                    <label class="text-xs font-bold text-gray-500 uppercase">Fallback / Default Category</label>
                    
                    <select name="rss_default_category" class="border border-gray-300 rounded p-2 w-full mt-1 text-sm bg-white text-gray-800 shadow-sm focus:outline-none focus:border-blue-500">
                        <option value="General">Select a Category...</option>
                        <?php 
                        // Fetch Categories for Dropdown (Only Article or Other types)
                        $cat_res = $conn->query("SELECT title FROM categories WHERE type='Article' OR type='Other' ORDER BY title ASC");
                        
                        if ($cat_res && $cat_res->num_rows > 0) {
                            while($c = $cat_res->fetch_assoc()): ?>
                                <option value="<?php echo htmlspecialchars($c['title']); ?>" <?php echo ($s('rss_default_category') == $c['title']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($c['title']); ?>
                                </option>
                            <?php endwhile; 
                        } else {
                            // Fallback if no categories exist in DB
                            echo '<option value="General" selected>General (Default)</option>';
                        }
                        ?>
                    </select>
                    <p class="text-xs text-gray-500 mt-1">Used if Auto-Detect is OFF or if the news feed has no category.</p>
                </div>

            <!-- SOURCES -->
            <div>
                <label class="font-bold text-gray-700 block mb-2">RSS Feed URLs</label>
                <textarea name="rss_feed_urls" rows="5" class="border rounded p-3 w-full shadow-sm font-mono text-sm bg-gray-50" placeholder="https://cointelegraph.com/rss"><?php echo $s('rss_feed_urls'); ?></textarea>
            </div>

            <!-- OTHER SETTINGS -->
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="font-medium text-sm">Import Limit (Per Run)</label>
                    <input type="number" name="news_import_limit" value="<?php echo $s('news_import_limit'); ?>" class="border rounded p-2 w-full">
                </div>
                <div class="flex items-center mt-6">
                    <label class="switch mr-3">
                        <input type="checkbox" name="show_news_source" <?php echo ($s('show_news_source') == '1') ? 'checked' : ''; ?>>
                        <span class="switch-button"></span>
                    </label>
                    <span class="text-sm">Show Source Link</span>
                </div>
            </div>

            <div class="mt-8 text-right border-t pt-4">
                <button type="submit" name="save_news" class="bg-blue-600 text-white px-8 py-2.5 rounded font-medium shadow hover:bg-blue-700 transition">Save Automation</button>
            </div>

        </div>
    </form>
</li>

                        <!-- TAB 4: SOCIAL LOGIN -->
                        <li>
                            <form method="POST" class="p-8">
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-10">
                                    
                                    <!-- Facebook -->
                                    <div class="space-y-4">
                                        <h4 class="text-lg font-bold text-blue-800 flex items-center"><ion-icon name="logo-facebook" class="mr-2"></ion-icon> Facebook Login</h4>
                                        <div>
                                            <label class="text-sm font-medium">App ID</label>
                                            <input type="text" name="fb_app_id" value="<?php echo $s('fb_app_id'); ?>" class="border rounded p-2 w-full shadow-sm">
                                        </div>
                                        <div>
                                            <label class="text-sm font-medium">App Secret</label>
                                            <input type="password" name="fb_app_secret" value="<?php echo $s('fb_app_secret'); ?>" class="border rounded p-2 w-full shadow-sm">
                                        </div>
                                    </div>

                                    <!-- Google -->
                                    <div class="space-y-4">
                                        <h4 class="text-lg font-bold text-red-600 flex items-center"><ion-icon name="logo-google" class="mr-2"></ion-icon> Google Login</h4>
                                        <div>
                                            <label class="text-sm font-medium">Client ID</label>
                                            <input type="text" name="google_client_id" value="<?php echo $s('google_client_id'); ?>" class="border rounded p-2 w-full shadow-sm">
                                        </div>
                                        <div>
                                            <label class="text-sm font-medium">Client Secret</label>
                                            <input type="password" name="google_client_secret" value="<?php echo $s('google_client_secret'); ?>" class="border rounded p-2 w-full shadow-sm">
                                        </div>
                                    </div>

                                </div>
                                <div class="mt-8 text-right border-t pt-4">
                                    <button type="submit" name="save_social" class="bg-blue-600 text-white px-6 py-2.5 rounded font-medium shadow hover:bg-blue-700 transition">Save API Keys</button>
                                </div>
                            </form>
                        </li>
                        <!-- TAB: EMAIL & SMTP -->
<li>
    <form method="POST" class="p-8">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            
            <div class="col-span-2 border-b pb-2 mb-2">
                <h4 class="text-lg font-bold text-blue-600">SMTP Configuration</h4>
                <p class="text-sm text-gray-500">Leave Host empty to use default PHP Mail.</p>
            </div>

            <div>
                <label class="font-medium">SMTP Host</label>
                <input type="text" name="smtp_host" value="<?php echo $s('smtp_host'); ?>" class="border rounded p-2 w-full shadow-sm" placeholder="smtp.gmail.com">
            </div>
            <div>
                <label class="font-medium">SMTP Port</label>
                <input type="text" name="smtp_port" value="<?php echo $s('smtp_port'); ?>" class="border rounded p-2 w-full shadow-sm" placeholder="587">
            </div>
            <div>
                <label class="font-medium">SMTP Username</label>
                <input type="text" name="smtp_user" value="<?php echo $s('smtp_user'); ?>" class="border rounded p-2 w-full shadow-sm">
            </div>
            <div>
                <label class="font-medium">SMTP Password</label>
                <input type="password" name="smtp_pass" value="<?php echo $s('smtp_pass'); ?>" class="border rounded p-2 w-full shadow-sm">
            </div>
            <div>
                <label class="font-medium">Encryption</label>
<select name="smtp_encryption" class="border rounded p-2 w-full shadow-sm">
    <!-- Added "None" Option for Cloudways/Localhost -->
    <option value="none" <?php echo ($s('smtp_encryption') == 'none' || empty($s('smtp_encryption'))) ? 'selected' : ''; ?>>None (Port 25)</option>
    <option value="tls" <?php echo ($s('smtp_encryption') == 'tls') ? 'selected' : ''; ?>>TLS</option>
    <option value="ssl" <?php echo ($s('smtp_encryption') == 'ssl') ? 'selected' : ''; ?>>SSL</option>
</select>
            </div>

            <div class="col-span-2 border-t pt-4 mt-2">
                <h4 class="text-lg font-bold text-gray-700">Sender Details</h4>
            </div>

            <div>
                <label class="font-medium">From Name</label>
                <input type="text" name="email_from_name" value="<?php echo $s('email_from_name'); ?>" class="border rounded p-2 w-full shadow-sm">
            </div>
            <div>
                <label class="font-medium">From Email</label>
                <input type="email" name="email_from_address" value="<?php echo $s('email_from_address'); ?>" class="border rounded p-2 w-full shadow-sm">
            </div>

        </div>
        <div class="mt-8 text-right">
            <button type="submit" name="save_email" class="bg-blue-600 text-white px-6 py-2.5 rounded font-medium shadow hover:bg-blue-700 transition">Save Email Settings</button>
        </div>
    </form>
</li>
<!-- TAB: WHATSAPP API -->
<li>
    <form method="POST" class="p-8">
        <div class="space-y-8">
            
            <!-- Instructions Panel -->
            <div class="bg-green-50 p-5 rounded border border-green-200">
                <h4 class="text-lg font-bold text-green-900 mb-2 flex items-center gap-2">
                    <ion-icon name="logo-whatsapp" class="text-xl"></ion-icon> Meta WhatsApp Cloud API
                </h4>
                <p class="text-sm text-green-800 mb-4">
                    Configure your Meta credentials to enable automated WhatsApp sequences and broadcast campaigns.
                </p>
                
                <div class="mt-2 text-xs text-green-900 bg-white p-4 rounded border border-green-100 shadow-sm">
                    <strong>How to get these credentials:</strong><br><br>
                    1. Go to the <a href="https://developers.facebook.com/" target="_blank" class="text-blue-600 underline font-bold">Meta Developer Portal</a> and create a Business App.<br>
                    2. Add the <strong>WhatsApp</strong> product to your app and set up your business phone number.<br>
                    3. Copy your <strong>Phone Number ID</strong> (Not the standard Phone Number) and generate a permanent <strong>System User Access Token</strong>.
                </div>
				<div class="mt-4 bg-[#0f1115] p-4 rounded-lg border border-gray-800 shadow-inner">
                    <h5 class="text-xs font-black text-white uppercase tracking-widest mb-2 flex items-center gap-2">
                        <ion-icon name="git-network" class="text-green-500"></ion-icon> Webhook Configuration
                    </h5>
                    <p class="text-[10px] text-gray-400 mb-3">Add these details to Meta so the platform can track <strong>Delivered</strong> and <strong>Read</strong> (Blue Tick) receipts.</p>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="text-[9px] text-gray-500 font-bold uppercase block mb-1">Callback URL</label>
                            <input type="text" readonly value="https://cryptoevangelist.ai/whatsapp_webhook.php" class="w-full bg-gray-900 text-green-400 border border-gray-700 rounded p-2 text-xs font-mono select-all outline-none">
                        </div>
                        <div>
                            <label class="text-[9px] text-gray-500 font-bold uppercase block mb-1">Verify Token</label>
                            <input type="text" readonly value="CE_WA_WEBHOOK_2026" class="w-full bg-gray-900 text-green-400 border border-gray-700 rounded p-2 text-xs font-mono select-all outline-none">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Inputs -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div class="md:col-span-1">
                    <label class="font-bold text-sm text-gray-700 block mb-1">Phone Number ID</label>
                    <input type="text" name="wa_phone_number_id" value="<?php echo $s('wa_phone_number_id'); ?>" class="border rounded p-2.5 w-full shadow-sm font-mono text-sm focus:ring-2 focus:ring-green-500 outline-none" placeholder="e.g. 101234567890123" required>
                    <p class="text-[10px] text-gray-500 mt-1">Found in the WhatsApp > Getting Started dashboard.</p>
                </div>
                
                <div class="col-span-1 md:col-span-2">
                    <label class="font-bold text-sm text-gray-700 block mb-1">Permanent Access Token</label>
                    <textarea name="wa_access_token" rows="4" class="border rounded p-3 w-full shadow-sm font-mono text-xs focus:ring-2 focus:ring-green-500 outline-none bg-gray-50" placeholder="EAAB..." required><?php echo $s('wa_access_token'); ?></textarea>
                    <p class="text-[10px] text-gray-500 mt-1 flex items-center gap-1"><ion-icon name="warning" class="text-yellow-500"></ion-icon> Do not use a temporary 24-hour token. You must generate a System User token with <code>whatsapp_business_messaging</code> permissions.</p>
                </div>
            </div>

            <div class="mt-8 text-right border-t pt-5">
                <button type="submit" name="save_whatsapp" class="bg-green-600 text-white px-8 py-2.5 rounded font-bold shadow-lg shadow-green-500/30 hover:bg-green-700 transition inline-flex items-center gap-2">
                    <ion-icon name="save-outline" class="text-lg"></ion-icon> Save API Credentials
                </button>
            </div>
        </div>
    </form>
</li>
<!-- TAB: EMAIL TEMPLATES -->
<li>
    <form method="POST" class="p-8">
        <div class="space-y-8">
            
            <!-- Enrollment Email -->
            <div class="bg-gray-50 p-5 rounded border">
                <h4 class="text-lg font-bold text-blue-600 mb-2">1. Course Enrollment Email</h4>
                <p class="text-sm text-gray-500 mb-4">Sent immediately when a student joins a course.</p>
                
                <div class="mb-3">
                    <label class="font-medium">Subject Line</label>
                    <input type="text" name="email_enroll_subject" value="<?php echo $s('email_enroll_subject'); ?>" class="border rounded p-2 w-full shadow-sm">
                </div>
                <div>
                    <label class="font-medium">Message Body</label>
                    <textarea name="email_enroll_body" class="tiny-editor"><?php echo $s('email_enroll_body'); ?></textarea>
                </div>
            </div>

            <!-- Certificate Email -->
            <div class="bg-gray-50 p-5 rounded border">
                <h4 class="text-lg font-bold text-green-600 mb-2">2. Course Completion / Certificate Email</h4>
                <p class="text-sm text-gray-500 mb-4">Sent when a student claims their certificate.</p>
                
                <div class="mb-3">
                    <label class="font-medium">Subject Line</label>
                    <input type="text" name="email_cert_subject" value="<?php echo $s('email_cert_subject'); ?>" class="border rounded p-2 w-full shadow-sm">
                </div>
                <div>
                    <label class="font-medium">Message Body</label>
                    <textarea name="email_cert_body" class="tiny-editor"><?php echo $s('email_cert_body'); ?></textarea>
                </div>
            </div>
			
			<!-- Welcome Email (After Onboarding) -->
            <div class="bg-gray-50 p-5 rounded border mt-6">
                <h4 class="text-lg font-bold text-purple-600 mb-2">3. Welcome Email (After Onboarding)</h4>
                <p class="text-sm text-gray-500 mb-4">Sent immediately when a student completes their profile setup.</p>
                
                <?php 
                // Define the defaults so they pre-fill the boxes
                $def_welcome_subj = "Welcome to Crypto Evangelist 🚀";
                $def_welcome_link = "https://youtube.com/YOUR_TUTORIAL_VIDEO_LINK_HERE";
                $def_welcome_body = "<p style=\"font-size: 18px; color: #111827; font-weight: bold;\">You now have access to real digital skills that can help you grow in Web3, AI, and tech.</p><p>Start simple. Stay consistent. Build real skills.</p>";
                ?>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-3">
                    <div>
                        <label class="font-medium">Subject Line</label>
                        <input type="text" name="email_welcome_subject" value="<?php echo !empty($s('email_welcome_subject')) ? $s('email_welcome_subject') : $def_welcome_subj; ?>" class="border rounded p-2 w-full shadow-sm">
                    </div>
                    <div>
                        <label class="font-medium">Tutorial Video Link</label>
                        <input type="url" name="welcome_tutorial_link" value="<?php echo !empty($s('welcome_tutorial_link')) ? $s('welcome_tutorial_link') : $def_welcome_link; ?>" class="border rounded p-2 w-full shadow-sm">
                    </div>
                </div>
                <div>
                    <label class="font-medium">Message Body</label>
                    <textarea name="email_welcome_body" class="tiny-editor"><?php echo !empty($s('email_welcome_body')) ? $s('email_welcome_body') : $def_welcome_body; ?></textarea>
                    <p class="text-xs text-gray-500 mt-1">Note: The "Explore Courses" button and "Watch Tutorial" button are automatically added below your text. You can use <strong>{student_name}</strong> and <strong>{site_name}</strong> tags.</p>
                </div>
            </div>

            <!-- Shortcode Guide -->
            <div class="p-4 bg-yellow-50 border border-yellow-200 rounded text-sm text-yellow-800">
                <strong>Available Smart Tags:</strong><br>
                <code>{student_name}</code> - Student's Full Name<br>
                <code>{course_title}</code> - Name of the Course<br>
                <code>{site_name}</code> - Your Website Name<br>
                <code>{course_link}</code> - Link to the classroom<br>
                <code>{cert_link}</code> - Link to the certificate (Certificate Email only)
            </div>

        </div>
        <div class="mt-8 text-right">
            <button type="submit" name="save_templates" class="bg-blue-600 text-white px-6 py-2.5 rounded font-medium shadow hover:bg-blue-700 transition">Save Templates</button>
        </div>
    </form>
</li>
<!-- TAB: FIREBASE SETTINGS -->
<li>
    <form method="POST" class="p-8">
        <div class="space-y-8">
            
            <!-- SECTION 1: BACKEND (Sending Messages) -->
            <div class="bg-blue-50 p-5 rounded border border-blue-200">
                <h4 class="text-lg font-bold text-blue-900 mb-2">1. Backend Configuration (Service Account)</h4>
                <p class="text-sm text-blue-700 mb-4">
                    This is required for the server to <strong>send</strong> notifications.
                </p>
                
                <div class="mb-4">
                    <label class="font-bold text-sm text-gray-700 mb-1 block">Service Account JSON Content</label>
                    <textarea name="firebase_service_json" rows="8" class="border rounded p-3 w-full shadow-sm font-mono text-xs bg-white" placeholder='{ "type": "service_account", "project_id": "...", ... }'><?php echo $s('firebase_service_json'); ?></textarea>
                    
                    <div class="mt-2 text-xs text-gray-600 bg-white p-3 rounded border">
                        <strong>How to get this:</strong><br>
                        1. Go to <a href="https://console.firebase.google.com/" target="_blank" class="text-blue-600 underline">Firebase Console</a> > Project Settings > <strong>Service accounts</strong>.<br>
                        2. Click <strong>Generate new private key</strong>.<br>
                        3. Open the downloaded file with Notepad and paste the entire content above.
                    </div>
                </div>
            </div>

            <!-- SECTION 2: FRONTEND (Receiving Messages) -->
            <div class="bg-gray-50 p-5 rounded border border-gray-200">
                <h4 class="text-lg font-bold text-gray-800 mb-2">2. Frontend Configuration (Client SDK)</h4>
                <p class="text-sm text-gray-600 mb-4">
                    This is required for users to <strong>receive</strong> notifications in their browser.
                    <br>Found in: <a href="https://console.firebase.google.com/" target="_blank" class="text-blue-600 underline">Firebase Console</a> > Project Settings > General > Your Apps (Web).
                </p>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <label class="font-medium text-sm block mb-1">apiKey</label>
                        <input type="text" name="fb_api_key" value="<?php echo $s('fb_api_key'); ?>" class="border rounded p-2 w-full shadow-sm" required>
                    </div>
                    <div>
                        <label class="font-medium text-sm block mb-1">authDomain</label>
                        <input type="text" name="fb_auth_domain" value="<?php echo $s('fb_auth_domain'); ?>" class="border rounded p-2 w-full shadow-sm" required>
                    </div>
                    <div>
                        <label class="font-medium text-sm block mb-1">projectId</label>
                        <input type="text" name="fb_project_id" value="<?php echo $s('fb_project_id'); ?>" class="border rounded p-2 w-full shadow-sm" required>
                    </div>
                    <div>
                        <label class="font-medium text-sm block mb-1">storageBucket</label>
                        <input type="text" name="fb_storage_bucket" value="<?php echo $s('fb_storage_bucket'); ?>" class="border rounded p-2 w-full shadow-sm">
                    </div>
                    <div>
                        <label class="font-medium text-sm block mb-1">messagingSenderId</label>
                        <input type="text" name="fb_messaging_sender_id" value="<?php echo $s('fb_messaging_sender_id'); ?>" class="border rounded p-2 w-full shadow-sm" required>
                    </div>
                    <div>
                        <label class="font-medium text-sm block mb-1">appId</label>
                        <input type="text" name="fb_app_id" value="<?php echo $s('fb_app_id'); ?>" class="border rounded p-2 w-full shadow-sm" required>
                    </div>
                    <div>
    <label class="font-medium text-sm block mb-1">VAPID Key (Web Push Certificate)</label>
    <input type="text" name="fb_vapid_key" value="<?php echo $s('fb_vapid_key'); ?>" class="border rounded p-2 w-full shadow-sm" placeholder="BM..." required>
    <p class="text-xs text-gray-500 mt-1">Found in Cloud Messaging > Web Configuration > Web Push certificates.</p>
</div>
                </div>
            </div>

            <div class="mt-8 text-right">
                <button type="submit" name="save_firebase" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition">Save Configuration</button>
            </div>
        </div>
    </form>
</li>

                        <!-- TAB 5: PAYMENT & CRYPTO -->
                        <li>
                            <form method="POST" class="p-8">
                                
                                <!-- Currency Settings -->
                                <div class="mb-8">
                                    <h4 class="text-lg font-bold text-gray-800 border-b pb-2 mb-4">Currency Configuration</h4>
                                    <div class="grid sm:grid-cols-2 gap-6">
                                        <div>
                                            <label class="font-medium">System Currency Code</label>
                                            <select name="currency" class="border rounded p-2 w-full shadow-sm">
                                                <option value="USD" <?php echo ($s('currency') == 'USD') ? 'selected' : ''; ?>>USD (US Dollar)</option>
                                                <option value="EUR" <?php echo ($s('currency') == 'EUR') ? 'selected' : ''; ?>>EUR (Euro)</option>
                                                <option value="NGN" <?php echo ($s('currency') == 'NGN') ? 'selected' : ''; ?>>NGN (Naira)</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="font-medium">Currency Symbol</label>
                                            <input type="text" name="currency_symbol" value="<?php echo $s('currency_symbol'); ?>" class="border rounded p-2 w-full shadow-sm" placeholder="$">
                                        </div>
                                    </div>
                                </div>

                                <!-- Crypto Wallets -->
                                <div class="mb-8">
                                    <h4 class="text-lg font-bold text-orange-500 border-b pb-2 mb-4 flex items-center"><ion-icon name="logo-bitcoin" class="mr-2"></ion-icon> Crypto Wallets (Manual Payment)</h4>
                                    <div class="grid grid-cols-1 gap-4">
                                        <div>
                                            <label class="font-medium">Bitcoin (BTC) Address</label>
                                            <input type="text" name="wallet_btc" value="<?php echo $s('wallet_btc'); ?>" class="border rounded p-2 w-full shadow-sm font-mono text-sm" placeholder="bc1...">
                                        </div>
                                        <div>
                                            <label class="font-medium">Ethereum (ETH) Address</label>
                                            <input type="text" name="wallet_eth" value="<?php echo $s('wallet_eth'); ?>" class="border rounded p-2 w-full shadow-sm font-mono text-sm" placeholder="0x...">
                                        </div>
                                        <div>
                                            <label class="font-medium">USDT (TRC20) Address</label>
                                            <input type="text" name="wallet_usdt" value="<?php echo $s('wallet_usdt'); ?>" class="border rounded p-2 w-full shadow-sm font-mono text-sm" placeholder="T...">
                                        </div>
                                    </div>
                                </div>

                                <!-- Payment Gateways -->
                                <div>
                                    <h4 class="text-lg font-bold text-gray-700 border-b pb-2 mb-4 flex items-center"><ion-icon name="card-outline" class="mr-2"></ion-icon> Payment Gateways</h4>
                                    
                                    <div class="grid sm:grid-cols-2 gap-6 mb-6">
                                        <div class="col-span-2 md:col-span-1">
                                            <h5 class="font-semibold mb-2">Stripe</h5>
                                            <input type="text" name="stripe_key" value="<?php echo $s('stripe_key'); ?>" class="border rounded p-2 w-full shadow-sm mb-2" placeholder="Publishable Key">
                                            <input type="password" name="stripe_secret" value="<?php echo $s('stripe_secret'); ?>" class="border rounded p-2 w-full shadow-sm" placeholder="Secret Key">
                                        </div>
                                        <div class="col-span-2 md:col-span-1">
                                            <h5 class="font-semibold mb-2">PayPal</h5>
                                            <input type="text" name="paypal_client_id" value="<?php echo $s('paypal_client_id'); ?>" class="border rounded p-2 w-full shadow-sm mb-2" placeholder="Client ID">
                                            <input type="password" name="paypal_secret" value="<?php echo $s('paypal_secret'); ?>" class="border rounded p-2 w-full shadow-sm" placeholder="Secret Key">
                                        </div>
                                    </div>
                                </div>

                                <div class="mt-5 text-right border-t pt-4">
                                    <button type="submit" name="save_payment" class="bg-blue-600 text-white px-6 py-2.5 rounded font-medium shadow hover:bg-blue-700 transition">Save Payment Settings</button>
                                </div>
                            </form>
                        </li>
<!-- TAB: PWA SETTINGS -->
<li>
    <form method="POST" enctype="multipart/form-data" class="p-8">
        <div class="space-y-6">
            
            <!-- Enable/Disable -->
            <div class="flex justify-between items-center bg-gray-50 p-4 rounded border">
                <div>
                    <h4 class="font-bold text-gray-800">Enable App Banner</h4>
                    <p class="text-xs text-gray-500">Show "Install App" popup to mobile visitors.</p>
                </div>
                <label class="switch">
                    <input type="checkbox" name="pwa_status" <?php echo ($s('pwa_status') == '1') ? 'checked' : ''; ?>>
                    <span class="switch-button"></span>
                </label>
            </div>

            <!-- Main Config -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div>
                    <label class="font-medium">App Name (Long)</label>
                    <input type="text" name="pwa_name" value="<?php echo $s('pwa_name'); ?>" class="border rounded p-2 w-full shadow-sm">
                </div>
                <div>
                    <label class="font-medium">App Name (Short)</label>
                    <input type="text" name="pwa_short_name" value="<?php echo $s('pwa_short_name'); ?>" class="border rounded p-2 w-full shadow-sm">
                </div>
                <div>
                    <label class="font-medium">Theme Color</label>
                    <input type="color" name="pwa_theme_color" value="<?php echo $s('pwa_theme_color'); ?>" class="border rounded w-full h-10 cursor-pointer">
                </div>
                <div>
                    <label class="font-medium">Background Color</label>
                    <input type="color" name="pwa_bg_color" value="<?php echo $s('pwa_bg_color'); ?>" class="border rounded w-full h-10 cursor-pointer">
                </div>
            </div>

            <!-- Install Banner Customization (NEW) -->
            <div class="bg-blue-50 p-4 rounded border border-blue-100">
                <h4 class="font-bold text-blue-900 mb-3 text-sm uppercase">Banner Customization</h4>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <label class="font-medium text-sm">Banner Position</label>
                        <select name="pwa_position" class="border rounded p-2 w-full shadow-sm bg-white">
                            <option value="bottom" <?php echo ($s('pwa_position') == 'bottom') ? 'selected' : ''; ?>>Bottom (Standard)</option>
                            <option value="top" <?php echo ($s('pwa_position') == 'top') ? 'selected' : ''; ?>>Top (Banner Style)</option>
                        </select>
                    </div>
                    <div>
                        <label class="font-medium text-sm">Offline Fallback Page</label>
                        <select name="pwa_offline_page" class="border rounded p-2 w-full shadow-sm bg-white">
                            <option value="offline.php" <?php echo ($s('pwa_offline_page') == 'offline.php') ? 'selected' : ''; ?>>Default Offline Message</option>
                            <option value="student-dashboard.php" <?php echo ($s('pwa_offline_page') == 'student-dashboard.php') ? 'selected' : ''; ?>>Student Dashboard (Cached)</option>
                            <option value="my-courses.php" <?php echo ($s('pwa_offline_page') == 'my-courses.php') ? 'selected' : ''; ?>>My Courses (Cached)</option>
                            <option value="index.php" <?php echo ($s('pwa_offline_page') == 'index.php') ? 'selected' : ''; ?>>Homepage</option>
                        </select>
                        <p class="text-xs text-gray-500 mt-1">Which page should load when there is no internet?</p>
                    </div>
                    <div class="col-span-1 md:col-span-2">
                        <label class="font-medium text-sm">Install Description Text</label>
                        <textarea name="pwa_install_text" rows="2" class="border rounded p-2 w-full shadow-sm" placeholder="Install this app for the best experience."><?php echo $s('pwa_install_text'); ?></textarea>
                    </div>
                </div>
            </div>

            <!-- Icons -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 border-t pt-4">
                <div class="text-center p-4 border border-dashed rounded">
                    <label class="block font-bold text-xs mb-2">Icon (192x192)</label>
                    <img src="../<?php echo $s('pwa_icon_192'); ?>" class="w-12 h-12 mx-auto mb-2 bg-gray-100 rounded">
                    <input type="file" name="icon_192" class="text-xs">
                </div>
                <div class="text-center p-4 border border-dashed rounded">
                    <label class="block font-bold text-xs mb-2">Splash Icon (512x512)</label>
                    <img src="../<?php echo $s('pwa_icon_512'); ?>" class="w-12 h-12 mx-auto mb-2 bg-gray-100 rounded">
                    <input type="file" name="icon_512" class="text-xs">
                </div>
                <div class="text-center p-4 border border-dashed rounded">
                    <label class="block font-bold text-xs mb-2">Apple Touch Icon</label>
                    <img src="../<?php echo $s('pwa_icon_apple'); ?>" class="w-12 h-12 mx-auto mb-2 bg-gray-100 rounded">
                    <input type="file" name="icon_apple" class="text-xs">
                </div>
            </div>

            <div class="mt-8 text-right">
                <button type="submit" name="save_pwa" class="bg-blue-600 text-white px-6 py-2.5 rounded font-medium shadow hover:bg-blue-700 transition">Save PWA Settings</button>
            </div>
        </div>
    </form>
</li>
<!-- TAB: HOMEPAGE VISUALS -->
<li>
    <form method="POST" enctype="multipart/form-data" class="p-8">
        <div class="space-y-8">
            <div class="bg-indigo-50 p-4 rounded border border-indigo-200">
                <h4 class="text-lg font-bold text-indigo-900">Hero Section Images</h4>
                <p class="text-sm text-indigo-700">Upload the 3 images that appear on the right side of the homepage.</p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                
                <!-- Image 1 -->
                <div class="border p-4 rounded bg-gray-50 text-center">
                    <label class="block font-bold mb-2">Top Circle Image</label>
                    <?php if($s('home_image_1')): ?>
                        <img src="../<?php echo $s('home_image_1'); ?>" class="h-24 mx-auto mb-3 rounded-full object-cover border-4 border-white shadow">
                    <?php endif; ?>
                    <input type="file" name="home_image_1" class="text-xs w-full">
                </div>

                <!-- Image 2 -->
                <div class="border p-4 rounded bg-gray-50 text-center">
                    <label class="block font-bold mb-2">Middle Circle Image</label>
                    <?php if($s('home_image_2')): ?>
                        <img src="../<?php echo $s('home_image_2'); ?>" class="h-24 mx-auto mb-3 rounded-full object-cover border-4 border-white shadow">
                    <?php endif; ?>
                    <input type="file" name="home_image_2" class="text-xs w-full">
                </div>

                <!-- Image 3 -->
                <div class="border p-4 rounded bg-gray-50 text-center">
                    <label class="block font-bold mb-2">Bottom Circle Image</label>
                    <?php if($s('home_image_3')): ?>
                        <img src="../<?php echo $s('home_image_3'); ?>" class="h-24 mx-auto mb-3 rounded-full object-cover border-4 border-white shadow">
                    <?php endif; ?>
                    <input type="file" name="home_image_3" class="text-xs w-full">
                </div>

            </div>

            <div class="mt-8 text-right">
                <button type="submit" name="save_home_visuals" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition">Update Images</button>
            </div>
        </div>
    </form>
</li>
<!-- TAB: PARTNERS -->
<li>
    <form method="POST" enctype="multipart/form-data" class="p-8">
        <div class="space-y-6">
            
            <div class="bg-gray-50 p-4 rounded border border-gray-200">
                <h4 class="text-lg font-bold text-gray-800">Ecosystem Partners</h4>
                <p class="text-sm text-gray-600">Upload logos of partners or sponsors. These will slide automatically on the homepage.</p>
                <p class="text-xs text-gray-400 mt-1">Recommended size: 150px height (PNG/SVG with transparent background).</p>
            </div>

            <div class="grid grid-cols-2 md:grid-cols-4 gap-6">
                <?php for ($i = 1; $i <= 8; $i++): 
                    $key = "partner_logo_" . $i;
                    $current_img = $s($key);
                ?>
                <div class="border p-4 rounded bg-white text-center shadow-sm relative">
                    <label class="block font-bold text-xs mb-2 text-gray-500">Slot #<?php echo $i; ?></label>
                    
                    <div class="h-20 flex items-center justify-center bg-gray-100 rounded mb-3 overflow-hidden">
                        <?php if (!empty($current_img)): ?>
                            <img src="../<?php echo $current_img; ?>" class="max-h-16 max-w-full object-contain">
                        <?php else: ?>
                            <span class="text-gray-300 text-xs">Empty</span>
                        <?php endif; ?>
                    </div>

                    <input type="file" name="<?php echo $key; ?>" class="text-xs w-full">
                    
                    <?php if (!empty($current_img)): ?>
                    <div class="mt-2 text-left">
                        <label class="inline-flex items-center text-xs text-red-500">
                            <input type="checkbox" name="delete_partner_<?php echo $i; ?>" class="mr-1"> Remove
                        </label>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endfor; ?>
            </div>

            <div class="mt-8 text-right">
                <button type="submit" name="save_partners" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition">Save Partners</button>
            </div>
        </div>
    </form>
</li>

<!-- TAB: ABOUT US PAGE -->
<li>
    <div class="p-8">
        
        <!-- SECTION 1: ABOUT US MAIN IMAGES -->
        <div class="bg-indigo-50 p-4 rounded border border-indigo-200 mb-4">
            <h4 class="text-lg font-bold text-indigo-900">About Us Page Images</h4>
            <p class="text-sm text-indigo-700">Update the 4 main visuals shown on the About Us page.</p>
        </div>

        <form method="POST" enctype="multipart/form-data" class="mb-10 pb-8 border-b border-gray-200">
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
                
                <!-- Hero Image -->
                <div class="border p-4 rounded bg-gray-50 text-center shadow-sm">
                    <label class="block font-bold mb-2 text-sm text-gray-700">Hero Image (Top)</label>
                    <?php if($s('about_hero_image')): ?>
                        <img src="../<?php echo $s('about_hero_image'); ?>" class="h-20 mx-auto mb-3 rounded object-cover border shadow">
                    <?php endif; ?>
                    <input type="file" name="about_hero_image" class="text-xs w-full">
                </div>

                <!-- Team Group Image -->
                <div class="border p-4 rounded bg-gray-50 text-center shadow-sm">
                    <label class="block font-bold mb-2 text-sm text-gray-700">Our Team (Middle)</label>
                    <?php if($s('about_team_image')): ?>
                        <img src="../<?php echo $s('about_team_image'); ?>" class="h-20 mx-auto mb-3 rounded object-cover border shadow">
                    <?php endif; ?>
                    <input type="file" name="about_team_image" class="text-xs w-full">
                </div>

                <!-- Drive Image 1 -->
                <div class="border p-4 rounded bg-gray-50 text-center shadow-sm">
                    <label class="block font-bold mb-2 text-sm text-gray-700">Drives Us (Top Left)</label>
                    <?php if($s('about_drive_image_1')): ?>
                        <img src="../<?php echo $s('about_drive_image_1'); ?>" class="h-20 mx-auto mb-3 rounded object-cover border shadow">
                    <?php endif; ?>
                    <input type="file" name="about_drive_image_1" class="text-xs w-full">
                </div>

                <!-- Drive Image 2 -->
                <div class="border p-4 rounded bg-gray-50 text-center shadow-sm">
                    <label class="block font-bold mb-2 text-sm text-gray-700">Drives Us (Bottom Right)</label>
                    <?php if($s('about_drive_image_2')): ?>
                        <img src="../<?php echo $s('about_drive_image_2'); ?>" class="h-20 mx-auto mb-3 rounded object-cover border shadow">
                    <?php endif; ?>
                    <input type="file" name="about_drive_image_2" class="text-xs w-full">
                </div>

            </div>
            <div class="mt-5 text-right">
                <button type="submit" name="save_about_visuals" class="bg-indigo-600 text-white px-6 py-2 rounded-md font-bold shadow hover:bg-indigo-700 transition">Save About Images</button>
            </div>
        </form>

        <!-- SECTION 2: CORE TEAM MANAGEMENT -->
        <form method="POST" enctype="multipart/form-data" class="space-y-6">
            <div class="bg-blue-50 p-4 rounded border border-blue-200 mb-6">
                <h4 class="text-lg font-bold text-blue-900">Core Team Management</h4>
                <p class="text-sm text-blue-700">Manage up to 5 team members displayed at the bottom of the page.</p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                <?php for ($i = 1; $i <= 5; $i++): 
                    $nameKey = "team_name_" . $i;
                    $roleKey = "team_role_" . $i;
                    $imgKey  = "team_image_" . $i;
                    
                    $valName = $s($nameKey);
                    $valRole = $s($roleKey);
                    $valImg  = $s($imgKey);
                ?>
                <div class="border p-4 rounded bg-white shadow-sm relative">
                    <h5 class="font-bold border-b pb-2 mb-3 text-gray-700">Team Member #<?php echo $i; ?></h5>
                    
                    <!-- Image Preview -->
                    <div class="flex items-center space-x-4 mb-3">
                        <div class="h-16 w-16 bg-gray-100 rounded-full overflow-hidden flex-shrink-0 border">
                            <?php if (!empty($valImg)): ?>
                                <img src="../<?php echo $valImg; ?>" class="h-full w-full object-cover">
                            <?php else: ?>
                                <div class="flex items-center justify-center h-full text-gray-400"><ion-icon name="person"></ion-icon></div>
                            <?php endif; ?>
                        </div>
                        <div class="flex-1">
                             <input type="file" name="<?php echo $imgKey; ?>" class="text-xs w-full">
                        </div>
                    </div>

                    <!-- Text Fields -->
                    <div class="space-y-2">
                        <div>
                            <label class="text-xs font-bold text-gray-500">Full Name</label>
                            <input type="text" name="<?php echo $nameKey; ?>" value="<?php echo $valName; ?>" class="border rounded p-1 w-full text-sm">
                        </div>
                        <div>
                            <label class="text-xs font-bold text-gray-500">Job Role</label>
                            <input type="text" name="<?php echo $roleKey; ?>" value="<?php echo $valRole; ?>" class="border rounded p-1 w-full text-sm">
                        </div>
                    </div>
                    
                    <!-- Delete Option -->
                    <?php if (!empty($valImg)): ?>
                    <div class="mt-3 pt-2 border-t text-right">
                        <label class="inline-flex items-center text-xs text-red-500 cursor-pointer">
                            <input type="checkbox" name="delete_team_img_<?php echo $i; ?>" class="mr-1"> Remove Image
                        </label>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endfor; ?>
            </div>

            <div class="mt-8 text-right border-t pt-4">
                <button type="submit" name="save_team" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition">Save Team Members</button>
            </div>
        </div>
    </form>
</li>



<!-- TAB: SOCIALS & LIMITS -->
<li>
    <form method="POST" class="p-8">
        <div class="space-y-8">
            
            <div class="bg-blue-50 p-4 rounded border border-blue-200">
                <h4 class="text-lg font-bold text-blue-900">Social Media Links</h4>
                <p class="text-sm text-blue-700">Paste your profile URLs here. If you leave a box empty, the icon will automatically hide on the frontend.</p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div>
                    <label class="font-medium flex items-center gap-2"><ion-icon name="logo-youtube" class="text-red-500"></ion-icon> YouTube URL</label>
                    <input type="url" name="social_youtube" value="<?php echo $s('social_youtube'); ?>" class="border rounded p-2 w-full shadow-sm mt-1" placeholder="https://youtube.com/...">
                </div>
                <div>
                    <label class="font-medium flex items-center gap-2"><ion-icon name="logo-tiktok" class="text-black dark:text-white"></ion-icon> TikTok URL</label>
                    <input type="url" name="social_tiktok" value="<?php echo $s('social_tiktok'); ?>" class="border rounded p-2 w-full shadow-sm mt-1" placeholder="https://tiktok.com/...">
                </div>
                <div>
                    <label class="font-medium flex items-center gap-2"><ion-icon name="logo-whatsapp" class="text-green-500"></ion-icon> WhatsApp Channel</label>
                    <input type="url" name="social_whatsapp" value="<?php echo $s('social_whatsapp'); ?>" class="border rounded p-2 w-full shadow-sm mt-1" placeholder="https://whatsapp.com/...">
                </div>
                <div>
                    <label class="font-medium flex items-center gap-2"><ion-icon name="logo-instagram" class="text-pink-500"></ion-icon> Instagram URL</label>
                    <input type="url" name="social_instagram" value="<?php echo $s('social_instagram'); ?>" class="border rounded p-2 w-full shadow-sm mt-1" placeholder="https://instagram.com/...">
                </div>
                <div>
                    <label class="font-medium flex items-center gap-2"><ion-icon name="logo-twitter" class="text-blue-400"></ion-icon> X (Twitter) URL</label>
                    <input type="url" name="social_x" value="<?php echo $s('social_x'); ?>" class="border rounded p-2 w-full shadow-sm mt-1" placeholder="https://x.com/...">
                </div>
                <div>
                    <label class="font-medium flex items-center gap-2"><ion-icon name="logo-linkedin" class="text-blue-700"></ion-icon> LinkedIn URL</label>
                    <input type="url" name="social_linkedin" value="<?php echo $s('social_linkedin'); ?>" class="border rounded p-2 w-full shadow-sm mt-1" placeholder="https://linkedin.com/...">
                </div>
            </div>

            <div class="border-t pt-6 mt-6">
                <div class="bg-gray-50 p-4 rounded border border-gray-200">
                    <h4 class="text-lg font-bold text-gray-800">UI Display Limits</h4>
                    <p class="text-sm text-gray-600 mb-4">Control how many items show on the homepage.</p>
                    
                    <div class="w-full md:w-1/2">
                        <label class="font-bold text-sm block mb-1">Number of Testimonials to show on Homepage</label>
                        <input type="number" name="testimonial_limit" value="<?php echo $s('testimonial_limit') ?: '8'; ?>" class="border rounded p-2 w-full shadow-sm font-bold" min="4" max="24">
                        <p class="text-xs text-gray-500 mt-1">Featured testimonials will always load first.</p>
                    </div>
                </div>
            </div>

            <div class="mt-8 text-right">
                <button type="submit" name="save_social_ui" class="bg-blue-600 text-white px-8 py-3 rounded-md font-bold shadow hover:bg-blue-700 transition">Save Socials & Limits</button>
            </div>
        </div>
    </form>
</li>

<!-- TAB: LIVE CHAT API -->
<li>
    <form method="POST" class="p-8">
        <div class="space-y-8">
            
            <!-- Instructions Panel -->
            <div class="bg-blue-50 dark:bg-blue-900/10 p-5 rounded-xl border border-blue-200 dark:border-blue-900/30">
                <h4 class="text-lg font-black text-blue-900 dark:text-blue-400 mb-2 flex items-center gap-2">
                    <ion-icon name="chatbubbles" class="text-xl"></ion-icon> Smart Live Chat Integration
                </h4>
                <p class="text-sm text-blue-800 dark:text-blue-300 mb-4">
                    Configure your live chat provider. The system will automatically inject student identities (Name, Email, Enrolled Course, Page URL) directly into the agent dashboard!
                </p>
                
                <div class="mt-2 text-xs text-blue-900 dark:text-blue-300 bg-white dark:bg-[#0f1115] p-4 rounded-lg border border-blue-100 dark:border-gray-800 shadow-sm leading-relaxed">
                    <strong>How to find your Site ID:</strong><br>
                    • <strong>Tawk.to:</strong> In your dashboard, go to Administration ➔ Chat Widget ➔ Widget Code. Look for the link inside `https://embed.tawk.to/XXXXXXXXX/default` (The X's are your ID).<br>
                    • <strong>Crisp.chat:</strong> Go to Settings ➔ Workspace Settings ➔ Setup Instructions. Look for the `CRISP_WEBSITE_ID` (It looks like a long UUID string).
                </div>
            </div>

            <!-- Inputs -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div>
                    <label class="font-bold text-sm text-gray-700 dark:text-gray-300 block mb-1">Select Provider</label>
                    <select name="chat_provider" class="border border-gray-300 dark:border-gray-700 rounded-xl p-3 w-full bg-white dark:bg-[#0f1115] text-gray-900 dark:text-white outline-none cursor-pointer">
                        <option value="disabled" <?php echo ($s('chat_provider') == 'disabled' || empty($s('chat_provider'))) ? 'selected' : ''; ?>>Disabled (Turn Off Chat)</option>
                        <option value="crisp" <?php echo ($s('chat_provider') == 'crisp') ? 'selected' : ''; ?>>Crisp.chat (Recommended)</option>
                        <option value="tawk" <?php echo ($s('chat_provider') == 'tawk') ? 'selected' : ''; ?>>Tawk.to</option>
                    </select>
                </div>
                
                <div>
                    <label class="font-bold text-sm text-gray-700 dark:text-gray-300 block mb-1">Provider Site ID / Key</label>
                    <input type="text" name="chat_site_id" value="<?php echo $s('chat_site_id'); ?>" class="border border-gray-300 dark:border-gray-700 rounded-xl p-3 w-full font-mono text-sm bg-gray-50 dark:bg-[#111318] text-gray-900 dark:text-white focus:ring-2 focus:ring-blue-500 outline-none" placeholder="e.g. 5f4e3d2c1b0a9...">
                    <p class="text-[10px] text-gray-500 mt-1">Paste ONLY the ID, do not paste the full JavaScript code block.</p>
                </div>
            </div>

            <div class="mt-8 text-right border-t border-gray-100 dark:border-gray-800 pt-5">
                <button type="submit" name="save_livechat" class="bg-blue-600 text-white px-8 py-2.5 rounded-xl font-bold shadow-lg shadow-blue-500/30 hover:bg-blue-700 transition inline-flex items-center gap-2">
                    <ion-icon name="save-outline" class="text-lg"></ion-icon> Save Chat Configuration
                </button>
            </div>
        </div>
    </form>
</li>

                    </ul>

                </div>
            </div>
            
            <!-- 2. Footer Content -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- 3. Sidebar -->
        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- 4. Footer Scripts -->
    <?php include 'includes/footer.php'; ?>

</body>
</html>