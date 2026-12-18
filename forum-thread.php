<?php
session_start();
require_once 'db.php';
require_once 'includes/badge_engine.php';
require_once 'includes/spam_guard.php';
// 1. USER STATE
$is_logged_in = isset($_SESSION['user_id']);
$user_id = $is_logged_in ? $_SESSION['user_id'] : 0;
$user_role = $_SESSION['role'] ?? 'Student';
$is_admin = ($user_role === 'Admin');

// 2. FETCH THREAD
if (isset($_GET['slug'])) {
    $slug = $_GET['slug'];
    $stmt = $conn->prepare("SELECT t.*, c.title as cat_title, c.slug as cat_slug, u.username, u.avatar, u.reputation, u.role, u.id as author_id 
                            FROM forum_threads t 
                            JOIN forum_categories c ON t.category_id = c.id 
                            JOIN users u ON t.user_id = u.id 
                            WHERE t.slug = ?");
    $stmt->bind_param("s", $slug);
} elseif (isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $stmt = $conn->prepare("SELECT t.*, c.title as cat_title, c.slug as cat_slug, u.username, u.avatar, u.reputation, u.role, u.id as author_id 
                            FROM forum_threads t 
                            JOIN forum_categories c ON t.category_id = c.id 
                            JOIN users u ON t.user_id = u.id 
                            WHERE t.id = ?");
    $stmt->bind_param("i", $id);
} else {
    header("Location: forum.php"); exit;
}

$stmt->execute();
$thread = $stmt->get_result()->fetch_assoc();

if (!$thread) { header("Location: forum.php"); exit; }

$thread_id = $thread['id'];
$is_author = ($user_id == $thread['author_id']); 

// Increment Views
$conn->query("UPDATE forum_threads SET views = views + 1 WHERE id = $thread_id");

// ---------------------------------------------------------
// 3. ACTION HANDLERS
// ---------------------------------------------------------

$msg = "";

// A. DELETE ACTION (Thread or Reply)
if (isset($_GET['delete']) && isset($_GET['type']) && isset($_GET['del_id'])) {
    if ($is_logged_in) {
        $del_type = $_GET['type'];
        $del_id = intval($_GET['del_id']);
        
        // Verify Ownership or Admin status
        $table = ($del_type == 'thread') ? 'forum_threads' : 'forum_replies';
        $check = $conn->query("SELECT user_id FROM $table WHERE id = $del_id")->fetch_assoc();
        
        if ($check && ($is_admin || $check['user_id'] == $user_id)) {
            // Proceed Delete
            $conn->query("DELETE FROM $table WHERE id = $del_id");
            
            if ($del_type == 'thread') {
                // Delete related replies
                $conn->query("DELETE FROM forum_replies WHERE thread_id = $del_id");
                header("Location: forum.php?msg=deleted"); exit;
            } else {
                header("Location: forum-thread.php?id=$thread_id&msg=deleted"); exit;
            }
        }
    }
}

// B. POST REPLY & NOTIFY
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_reply'])) {
    if (!$is_logged_in) {
        $msg = '<div class="bg-red-100 text-red-700 p-3 rounded mb-4">Please login to reply.</div>';
    } else {
        $content = $_POST['content'];
        
        if (!empty($content)) {
            // Spam Check
            $spam_check = check_spam_protection($user_id, $content, $conn);
            if ($spam_check['status'] === false) {
                $msg = '<div class="bg-yellow-100 border border-yellow-400 text-yellow-700 px-4 py-3 rounded mb-4">' . $spam_check['msg'] . '</div>';
            } else {
                $safe_content = $spam_check['sanitized_content'];
                
                $stmt = $conn->prepare("INSERT INTO forum_replies (thread_id, user_id, content, created_at) VALUES (?, ?, ?, NOW())");
                $stmt->bind_param("iis", $thread_id, $user_id, $safe_content);
                
                if ($stmt->execute()) {
    // Gamification: +2 Rep
    $conn->query("UPDATE users SET reputation = reputation + 2 WHERE id = $user_id");
    // --- TRIGGER BADGE CHECK ---
    check_badges($conn, $user_id);
    
    // --- NOTIFICATION LOGIC (DB + FIREBASE) ---
    // Notify Thread Owner (if it's not me replying to myself)
    if ($thread['author_id'] != $user_id) {
        
        // 1. Database Notification
        $n_title = "New Reply: " . substr($thread['title'], 0, 20) . "...";
        $n_msg = "Someone replied to your topic.";
        $n_url = "forum-thread.php?id=$thread_id";
        
        $n_stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())");
        $n_stmt->bind_param("isss", $thread['author_id'], $n_title, $n_msg, $n_url);
        $n_stmt->execute();

        // 2. Firebase Push Notification
        require_once 'includes/fcm_engine.php';
        send_push_notification(
            $thread['author_id'], 
            "New Reply in Forum", 
            "Someone replied to: " . $thread['title'], 
            "https://" . $_SERVER['HTTP_HOST'] . "/forum-thread.php?id=" . $thread_id
        );
    }
    // ------------------------------------------

    header("Location: forum-thread.php?id=$thread_id&posted=1");
    exit;
}
            }
        }
    }
}

// C. UPVOTE & NOTIFY
if (isset($_GET['action']) && $_GET['action'] == 'vote' && isset($_GET['item_id']) && isset($_GET['type'])) {
    if ($is_logged_in) {
        $item_id = intval($_GET['item_id']);
        $type = $_GET['type'];
        
        $check = $conn->query("SELECT id FROM forum_votes WHERE user_id = $user_id AND item_id = $item_id AND item_type = '$type'");
        
        if ($check->num_rows == 0) {
            $stmt = $conn->prepare("INSERT INTO forum_votes (user_id, item_id, item_type) VALUES (?, ?, ?)");
            $stmt->bind_param("iis", $user_id, $item_id, $type);
            $stmt->execute();
            
            // Award Rep & Notify Creator
            if ($type == 'thread') {
                // Thread has a title
                $creator_res = $conn->query("SELECT user_id, title FROM forum_threads WHERE id = $item_id");
            } else {
                // Reply does NOT have a title, just fetch user_id
                $creator_res = $conn->query("SELECT user_id FROM forum_replies WHERE id = $item_id");
            }
            
            if ($creator_res->num_rows > 0) {
                $c_row = $creator_res->fetch_assoc();
                $creator_id = $c_row['user_id'];
                
                if ($creator_id != $user_id) {
                    $conn->query("UPDATE users SET reputation = reputation + 5 WHERE id = $creator_id");
                    // --- TRIGGER BADGE CHECK ---
    check_badges($conn, $creator_id);
                    
                    // --- NOTIFICATION LOGIC ---
                    $n_title = "New Upvote!";
                    $n_msg = "Someone liked your " . $type . ".";
                    $n_url = "forum-thread.php?id=$thread_id";
                    $conn->query("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES ($creator_id, '$n_title', '$n_msg', '$n_url', NOW())");
                    // --------------------------
                }
            }
        }
        header("Location: forum-thread.php?id=$thread_id");
        exit;
    } else {
        $return = base64_encode("forum-thread.php?id=$thread_id");
        header("Location: login.php?return=$return");
        exit;
    }
}

// D. MARK AS SOLUTION
if (isset($_GET['action']) && $_GET['action'] == 'solve' && isset($_GET['reply_id'])) {
    // Only logged-in Thread Author can accept a solution
    if ($is_logged_in && $is_author) {
        $reply_id = intval($_GET['reply_id']);

        // Verify that this reply actually belongs to this thread
        $verify = $conn->query("SELECT id, user_id FROM forum_replies WHERE id = $reply_id AND thread_id = $thread_id");
        
        if ($verify->num_rows > 0) {
            $r_data = $verify->fetch_assoc();
            $solver_id = $r_data['user_id'];

            // 1. Unmark any previous solution in this thread (only 1 allowed)
            $conn->query("UPDATE forum_replies SET is_solution = 0 WHERE thread_id = $thread_id");

            // 2. Mark this reply as the solution
            $conn->query("UPDATE forum_replies SET is_solution = 1 WHERE id = $reply_id");

            // 3. Mark thread as Solved
            $conn->query("UPDATE forum_threads SET is_solved = 1 WHERE id = $thread_id");

            // 4. Gamification: Award +10 Rep to the Solver (if they didn't solve their own question)
            if ($solver_id != $user_id) {
                $conn->query("UPDATE users SET reputation = reputation + 10 WHERE id = $solver_id");
                // --- TRIGGER BADGE CHECK ---
    check_badges($conn, $solver_id);
                
                // Notify the Solver
                $n_title = "Solution Accepted!";
                $n_msg = "Your answer was marked as the best solution.";
                $n_url = "forum-thread.php?id=$thread_id";
                $conn->query("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES ($solver_id, '$n_title', '$n_msg', '$n_url', NOW())");
            }

            header("Location: forum-thread.php?id=$thread_id&msg=solved");
            exit;
        }
    }
}

// 4. FETCH REPLIES
$replies_sql = "SELECT r.*, u.username, u.avatar, u.role, u.reputation, u.id as author_id,
                (SELECT COUNT(*) FROM forum_votes WHERE item_id = r.id AND item_type = 'reply') as votes
                FROM forum_replies r 
                JOIN users u ON r.user_id = u.id 
                WHERE r.thread_id = $thread_id 
                ORDER BY r.is_solution DESC, r.created_at ASC"; 
$replies_res = $conn->query($replies_sql);

// Thread Votes
$thread_votes = $conn->query("SELECT COUNT(*) FROM forum_votes WHERE item_id = $thread_id AND item_type = 'thread'")->fetch_row()[0];
?>

<!DOCTYPE html>
<html lang="en">
<!-- Head Section (Same as before) -->
<head> 
    <title><?php echo htmlspecialchars($thread['title']); ?> - Forum</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js"></script>
    <script>
        var isNight = localStorage.getItem('gmtNightMode');
        if (isNight) { document.documentElement.className += ' night-mode'; }
        
        tinymce.init({
            selector: '#reply_content',
            height: 250,
            skin: isNight ? 'oxide-dark' : 'oxide',
            content_css: isNight ? 'dark' : 'default',
            plugins: 'link image codesample',
            toolbar: 'bold italic | bullist numlist | link image codesample',
            menubar: false,
            statusbar: false
        });
    </script>
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-600 { color: #9ca3af !important; }
        html.night-mode .border-gray-100 { border-color: #374151 !important; }
        html.night-mode .bg-gray-50 { background-color: #111827 !important; border-color: #374151 !important; }
        .solution-glow { border: 2px solid #10b981; box-shadow: 0 0 15px rgba(16, 185, 129, 0.2); }
    </style>
    <!-- GOOGLE SCHEMA MARKUP (Q&A) -->
    <?php
    // 1. Prepare Data for Schema
    $schema_answers = [];
    $accepted_answer_schema = null;
    $schema_reply_count = 0;

    // Loop through replies to build Schema Object
    if ($replies_res->num_rows > 0) {
        while($r = $replies_res->fetch_assoc()) {
            $schema_reply_count++;
            
            // Clean content for SEO (Strip HTML tags)
            $clean_text = strip_tags(html_entity_decode($r['content']));
            // If text is too short, provide default to avoid errors
            if(empty($clean_text)) $clean_text = "See image/content in post.";

            $answer_node = [
                "@type" => "Answer",
                "text" => $clean_text,
                "dateCreated" => date("c", strtotime($r['created_at'])),
                "upvoteCount" => intval($r['votes']),
                "url" => (isset($_SERVER['HTTPS']) ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'] . "#reply-" . $r['id'],
                "author" => [
                    "@type" => "Person",
                    "name" => $r['username']
                ]
            ];

            if ($r['is_solution'] == 1) {
                $accepted_answer_schema = $answer_node;
            } else {
                $schema_answers[] = $answer_node;
            }
        }
        // CRITICAL: Reset the pointer so the HTML loop below works!
        $replies_res->data_seek(0);
    }

    // 2. Build the Main Question Object
    $schema_data = [
        "@context" => "https://schema.org",
        "@type" => "QAPage",
        "mainEntity" => [
            "@type" => "Question",
            "name" => $thread['title'],
            "text" => strip_tags(html_entity_decode($thread['content'])),
            "answerCount" => $schema_reply_count,
            "upvoteCount" => intval($thread_votes),
            "dateCreated" => date("c", strtotime($thread['created_at'])),
            "author" => [
                "@type" => "Person",
                "name" => $thread['username']
            ]
        ]
    ];

    // 3. Inject Answers into Object
    if ($accepted_answer_schema) {
        $schema_data['mainEntity']['acceptedAnswer'] = $accepted_answer_schema;
    }
    if (!empty($schema_answers)) {
        $schema_data['mainEntity']['suggestedAnswer'] = $schema_answers;
    }
    ?>

    <script type="application/ld+json">
        <?php echo json_encode($schema_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>
    </script>
</head>

<body>

    <div id="wrapper" class="<?php echo $is_logged_in ? 'is-verticle' : ''; ?>">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <!-- Breadcrumbs -->
                <div class="flex items-center space-x-2 text-sm text-gray-500 mb-6">
                    <a href="forum.php" class="hover:text-blue-600">Forum</a>
                    <span class="text-gray-300">/</span>
                    <a href="forum.php?category=<?php echo $thread['cat_slug']; ?>" class="hover:text-blue-600"><?php echo htmlspecialchars($thread['cat_title']); ?></a>
                </div>

                <div class="lg:flex lg:space-x-12">
                    
                    <!-- LEFT: Discussion -->
                    <div class="lg:w-3/4">
                        
                        <!-- Main Thread Post (Redesigned) -->
                        <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 md:p-8 mb-8 relative">
                            
                            <?php if($thread['is_solved']): ?>
                                <div class="inline-block bg-green-100 text-green-700 text-xs font-bold px-3 py-1 rounded-full mb-4 border border-green-200">
                                    <ion-icon name="checkmark-circle" class="mr-1 text-sm align-middle"></ion-icon> Solved
                                </div>
                            <?php endif; ?>

                            <!-- 1. HEADER: Title & Actions -->
                            <div class="flex justify-between items-start mb-6">
                                <h1 class="text-2xl md:text-3xl font-extrabold text-gray-900 leading-tight w-full"> 
                                    <?php echo htmlspecialchars($thread['title']); ?> 
                                </h1>
                                
                                <!-- Edit/Delete Actions (Top Right) -->
                                <?php if($is_admin || $is_author): ?>
                                    <div class="flex space-x-2 shrink-0 ml-4">
                                        <a href="forum-edit.php?type=thread&id=<?php echo $thread['id']; ?>" class="p-2 bg-gray-50 rounded-md hover:bg-blue-600 hover:text-white text-gray-500 transition border">
                                            <ion-icon name="create-outline" class="text-lg"></ion-icon>
                                        </a>
                                        <a href="?id=<?php echo $thread['id']; ?>&delete=true&type=thread&del_id=<?php echo $thread['id']; ?>" onclick="return confirm('Delete this thread?');" class="p-2 bg-gray-50 rounded-md hover:bg-red-600 hover:text-white text-gray-500 transition border">
                                            <ion-icon name="trash-outline" class="text-lg"></ion-icon>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- 2. META BAR: Author & Votes (The "Admin at Top") -->
                            <div class="flex flex-wrap items-center justify-between border-b border-gray-100 pb-6 mb-6 gap-4">
                                
                                <!-- Author Info -->
                                <div class="flex items-center space-x-3">
                                    <?php 
                                        $t_avatar = !empty($thread['avatar']) ? str_replace("../", "", $thread['avatar']) : 'assets/images/avatars/placeholder.png'; 
                                    ?>
                                    <img src="<?php echo htmlspecialchars($t_avatar); ?>" class="w-12 h-12 rounded-full object-cover border-2 border-white shadow-sm">
                                    <div>
                                        <a href="profile-public.php?username=<?php echo urlencode($thread['username']); ?>" class="font-bold text-gray-900 hover:text-blue-600 transition text-base block"> 
                                            <?php echo htmlspecialchars($thread['username']); ?> 
                                        </a>
                                        <div class="text-xs text-gray-500 flex items-center gap-2"> 
                                            <span class="bg-blue-50 text-blue-600 px-1.5 py-0.5 rounded font-bold"><?php echo $thread['reputation']; ?> Rep</span>
                                            <span>&bull;</span>
                                            <span><?php echo date("M d, Y", strtotime($thread['created_at'])); ?></span>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Voting Button (Enhanced & Fixed) -->
                                <div>
                                    <a href="?id=<?php echo $thread['id']; ?>&action=vote&type=thread&item_id=<?php echo $thread['id']; ?>" 
                                       class="group flex items-center gap-3 px-5 py-2 rounded-full border border-gray-300 bg-white hover:border-blue-600 hover:shadow-md hover:-translate-y-0.5 transition-all duration-200"
                                       title="Found this helpful? Upvote it!">
                                        
                                        <!-- Animated Icon Box -->
                                        <div class="bg-gray-100 text-gray-500 w-8 h-8 rounded-full flex items-center justify-center group-hover:bg-blue-600 group-hover:text-white transition-colors">
                                            <ion-icon name="thumbs-up" class="text-lg"></ion-icon>
                                        </div>

                                        <!-- Text & Count -->
                                        <div class="flex flex-col">
                                            <span class="text-[10px] font-bold uppercase text-gray-400 tracking-wider group-hover:text-blue-600">Upvote</span>
                                            <span class="text-lg font-extrabold text-gray-800 leading-none group-hover:text-blue-800"><?php echo $thread_votes; ?></span>
                                        </div>
                                    </a>
                                </div>

                            </div>

                            <!-- 3. CONTENT (The "Drop Down") -->
                            <div class="prose max-w-none text-gray-800 text-lg leading-relaxed">
                                <?php echo $thread['content']; ?>
                            </div>

                        </div>
                    

                        <!-- Replies Section -->
                        <h3 class="text-lg font-semibold mb-4"> Replies (<?php echo $replies_res->num_rows; ?>) </h3>
                        
                        <div class="space-y-6">
                            <?php if($replies_res->num_rows > 0): ?>
                                <?php while($reply = $replies_res->fetch_assoc()): 
                                    $r_avatar = !empty($reply['avatar']) ? str_replace("../", "", $reply['avatar']) : 'assets/images/avatars/placeholder.png';
                                    $is_solution = $reply['is_solution'];
                                    $solution_class = $is_solution ? 'solution-glow border-green-500' : 'border-gray-100';
                                    
                                    // Check reply ownership
                                    $is_reply_author = ($user_id == $reply['author_id']);
                                ?>
                                <div class="bg-white rounded-md shadow p-6 border <?php echo $solution_class; ?> relative group" id="reply-<?php echo $reply['id']; ?>">
                                    
                                    <?php if($is_solution): ?>
                                        <div class="absolute -top-3 left-6 bg-green-100 text-green-700 px-3 py-1 rounded-full text-xs font-bold border border-green-200 flex items-center shadow-sm">
                                            <ion-icon name="checkmark-circle" class="mr-1 text-lg"></ion-icon> Best Solution
                                        </div>
                                    <?php endif; ?>

                                    <!-- Edit/Delete Reply Buttons -->
                                    <?php if($is_admin || $is_reply_author): ?>
                                        <div class="absolute top-4 right-4 opacity-0 group-hover:opacity-100 transition flex space-x-2">
                                            <a href="forum-edit.php?type=reply&id=<?php echo $reply['id']; ?>" class="text-xs text-blue-500 hover:underline">Edit</a>
                                            <a href="?id=<?php echo $thread['id']; ?>&delete=true&type=reply&del_id=<?php echo $reply['id']; ?>" onclick="return confirm('Delete this reply?');" class="text-xs text-red-500 hover:underline">Delete</a>
                                        </div>
                                    <?php endif; ?>

                                    <div class="flex gap-4">
                                       <!-- Vote Control (Fixed & Improved) -->
                                    <div class="flex flex-col items-center pt-2 mr-2">
                                        <a href="?id=<?php echo $thread['id']; ?>&action=vote&type=reply&item_id=<?php echo $reply['id']; ?>" 
                                           class="w-10 h-10 rounded-full bg-gray-50 border border-gray-200 flex items-center justify-center text-gray-400 hover:text-blue-600 hover:bg-blue-50 hover:border-blue-200 transition shadow-sm"
                                           title="Upvote this answer">
                                            <ion-icon name="thumbs-up" class="text-lg"></ion-icon>
                                        </a>
                                        <span class="font-bold text-sm text-gray-600 mt-1"> <?php echo $reply['votes']; ?> </span>
                                    </div>

                                        <div class="flex-1">
                                            <!-- Meta -->
                                            <div class="flex items-center justify-between mb-3">
                                                <div class="flex items-center space-x-2">
                                                    <img src="<?php echo htmlspecialchars($r_avatar); ?>" class="w-8 h-8 rounded-full object-cover">
                                                   <a href="profile-public.php?username=<?php echo urlencode($reply['username']); ?>" class="font-semibold text-sm hover:text-blue-600 hover:underline transition"> 
    <?php echo htmlspecialchars($reply['username']); ?> 
</a>
                                                    <span class="text-xs bg-gray-100 px-2 py-0.5 rounded text-gray-500"> <?php echo $reply['reputation']; ?> Rep </span>
                                                    <span class="text-xs text-gray-400"> &bull; <?php echo date("M d, H:i", strtotime($reply['created_at'])); ?> </span>
                                                </div>
                                                
                                                <!-- Action: Mark as Solution -->
                                                <?php if($is_logged_in && $is_author && !$is_solution): ?>
                                                    <a href="?id=<?php echo $thread['id']; ?>&action=solve&reply_id=<?php echo $reply['id']; ?>" class="text-xs border border-green-500 text-green-600 px-2 py-1 rounded hover:bg-green-50 transition">
                                                        <ion-icon name="checkmark-outline"></ion-icon> Accept Answer
                                                    </a>
                                                <?php endif; ?>
                                            </div>

                                            <!-- Body -->
                                            <div class="text-gray-700 text-sm leading-relaxed">
                                                <?php echo $reply['content']; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <div class="text-center py-10 bg-gray-50 rounded border border-dashed text-gray-500">
                                    No replies yet. Be the first to help!
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Reply Box -->
                        <div class="mt-10 mb-20">
                            <?php if($is_logged_in): ?>
                                <h3 class="text-lg font-semibold mb-3"> Post a Reply </h3>
                                <?php echo is_array($msg) ? implode('<br>', $msg) : $msg; ?>
                                <div class="bg-white rounded-md shadow p-6">
                                    <form method="POST">
                                        <textarea id="reply_content" name="content"></textarea>
                                        <div class="text-right mt-4">
                                            <button type="submit" name="submit_reply" class="bg-blue-600 text-white px-6 py-2.5 rounded-md font-bold hover:bg-blue-700 shadow-md transition">
                                                Post Reply
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            <?php else: ?>
                                <div class="bg-blue-50 border border-blue-100 p-6 rounded-md text-center">
                                    <h4 class="font-bold text-blue-900 mb-2">Join the conversation</h4>
                                    <p class="text-blue-700 mb-4">You must be logged in to reply to this topic.</p>
                                    <a href="login.php?return=<?php echo base64_encode("forum-thread.php?id=$thread_id"); ?>" class="bg-blue-600 text-white px-6 py-2 rounded-md font-bold hover:bg-blue-700">Log In</a>
                                </div>
                           <?php endif; ?>
                        </div>

                    </div> <!-- This closes the Left Column (lg:w-3/4) -->

                    <!-- RIGHT: Sidebar (Now properly inside the flex container) -->
                    <div class="lg:w-1/4 mt-8 lg:mt-0 space-y-6">
                        
                        <!-- Stats Widget -->
                        <div class="bg-white rounded-md shadow p-5">
                            <div class="grid grid-cols-2 gap-4 text-center">
                                <div>
                                    <div class="text-2xl font-bold text-gray-700"><?php echo $thread['views']; ?></div>
                                    <div class="text-xs text-gray-500 uppercase">Views</div>
                                </div>
                                <div>
                                    <div class="text-2xl font-bold text-gray-700"><?php echo $replies_res->num_rows; ?></div>
                                    <div class="text-xs text-gray-500 uppercase">Replies</div>
                                </div>
                            </div>
                        </div>

                    </div> 

                </div>

            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php if($is_logged_in) include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>


</body>
</html>