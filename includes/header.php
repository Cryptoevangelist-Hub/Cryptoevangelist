<?php
// includes/header.php

// 1. Start Session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 2. Database & Paths
if (!isset($conn)) {
    if (file_exists('db.php')) { require_once 'db.php'; } 
    elseif (file_exists('../db.php')) { require_once '../db.php'; }
}

// 3. Fetch Site Logo (Dynamic)
$settings_logo = [];
if (isset($conn)) {
    $s_res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'site_logo'");
    if ($s_res && $s_res->num_rows > 0) {
        $settings_logo = $s_res->fetch_assoc();
    }
}
$raw_logo = !empty($settings_logo['setting_value']) ? $settings_logo['setting_value'] : 'assets/images/logo.png';
$site_logo = str_replace("../", "", $raw_logo);

// 4. User Data Logic
$is_logged_in = isset($_SESSION['user_id']);
$header_uid = $is_logged_in ? (int)$_SESSION['user_id'] : 0;
$header_username = "Guest";
$header_avatar = "assets/images/avatars/placeholder.png"; 
$unread_notif = 0;
$unread_msg_count = 0;
$msg_previews = [];
$notif_previews = [];

if ($is_logged_in && isset($conn)) {
    // A. User Details
    $h_stmt = $conn->prepare("SELECT username, first_name, avatar FROM users WHERE id = ?");
    $h_stmt->bind_param("i", $header_uid);
    $h_stmt->execute();
    $h_user = $h_stmt->get_result()->fetch_assoc();

    if ($h_user) {
        $header_username = !empty($h_user['first_name']) ? $h_user['first_name'] : $h_user['username'];
        if (!empty($h_user['avatar'])) {
            $header_avatar = str_replace("../", "", $h_user['avatar']);
        }
    }

    // B. Notifications
    $n_stmt = $conn->prepare("SELECT COUNT(*) as total FROM notifications WHERE user_id = ? AND is_read = 0");
    $n_stmt->bind_param("i", $header_uid);
    $n_stmt->execute();
    $unread_notif = $n_stmt->get_result()->fetch_assoc()['total'];

    $nl_stmt = $conn->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5");
    $nl_stmt->bind_param("i", $header_uid);
    $nl_stmt->execute();
    $nl_res = $nl_stmt->get_result();
    while ($row = $nl_res->fetch_assoc()) { 
        $notif_previews[] = $row; 
    }

    // C. Messages
    $m_count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM messages WHERE receiver_id = ? AND is_read = 0");
    $m_count_stmt->bind_param("i", $header_uid);
    $m_count_stmt->execute();
    $unread_msg_count = $m_count_stmt->get_result()->fetch_assoc()['total'];

    $prev_sql = "SELECT m.message, m.created_at, m.sender_id, u.username, u.avatar 
                 FROM messages m 
                 JOIN users u ON m.sender_id = u.id 
                 WHERE m.receiver_id = ? AND m.is_read = 0 
                 GROUP BY m.sender_id 
                 ORDER BY m.created_at DESC LIMIT 5";
    $prev_stmt = $conn->prepare($prev_sql);
    $prev_stmt->bind_param("i", $header_uid);
    $prev_stmt->execute();
    $prev_result = $prev_stmt->get_result();
    while ($row = $prev_result->fetch_assoc()) {
        $row['avatar'] = str_replace("../", "", $row['avatar']);
        $msg_previews[] = $row;
    }
}
?>

<!-- Header Styling -->
<style>
    .header_inner { background-color: #ffffff; border-bottom: 1px solid #e5e7eb; padding: 0 16px; height: 70px; display: flex; align-items: center; justify-content: space-between; }
    #logo img { max-height: 38px; width: auto; object-fit: contain; }
    
    /* Header Quick Links */
    .header-quick-link {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        border-radius: 9999px;
        font-size: 0.82rem;
        font-weight: 600;
        background: #f3f4f6;
        color: #374151;
        transition: all 0.2s ease;
    }
    .header-quick-link:hover {
        background: #e5e7eb;
        color: #111827;
    }

    /* Night Mode */
    html.night-mode .header_inner { background-color: #0f172a !important; border-bottom: 1px solid #1e293b !important; }
    html.night-mode .header_widgets ion-icon { color: #cbd5e1 !important; }
    html.night-mode .header-quick-link { background: #1e293b; color: #cbd5e1; }
    html.night-mode .header-quick-link:hover { background: #334155; color: #ffffff; }
    html.night-mode .profile-text { color: #f1f5f9 !important; }
    html.night-mode .header_dropdown { background-color: #1e293b !important; border: 1px solid #334155 !important; }
    html.night-mode .header_dropdown h4, 
    html.night-mode .drop_content strong { color: #ffffff !important; }
    html.night-mode .drop_content p { color: #94a3b8 !important; }
    html.night-mode .drop_content span { color: #64748b !important; }
    html.night-mode .header_dropdown ul li a:hover { background-color: #334155 !important; }

    /* Mobile Burger Menu & Icon Fixes */
    .triger, .triger::before, .triger::after { background-color: #1e293b !important; }
    html.night-mode .triger, html.night-mode .triger::before, html.night-mode .triger::after { background-color: #f1f5f9 !important; }

    @media (max-width: 640px) {
        .header_inner { padding: 0 12px; }
        .hide-mobile { display: none !important; }
    }
</style>

<header uk-sticky="cls-active: shadow-sm; offset: 0;"> 
    <div class="header_inner">
        <!-- LEFT: LOGO & TRIGGER -->
        <div class="flex items-center gap-4">
            <div id="logo">
                <a href="<?php echo $is_logged_in ? 'student-dashboard.php' : 'index.php'; ?>">
                    <img src="<?php echo htmlspecialchars($site_logo); ?>" alt="Crypto Evangelist Hub">
                </a>
            </div>

            <?php if ($is_logged_in): ?>
                <div class="triger" uk-toggle="target: #wrapper ; cls: is-active"></div>
            <?php endif; ?>
        </div>
        
        <!-- RIGHT: WIDGETS & PROFILE -->
        <div class="flex items-center gap-3 sm:gap-4 ml-auto">

            <?php if ($is_logged_in): ?>
                <!-- ==================== LOGGED IN USER ==================== -->

                <!-- 1. QUICK SHORTCUT: MY PURCHASES (Desktop & Tablet) -->
                <a href="my-purchases" class="header-quick-link hide-mobile">
                    <ion-icon name="bag-handle-outline" class="text-blue-600 text-base"></ion-icon>
                    <span>My Purchases</span>
                </a>

                <!-- 2. MESSAGES -->
                <a href="#" class="header_widgets relative p-2 rounded-full hover:bg-gray-100 dark:hover:bg-gray-800 transition">
                    <ion-icon name="mail-outline" class="text-2xl text-gray-700"></ion-icon>
                    <?php if ($unread_msg_count > 0): ?>
                        <span class="absolute top-1 right-1 bg-blue-600 text-white text-[10px] font-extrabold px-1 rounded-full flex items-center justify-center min-w-[16px] h-4">
                            <?php echo $unread_msg_count > 9 ? '9+' : $unread_msg_count; ?>
                        </span>
                    <?php endif; ?>
                </a>

                <!-- Messages Dropdown -->
                <div uk-drop="mode: click; offset: 8; pos: bottom-right" class="header_dropdown rounded-2xl shadow-xl overflow-hidden w-80">
                    <div class="drop_headline flex justify-between items-center p-4 border-b border-gray-100 dark:border-gray-800">
                        <h4 class="font-bold text-sm text-gray-900">Messages</h4>
                        <a href="messages.php" class="text-xs text-blue-600 font-bold hover:underline">View All</a>
                    </div>
                    <ul class="dropdown_scrollbar divide-y divide-gray-100 dark:divide-gray-800 max-h-64 overflow-y-auto" data-simplebar>
                        <?php if (!empty($msg_previews)): ?>
                            <?php foreach ($msg_previews as $msg): 
                                $s_avatar = !empty($msg['avatar']) ? $msg['avatar'] : 'assets/images/avatars/placeholder.png';
                                $s_avatar = str_replace("../", "", $s_avatar);
                            ?>
                            <li>
                                <a href="messages.php?chat_id=<?php echo $msg['sender_id']; ?>" class="flex items-center gap-3 p-3 hover:bg-gray-50 dark:hover:bg-gray-800 transition">
                                    <img src="<?php echo htmlspecialchars($s_avatar); ?>" class="w-10 h-10 rounded-full object-cover flex-shrink-0" alt="">
                                    <div class="drop_content min-w-0 flex-1">
                                        <div class="flex justify-between items-baseline mb-0.5">
                                            <strong class="text-xs font-bold text-gray-800 truncate"><?php echo htmlspecialchars($msg['username']); ?></strong> 
                                            <span class="text-[10px] text-gray-400"><?php echo date("H:i", strtotime($msg['created_at'])); ?></span>
                                        </div>
                                        <p class="text-xs text-gray-500 truncate"><?php echo htmlspecialchars($msg['message']); ?></p>
                                    </div>
                                </a>
                            </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li class="p-6 text-center text-xs text-gray-400">No new messages.</li>
                        <?php endif; ?>
                    </ul>
                    <a href="messages.php" class="block py-2.5 text-center text-xs font-bold text-blue-600 bg-gray-50 dark:bg-gray-800/50 hover:bg-gray-100 transition">See all messages</a>
                </div>

                <!-- 3. NOTIFICATIONS -->
                <a href="#" class="header_widgets relative p-2 rounded-full hover:bg-gray-100 dark:hover:bg-gray-800 transition">
                    <ion-icon name="notifications-outline" class="text-2xl text-gray-700"></ion-icon>
                    <?php if ($unread_notif > 0): ?>
                        <span class="absolute top-1 right-1 bg-red-500 text-white text-[10px] font-extrabold px-1 rounded-full flex items-center justify-center min-w-[16px] h-4">
                            <?php echo $unread_notif > 9 ? '9+' : $unread_notif; ?>
                        </span>
                    <?php endif; ?>
                </a>
                
                <!-- Notifications Dropdown -->
                <div uk-drop="mode: click; offset: 8; pos: bottom-right" class="header_dropdown rounded-2xl shadow-xl overflow-hidden w-80"> 
                    <div class="drop_headline flex justify-between items-center p-4 border-b border-gray-100 dark:border-gray-800">
                        <h4 class="font-bold text-sm text-gray-900">Notifications</h4>
                        <a href="notifications.php" class="text-xs text-blue-600 font-bold hover:underline">View All</a>
                    </div>
                    <ul class="dropdown_scrollbar divide-y divide-gray-100 dark:divide-gray-800 max-h-64 overflow-y-auto" data-simplebar>
                        <?php if (!empty($notif_previews)): ?>
                            <?php foreach ($notif_previews as $notif): 
                                $n_icon = 'information-circle';
                                $n_bg = 'bg-blue-100 text-blue-600';
                                if (stripos($notif['title'], 'badge') !== false) { $n_icon='medal'; $n_bg='bg-yellow-100 text-yellow-600'; }
                                if (stripos($notif['title'], 'course') !== false) { $n_icon='book'; $n_bg='bg-green-100 text-green-600'; }
                                if (stripos($notif['title'], 'payment') !== false || stripos($notif['title'], 'order') !== false) { $n_icon='wallet'; $n_bg='bg-purple-100 text-purple-600'; }
                            ?>
                            <li>
                                <a href="<?php echo htmlspecialchars($notif['url']); ?>" class="flex items-center gap-3 p-3 hover:bg-gray-50 dark:hover:bg-gray-800 transition">
                                    <div class="<?php echo $n_bg; ?> w-9 h-9 rounded-full flex items-center justify-center text-lg flex-shrink-0">
                                        <ion-icon name="<?php echo $n_icon; ?>"></ion-icon>
                                    </div>
                                    <div class="drop_content min-w-0 flex-1">
                                        <strong class="text-xs font-bold text-gray-800 block truncate"><?php echo htmlspecialchars($notif['title']); ?></strong>
                                        <p class="text-[11px] text-gray-500 truncate mt-0.5"><?php echo htmlspecialchars($notif['message']); ?></p>
                                        <span class="text-[9px] text-gray-400 mt-1 block"><?php echo date("M j, H:i", strtotime($notif['created_at'])); ?></span>
                                    </div>
                                </a>
                            </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li class="p-6 text-center text-xs text-gray-400">No new notifications.</li>
                        <?php endif; ?>
                    </ul>
                    <a href="notifications.php" class="block py-2.5 text-center text-xs font-bold text-blue-600 bg-gray-50 dark:bg-gray-800/50 hover:bg-gray-100 transition">View all notifications</a>
                </div>

                <!-- 4. PROFILE AVATAR TRIGGER (Clean Container) -->
                <div class="relative cursor-pointer">
                    <div class="flex items-center gap-2">
                        <img src="<?php echo htmlspecialchars($header_avatar); ?>" class="w-9 h-9 rounded-full object-cover border border-gray-200 dark:border-gray-700 shadow-sm" alt="Avatar">
                        <span class="hidden md:inline font-bold text-sm text-gray-800 profile-text"><?php echo htmlspecialchars($header_username); ?></span>
                    </div>

                    <!-- Profile Dropdown Menu -->
                    <div uk-drop="mode: click; offset: 8; pos: bottom-right" class="header_dropdown profile_dropdown rounded-2xl shadow-xl border border-gray-100 dark:border-gray-800 p-2 w-56 text-left">
                        <ul class="space-y-1 text-xs">
                            <li class="p-2 border-b border-gray-100 dark:border-gray-800 mb-1">
                                <div class="font-bold text-sm text-gray-900"><?php echo htmlspecialchars($header_username); ?></div>
                                <span class="text-[10px] text-gray-400 font-semibold uppercase tracking-wider">Learner Account</span>
                            </li>
                            <li>
                                <a href="profile.php" class="flex items-center gap-2.5 px-3 py-2 rounded-lg font-semibold text-gray-700 hover:bg-gray-100 transition">
                                    <ion-icon name="person-circle-outline" class="text-base text-gray-400"></ion-icon> My Profile
                                </a>
                            </li>
                            <li>
                                <a href="my-courses.php" class="flex items-center gap-2.5 px-3 py-2 rounded-lg font-semibold text-gray-700 hover:bg-gray-100 transition">
                                    <ion-icon name="play-circle-outline" class="text-base text-gray-400"></ion-icon> My Courses
                                </a>
                            </li>
                            <!-- Clean Dropdown Integration for My Purchases -->
                            <li>
                                <a href="my-purchases" class="flex items-center gap-2.5 px-3 py-2 rounded-lg font-semibold text-blue-600 hover:bg-blue-50 transition">
                                    <ion-icon name="bag-handle-outline" class="text-base text-blue-600"></ion-icon> My Purchases
                                </a>
                            </li>
                            <li>
                                <a href="setting.php" class="flex items-center gap-2.5 px-3 py-2 rounded-lg font-semibold text-gray-700 hover:bg-gray-100 transition">
                                    <ion-icon name="settings-outline" class="text-base text-gray-400"></ion-icon> Settings
                                </a>
                            </li>
                            <li class="border-t border-gray-100 dark:border-gray-800 my-1 pt-1"></li>
                            <li>
                                <a href="#" id="night-mode" class="btn-night-mode flex items-center justify-between px-3 py-2 rounded-lg font-semibold text-gray-700 hover:bg-gray-100 transition">
                                    <span class="flex items-center gap-2.5"><ion-icon name="moon-outline" class="text-base text-gray-400"></ion-icon> Night mode</span>
                                    <span class="btn-night-mode-switch"><span class="uk-switch-button"></span></span>
                                </a>
                            </li>
                            <li>
                                <a href="logout.php" class="flex items-center gap-2.5 px-3 py-2 rounded-lg font-bold text-red-600 hover:bg-red-50 transition">
                                    <ion-icon name="log-out-outline" class="text-base text-red-600"></ion-icon> Log Out
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>

            <?php else: ?>
                <!-- ==================== GUEST USER ==================== -->
                <div class="flex items-center gap-2 md:gap-3">
                    <!-- Night Mode Quick Toggle -->
                    <a href="#" id="night-mode" class="header_widgets text-gray-500 hover:bg-gray-100 p-2 rounded-full transition">
                        <ion-icon name="moon-outline" class="text-xl"></ion-icon>
                    </a>

                    <!-- LOGIN -->
                    <a href="login.php" class="font-bold text-gray-700 hover:text-blue-600 px-3 py-2 text-xs md:text-sm whitespace-nowrap"> 
                        Log In
                    </a>
                    
                    <!-- REGISTER -->
                    <a href="register.php" class="bg-blue-600 text-white px-4 md:px-5 py-2 rounded-xl font-bold hover:bg-blue-700 shadow-sm transition text-xs md:text-sm whitespace-nowrap"> 
                        Register 
                    </a>

                    <!-- PWA INSTALL BUTTON (Header) -->
                    <div id="pwa-install-container-header" style="display: none;">
                        <button id="pwa-install-btn-header" class="flex items-center gap-1.5 border border-blue-600 text-blue-600 px-3 py-1.5 rounded-xl font-bold text-xs hover:bg-blue-50 transition whitespace-nowrap">
                            <ion-icon name="download-outline" class="text-base"></ion-icon>
                            <span>Install</span>
                        </button>
                    </div>
                </div>
            <?php endif; ?>

        </div>
    </div>
	
    <!-- iOS INSTALL INSTRUCTIONS (Modal) -->
    <div id="ios-install-instructions" style="display: none;" class="fixed inset-0 z-[10000] flex items-end justify-center p-4 bg-black bg-opacity-60 backdrop-blur-sm" onclick="closeIosInstructions()">
        <div class="bg-white dark:bg-gray-900 rounded-t-3xl md:rounded-2xl w-full max-w-sm p-6 pb-10 shadow-2xl transform animate-slide-up" onclick="event.stopPropagation()">
            <div class="text-center">
                <div class="w-14 h-14 bg-gray-50 dark:bg-gray-800 text-gray-900 dark:text-white rounded-2xl flex items-center justify-center mx-auto mb-4 border border-gray-100 dark:border-gray-700">
                    <ion-icon name="logo-apple" class="text-3xl"></ion-icon>
                </div>
                <h3 class="text-xl font-bold text-gray-900 dark:text-white">Install App</h3>
                <p class="text-sm text-gray-500 mt-2 mb-8">Add to your home screen for fast digital access.</p>
                <div class="space-y-3 text-left">
                    <div class="flex items-center gap-4 bg-gray-50 dark:bg-gray-800 p-4 rounded-2xl">
                        <ion-icon name="share-outline" class="text-xl text-blue-600"></ion-icon>
                        <p class="text-sm text-gray-800 dark:text-gray-200">1. Tap the <strong class="text-gray-900 dark:text-white">'Share'</strong> button.</p>
                    </div>
                    <div class="flex items-center gap-4 bg-gray-50 dark:bg-gray-800 p-4 rounded-2xl">
                        <ion-icon name="add-outline" class="text-xl text-blue-600"></ion-icon>
                        <p class="text-sm text-gray-800 dark:text-gray-200">2. Select <strong class="text-gray-900 dark:text-white">'Add to Home Screen'</strong>.</p>
                    </div>
                </div>
                <button onclick="closeIosInstructions()" class="mt-8 w-full py-4 bg-gray-900 text-white rounded-2xl font-bold">Got it</button>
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

    <!-- PWA Install Prompter Script -->
    <script>
        let deferredPrompt;
        const installContainerHeader = document.getElementById('pwa-install-container-header');
        const installBtnHeader = document.getElementById('pwa-install-btn-header');
        const iosModal = document.getElementById('ios-install-instructions');

        const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
        const isStandalone = window.matchMedia('(display-mode: standalone)').matches;

        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;
            if (!isStandalone && installContainerHeader) installContainerHeader.style.display = 'block';
        });

        if (isIos && !isStandalone && installContainerHeader) {
            installContainerHeader.style.display = 'block';
        }

        if (installBtnHeader) {
            installBtnHeader.addEventListener('click', () => {
                if (isIos) {
                    iosModal.style.display = 'flex';
                } else if (deferredPrompt) {
                    deferredPrompt.prompt();
                    deferredPrompt.userChoice.then((result) => {
                        if (result.outcome === 'accepted' && installContainerHeader) installContainerHeader.style.display = 'none';
                        deferredPrompt = null;
                    });
                }
            });
        }

        function closeIosInstructions() {
            if (iosModal) iosModal.style.display = 'none';
        }
    </script>
</header>