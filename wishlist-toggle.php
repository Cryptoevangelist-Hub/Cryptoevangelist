<?php
session_start();
require_once 'db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    // If not logged in, redirect to login
    header("Location: login.php");
    exit;
}

if (!isset($_GET['id'])) {
    header("Location: courses.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$course_id = intval($_GET['id']);

// 2. Check if already in Wishlist
$check = $conn->prepare("SELECT id FROM wishlist WHERE user_id = ? AND course_id = ?");
$check->bind_param("ii", $user_id, $course_id);
$check->execute();
$result = $check->get_result();

if ($result->num_rows > 0) {
    // ALREADY EXISTS -> REMOVE IT
    $delete = $conn->prepare("DELETE FROM wishlist WHERE user_id = ? AND course_id = ?");
    $delete->bind_param("ii", $user_id, $course_id);
    $delete->execute();
} else {
    // DOES NOT EXIST -> ADD IT
    $insert = $conn->prepare("INSERT INTO wishlist (user_id, course_id) VALUES (?, ?)");
    $insert->bind_param("ii", $user_id, $course_id);
    $insert->execute();
}

// 3. Redirect back to the course page
header("Location: course-details.php?id=" . $course_id);
exit;
?>