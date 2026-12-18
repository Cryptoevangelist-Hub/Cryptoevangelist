<?php
session_start();
require_once '../db.php';

if (!isset($_SESSION['user_id']) || !isset($_GET['id'])) {
    header("Location: courses.php");
    exit;
}

$id = intval($_GET['id']);
$stmt = $conn->prepare("DELETE FROM courses WHERE id = ?");
$stmt->bind_param("i", $id);

if ($stmt->execute()) {
    header("Location: courses.php?msg=deleted");
} else {
    echo "Error deleting course.";
}
?>