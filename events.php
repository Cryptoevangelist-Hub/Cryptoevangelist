<?php
session_start();
require_once 'db.php';

// 1. Auth & Settings
$is_logged_in = isset($_SESSION['user_id']);
$user_id = $is_logged_in ? $_SESSION['user_id'] : 0;

// 2. Fetch UPCOMING Events
$sql = "SELECT e.*, 
        (SELECT COUNT(*) FROM event_rsvps WHERE event_id = e.id) as rsvp_count,
        (SELECT COUNT(*) FROM event_rsvps WHERE event_id = e.id AND user_id = $user_id) as is_going
        FROM events e 
        WHERE e.event_date >= NOW() 
        ORDER BY e.event_date ASC";
$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Events - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Card Styling */
        .event-card {
            transition: all 0.3s ease;
            border: 1px solid #f3f4f6;
        }
        .event-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
            border-color: #dbeafe;
        }
        
        /* Date Badge */
        .date-badge {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(4px);
            color: #1f2937;
            text-align: center;
            border-radius: 12px;
            padding: 8px 12px;
            min-width: 65px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            border: 1px solid rgba(0,0,0,0.05);
        }
        .date-day { font-size: 1.5rem; font-weight: 800; line-height: 1; letter-spacing: -1px; }
        .date-month { font-size: 0.7rem; text-transform: uppercase; letter-spacing: 1px; font-weight: 700; color: #ef4444; }
        
        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode .event-card { background-color: #1f2937; border-color: #374151; }
        html.night-mode .text-gray-600, html.night-mode .text-gray-500 { color: #9ca3af; }
        html.night-mode .bg-gray-50 { background-color: #111827; }
        html.night-mode .date-badge { background: rgba(31, 41, 55, 0.95); border-color: #4b5563; color: white; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>
<body>

    <div id="wrapper" class="<?php echo $is_logged_in ? 'is-verticle' : 'horizontal'; ?>">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            
            <!-- Hero Header (Reduced Padding & Margin) -->
            <div class="bg-white border-b border-gray-200 py-6 mb-6">
                <div class="container">
                    <div class="flex flex-col md:flex-row justify-between items-end gap-4">
                        <div>
                            <span class="text-blue-600 font-bold tracking-wider uppercase text-xs">Community & Learning</span>
                            <h2 class="text-2xl md:text-3xl font-extrabold text-gray-900 mt-1">Upcoming Events</h2>
                            <p class="text-gray-500 mt-1 text-base md:text-lg">Workshops, webinars, and meetups designed to build future-ready digital skills.</p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="container pb-20">
                
                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <?php if ($result->num_rows > 0): ?>
                        <?php while($row = $result->fetch_assoc()): 
                            $eid = $row['id'];
                            $img = !empty($row['image']) ? str_replace("../", "", $row['image']) : 'assets/images/events/default.jpg';
                            $details_url = "event-details.php?id=" . $eid;
                            
                            // Date logic
                            $event_time = strtotime($row['event_date']);
                            $day = date("d", $event_time);
                            $month = date("M", $event_time);
                            $time_display = date("h:i A", $event_time);
                            
                            // Live Logic
                            $is_live = (time() >= ($event_time - 900) && time() <= ($event_time + 7200)); 
                            
                            // Type Colors
                            $type_bg = 'bg-blue-100 text-blue-600';
                            if($row['event_type'] == 'Meetup') $type_bg = 'bg-purple-100 text-purple-600';
                            if($row['event_type'] == 'Conference') $type_bg = 'bg-orange-100 text-orange-600';
                        ?>
                        
                        <!-- Event Card -->
                        <div class="event-card bg-white rounded-2xl overflow-hidden flex flex-col h-full relative group">
                            
                            <!-- Clickable Image Area -->
                            <a href="<?php echo $details_url; ?>" class="h-48 overflow-hidden relative block">
                                <img src="<?php echo htmlspecialchars($img); ?>" class="w-full h-full object-cover transform group-hover:scale-105 transition duration-700">
                                
                                <!-- Date Badge -->
                                <div class="absolute top-4 left-4 date-badge">
                                    <div class="date-day"><?php echo $day; ?></div>
                                    <div class="date-month"><?php echo $month; ?></div>
                                </div>

                                <!-- Status Badge -->
                                <div class="absolute top-4 right-4">
                                    <?php if($is_live): ?>
                                        <span class="bg-red-600 text-white text-xs font-bold px-3 py-1 rounded-full shadow-lg flex items-center gap-1 animate-pulse">
                                            <span class="w-2 h-2 bg-white rounded-full"></span> LIVE
                                        </span>
                                    <?php else: ?>
                                        <span class="<?php echo $type_bg; ?> text-xs font-bold px-3 py-1 rounded-full shadow-sm">
                                            <?php echo htmlspecialchars($row['event_type']); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </a>
                            
                            <div class="p-6 flex-1 flex flex-col">
                                
                                <!-- Title (Clickable) -->
                                <a href="<?php echo $details_url; ?>" class="block">
                                    <h3 class="text-xl font-bold text-gray-900 mb-2 leading-snug group-hover:text-blue-600 transition">
                                        <?php echo htmlspecialchars($row['title']); ?>
                                    </h3>
                                </a>

                                <!-- Smart Description (Sanitized & Cleaned) -->
                                <div class="text-sm text-gray-600 mb-4 line-clamp-3 leading-relaxed">
                                    <?php 
                                        // 1. Remove Backslashes (\)
                                        $clean_desc = stripcslashes($row['description']);
                                        // 2. Decode HTML Entities (&amp; -> &)
                                        $clean_desc = html_entity_decode($clean_desc);
                                        // 3. Strip HTML Tags (<p>, <b>)
                                        $clean_desc = strip_tags($clean_desc);
                                        // 4. Remove literal "\r\n" strings and replace with space
                                        $clean_desc = str_replace(array('\r\n', '\n', '\r'), ' ', $clean_desc);
                                        
                                        echo $clean_desc;
                                    ?>
                                </div>
                                
                                <!-- Meta Info -->
                                <div class="flex items-center gap-4 text-sm text-gray-500 font-medium mb-6 mt-auto">
                                    <div class="flex items-center">
                                        <ion-icon name="time-outline" class="mr-1.5 text-lg"></ion-icon> 
                                        <?php echo $time_display; ?>
                                    </div>
                                    <div class="flex items-center">
                                        <ion-icon name="location-outline" class="mr-1.5 text-lg"></ion-icon> 
                                        <?php echo htmlspecialchars($row['location']); ?>
                                    </div>
                                </div>
                                
                                <!-- Action Footer -->
                                <div class="pt-5 border-t border-gray-100 flex items-center justify-between">
                                    
                                    <!-- Social Proof -->
                                    <div class="flex items-center gap-2">
                                        <div class="flex -space-x-2">
                                            <?php 
                                            $av_sql = "SELECT u.avatar FROM event_rsvps e JOIN users u ON e.user_id = u.id WHERE e.event_id = $eid ORDER BY e.created_at DESC LIMIT 3";
                                            $av_res = $conn->query($av_sql);
                                            while($av = $av_res->fetch_assoc()):
                                                $pic = !empty($av['avatar']) ? str_replace("../", "", $av['avatar']) : 'assets/images/avatars/placeholder.png';
                                            ?>
                                            <img class="w-7 h-7 rounded-full border-2 border-white object-cover" src="<?php echo htmlspecialchars($pic); ?>">
                                            <?php endwhile; ?>
                                        </div>
                                        <?php if($row['rsvp_count'] > 0): ?>
                                            <span class="text-xs text-gray-500 font-medium">+<?php echo $row['rsvp_count']; ?> Going</span>
                                        <?php else: ?>
                                            <span class="text-xs text-gray-400">Be the first</span>
                                        <?php endif; ?>
                                    </div>

                                    <!-- Quick RSVP Button -->
                                    <?php 
                                        $is_going = $row['is_going'] > 0;
                                        $btn_class = $is_going ? 'bg-green-50 text-green-600 border-green-200' : 'bg-gray-50 text-gray-600 hover:bg-gray-100 border-transparent';
                                        $icon = $is_going ? 'checkmark-circle' : 'calendar-outline';
                                    ?>
                                    <button onclick="toggleRSVP(<?php echo $eid; ?>, this)" class="border px-3 py-1.5 rounded-lg text-xs font-bold flex items-center gap-1 transition <?php echo $btn_class; ?>">
                                        <ion-icon name="<?php echo $icon; ?>" class="text-base"></ion-icon>
                                        <span class="text"><?php echo $is_going ? 'Registered' : 'RSVP'; ?></span>
                                    </button>

                                </div>
                            </div>
                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-1 md:col-span-3 py-20 text-center">
                            <div class="w-24 h-24 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-4 text-gray-400">
                                <ion-icon name="calendar-number-outline" class="text-4xl"></ion-icon>
                            </div>
                            <h3 class="text-xl font-bold text-gray-900">No events found</h3>
                            <p class="text-gray-500 mt-2">There are no upcoming events scheduled at the moment.</p>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        
        <?php if($is_logged_in) include 'includes/sidebar.php'; ?>
    </div>
    
    <?php include 'includes/footer.php'; ?>

    <script>
        // RSVP Logic
        function toggleRSVP(eventId, btn) {
            <?php if(!$is_logged_in): ?>
                window.location.href = 'login.php';
                return;
            <?php endif; ?>

            let formData = new FormData();
            formData.append('action', 'toggle_rsvp');
            formData.append('event_id', eventId);

            fetch('includes/ajax_actions.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if(data.status === 'success') {
                    const icon = btn.querySelector('ion-icon');
                    const text = btn.querySelector('.text');
                    
                    if(data.rsvpd) {
                        btn.className = "border px-3 py-1.5 rounded-lg text-xs font-bold flex items-center gap-1 transition bg-green-50 text-green-600 border-green-200";
                        icon.setAttribute('name', 'checkmark-circle');
                        text.innerText = "Registered";
                    } else {
                        btn.className = "border px-3 py-1.5 rounded-lg text-xs font-bold flex items-center gap-1 transition bg-gray-50 text-gray-600 hover:bg-gray-100 border-transparent";
                        icon.setAttribute('name', 'calendar-outline');
                        text.innerText = "RSVP";
                    }
                }
            });
        }
    </script>

</body>
</html>