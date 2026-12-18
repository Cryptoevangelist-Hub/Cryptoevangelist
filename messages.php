<?php
// ENABLE ERROR REPORTING (Development only - disable in prod)
// ini_set('display_errors', 1); error_reporting(E_ALL);

session_start();
require_once 'db.php';

// 1. SECURITY & AUTH
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'Student';
$my_avatar = $_SESSION['avatar'] ?? 'assets/images/avatars/placeholder.png';

// Generate CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// 2. HANDLE SENDING MESSAGES
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['send_message'])) {
    
    // CSRF Check
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        die("Security Validation Failed.");
    }

    $receiver_id = intval($_POST['receiver_id']);
    $message_content = trim($_POST['message']);

    if (!empty($message_content) && $receiver_id > 0) {
        $stmt = $conn->prepare("INSERT INTO messages (sender_id, receiver_id, message, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->bind_param("iis", $user_id, $receiver_id, $message_content);
        
       if ($stmt->execute()) {
            
            // --- FIREBASE NOTIFICATION TRIGGER (DEBUGGED) ---
            $fcm_path = __DIR__ . '/includes/fcm_engine.php';
            
            if (file_exists($fcm_path)) {
                require_once $fcm_path;
                
                // 1. Get Sender Info safely
                $my_name = $_SESSION['username'] ?? 'User';
                
                // 2. Fix Avatar URL (Must be Absolute for Push)
                $raw_avatar = $_SESSION['avatar'] ?? 'assets/images/avatars/placeholder.png';
                // Remove any leading "../" or "/"
                $clean_avatar = ltrim(str_replace("../", "", $raw_avatar), "/");
                // Build full URL
                $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http");
                $full_avatar_url = $protocol . "://" . $_SERVER['HTTP_HOST'] . "/" . $clean_avatar;

                // 3. Prepare Preview
                $preview = (strlen($message_content) > 50) ? substr($message_content, 0, 50) . '...' : $message_content;
                
                // 4. Click URL
                $chat_url = $protocol . "://" . $_SERVER['HTTP_HOST'] . "/messages.php?chat_id=" . $user_id;

                // 5. Send Push
                // NOTE: Ensure your send_push_notification function accepts these exact arguments
                send_push_notification(
                    $receiver_id,                
                    "New Message from " . $my_name, 
                    $preview,                    
                    $chat_url,                   
                    $full_avatar_url             
                );
                
                // 6. DB Notification (Bell)
                $n_title = "New Message from " . $my_name;
                $n_stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())");
                $n_stmt->bind_param("isss", $receiver_id, $n_title, $preview, $chat_url);
                $n_stmt->execute();
            }
            // -------------------------------------

            header("Location: messages.php?chat_id=" . $receiver_id);
            exit;
        }
    }
}

// 3. OPTIMIZED CONTACT FETCHING (Single Query)
// Fetches list of users you have chatted with, ordered by most recent message
$contacts = [];
$chat_sql = "
    SELECT 
        u.id, u.username, u.avatar, u.role,
        m.message as last_msg, m.created_at as last_time,
        (SELECT COUNT(*) FROM messages WHERE sender_id = u.id AND receiver_id = ? AND is_read = 0) as unread
    FROM users u
    JOIN messages m ON (
        (m.sender_id = u.id AND m.receiver_id = ?) OR 
        (m.sender_id = ? AND m.receiver_id = u.id)
    )
    WHERE m.id IN (
        SELECT MAX(id) 
        FROM messages 
        WHERE (sender_id = ? OR receiver_id = ?)
        GROUP BY IF(sender_id = ?, receiver_id, sender_id)
    )
    ORDER BY m.created_at DESC
";

$stmt = $conn->prepare($chat_sql);
// Note: We bind user_id 6 times for the complex query logic
$stmt->bind_param("iiiiii", $user_id, $user_id, $user_id, $user_id, $user_id, $user_id);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $contacts[] = $row;
}

// 4. FALLBACK: IF NO CHATS YET (Show Admins/Staff)
if (empty($contacts) && $user_role == 'Student') {
    $fallback_sql = "SELECT id, username, avatar, role, 'Start a conversation' as last_msg, NOW() as last_time, 0 as unread 
                     FROM users WHERE role IN ('Admin', 'Instructor') LIMIT 5";
    $fb_res = $conn->query($fallback_sql);
    while ($row = $fb_res->fetch_assoc()) {
        $contacts[] = $row;
    }
}

// 5. ACTIVE CHAT LOGIC
$active_chat_id = isset($_GET['chat_id']) ? intval($_GET['chat_id']) : 0;
$active_user = null;
$messages = [];

// If no chat selected but contacts exist, default to first one (Desktop behavior)
if ($active_chat_id == 0 && !empty($contacts)) {
    // Only auto-select on desktop? For now, we leave 0 to show "Select a chat" state
}

if ($active_chat_id > 0) {
    // Get Partner Details
    $au_stmt = $conn->prepare("SELECT id, username, avatar, role FROM users WHERE id = ?");
    $au_stmt->bind_param("i", $active_chat_id);
    $au_stmt->execute();
    $active_user = $au_stmt->get_result()->fetch_assoc();

    if ($active_user) {
        // MARK READ (Only for this specific chat)
        $read_stmt = $conn->prepare("UPDATE messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ? AND is_read = 0");
        $read_stmt->bind_param("ii", $active_chat_id, $user_id);
        $read_stmt->execute();

        // FETCH CONVERSATION
        $msg_sql = "SELECT * FROM messages 
                    WHERE (sender_id = ? AND receiver_id = ?) 
                       OR (sender_id = ? AND receiver_id = ?) 
                    ORDER BY created_at ASC";
        $m_stmt = $conn->prepare($msg_sql);
        $m_stmt->bind_param("iiii", $user_id, $active_chat_id, $active_chat_id, $user_id);
        $m_stmt->execute();
        $m_res = $m_stmt->get_result();
        while($row = $m_res->fetch_assoc()){
            $messages[] = $row;
        }
    }
}

// 6. FETCH SUPPORT TEAM (For "Start New Chat" Section)
$support_team = [];
if ($user_role == 'Student') {
    $staff_sql = "SELECT id, username, avatar, role FROM users WHERE role IN ('Admin', 'Instructor') AND id != ? LIMIT 10";
    $s_stmt = $conn->prepare($staff_sql);
    $s_stmt->bind_param("i", $user_id);
    $s_stmt->execute();
    $s_res = $s_stmt->get_result();
    while ($staff = $s_res->fetch_assoc()) {
        $support_team[] = $staff;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Messages - Support</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* --- MODERN CHAT LAYOUT (FLEXBOX) --- */
        
        /* 1. Main Container: Fits screen height perfectly */
        .chat-layout {
            display: flex;
            height: calc(100vh - 80px); /* Subtract header height */
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 0.5rem;
            overflow: hidden;
            margin-top: 20px;
        }

        /* 2. Sidebar (Contacts) */
        .chat-sidebar {
            width: 320px;
            border-right: 1px solid #e5e7eb;
            display: flex;
            flex-direction: column;
            background: #f9fafb;
            flex-shrink: 0;
        }
        
        .contact-list { overflow-y: auto; flex: 1; }
        
        .contact-item {
            display: flex; align-items: center; padding: 15px;
            cursor: pointer; transition: background 0.2s; border-bottom: 1px solid #f3f4f6;
        }
        .contact-item:hover { background: #f3f4f6; }
        .contact-item.active { background: #eff6ff; border-left: 3px solid #2563eb; }
        
        .contact-avatar { width: 40px; height: 40px; border-radius: 50%; object-fit: cover; margin-right: 12px; }
        
        /* 3. Main Chat Area */
        .chat-main {
            flex: 1;
            display: flex;
            flex-direction: column;
            background: #fff;
            position: relative;
        }
        
        .chat-header {
            padding: 15px 20px;
            border-bottom: 1px solid #e5e7eb;
            display: flex; align-items: center; justify-content: space-between;
            background: #fff;
        }
        
        .chat-messages {
            flex: 1;
            overflow-y: auto;
            padding: 20px;
            background-color: #f9fafb;
            display: flex; flex-direction: column; gap: 15px;
        }
        
        .chat-input-area {
            padding: 15px;
            border-top: 1px solid #e5e7eb;
            background: #fff;
        }

        /* 4. Message Bubbles */
        .msg-bubble {
            max-width: 75%;
            padding: 12px 16px;
            border-radius: 12px;
            font-size: 0.95rem;
            line-height: 1.5;
            position: relative;
            word-wrap: break-word;
        }
        
        .msg-sent {
            align-self: flex-end;
            background: #2563eb;
            color: white;
            border-bottom-right-radius: 2px;
        }
        
        .msg-received {
            align-self: flex-start;
            background: #e5e7eb;
            color: #1f2937;
            border-bottom-left-radius: 2px;
        }
        
        .msg-time {
            font-size: 0.7rem; opacity: 0.7; margin-top: 4px; display: block; text-align: right;
        }

        /* 5. Mobile Responsiveness */
        @media (max-width: 768px) {
            .chat-layout { height: calc(100vh - 60px); margin-top: 0; border: none; border-radius: 0; }
            .chat-sidebar { width: 100%; position: absolute; z-index: 20; height: 100%; transition: transform 0.3s; }
            .chat-sidebar.hidden-mobile { transform: translateX(-100%); }
            .chat-main { width: 100%; }
            .back-btn { display: inline-flex; }
        }
        @media (min-width: 769px) {
            .chat-sidebar { transform: none !important; }
            .back-btn { display: none; }
        }

        /* Night Mode Overrides */
        html.night-mode .chat-layout, html.night-mode .chat-main, html.night-mode .chat-header, html.night-mode .chat-input-area { background: #111827; border-color: #374151; }
        html.night-mode .chat-sidebar { background: #1f2937; border-color: #374151; }
        html.night-mode .contact-item { border-color: #374151; }
        html.night-mode .contact-item:hover { background: #374151; }
        html.night-mode .contact-item.active { background: #374151; border-color: #60a5fa; }
        html.night-mode .chat-messages { background: #0f131a; }
        html.night-mode .msg-received { background: #374151; color: white; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af; }
        html.night-mode h4, html.night-mode h5 { color: white; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="is-verticle">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container p-0 md:p-5">

                <div class="chat-layout">
                    
                    <!-- LEFT: SIDEBAR -->
                    <div class="chat-sidebar <?php echo ($active_chat_id > 0) ? 'hidden-mobile' : ''; ?>" id="chatSidebar">
                        <div class="p-4 border-b border-gray-200 flex justify-between items-center">
                            <h2 class="text-xl font-bold text-gray-800">Messages</h2>
                        </div>
                        
                        <div class="contact-list" data-simplebar>
                            <?php if (!empty($contacts)): ?>
                                <?php foreach ($contacts as $contact): 
                                    $c_avatar = !empty($contact['avatar']) ? $contact['avatar'] : 'assets/images/avatars/placeholder.png';
                                    if(strpos($c_avatar, '../') !== false) $c_avatar = str_replace("../", "", $c_avatar);
                                    
                                    $isActive = ($contact['id'] == $active_chat_id) ? 'active' : '';
                                    $unreadClass = ($contact['unread'] > 0) ? 'font-bold text-black' : 'text-gray-500';
                                ?>
                                <a href="?chat_id=<?php echo $contact['id']; ?>" class="contact-item <?php echo $isActive; ?>">
                                    <div class="relative">
                                        <img src="<?php echo htmlspecialchars($c_avatar); ?>" class="contact-avatar">
                                        <?php if($contact['unread'] > 0): ?>
                                            <span class="absolute top-0 right-0 w-3 h-3 bg-red-500 border-2 border-white rounded-full"></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="flex justify-between items-baseline mb-1">
                                            <h5 class="text-sm font-semibold text-gray-900 truncate"><?php echo htmlspecialchars($contact['username']); ?></h5>
                                            <span class="text-xs text-gray-400"><?php echo date("M d", strtotime($contact['last_time'])); ?></span>
                                        </div>
                                        <p class="text-xs truncate <?php echo $unreadClass; ?>"><?php echo htmlspecialchars(substr($contact['last_msg'], 0, 35)) . '...'; ?></p>
                                    </div>
                                </a>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="p-8 text-center text-gray-400 text-sm">No conversations yet.</div>
                            <?php endif; ?>

                            <!-- Support Team Section -->
                            <?php if (!empty($support_team)): ?>
                                <div class="px-4 py-2 mt-4 bg-gray-100 text-xs font-bold text-gray-500 uppercase">Start New Chat</div>
                                <?php foreach ($support_team as $staff): 
                                    $s_avatar = !empty($staff['avatar']) ? $staff['avatar'] : 'assets/images/avatars/placeholder.png';
                                    if(strpos($s_avatar, '../') !== false) $s_avatar = str_replace("../", "", $s_avatar);
                                ?>
                                <a href="?chat_id=<?php echo $staff['id']; ?>" class="contact-item">
                                    <img src="<?php echo htmlspecialchars($s_avatar); ?>" class="contact-avatar">
                                    <div>
                                        <h5 class="text-sm font-semibold text-gray-900"><?php echo htmlspecialchars($staff['username']); ?></h5>
                                        <span class="text-xs text-blue-500 bg-blue-50 px-1.5 py-0.5 rounded"><?php echo $staff['role']; ?></span>
                                    </div>
                                </a>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- RIGHT: CHAT WINDOW -->
                    <div class="chat-main">
                        <?php if ($active_user): 
                             $active_avatar = !empty($active_user['avatar']) ? $active_user['avatar'] : 'assets/images/avatars/placeholder.png';
                             if(strpos($active_avatar, '../') !== false) $active_avatar = str_replace("../", "", $active_avatar);
                        ?>
                            <!-- Chat Header -->
                            <div class="chat-header">
                                <div class="flex items-center">
                                    <!-- Mobile Back Button -->
                                    <a href="messages.php" class="back-btn mr-3 text-gray-600 hover:text-blue-600">
                                        <ion-icon name="arrow-back" class="text-2xl"></ion-icon>
                                    </a>
                                    
                                    <img src="<?php echo htmlspecialchars($active_avatar); ?>" class="w-10 h-10 rounded-full object-cover mr-3 border border-gray-200">
                                    <div>
                                        <h4 class="font-bold text-gray-800 leading-tight"><?php echo htmlspecialchars($active_user['username']); ?></h4>
                                        <span class="text-xs text-green-600 font-medium"><?php echo $active_user['role']; ?></span>
                                    </div>
                                </div>
                                <button class="text-gray-400 hover:text-gray-600"><ion-icon name="ellipsis-vertical" class="text-xl"></ion-icon></button>
                            </div>

                            <!-- Messages Area -->
                            <div class="chat-messages" id="messageContainer">
                                <?php if(empty($messages)): ?>
                                    <div class="flex flex-col items-center justify-center h-full text-gray-400">
                                        <ion-icon name="chatbubbles-outline" class="text-5xl mb-2 opacity-50"></ion-icon>
                                        <p class="text-sm">Start the conversation with <?php echo htmlspecialchars($active_user['username']); ?>.</p>
                                    </div>
                                <?php else: ?>
                                    <?php foreach ($messages as $msg): 
                                        $is_me = ($msg['sender_id'] == $user_id);
                                        $align = $is_me ? 'msg-sent' : 'msg-received';
                                    ?>
                                    <div class="msg-bubble <?php echo $align; ?>">
                                        <?php echo nl2br(htmlspecialchars($msg['message'])); ?>
                                        <span class="msg-time <?php echo $is_me ? 'text-blue-200' : 'text-gray-500'; ?>">
                                            <?php echo date("H:i", strtotime($msg['created_at'])); ?>
                                            <?php if($is_me): ?>
                                                <ion-icon name="<?php echo ($msg['is_read'] == 1) ? 'checkmark-done' : 'checkmark'; ?>" class="ml-1"></ion-icon>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>

                            <!-- Input Area -->
                            <div class="chat-input-area">
                                <form method="POST" class="flex gap-2">
                                    <input type="hidden" name="send_message" value="1">
                                    <input type="hidden" name="receiver_id" value="<?php echo $active_chat_id; ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                    
                                    <input type="text" name="message" class="w-full border border-gray-300 rounded-full px-4 py-2.5 focus:outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 transition" placeholder="Type a message..." required autocomplete="off">
                                    
                                    <button type="submit" class="bg-blue-600 text-white w-10 h-10 rounded-full flex items-center justify-center hover:bg-blue-700 transition shadow-md flex-shrink-0">
                                        <ion-icon name="send" class="text-lg ml-0.5"></ion-icon>
                                    </button>
                                </form>
                            </div>

                        <?php else: ?>
                            <!-- Empty State (No Chat Selected) -->
                            <div class="flex flex-col items-center justify-center h-full bg-gray-50 text-gray-500 hidden md:flex">
                                <div class="w-20 h-20 bg-blue-100 text-blue-500 rounded-full flex items-center justify-center mb-4">
                                    <ion-icon name="paper-plane" class="text-4xl"></ion-icon>
                                </div>
                                <h3 class="text-lg font-bold text-gray-700">Select a Conversation</h3>
                                <p class="text-sm">Choose a contact from the left to start chatting.</p>
                            </div>
                            
                            <!-- Mobile Empty State (Show Sidebar) -->
                            <script>
                                if(window.innerWidth < 768) {
                                    document.getElementById('chatSidebar').classList.remove('hidden-mobile');
                                }
                            </script>
                        <?php endif; ?>
                    </div>

                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php if($is_logged_in) include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>

    <script>
        // Auto-Scroll to Bottom
        const container = document.getElementById('messageContainer');
        if (container) {
            container.scrollTop = container.scrollHeight;
        }
    </script>

</body>
</html>