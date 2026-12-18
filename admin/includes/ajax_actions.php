<?php
session_start();
require_once '../../db.php'; // Adjust path if needed

header('Content-Type: application/json');

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'msg' => 'Unauthorized']);
    exit;
}

$action = $_POST['action'] ?? '';

// =========================================================
// ACTION 1: REORDER MODULES (Sort Sections)
// =========================================================
if ($action == 'reorder_modules') {
    $order = isset($_POST['order']) ? json_decode($_POST['order'], true) : [];

    if (!empty($order) && is_array($order)) {
        foreach ($order as $position => $mod_id) {
            $mid = intval($mod_id);
            $pos = intval($position);
            $conn->query("UPDATE course_modules SET sort_order = $pos WHERE id = $mid");
        }
        echo json_encode(['status' => 'success']);
    }
    exit;
}

// =========================================================
// ACTION 2: REORDER LESSONS V2 (Cross-Module Dragging)
// =========================================================
if ($action == 'reorder_lessons_v2') {
    
    $module_id = intval($_POST['module_id']);
    $lesson_ids = isset($_POST['lesson_ids']) ? json_decode($_POST['lesson_ids'], true) : [];

    if (!empty($lesson_ids) && is_array($lesson_ids)) {
        foreach ($lesson_ids as $position => $lesson_id) {
            $lid = intval($lesson_id);
            $pos = intval($position);
            
            // Update Sort Order AND Module ID (in case it was moved from another module)
            $conn->query("UPDATE lessons SET sort_order = $pos, module_id = $module_id WHERE id = $lid");
        }
        echo json_encode(['status' => 'success']);
    }
    exit;
}
// =========================================================
// ACTION 3: REORDER RESOURCES
// =========================================================
if ($action == 'reorder_resources') {
    $order = isset($_POST['order']) ? json_decode($_POST['order'], true) : [];

    if (!empty($order) && is_array($order)) {
        foreach ($order as $position => $res_id) {
            $rid = intval($res_id);
            $pos = intval($position) + 1; // 1-based ordering
            $conn->query("UPDATE lesson_resources SET sort_order = $pos WHERE id = $rid");
        }
        echo json_encode(['status' => 'success']);
    }
    exit;
}

// Default Error
echo json_encode(['status' => 'error', 'msg' => 'Invalid Action']);
?>