<?php
// includes/spam_guard.php

function check_spam_protection($user_id, $content, $conn) {
    
    // 1. REPUTATION FIREWALL (Link Ban)
    // Fetch user reputation
    $rep_check = $conn->query("SELECT reputation FROM users WHERE id = $user_id")->fetch_row()[0];
    
    // If reputation is less than 20, DO NOT ALLOW LINKS
    if ($rep_check < 20) {
        // Check for http, https, www, or HTML anchor tags
        if (preg_match('/(http|https|ftp|www\.)/i', $content) || preg_match('/<a\s+[^>]*href/i', $content)) {
            return [
                'status' => false, 
                'msg' => '<b>Spam Protection:</b> You need at least 20 Reputation Points to post links. Please remove external links and try again.'
            ];
        }
    }

    // 2. RATE LIMITING (Time Gap)
    // Check last post time (Thread or Reply)
    $last_thread = $conn->query("SELECT created_at FROM forum_threads WHERE user_id = $user_id ORDER BY created_at DESC LIMIT 1")->fetch_assoc();
    $last_reply  = $conn->query("SELECT created_at FROM forum_replies WHERE user_id = $user_id ORDER BY created_at DESC LIMIT 1")->fetch_assoc();
    
    $last_time = 0;
    if ($last_thread) $last_time = strtotime($last_thread['created_at']);
    if ($last_reply) {
        $r_time = strtotime($last_reply['created_at']);
        if ($r_time > $last_time) $last_time = $r_time;
    }

    // If last post was less than 60 seconds ago
    if ((time() - $last_time) < 60) {
        $wait_time = 60 - (time() - $last_time);
        return [
            'status' => false, 
            'msg' => "<b>Slow down!</b> Please wait $wait_time seconds before posting again."
        ];
    }

    // 3. KEYWORD BLACKLIST
    $blacklist = ['casino', 'viagra', 'essay writing', 'crypto doubling', 'forex guarantee', 'hot singles'];
    foreach ($blacklist as $word) {
        if (stripos($content, $word) !== false) {
            return [
                'status' => false, 
                'msg' => '<b>Post Rejected:</b> Your content contains prohibited keywords.'
            ];
        }
    }

    // 4. SEO NUKE (Sanitize Output)
    // If they pass the checks, ensure any links have rel="nofollow"
    // We modify the content variable passed by reference, or return it.
    // Note: This regex finds <a> tags and injects rel="nofollow ugc"
    $clean_content = preg_replace_callback('/<a\s+(?:[^>]*?\s+)?href=(["\'])(.*?)\1/', function($matches) {
        // If it already has rel, replace it, otherwise add it
        return '<a href="' . $matches[2] . '" rel="nofollow ugc" target="_blank"';
    }, $content);

    return ['status' => true, 'sanitized_content' => $clean_content];
}
?>