<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// 1. Get Current User Role
$current_role = $_SESSION['role'] ?? 'Instructor'; 

// Initialize variables to avoid "Array" conflicts
$event_success = "";
$event_error = "";

// 2. Handle Delete (Secure: Admin Only)
if (isset($_GET['delete_id'])) {
    $del_id = intval($_GET['delete_id']);
    
    // Strict Check: Only Admin can delete
    if ($current_role === 'Admin') {
        $stmt = $conn->prepare("DELETE FROM events WHERE id = ?");
        $stmt->bind_param("i", $del_id);
        
        if($stmt->execute()) {
            $event_success = "Event deleted successfully.";
        } else {
            $event_error = "Database Error: Could not delete.";
        }
    } else {
        $event_error = "Permission Denied: Only Admins can delete events.";
    }
}

// 3. Fetch Events with RSVP Count
$sql = "SELECT e.*, 
       (SELECT COUNT(*) FROM event_rsvps WHERE event_id = e.id) as attendee_count 
       FROM events e 
       ORDER BY e.event_date DESC";
$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Manage Events - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Table Styles */
        .event-thumb { width: 50px; height: 50px; object-fit: cover; border-radius: 8px; }
        .status-badge { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 700; text-transform: uppercase; }
        .status-upcoming { background: #d1fae5; color: #059669; }
        .status-past { background: #f3f4f6; color: #6b7280; }
        
        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .border-b { border-color: #374151 !important; }
        html.night-mode td { color: #d1d5db !important; }
        html.night-mode .text-gray-500 { color: #9ca3af !important; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>
<body>

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>
        
        <div class="main_content">
            <div class="container">
                
                <!-- Page Header -->
                <div class="flex justify-between items-center mb-8">
                    <div>
                        <h3 class="text-2xl font-bold text-gray-800"> Events Manager </h3>
                        <p class="text-sm text-gray-500">Manage webinars, meetups, and conferences.</p>
                    </div>
                    <a href="add-event.php" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2.5 rounded-md font-bold flex items-center shadow-lg transition transform hover:-translate-y-0.5">
                        <ion-icon name="add-circle-outline" class="text-xl mr-2"></ion-icon> Create Event
                    </a>
                </div>

                <!-- Messages (Updated Variables) -->
                <?php if(!empty($event_success)): ?>
                    <div class="bg-green-100 text-green-700 p-4 rounded mb-6 border-l-4 border-green-500">
                        <?php echo $event_success; ?>
                    </div>
                <?php endif; ?>
                
                <?php if(!empty($event_error)): ?>
                    <div class="bg-red-100 text-red-700 p-4 rounded mb-6 border-l-4 border-red-500">
                        <?php echo $event_error; ?>
                    </div>
                <?php endif; ?>

                <!-- Events Table Card -->
                <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead class="bg-gray-50 text-gray-500 border-b border-gray-200 uppercase text-xs tracking-wider font-semibold">
                                <tr>
                                    <th class="p-5">Event Details</th>
                                    <th class="p-5">Type & Location</th>
                                    <th class="p-5">Date & Status</th>
                                    <th class="p-5 text-center">Attendees</th>
                                    <th class="p-5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 text-sm">
                                <?php if ($result->num_rows > 0): ?>
                                    <?php while($row = $result->fetch_assoc()): 
                                        $img = !empty($row['image']) ? str_replace("../", "", $row['image']) : '../assets/images/events/default.jpg';
                                        $is_past = strtotime($row['event_date']) < time();
                                        
                                        // Badge Color based on Type
                                        $type_class = 'bg-blue-100 text-blue-600';
                                        if($row['event_type'] == 'Meetup') $type_class = 'bg-purple-100 text-purple-600';
                                        if($row['event_type'] == 'Workshop') $type_class = 'bg-orange-100 text-orange-600';
                                    ?>
                                    <tr class="hover:bg-gray-50 transition">
                                        
                                        <!-- 1. Event Info -->
                                        <td class="p-5">
                                            <div class="flex items-center space-x-4">
                                                <img src="../<?php echo $img; ?>" class="event-thumb shadow-sm">
                                                <div>
                                                    <a href="edit-event.php?id=<?php echo $row['id']; ?>" class="font-bold text-gray-800 hover:text-blue-600 block text-base mb-0.5">
                                                        <?php echo htmlspecialchars($row['title']); ?>
                                                    </a>
                                                    <span class="text-xs text-gray-500 truncate block max-w-[200px]">
                                                        Created by Admin
                                                    </span>
                                                </div>
                                            </div>
                                        </td>

                                        <!-- 2. Type -->
                                        <td class="p-5">
                                            <span class="px-2.5 py-1 rounded text-xs font-bold mb-1 inline-block <?php echo $type_class; ?>">
                                                <?php echo htmlspecialchars($row['event_type']); ?>
                                            </span>
                                            <div class="text-gray-500 text-xs flex items-center mt-1">
                                                <ion-icon name="location-outline" class="mr-1"></ion-icon> 
                                                <?php echo htmlspecialchars($row['location']); ?>
                                            </div>
                                        </td>

                                        <!-- 3. Date & Status -->
                                        <td class="p-5">
                                            <div class="font-medium text-gray-700 mb-1">
                                                <?php echo date("M j, Y", strtotime($row['event_date'])); ?>
                                            </div>
                                            <div class="text-xs text-gray-500 mb-2">
                                                <?php echo date("h:i A", strtotime($row['event_date'])); ?>
                                            </div>
                                            <?php if($is_past): ?>
                                                <span class="status-badge status-past">Completed</span>
                                            <?php else: ?>
                                                <span class="status-badge status-upcoming">Upcoming</span>
                                            <?php endif; ?>
                                        </td>

                                        <!-- 4. Attendees -->
                                        <td class="p-5 text-center">
                                            <div class="inline-flex items-center bg-gray-100 px-3 py-1 rounded-full">
                                                <ion-icon name="people" class="text-gray-500 mr-2"></ion-icon>
                                                <span class="font-bold text-gray-700"><?php echo $row['attendee_count']; ?></span>
                                            </div>
                                        </td>

                                        <!-- 5. Actions -->
                                        <td class="p-5 text-right space-x-2">
                                            <a href="edit-event.php?id=<?php echo $row['id']; ?>" class="inline-flex items-center justify-center w-8 h-8 rounded bg-blue-50 text-blue-600 hover:bg-blue-600 hover:text-white transition" uk-tooltip="Edit">
                                                <ion-icon name="create-outline" class="text-lg"></ion-icon>
                                            </a>
                                            
                                            <a href="../event-details.php?id=<?php echo $row['id']; ?>" target="_blank" class="inline-flex items-center justify-center w-8 h-8 rounded bg-gray-100 text-gray-600 hover:bg-gray-600 hover:text-white transition" uk-tooltip="View Live">
                                                <ion-icon name="eye-outline" class="text-lg"></ion-icon>
                                            </a>

                                            <?php if($current_role === 'Admin'): ?>
                                            <a href="?delete_id=<?php echo $row['id']; ?>" onclick="return confirm('Are you sure? This action cannot be undone.')" class="inline-flex items-center justify-center w-8 h-8 rounded bg-red-50 text-red-600 hover:bg-red-600 hover:text-white transition" uk-tooltip="Delete">
                                                <ion-icon name="trash-outline" class="text-lg"></ion-icon>
                                            </a>
                                            <?php endif; ?>
                                        </td>

                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="p-10 text-center text-gray-500">
                                            <div class="text-4xl mb-2 opacity-50"><ion-icon name="calendar-outline"></ion-icon></div>
                                            No events found. Start by creating one!
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>
</body>
</html>