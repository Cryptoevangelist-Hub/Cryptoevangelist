<?php
session_start();
require_once '../db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// 2. Validate Request
if (isset($_GET['id']) && is_numeric($_GET['id'])) {
    $article_id = intval($_GET['id']);

    // 3. Image Cleanup Logic
    // Before deleting the row, we get the image path to delete the actual file
    $stmt = $conn->prepare("SELECT image FROM articles WHERE id = ?");
    $stmt->bind_param("i", $article_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $article = $result->fetch_assoc();
        $image_path = $article['image'];

        // Check if image is local (not a URL) and exists
        // We need to adjust path because we are in 'admin', but assets are in '../assets'
        if (!empty($image_path) && !filter_var($image_path, FILTER_VALIDATE_URL)) {
            
            // Normalize path: Remove any existing '../' to avoid confusion, then prepend correct relative path
            $clean_path = str_replace("../", "", $image_path);
            $file_to_delete = "../" . $clean_path;

            if (file_exists($file_to_delete)) {
                unlink($file_to_delete); // Delete file from server
            }
        }

        // 4. Delete Database Record
        // We also delete associated comments/likes/bookmarks to maintain DB integrity (Cascading delete manually)
        $conn->query("DELETE FROM article_comments WHERE article_id = $article_id");
        $conn->query("DELETE FROM article_likes WHERE article_id = $article_id");
        $conn->query("DELETE FROM article_bookmarks WHERE article_id = $article_id");

        // Delete the article
        $del_stmt = $conn->prepare("DELETE FROM articles WHERE id = ?");
        $del_stmt->bind_param("i", $article_id);

        if ($del_stmt->execute()) {
            // Success: Redirect back with success flag
            header("Location: articles.php?msg=deleted");
            exit;
        } else {
            // Database Error
            echo "Error deleting record: " . $conn->error;
        }

    } else {
        // ID doesn't exist
        header("Location: articles.php");
        exit;
    }

} else {
    // No ID provided
    header("Location: articles.php");
    exit;
}
?>