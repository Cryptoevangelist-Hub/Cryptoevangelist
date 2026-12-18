<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php'; // Ensures Admin/Instructor Access

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$my_avatar = $_SESSION['avatar'] ?? '../assets/images/avatars/placeholder.png';

// Ensure avatar path is correct for Admin view
if (strpos($my_avatar, '../') === false) {
    $my_avatar = "../" . $my_avatar;
}

// Generate CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// -------------------------------------------------------------
// 1. HANDLE SENDING MESSAGES
// -------------------------------------------------------------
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
            
            // --- FIREBASE TRIGGER ---
            $fcm_path = __DIR__ . '/../includes/fcm_engine.php'; // Path from admin folder
            if (file_exists($fcm_path)) {
                require_once $fcm_path;
                
                $my_name = $_SESSION['username'] ?? 'Support Team';
                $preview = (strlen($message_content) > 50) ? substr($message_content, 0, 50) . '...' : $message_content;
                
                // Construct URL for Student (Student is in root)
                $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http");
                $chat_url = $protocol . "://" . $_SERVER['HTTP_HOST'] . "/messages.php?chat_id=" . $user_id; // Student sees Admin ID
                
                // Fix Image Path for Push
                $raw_avatar = str_replace("../", "", $my_avatar);
                $full_avatar_url = $protocol . "://" . $_SERVER['HTTP_HOST'] . "/" . $raw_avatar;

                send_push_notification($receiver_id, "New Message from " . $my_name, $preview, $chat_url, $full_avatar_url);
                
                // DB Notification
                $n_title = "New Message from Support";
                $n_stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())");
                $n_stmt->bind_param("isss", $receiver_id, $n_title, $preview, $chat_url);
                $n_stmt->execute();
            }
            // ------------------------

            header("Location: messages.php?chat_id=" . $receiver_id);
            exit;
        }
    }
}

// -------------------------------------------------------------
// 2. FETCH CONTACT LIST (Optimized)
// -------------------------------------------------------------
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
$stmt->bind_param("iiiiii", $user_id, $user_id, $user_id, $user_id, $user_id, $user_id);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $contacts[] = $row;
}

// -------------------------------------------------------------
// 3. ACTIVE CHAT LOGIC
// -------------------------------------------------------------
$active_chat_id = isset($_GET['chat_id']) ? intval($_GET['chat_id']) : 0;
$active_user = null;
$messages = [];

if ($active_chat_id > 0) {
    // Get Partner Details
    $au_stmt = $conn->prepare("SELECT id, username, avatar, role FROM users WHERE id = ?");
    $au_stmt->bind_param("i", $active_chat_id);
    $au_stmt->execute();
    $active_user = $au_stmt->get_result()->fetch_assoc();

    if ($active_user) {
        // Fix path for view
        if (!empty($active_user['avatar']) && strpos($active_user['avatar'], '../') === false) {
            $active_user['avatar'] = "../" . $active_user['avatar'];
        }

        // Mark Read
        $read_stmt = $conn->prepare("UPDATE messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ? AND is_read = 0");
        $read_stmt->bind_param("ii", $active_chat_id, $user_id);
        $read_stmt->execute();

        // Fetch Conversation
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
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Support Messages - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* --- MODERN CHAT LAYOUT (Identical to Student) --- */
        .chat-layout {
            display: flex;
            height: calc(100vh - 80px);
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 0.5rem;
            overflow: hidden;
            margin-top: 20px;
        }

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

        .msg-bubble {
            max-width: 75%;
            padding: 12px 16px;
            border-radius: 12px;
            font-size: 0.95rem;
            line-height: 1.5;
            position: relative;
            word-wrap: break-word;
        }
        
        .msg-sent { align-self: flex-end; background: #2563eb; color: white; border-bottom-right-radius: 2px; }
        .msg-received { align-self: flex-start; background: #e5e7eb; color: #1f2937; border-bottom-left-radius: 2px; }
        .msg-time { font-size: 0.7rem; opacity: 0.7; margin-top: 4px; display: block; text-align: right; }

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
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container p-0 md:p-5">

                <div class="chat-layout">
                    
                    <!-- LEFT: SIDEBAR -->
                    <div class="chat-sidebar <?php echo ($active_chat_id > 0) ? 'hidden-mobile' : ''; ?>" id="chatSidebar">
                        <div class="p-4 border-b border-gray-200 flex justify-between items-center">
                            <h2 class="text-xl font-bold text-gray-800">Inbox</h2>
                            
                            <!-- New Chat Button -->
                            <button class="bg-blue-100 text-blue-600 p-2 rounded-full hover:bg-blue-200" uk-toggle="target: #search-modal">
                                <ion-icon name="create-outline" class="text-xl"></ion-icon>
                            </button>
                        </div>
                        
                        <div class="contact-list" data-simplebar>
                            <?php if (!empty($contacts)): ?>
                               <?php foreach ($contacts as $contact): 
                                    $c_avatar = !empty($contact['avatar']) ? $contact['avatar'] : '../assets/images/avatars/placeholder.png';
                                    
                                    // SMART AVATAR LOGIC
                                    if (!filter_var($c_avatar, FILTER_VALIDATE_URL)) {
                                        // It's a local file, ensure it has ../
                                        if(strpos($c_avatar, '../') === false) {
                                            $c_avatar = "../" . $c_avatar;
                                        }
                                    }
                                    // If it is a URL (Google), leave it alone.
                                    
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
                                <div class="p-10 text-center text-gray-400 text-sm">
                                    <ion-icon name="mail-open-outline" class="text-4xl mb-2 opacity-50"></ion-icon>
                                    <p>No messages yet.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- RIGHT: CHAT WINDOW -->
                    <div class="chat-main">
                        <div class="message-content">
                        <?php if ($active_user): 
                             $active_avatar = !empty($active_user['avatar']) ? $active_user['avatar'] : '../assets/images/avatars/placeholder.png';
                             
                             // SMART AVATAR LOGIC (Fix for Google/Facebook)
                             if (!filter_var($active_avatar, FILTER_VALIDATE_URL)) {
                                 // Only add ../ if it's a local file and missing it
                                 if(strpos($active_avatar, '../') === false) {
                                     $active_avatar = "../" . $active_avatar;
                                 }
                             }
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
                                        <span class="text-xs text-blue-600 font-medium"><?php echo $active_user['role']; ?></span>
                                    </div>
                                </div>
                                <a href="students.php?edit=<?php echo $active_chat_id; ?>" target="_blank" class="text-gray-400 hover:text-blue-600" title="View Profile">
                                     <ion-icon name="information-circle" class="text-2xl"></ion-icon>
                                     </a>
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
                                    
                                    <input type="text" name="message" class="w-full border border-gray-300 rounded-full px-4 py-2.5 focus:outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 transition" placeholder="Type a reply..." required autocomplete="off">
                                    
                                    <button type="submit" class="bg-blue-600 text-white w-10 h-10 rounded-full flex items-center justify-center hover:bg-blue-700 transition shadow-md flex-shrink-0">
                                        <ion-icon name="send" class="text-lg ml-0.5"></ion-icon>
                                    </button>
                                </form>
                            </div>

                        <?php else: ?>
                            <!-- Empty State -->
                            <div class="flex flex-col items-center justify-center h-full bg-gray-50 text-gray-500 hidden md:flex">
                                <div class="w-20 h-20 bg-blue-100 text-blue-500 rounded-full flex items-center justify-center mb-4">
                                    <ion-icon name="mail-unread" class="text-4xl"></ion-icon>
                                </div>
                                <h3 class="text-lg font-bold text-gray-700">Support Inbox</h3>
                                <p class="text-sm">Select a conversation or start a new one.</p>
                            </div>
                            
                            <!-- Mobile Fix -->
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

        <?php include 'includes/sidebar.php'; ?>
    </div>

    <!-- NEW CHAT SEARCH MODAL -->
    <div id="search-modal" uk-modal>
        <div class="uk-modal-dialog rounded-md shadow-lg">
            <button class="uk-modal-close-default m-3" type="button" uk-close></button>
            <div class="uk-modal-header rounded-t-md"><h3 class="text-lg font-bold">Start New Chat</h3></div>
            <div class="p-6">
                <input type="text" id="userSearch" class="w-full border p-2 rounded mb-4" placeholder="Search user by name..." onkeyup="searchUsers()">
                <ul id="userResults" class="divide-y max-h-60 overflow-y-auto"></ul>
            </div>
        </div>
    </div>

    <?php include 'includes/footer.php'; ?>

    <script>
        // Auto-Scroll
        const container = document.getElementById('messageContainer');
        if (container) { container.scrollTop = container.scrollHeight; }

        // AJAX User Search Logic
        function searchUsers() {
            let query = document.getElementById('userSearch').value;
            let list = document.getElementById('userResults');
            
            if(query.length < 2) {
                list.innerHTML = '';
                return;
            }

            fetch('admin_search_users.php?q=' + encodeURIComponent(query))
            .then(res => res.json())
            .then(data => {
                list.innerHTML = ''; // Clear previous
                
                if (data.length === 0) {
                    list.innerHTML = '<li class="p-3 text-sm text-gray-500 text-center">No users found.</li>';
                    return;
                }

                data.forEach(user => {
                    let item = `
                        <li class="p-2 hover:bg-gray-50 cursor-pointer">
                            <a href="messages.php?chat_id=${user.id}" class="flex items-center gap-3">
                                <img src="${user.avatar}" class="w-8 h-8 rounded-full object-cover">
                                <div>
                                    <div class="font-bold text-sm text-gray-800">${user.username}</div>
                                    <div class="text-xs text-gray-500">${user.role} • ${user.email}</div>
                                </div>
                            </a>
                        </li>
                    `;
                    list.insertAdjacentHTML('beforeend', item);
                });
            })
            .catch(err => console.error('Search error:', err));
        }
    </script>

</body>
</html>