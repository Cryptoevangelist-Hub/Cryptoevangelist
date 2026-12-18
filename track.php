<?php
// track.php - Root Directory
// Handles Email Opens (1x1 pixel) and Link Clicks (Redirects)

require_once 'db.php'; // Adjust path if your db.php is located elsewhere

$action = isset($_GET['action']) ? $_GET['action'] : '';

// ==========================================
// 1. OPEN TRACKING (Invisible 1x1 Pixel)
// ==========================================
if ($action === 'open' && isset($_GET['log_id'])) {
    $log_id = intval($_GET['log_id']);
    
    if ($log_id > 0) {
        // Update the log to mark it as read and record the timestamp
        // We only update if it hasn't been opened yet to preserve the FIRST open time
        $stmt = $conn->prepare("UPDATE communication_logs SET status = 'read', opened_at = NOW() WHERE id = ? AND opened_at IS NULL");
        $stmt->bind_param("i", $log_id);
        $stmt->execute();
    }

    // Return a 1x1 transparent GIF image
    header('Content-Type: image/gif');
    header('Cache-Control: no-cache, no-store, must-revalidate'); // Prevent email clients from caching the pixel
    header('Pragma: no-cache');
    header('Expires: 0');
    
    // Base64 encoded 1x1 transparent GIF
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    exit;
}

// ==========================================
// 2. CLICK TRACKING (Link Wrapper)
// ==========================================
if ($action === 'click' && isset($_GET['link_id'])) {
    $link_id = intval($_GET['link_id']);
    $redirect_url = "index.php"; // Fallback URL if something goes wrong
    
    if ($link_id > 0) {
        // Fetch the original URL and the associated log_id
        $stmt = $conn->prepare("SELECT log_id, original_url FROM tracked_links WHERE id = ?");
        $stmt->bind_param("i", $link_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result && $result->num_rows > 0) {
            $link_data = $result->fetch_assoc();
            $redirect_url = $link_data['original_url'];
            $log_id = $link_data['log_id'];

            // 1. Mark the specific link as clicked
            $conn->query("UPDATE tracked_links SET clicked_at = NOW() WHERE id = $link_id");
            
            // 2. Update the master communication log to register that the user clicked *something* in this email
            $conn->query("UPDATE communication_logs SET clicked_at = NOW(), status = 'read' WHERE id = $log_id AND clicked_at IS NULL");
            // Note: We also set status to 'read' because if they clicked a link, they definitely opened the email (even if images/pixels were blocked by their mail client!)
        }
    }

    // Redirect the user to their actual destination
    header("Location: " . $redirect_url);
    exit;
}

// Fallback for invalid requests
header("Location: index.php");
exit;
?>