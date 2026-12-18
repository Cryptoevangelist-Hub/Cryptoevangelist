<?php
// includes/badge_engine.php

/**
 * Triggers a badge check for a specific user.
 * Calculates TOTAL history (Retroactive).
 */
function check_badges($conn, $target_user_id = null) {
    
    // Default to current logged-in user if no specific ID provided
    if ($target_user_id === null) {
        if (isset($_SESSION['user_id'])) {
            $target_user_id = $_SESSION['user_id'];
        } else {
            return; // No user to check
        }
    }

    $uid = intval($target_user_id);

    // -----------------------------------------
    // 1. GET ALL STATS (Historical Calculation)
    // -----------------------------------------

    // A. Learning Stats
    $courses_count = $conn->query("SELECT COUNT(*) FROM certificates WHERE user_id = $uid")->fetch_row()[0];
    
    // B. Engagement Stats (Combine Article Comments + Forum Replies)
    $article_comments = $conn->query("SELECT COUNT(*) FROM article_comments WHERE user_id = $uid")->fetch_row()[0];
    $forum_replies    = $conn->query("SELECT COUNT(*) FROM forum_replies WHERE user_id = $uid")->fetch_row()[0];
    $total_comments   = $article_comments + $forum_replies;

    // C. Forum Specific Stats
    $thread_count = $conn->query("SELECT COUNT(*) FROM forum_threads WHERE user_id = $uid")->fetch_row()[0];
    $solutions_count = $conn->query("SELECT COUNT(*) FROM forum_replies WHERE user_id = $uid AND is_solution = 1")->fetch_row()[0];

    // D. Reputation / Upvotes Received
    // (Note: You can check the 'reputation' column in users table directly if you store it there)
    $reputation_score = $conn->query("SELECT reputation FROM users WHERE id = $uid")->fetch_row()[0];


    // -----------------------------------------
    // 2. CHECK AGAINST BADGE RULES
    // -----------------------------------------
    $badges_res = $conn->query("SELECT * FROM badges");

    while ($badge = $badges_res->fetch_assoc()) {
        $award = false;
        $val = intval($badge['criteria_value']);

        switch ($badge['criteria_type']) {
            case 'signup':
                $award = true; 
                break;
                
            case 'courses':
                if ($courses_count >= $val) $award = true;
                break;
                
            case 'comments': 
                // Checks total of Article Comments + Forum Replies
                if ($total_comments >= $val) $award = true;
                break;
                
            // --- NEW FORUM CRITERIA ---
            case 'reputation': // Maps to Upvotes/Reputation
                if ($reputation_score >= $val) $award = true;
                break;
                
            case 'threads': // If you add "Threads Created" to Admin Panel later
                if ($thread_count >= $val) $award = true;
                break;
                
            case 'solutions': // If you add "Solutions" to Admin Panel later
                if ($solutions_count >= $val) $award = true;
                break;
                
            case 'special':
                // Keep your hardcoded logic just in case
                if ($badge['name'] == 'Discussion Starter' && $thread_count >= $val) $award = true;
                if ($badge['name'] == 'Problem Solver' && $solutions_count >= $val) $award = true;
                break;
        }

        // -----------------------------------------
        // 3. AWARD BADGE (Idempotent: Won't duplicate)
        // -----------------------------------------
        if ($award) {
            $badge_id = $badge['id'];
            
            // INSERT IGNORE ensures we don't give the same badge twice
            $conn->query("INSERT IGNORE INTO user_badges (user_id, badge_id, awarded_at) VALUES ($uid, $badge_id, NOW())");
            
            // Only notify if the row was actually inserted (Newly earned)
            if ($conn->affected_rows > 0) {
                $title = "Badge Unlocked: " . $conn->real_escape_string($badge['name']);
                $msg = "Congratulations! You earned the " . $conn->real_escape_string($badge['name']) . " badge.";
                $url = "profile.php";
                
                $n_stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, url, created_at) VALUES (?, ?, ?, ?, NOW())");
                $n_stmt->bind_param("isss", $uid, $title, $msg, $url);
                $n_stmt->execute();
            }
        }
    }
}
?>