<?php
session_start();
require_once 'db.php';
if (!isset($_SESSION['user_id']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    exit;
}

$user_id   = (int)$_SESSION['user_id'];
$course_id = isset($_POST['course_id']) ? intval($_POST['course_id']) : 0;
$lesson_id = isset($_POST['lesson_id']) ? intval($_POST['lesson_id']) : 0;
$seconds   = isset($_POST['seconds'])   ? intval($_POST['seconds'])   : 0;

if ($course_id > 0 && $lesson_id > 0 && $seconds > 0) {
    // Check if progress row exists
    $check = $conn->query("SELECT id FROM course_progress WHERE user_id = $user_id AND lesson_id = $lesson_id");
    
    if ($check && $check->num_rows > 0) {
        $conn->query("UPDATE course_progress SET time_watched = time_watched + $seconds WHERE user_id = $user_id AND lesson_id = $lesson_id");
    } else {
        $conn->query("INSERT INTO course_progress (user_id, course_id, lesson_id, time_watched) VALUES ($user_id, $course_id, $lesson_id, $seconds)");
    }
}
?>