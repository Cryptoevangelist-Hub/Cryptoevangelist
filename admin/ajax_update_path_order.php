<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// Check if user is Admin
if ($_SESSION['role'] !== 'Admin') { die(json_encode(['status' => 'error'])); }

// Get JSON data
$data = json_decode(file_get_contents('php://input'), true);

if (!empty($data)) {
    foreach ($data as $item) {
        $id = intval($item['id']);
        $pos = intval($item['pos']);
        $conn->query("UPDATE learning_path_courses SET order_number = $pos WHERE id = $id");
    }
    echo json_encode(['status' => 'success']);
} else {
    echo json_encode(['status' => 'error']);
}