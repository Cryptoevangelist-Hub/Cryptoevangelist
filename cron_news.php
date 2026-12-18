<?php
// cron_news.php

// 1. SECURITY: Only allow if Secret Key is present
// This prevents hackers from spam-running your importer
$secret_key = "AutoNewsUpdate2025"; // Change this if you want

if (!isset($_GET['key']) || $_GET['key'] !== $secret_key) {
    // If running from CLI (Command Line), skip check
    if (php_sapi_name() !== 'cli') {
        die("Access Denied: Invalid Secret Key.");
    }
}

// ... rest of your code ...
// cron_news.php (The Silent Worker)
// This script should be called by the Server Cron Job every 5 minutes.

// Prevent browser access if needed (Optional, remove if you want to test manually)
// if (php_sapi_name() !== 'cli' && !isset($_GET['force'])) { die("Access Denied"); }

require_once __DIR__ . '/db.php';

// 1. FETCH SETTINGS
$settings = [];
$res = $conn->query("SELECT * FROM system_settings WHERE setting_key LIKE 'rss_%' OR setting_key = 'news_import_limit'");
while ($row = $res->fetch_assoc()) $settings[$row['setting_key']] = $row['setting_value'];

// 2. CHECK: Is Automation Enabled?
if (($settings['rss_auto_enabled'] ?? '0') !== '1') {
    die("Automation is OFF.");
}

// 3. CHECK: Is it time to run?
$last_run = intval($settings['rss_last_run'] ?? 0);
$interval_minutes = intval($settings['rss_fetch_interval'] ?? 60);
$interval_seconds = $interval_minutes * 60;
$time_now = time();

if (($time_now - $last_run) < $interval_seconds) {
    die("Too soon. Waiting for next interval.");
}

// ==========================================
// START IMPORT PROCESS
// ==========================================

$feed_urls = array_filter(array_map('trim', explode("\n", $settings['rss_feed_urls'] ?? '')));
$limit = intval($settings['news_import_limit'] ?? 5);
$default_cat = $settings['rss_default_category'] ?? 'General';
$smart_cat_enabled = ($settings['rss_smart_category'] ?? '0') == '1';

$imported_count = 0;

foreach ($feed_urls as $rss_url) {
    if (empty($rss_url)) continue;

    $xml = @simplexml_load_file($rss_url);
    if (!$xml) continue;

    $count = 0;
    foreach ($xml->channel->item as $item) {
        if ($count >= $limit) break;

        $title = $conn->real_escape_string(strip_tags($item->title));
        $link = $conn->real_escape_string($item->link);
        $date = date("Y-m-d H:i:s", strtotime($item->pubDate));
        
        // --- SMART CATEGORY LOGIC ---
        $category = $default_cat;
        if ($smart_cat_enabled && !empty($item->category)) {
            // Use the feed's category
            $feed_cat = trim((string)$item->category);
            
            // Check if this category exists in our DB, if not, create it? 
            // Or just use it as text. Let's just use it as text for the article row.
            $category = $conn->real_escape_string($feed_cat);
        }

        // --- IMAGE LOGIC ---
        $image = "assets/images/blog/blog-1.jpg";
        // Attempt 1: Media Namespace
        $namespaces = $item->getNamespaces(true);
        if (isset($namespaces['media'])) {
            $media = $item->children($namespaces['media']);
            if (isset($media->content->attributes()['url'])) {
                $image = (string)$media->content->attributes()['url'];
            }
        }
        // Attempt 2: Enclosure
        if ($image == "assets/images/blog/blog-1.jpg" && isset($item->enclosure['url'])) {
            $image = (string)$item->enclosure['url'];
        }
        // Attempt 3: Scrape from Description (Regex)
        if ($image == "assets/images/blog/blog-1.jpg") {
            preg_match('/<img.+src=[\'"](?P<src>.+?)[\'"].*>/i', (string)$item->description, $match);
            if(isset($match['src'])) $image = $match['src'];
        }

        // --- CONTENT LOGIC ---
        $content = "";
        // Try content:encoded
        if (isset($namespaces['content'])) {
            $content = (string)$item->children($namespaces['content'])->encoded;
        }
        // Fallback to description
        if (strlen($content) < 50) {
            $content = (string)$item->description;
        }
        // Clean up
        $content = $conn->real_escape_string(strip_tags(html_entity_decode($content), '<p><br><b><strong>'));

        // --- SLUG LOGIC ---
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title)));

        // --- DATABASE INSERT (Prevent Duplicates) ---
        $check = $conn->query("SELECT id FROM articles WHERE source_url = '$link' OR slug = '$slug'");
        if ($check->num_rows == 0) {
            $sql = "INSERT INTO articles (title, slug, content, image, category, source_name, source_url, is_automated, created_at) 
                    VALUES ('$title', '$slug', '$content', '$image', '$category', 'Automated Feed', '$link', 1, '$date')";
            
            if ($conn->query($sql)) {
                $imported_count++;
            }
        }
        
        $count++;
    }
}

// 4. UPDATE LAST RUN TIME
$conn->query("UPDATE system_settings SET setting_value = '$time_now' WHERE setting_key = 'rss_last_run'");

echo "Success. Imported $imported_count articles.";
?>