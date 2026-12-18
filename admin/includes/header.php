<?php
// admin/includes/header.php

// 1. Start Session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 2. Database & Paths
if (!isset($conn)) {
    $db_path = __DIR__ . '/../../db.php';
    if (file_exists($db_path)) { require_once $db_path; }
}

// 3. Fetch Settings (For Logo)
$settings = [];
if (isset($conn)) {
    $set_res = $conn->query("SELECT * FROM system_settings");
    while ($row = $set_res->fetch_assoc()) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
}

// 4. Logo Logic (Robust Path Fixer)
$raw_logo = !empty($settings['site_logo']) ? $settings['site_logo'] : 'assets/images/logo.png';

// Ensure we are pointing correctly from the admin folder
if (filter_var($raw_logo, FILTER_VALIDATE_URL)) {
    $site_logo = $raw_logo; // It's a full URL (http...)
} else {
    // It's a local file. Clean it and add ../
    $clean_path = str_replace("../", "", $raw_logo); // Remove existing dots to start fresh
    $site_logo = "../" . $clean_path;
}

// 5. User Data Logic
$header_uid = $_SESSION['user_id'] ?? 0;
$header_username = "Admin";
$header_avatar = "../assets/images/avatars/placeholder.png"; 

$unread_notif = 0;
$notif_previews = [];
$unread_msg_count = 0;
$msg_previews = [];

if ($header_uid > 0 && isset($conn)) {
    // User Details
    $h_stmt = $conn->prepare("SELECT username, avatar FROM users WHERE id = ?");
    $h_stmt->bind_param("i", $header_uid);
    $h_stmt->execute();
    $h_user = $h_stmt->get_result()->fetch_assoc();

    if ($h_user) {
        $header_username = $h_user['username'];
        if (!empty($h_user['avatar'])) {
            $av_path = str_replace("../", "", $h_user['avatar']);
            $header_avatar = "../" . $av_path;
        }
    }

    // Counts & Lists
    $n_count = $conn->query("SELECT COUNT(*) as total FROM notifications WHERE user_id = $header_uid AND is_read = 0");
    $unread_notif = $n_count->fetch_assoc()['total'];
    
    $n_list = $conn->query("SELECT * FROM notifications WHERE user_id = $header_uid ORDER BY created_at DESC LIMIT 5");
    while($row = $n_list->fetch_assoc()) { $notif_previews[] = $row; }

    $m_count = $conn->query("SELECT COUNT(*) as total FROM messages WHERE receiver_id = $header_uid AND is_read = 0");
    $unread_msg_count = $m_count->fetch_assoc()['total'];

    $m_list = $conn->query("SELECT m.message, m.created_at, m.sender_id, u.username, u.avatar 
                            FROM messages m JOIN users u ON m.sender_id = u.id 
                            WHERE m.receiver_id = $header_uid AND m.is_read = 0 
                            GROUP BY m.sender_id ORDER BY m.created_at DESC LIMIT 5");
    while($row = $m_list->fetch_assoc()) {
        $av_path = str_replace("../", "", $row['avatar']);
        $row['avatar'] = "../" . $av_path;
        $msg_previews[] = $row;
    }
}
?>

<!-- Header Styling -->
<style>
    /* Force Header Colors */
    .header_inner { background-color: #ffffff; border-bottom: 1px solid #e5e7eb; }
    
    /* LOGO FIXES */
    #logo {
        display: flex;
        align-items: center;
        height: 100%;
        min-width: 150px;
    }
    
    #logo img { 
        max-height: 45px; 
        width: auto; 
        display: block !important; /* Force visible */
        opacity: 1 !important;
        visibility: visible !important;
        object-fit: contain;
    }

    /* OPTIONAL: Uncomment this if your logo is dark text on a dark sidebar */
    /* #logo img { background: rgba(255,255,255,0.9); padding: 5px; border-radius: 4px; } */

    /* Night Mode Overrides */
    html.night-mode .header_inner { background-color: #1f2937 !important; border-bottom: 1px solid #374151 !important; }
    html.night-mode .header_widgets ion-icon { color: #e5e7eb !important; }
    html.night-mode .header_search input { background-color: #111827 !important; border-color: #374151; color: #fff; }
    html.night-mode .profile-text { color: #e5e7eb !important; }
    
    html.night-mode .header_dropdown { background-color: #1f2937 !important; border: 1px solid #374151; }
    html.night-mode .header_dropdown h4 { color: #fff !important; }
    html.night-mode .drop_content strong { color: #fff !important; }
    html.night-mode .drop_content p { color: #d1d5db !important; }
    html.night-mode .drop_content span { color: #9ca3af !important; }
    html.night-mode .header_dropdown ul li:hover { background-color: #374151 !important; }
</style>

<header uk-sticky> 
    <div class="header_inner">
        <div class="left-side">
            
            <!-- Logo -->
            <div id="logo">
                <a href="dashboard.php">
                    <!-- Debug info in alt tag just in case -->
                    <img src="<?php echo htmlspecialchars($site_logo); ?>" alt="Logo Path: <?php echo htmlspecialchars($site_logo); ?>">
                </a>
            </div>

            <!-- Mobile Sidebar Trigger -->
            <div class="triger" uk-toggle="target: #wrapper ; cls: is-active"></div>
        </div>
        
        <div class="right-side">

            <!-- Search -->
            <div class="header_search"><i class="uil-search-alt"></i> 
                <input value="" type="text" class="form-control" placeholder=" Quick search..." autocomplete="off">
                <div uk-drop="mode: click;offset:10" class="header_search_dropdown"></div>
            </div>
            
            <div class="flex items-center space-x-3 md:space-x-4">
                <div class="header-search-icon" uk-toggle="target: #wrapper ; cls: show-searchbox"> </div>

                <!-- 1. MESSAGES -->
                <a href="#" class="header_widgets relative">
                    <ion-icon name="mail-outline" class="is-icon"></ion-icon>
                    <?php if ($unread_msg_count > 0): ?>
                        <span class="absolute -top-1 -right-1 bg-blue-600 text-white text-[10px] font-bold px-1 rounded-full flex items-center justify-center min-w-[16px] h-4">
                            <?php echo $unread_msg_count > 9 ? '9+' : $unread_msg_count; ?>
                        </span>
                    <?php endif; ?>
                </a>

                <div uk-drop="mode: click; offset: 5" class="header_dropdown">
                    <div class="drop_headline">
                        <h4>Messages</h4>
                        <div class="btn_action">
                            <a href="messages.php"><ion-icon name="settings-outline" uk-tooltip="title: View All; pos: left"></ion-icon></a>
                        </div>
                    </div>
                    <ul class="dropdown_scrollbar" data-simplebar>
                        <?php if (!empty($msg_previews)): ?>
                            <?php foreach ($msg_previews as $msg): ?>
                            <li>
                                <a href="messages.php?chat_id=<?php echo $msg['sender_id']; ?>">
                                    <div class="drop_avatar"> 
                                        <img src="<?php echo htmlspecialchars($msg['avatar']); ?>" alt="">
                                    </div>
                                    <div class="drop_content">
                                        <strong> <?php echo htmlspecialchars($msg['username']); ?> </strong> 
                                        <span class="time-ago"> <?php echo date("H:i", strtotime($msg['created_at'])); ?> </span>
                                        <p> <?php echo htmlspecialchars(substr($msg['message'], 0, 30)) . '...'; ?> </p>
                                    </div>
                                </a>
                            </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li class="p-4 text-center text-gray-500">No new messages.</li>
                        <?php endif; ?>
                    </ul>
                    <a href="messages.php" class="see-all">See all messages</a>
                </div>

                <!-- 2. NOTIFICATIONS -->
                <a href="#" class="header_widgets relative">
                    <ion-icon name="notifications-outline" class="is-icon"></ion-icon>
                    <?php if ($unread_notif > 0): ?>
                        <span class="absolute -top-1 -right-1 bg-red-500 text-white text-[10px] font-bold px-1 rounded-full flex items-center justify-center min-w-[16px] h-4">
                            <?php echo $unread_notif > 9 ? '9+' : $unread_notif; ?>
                        </span>
                    <?php endif; ?>
                </a>
                
                <div uk-drop="mode: click; offset: 5" class="header_dropdown"> 
                    <div class="drop_headline">
                        <h4>Notifications </h4>
                        <div class="btn_action">
                            <a href="notifications.php"><ion-icon name="settings-outline" uk-tooltip="title: View All; pos: left"></ion-icon></a>
                        </div>
                    </div>
                    <ul class="dropdown_scrollbar" data-simplebar>
                        <?php if (!empty($notif_previews)): ?>
                            <?php foreach ($notif_previews as $notif): 
                                $n_icon = 'information-circle';
                                $n_bg = 'bg-blue-100 text-blue-600';
                                
                                // Auto-Icon Logic
                                if(stripos($notif['title'], 'order') !== false) { $n_icon='cart'; $n_bg='bg-green-100 text-green-600'; }
                                if(stripos($notif['title'], 'badge') !== false) { $n_icon='trophy'; $n_bg='bg-yellow-100 text-yellow-600'; }
                                if(stripos($notif['title'], 'error') !== false) { $n_icon='alert'; $n_bg='bg-red-100 text-red-600'; }
                                if(stripos($notif['title'], 'news') !== false || stripos($notif['title'], 'article') !== false) { $n_icon='newspaper'; $n_bg='bg-purple-100 text-purple-600'; }

                                // --- PATH FIXER LOGIC ---
                                $n_url = $notif['url'];
                                // If it's NOT a full URL (http) AND NOT an admin link, assume it's a frontend page
                                if (!filter_var($n_url, FILTER_VALIDATE_URL) && strpos($n_url, 'admin/') === false && strpos($n_url, '../') === false) {
                                    $n_url = "../" . $n_url; // Go up one level
                                }
                                // ------------------------
                            ?>
                            <li>
                                <a href="<?php echo htmlspecialchars($n_url); ?>">
                                    <div class="drop_avatar"> 
                                        <div class="<?php echo $n_bg; ?> w-full h-full rounded-full flex items-center justify-center text-xl">
                                            <ion-icon name="<?php echo $n_icon; ?>"></ion-icon>
                                        </div>
                                    </div>
                                    <div class="drop_content">
                                        <strong> <?php echo htmlspecialchars($notif['title']); ?> </strong>
                                        <p class="truncate"> <?php echo htmlspecialchars($notif['message']); ?> </p>
                                        <span class="time-ago"> <?php echo date("M j, H:i", strtotime($notif['created_at'])); ?> </span>
                                    </div>
                                </a>
                            </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li class="p-4 text-center text-gray-500">No new notifications.</li>
                        <?php endif; ?>
                    </ul>
                    <a href="../notifications.php" class="see-all">View all notifications</a>
                </div>

                <!-- 3. PROFILE -->
                <a href="#" class="flex items-center space-x-2">
                    <img src="<?php echo htmlspecialchars($header_avatar); ?>" class="header_widgets_avatar mr-0 border border-gray-200" alt=""> 
                    <span class="sm:inline hidden font-medium profile-text"> <?php echo htmlspecialchars($header_username); ?> </span>
                </a>
                
                <div uk-drop="mode: click; pos: bottom-right; offset: 10" class="header_dropdown profile_dropdown">
                    <ul>   
                        <li>
                            <a href="#" class="user">
                                <div class="user_avatar">
                                    <img src="<?php echo htmlspecialchars($header_avatar); ?>" alt="">
                                </div>
                                <div class="user_name"><div> <?php echo htmlspecialchars($header_username); ?> </div><span> Admin </span></div>
                            </a>
                        </li>
                        <li> <hr> </li>
                        <li> <a href="personal-profile.php"> <ion-icon name="person-circle-outline" class="is-icon"></ion-icon> My Profile </a> </li>
                        <li> <a href="setting.php"> <ion-icon name="settings-outline" class="is-icon"></ion-icon> Settings </a> </li>
                        <li> <hr> </li>
                        <li> <a href="#" id="night-mode" class="btn-night-mode"> <ion-icon name="moon-outline" class="is-icon"></ion-icon> Night mode <span class="btn-night-mode-switch"><span class="uk-switch-button"></span></span> </a> </li>
                        <li> <a href="../logout.php"> <ion-icon name="log-out-outline" class="is-icon"></ion-icon> Log Out </a> </li>
                    </ul>
                </div> 

            </div>
        </div>
    </div>
    
    <!-- JS Auto-Fix for Favicon -->
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            var link = document.querySelector("link[rel~='icon']");
            if (!link) {
                link = document.createElement('link');
                link.rel = 'icon';
                document.head.appendChild(link);
            }
            link.href = '<?php echo $site_logo; ?>';
        });
    </script>
</header>