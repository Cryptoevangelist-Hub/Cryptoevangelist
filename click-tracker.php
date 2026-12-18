<?php
require_once 'db.php';

// 1. Validate Input
$job_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($job_id > 0) {
    // 2. Fetch Target URL AND Job Title (Updated Query)
    $stmt = $conn->prepare("SELECT application_link, title, company_name FROM jobs WHERE id = ?");
    $stmt->bind_param("i", $job_id);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows > 0) {
        $row = $res->fetch_assoc();
        $raw_link = trim($row['application_link']);
        $job_title = $row['title'];

        // 3. Analytics: Increment Click Count
        $conn->query("UPDATE jobs SET clicks = clicks + 1 WHERE id = $job_id");

        // 4. SMART REDIRECTION ENGINE
        
        // A. Check explicit email format (contains @ and no slashes/http)
        if (strpos($raw_link, '@') !== false && strpos($raw_link, '/') === false && strpos($raw_link, 'http') === false) {
            
            // Create a professional subject line
            $subject = "Application for " . $job_title;
            
            // Encode spaces to %20 so it works in links
            $subject_encoded = rawurlencode($subject);

            // Construct Mailto Link
            if (strpos($raw_link, 'mailto:') !== 0) {
                $final_url = "mailto:" . $raw_link . "?subject=" . $subject_encoded;
            } else {
                // If admin already wrote "mailto:", check if they added a subject manually
                if (strpos($raw_link, '?') === false) {
                    $final_url = $raw_link . "?subject=" . $subject_encoded;
                } else {
                    $final_url = $raw_link; // Use admin's custom params
                }
            }
        } 
        // B. Check standard URL
        else {
            $final_url = $raw_link;
            // Force https if missing protocol
            if (!preg_match("~^(?:f|ht)tps?://~i", $final_url) && strpos($final_url, 'mailto:') === false) {
                $final_url = "https://" . $final_url;
            }
        }

        header("Location: " . $final_url);
        exit;
    }
}

// Fallback if invalid
header("Location: career.php");
exit;
?>