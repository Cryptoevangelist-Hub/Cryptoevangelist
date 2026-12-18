<?php
session_start();
require_once '../db.php';

header('Content-Type: application/json');

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'msg' => 'Please login']);
    exit;
}

$user_id = $_SESSION['user_id'];
$action = $_POST['action'] ?? '';

// =========================================================
// ACTION 1: TOGGLE LIKE (With Firebase Image Support)
// =========================================================
if ($action == 'toggle_like') {
    
    $article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : 0;

    if ($article_id <= 0) {
        echo json_encode(['status' => 'error', 'msg' => 'Invalid Article ID']);
        exit;
    }

    $check = $conn->query("SELECT id FROM article_likes WHERE user_id = $user_id AND article_id = $article_id");
    
    if ($check && $check->num_rows > 0) {
        // Unlike
        $conn->query("DELETE FROM article_likes WHERE user_id = $user_id AND article_id = $article_id");
        $liked = false;
    } else {
        // Like
        $conn->query("INSERT INTO article_likes (user_id, article_id) VALUES ($user_id, $article_id)");
        $liked = true;

        // --- FIREBASE NOTIFICATION TRIGGER (WITH IMAGE) ---
        // 1. Fetch Article Title AND Image
        $art_query = $conn->query("SELECT title, image FROM articles WHERE id = $article_id");
        $art_data = $art_query->fetch_assoc();
        
        if ($art_data) {
            $author_id = 1; // Admin ID (Or fetch dynamic author if needed)

            if ($user_id != $author_id) {
                require_once 'fcm_engine.php';

                // 2. Prepare Absolute Image URL (Required for Push)
                $image_url = null;
                if (!empty($art_data['image'])) {
                    // Remove "../" if saved from admin to get clean relative path
                    $clean_path = str_replace("../", "", $art_data['image']);
                    // Construct full https link
                    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http");
                    $image_url = $protocol . "://" . $_SERVER['HTTP_HOST'] . "/" . $clean_path;
                }

                // 3. Send Push with Image (5th Argument)
                send_push_notification(
                    $author_id, 
                    "New Like", 
                    "Someone liked your article: " . substr($art_data['title'], 0, 30) . "...", 
                    "https://" . $_SERVER['HTTP_HOST'] . "/article-read.php?id=" . $article_id,
                    $image_url // <--- PASSING THE IMAGE HERE
                );

                // Save to Internal Notifications (Bell Icon)
                $n_title = "New Like";
                $n_msg = "Someone liked your article: " . $art_data['title'];
                $n_url = "article-read.php?id=" . $article_id;
                $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())");
                $stmt->bind_param("isss", $author_id, $n_title, $n_msg, $n_url);
                $stmt->execute();
            }
        }
        // -------------------------------------
    }
    
    // Return new count
    $count = $conn->query("SELECT COUNT(*) FROM article_likes WHERE article_id = $article_id")->fetch_row()[0];
    echo json_encode(['status' => 'success', 'liked' => $liked, 'count' => $count]);
    exit;
}

// =========================================================
// ACTION 2: TOGGLE BOOKMARK
// =========================================================
if ($action == 'toggle_bookmark') {
    
    $article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : 0;
    
    if ($article_id <= 0) {
        echo json_encode(['status' => 'error', 'msg' => 'Invalid Article ID']);
        exit;
    }

    $check = $conn->query("SELECT id FROM article_bookmarks WHERE user_id = $user_id AND article_id = $article_id");
    
    if ($check && $check->num_rows > 0) {
        $conn->query("DELETE FROM article_bookmarks WHERE user_id = $user_id AND article_id = $article_id");
        $bookmarked = false;
    } else {
        $conn->query("INSERT INTO article_bookmarks (user_id, article_id) VALUES ($user_id, $article_id)");
        $bookmarked = true;
    }
    
    echo json_encode(['status' => 'success', 'bookmarked' => $bookmarked]);
    exit;
}

// =========================================================
// ACTION 4: TOGGLE JOB SAVE (NEW)
// =========================================================
if ($action == 'toggle_job_save') {
    
    $job_id = isset($_POST['job_id']) ? intval($_POST['job_id']) : 0;
    
    if ($job_id <= 0) { 
        echo json_encode(['status' => 'error', 'msg' => 'Invalid Job ID']); 
        exit; 
    }
    
    $check = $conn->query("SELECT id FROM job_bookmarks WHERE user_id = $user_id AND job_id = $job_id");
    
    if ($check->num_rows > 0) {
        // Remove Bookmark
        $conn->query("DELETE FROM job_bookmarks WHERE user_id = $user_id AND job_id = $job_id");
        $saved = false;
    } else {
        // Add Bookmark
        $conn->query("INSERT INTO job_bookmarks (user_id, job_id) VALUES ($user_id, $job_id)");
        $saved = true;
    }
    
    echo json_encode(['status' => 'success', 'saved' => $saved]);
    exit;
}

// =========================================================
// ACTION 3: TOGGLE EVENT RSVP (NEW FEATURE)
// =========================================================
if ($action == 'toggle_rsvp') {
    
    $event_id = isset($_POST['event_id']) ? intval($_POST['event_id']) : 0;
    
    if ($event_id <= 0) { 
        echo json_encode(['status' => 'error', 'msg' => 'Invalid Event ID']); 
        exit; 
    }
    
    $check = $conn->query("SELECT id FROM event_rsvps WHERE user_id = $user_id AND event_id = $event_id");
    
    if ($check->num_rows > 0) {
        // Remove RSVP
        $conn->query("DELETE FROM event_rsvps WHERE user_id = $user_id AND event_id = $event_id");
        $rsvpd = false;
    } else {
        // Add RSVP
        $conn->query("INSERT INTO event_rsvps (user_id, event_id) VALUES ($user_id, $event_id)");
        $rsvpd = true;
        
        // Optional: Notify Admin about new RSVP?
        // (You can add notification logic here if desired later)
    }
    
    // Get new count
    $count = $conn->query("SELECT COUNT(*) FROM event_rsvps WHERE event_id = $event_id")->fetch_row()[0];
    
    echo json_encode(['status' => 'success', 'rsvpd' => $rsvpd, 'count' => $count]);
    exit;
}

// Default error if action not matched
echo json_encode(['status' => 'error', 'msg' => 'Invalid Action', 'received_action' => $action]);
?>