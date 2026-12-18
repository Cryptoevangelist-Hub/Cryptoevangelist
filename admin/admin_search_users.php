<?php
session_start();
require_once '../db.php';

// Security Check
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'Admin' && $_SESSION['role'] !== 'Instructor')) {
    echo json_encode([]);
    exit;
}

$q = isset($_GET['q']) ? trim($_GET['q']) : '';

if (strlen($q) < 2) {
    echo json_encode([]);
    exit;
}

// Search Users (Limit 10)
$sql = "SELECT id, username, email, role, avatar FROM users 
        WHERE username LIKE ? OR email LIKE ? 
        LIMIT 10";

$searchTerm = "%" . $q . "%";
$stmt = $conn->prepare($sql);
$stmt->bind_param("ss", $searchTerm, $searchTerm);
$stmt->execute();
$result = $stmt->get_result();

$users = [];
while ($row = $result->fetch_assoc()) {
    // Fix avatar path for display
    $avatar = !empty($row['avatar']) ? $row['avatar'] : '../assets/images/avatars/placeholder.png';
    if(strpos($avatar, '../') === false) $avatar = "../" . $avatar;
    
    $users[] = [
        'id' => $row['id'],
        'username' => $row['username'],
        'email' => $row['email'],
        'role' => $row['role'],
        'avatar' => $avatar
    ];
}

header('Content-Type: application/json');
echo json_encode($users);
?>