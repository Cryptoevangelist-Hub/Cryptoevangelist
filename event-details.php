<?php
session_start();
require_once 'db.php';

// 1. Get Event ID
if (!isset($_GET['id'])) {
    header("Location: events.php");
    exit;
}
$event_id = intval($_GET['id']);
$user_id = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0;

// 2. Fetch Event Data
$stmt = $conn->prepare("SELECT e.*, 
        (SELECT COUNT(*) FROM event_rsvps WHERE event_id = e.id) as rsvp_count,
        (SELECT COUNT(*) FROM event_rsvps WHERE event_id = e.id AND user_id = ?) as am_i_going 
        FROM events e WHERE e.id = ?");
$stmt->bind_param("ii", $user_id, $event_id);
$stmt->execute();
$event = $stmt->get_result()->fetch_assoc();

if (!$event) die("Event not found.");

// 3. Decode JSON Data (Speakers & Agenda)
$speakers = !empty($event['speakers']) ? json_decode($event['speakers'], true) : [];
$agenda = !empty($event['agenda']) ? json_decode($event['agenda'], true) : [];

// 4. Date Logic
$start_time = strtotime($event['event_date']);
$end_time = $start_time + 7200; // Assume 2 hours duration by default
$is_live = (time() >= ($start_time - 900) && time() <= $end_time);

// 5. Image & URL
$site_url = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://$_SERVER[HTTP_HOST]";
$img_url = $site_url . "/" . str_replace("../", "", $event['image']);
$page_url = $site_url . "/event-details.php?id=" . $event_id;

?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title><?php echo htmlspecialchars($event['title']); ?> - Event Details</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    
    <!-- SEO Meta Tags -->
    <meta name="description" content="<?php echo substr(strip_tags($event['description']), 0, 160); ?>">
    <meta property="og:title" content="<?php echo htmlspecialchars($event['title']); ?>">
    <meta property="og:image" content="<?php echo $img_url; ?>">
    <meta property="og:type" content="event">
    <meta property="og:url" content="<?php echo $page_url; ?>">

<!-- GOOGLE EVENT SCHEMA (Final Version) -->
    <?php
    // --- 1. CLEAN THE DESCRIPTION (Multibyte Safe) ---
    $cleanDesc = isset($event['description']) ? $event['description'] : '';
    $cleanDesc = str_replace(array('\r', '\n', '\\r', '\\n'), ' ', $cleanDesc);
    $cleanDesc = html_entity_decode($cleanDesc);
    $cleanDesc = strip_tags($cleanDesc);
    $cleanDesc = preg_replace('/[\x00-\x1F\x7F]/u', '', $cleanDesc);
    $cleanDesc = trim(preg_replace('/\s+/', ' ', $cleanDesc));

    // Use mb_substr to avoid breaking special characters
    if (mb_strlen($cleanDesc) > 300) {
        $cleanDesc = mb_substr($cleanDesc, 0, 300, 'UTF-8') . '...';
    }
    if (empty($cleanDesc)) { $cleanDesc = $event['title'] . " - Join us."; }

    // --- 2. PREPARE PERFORMERS ---
    $performers = [];
    if (!empty($speakers)) {
        foreach ($speakers as $sp) {
            $performers[] = [
                "@type" => "Person",
                "name" => $sp['name']
            ];
        }
    }

    // --- 3. DEFINE LOCATION ---
    if ($event['event_type'] == 'Webinar') {
        // Online Event Logic
        $locationData = [
            "@type" => "VirtualLocation",
            "url" => !empty($event['registration_link']) ? $event['registration_link'] : $page_url
        ];
        $attendanceMode = "https://schema.org/OnlineEventAttendanceMode";
    } else {
        // Physical Event Logic
        $locationData = [
            "@type" => "Place",
            "name" => $event['location'],
            "address" => [
                "@type" => "PostalAddress",
                "addressLocality" => "Lagos", 
                "addressCountry" => "NG"
            ]
        ];
        $attendanceMode = "https://schema.org/OfflineEventAttendanceMode";
    }

    // --- 4. BUILD SCHEMA ---
    $schemaData = [
        "@context" => "https://schema.org",
        "@type" => "Event",
        "name" => $event['title'],
        "description" => $cleanDesc,
        "startDate" => date('c', $start_time),
        "endDate" => date('c', $end_time),
        "eventStatus" => "https://schema.org/EventScheduled",
        "eventAttendanceMode" => $attendanceMode,
        "location" => $locationData,
        "image" => [ $img_url ],
        "organizer" => [
            "@type" => "Organization",
            "name" => "Crypto Evangelist Hub",
            "url" => $site_url
        ],
        "isAccessibleForFree" => true, // Explicitly tell Google it's free
        "offers" => [
            "@type" => "Offer",
            "url" => $page_url,
            "price" => "0",
            "priceCurrency" => "USD",
            "availability" => "https://schema.org/InStock",
            "validFrom" => date('Y-m-d', time())
        ]
    ];

    // Only add performer if not empty (Prevents empty array issues)
    if (!empty($performers)) {
        $schemaData['performer'] = $performers;
    }
    ?>

    <!-- Output JSON -->
    <script type="application/ld+json">
        <?php 
        // Force output even if there are bad characters
        echo json_encode($schemaData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_IGNORE); 
        ?>
    </script>
    
    <link href="assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Hero Backdrop */
        .event-hero-bg {
            position: absolute; inset: 0; 
            background-image: url('<?php echo htmlspecialchars(str_replace("../", "", $event['image'])); ?>');
            background-size: cover; background-position: center;
            filter: blur(20px) brightness(0.4); z-index: 0;
        }
        .map-responsive iframe { width: 100%; height: 250px; border-radius: 10px; border: 0; }
        
        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6; }
        html.night-mode .text-gray-600 { color: #9ca3af; }
        html.night-mode .bg-gray-50 { background-color: #111827 !important; border: 1px solid #374151; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>
<body>

    <div id="wrapper" class="<?php echo $user_id > 0 ? 'is-verticle' : ''; ?>">
        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            
            <!-- 1. HERO SECTION -->
            <div class="relative bg-gray-900 overflow-hidden">
                <div class="event-hero-bg"></div>
                
                <div class="container relative z-10 py-16 lg:py-20">
                    <div class="grid lg:grid-cols-2 gap-10 items-center">
                        
                        <!-- Event Cover -->
                        <div class="relative">
                            <img src="<?php echo htmlspecialchars(str_replace("../", "", $event['image'])); ?>" 
                                 class="rounded-xl shadow-2xl border-4 border-white/10 w-full object-cover max-h-[400px]">
                            
                            <!-- Date Badge -->
                            <div class="absolute top-4 left-4 bg-white/90 backdrop-blur text-gray-900 rounded-lg p-3 text-center shadow-lg min-w-[70px]">
                                <div class="text-2xl font-extrabold leading-none"><?php echo date("d", $start_time); ?></div>
                                <div class="text-xs font-bold uppercase text-red-500 tracking-wider"><?php echo date("M", $start_time); ?></div>
                            </div>
                        </div>

                        <!-- Header Info -->
                        <div class="text-white">
                            <span class="bg-blue-600 text-xs font-bold px-3 py-1 rounded-full uppercase tracking-wide mb-4 inline-block">
                                <?php echo htmlspecialchars($event['event_type']); ?>
                            </span>
                            
                            <h1 class="text-4xl lg:text-6xl font-extrabold mb-4 leading-tight text-white drop-shadow-md tracking-tight">
                                <?php echo htmlspecialchars($event['title']); ?>
                            </h1>
                            
                            <div class="flex flex-col gap-3 text-gray-300 text-lg mb-8">
                                <div class="flex items-center">
                                    <ion-icon name="time-outline" class="mr-3 text-xl"></ion-icon> 
                                    <?php echo date("l, F jS • h:i A", $start_time); ?>
                                </div>
                                <div class="flex items-center">
                                    <ion-icon name="location-outline" class="mr-3 text-xl"></ion-icon> 
                                    <?php echo htmlspecialchars($event['location']); ?>
                                </div>
                            </div>

                            <!-- RSVP & Calendar Actions -->
                            <div class="flex flex-wrap gap-4 mt-8">
                                
                                <!-- 1. PRIMARY ACTION: REGISTER -->
                                <?php if($event['am_i_going'] > 0): ?>
                                    <!-- User is already registered -->
                                    <button class="bg-green-600 text-white px-8 py-3 rounded-full font-bold shadow-lg cursor-default flex items-center border border-green-500">
                                        <ion-icon name="checkmark-circle" class="mr-2 text-xl"></ion-icon> You are attending
                                    </button>
                                
                                <?php else: ?>
                                    <!-- Register Button -->
                                    <?php 
                                        // Logic: If external link exists, use it. Otherwise use internal toggle.
                                        $reg_url = !empty($event['registration_link']) ? $event['registration_link'] : 'javascript:void(0);';
                                        $onclick = !empty($event['registration_link']) ? "target='_blank' onclick='toggleRSVP(".$event_id.", this)'" : "onclick='toggleRSVP(".$event_id.", this)'";
                                    ?>
                                    <a href="<?php echo $reg_url; ?>" <?php echo $onclick; ?> class="bg-white text-gray-900 px-8 py-3 rounded-full font-bold hover:bg-gray-100 transition shadow-lg flex items-center">
                                        Register for Event
                                    </a>
                                <?php endif; ?>

                                <!-- 2. ADD TO CALENDAR (Dropdown) -->
                                <?php
                                    // Generate Google Calendar Link
                                    $g_title = urlencode($event['title']);
                                    $g_desc = urlencode(substr(strip_tags($event['description']), 0, 300) . "...");
                                    $g_loc = urlencode($event['location']);
                                    $g_start = gmdate('Ymd\THis\Z', $start_time);
                                    $g_end = gmdate('Ymd\THis\Z', $end_time);
                                    
                                    $google_link = "https://calendar.google.com/calendar/render?action=TEMPLATE&text=$g_title&dates=$g_start/$g_end&details=$g_desc&location=$g_loc";
                                ?>
                                
                                <div class="relative">
                                    <button class="bg-white/10 hover:bg-white/20 text-white px-5 py-3 rounded-full font-bold backdrop-blur-md transition flex items-center border border-white/20">
                                        <ion-icon name="calendar-outline" class="mr-2 text-xl"></ion-icon> Add to Calendar
                                    </button>
                                    
                                    <!-- Dropdown Menu -->
                                    <div uk-dropdown="mode: click; pos: bottom-right; boundary: viewport; boundary-align: true" class="bg-white text-gray-800 rounded-lg shadow-xl min-w-[220px] p-2 mt-2 z-50 relative">
                                        <a href="<?php echo $google_link; ?>" target="_blank" class="flex items-center px-4 py-2 hover:bg-gray-50 rounded-md transition text-sm">
                                            <ion-icon name="logo-google" class="mr-2 text-blue-600"></ion-icon> Google Calendar
                                        </a>
                                        <a href="javascript:void(0);" onclick="downloadICS()" class="flex items-center px-4 py-2 hover:bg-gray-50 rounded-md transition text-sm">
                                            <ion-icon name="download-outline" class="mr-2 text-gray-600"></ion-icon> Download .ICS (Outlook/Apple)
                                        </a>
                                    </div>
                                </div>

                                <!-- 3. SHARE -->
                                <div class="flex items-center gap-2 ml-2">
                                    <a href="https://wa.me/?text=<?php echo urlencode($event['title'] . ' ' . $page_url); ?>" target="_blank" class="w-10 h-10 rounded-full bg-white/10 flex items-center justify-center hover:bg-green-500 transition text-white border border-white/10"><ion-icon name="logo-whatsapp"></ion-icon></a>
                                    <a href="https://twitter.com/intent/tweet?text=<?php echo urlencode('Join me at ' . $event['title']); ?>&url=<?php echo urlencode($page_url); ?>" target="_blank" class="w-10 h-10 rounded-full bg-white/10 flex items-center justify-center hover:bg-blue-400 transition text-white border border-white/10"><ion-icon name="logo-twitter"></ion-icon></a>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>

            <!-- 2. MAIN CONTENT GRID -->
            <div class="container py-12">
                <div class="grid lg:grid-cols-3 gap-12">
                    
                    <!-- Left Column (Description, Speakers, Agenda) -->
                    <div class="lg:col-span-2 space-y-12">
                        
                        <!-- Description -->
                        <div class="bg-white p-8 rounded-xl shadow-sm border border-gray-100">
                            <h3 class="text-2xl font-bold mb-6 text-gray-900 border-b pb-4">About this Event</h3>
                            
                            <!-- Internal Style to force links to be Blue -->
                            <style>
                                .event-content a { color: #2563eb !important; text-decoration: underline; }
                                .event-content a:hover { color: #1d4ed8 !important; }
                                .event-content ul { list-style-type: disc; padding-left: 20px; margin-bottom: 10px; }
                                .event-content ol { list-style-type: decimal; padding-left: 20px; margin-bottom: 10px; }
                            </style>

                            <!-- Added 'event-content' class here -->
                            <div class="prose max-w-none text-gray-600 leading-relaxed event-content">
                                <?php echo html_entity_decode(stripcslashes($event['description'])); ?>
                            </div>
                        </div>

                        <!-- Speakers -->
                        <?php if(!empty($speakers)): ?>
                        <div>
                            <h3 class="text-2xl font-bold mb-6 text-gray-900">Featured Speakers</h3>
                            <div class="grid md:grid-cols-2 gap-6">
                                <?php foreach($speakers as $sp): 
                                    $sp_img = !empty($sp['image']) ? str_replace("../", "", $sp['image']) : 'assets/images/avatars/placeholder.png';
                                ?>
                                <div class="flex items-center gap-4 bg-white p-4 rounded-xl border border-gray-100 shadow-sm hover:shadow-md transition">
                                    <img src="<?php echo htmlspecialchars($sp_img); ?>" class="w-16 h-16 rounded-full object-cover border-2 border-blue-100">
                                    <div>
                                        <h4 class="font-bold text-gray-900"><?php echo htmlspecialchars($sp['name']); ?></h4>
                                        <p class="text-sm text-blue-600"><?php echo htmlspecialchars($sp['role']); ?></p>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Agenda -->
                        <?php if(!empty($agenda)): ?>
                        <div>
                            <h3 class="text-2xl font-bold mb-6 text-gray-900">Event Schedule</h3>
                            <div class="space-y-6 border-l-2 border-gray-200 ml-3 pl-8 relative">
                                <?php foreach($agenda as $slot): ?>
                                <div class="relative">
                                    <!-- Dot -->
                                    <span class="absolute -left-[41px] top-1 w-5 h-5 bg-blue-600 rounded-full border-4 border-white"></span>
                                    
                                    <div class="bg-gray-50 p-5 rounded-lg border border-gray-100">
                                        <div class="flex flex-wrap justify-between items-center mb-2">
                                            <h4 class="font-bold text-gray-900 text-lg"><?php echo htmlspecialchars($slot['title']); ?></h4>
                                            <span class="text-sm font-mono bg-blue-100 text-blue-700 px-2 py-1 rounded"><?php echo htmlspecialchars($slot['time']); ?></span>
                                        </div>
                                        <p class="text-gray-600 text-sm"><?php echo htmlspecialchars($slot['desc']); ?></p>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                    </div>

                    <!-- Right Column (Sidebar) -->
                    <div class="lg:col-span-1 space-y-8">
                        
                        <!-- Map Widget -->
                        <?php if(!empty($event['google_map_embed'])): ?>
                        <div class="bg-white p-5 rounded-xl shadow-sm border border-gray-100">
                            <h4 class="font-bold text-gray-900 mb-4">Location Map</h4>
                            <div class="map-responsive overflow-hidden rounded-lg">
                                <?php echo html_entity_decode($event['google_map_embed']); ?>
                            </div>
                            <a href="https://maps.google.com/?q=<?php echo urlencode($event['location']); ?>" target="_blank" class="block mt-3 text-center text-blue-600 text-sm font-bold hover:underline">
                                View on Google Maps
                            </a>
                        </div>
                        <?php endif; ?>

                        <!-- Attendees Widget -->
                        <div class="bg-white p-6 rounded-xl shadow-sm border border-gray-100 text-center">
                            <h4 class="font-bold text-gray-900 mb-4">Who's Going?</h4>
                            
                            <?php 
                                $av_sql = "SELECT u.avatar FROM event_rsvps e JOIN users u ON e.user_id = u.id WHERE e.event_id = $event_id ORDER BY e.created_at DESC LIMIT 5";
                                $av_res = $conn->query($av_sql);
                            ?>
                            
                            <div class="flex justify-center -space-x-3 mb-4">
                                <?php while($av = $av_res->fetch_assoc()): 
                                    $pic = !empty($av['avatar']) ? str_replace("../", "", $av['avatar']) : 'assets/images/avatars/placeholder.png';
                                ?>
                                    <img class="w-10 h-10 rounded-full border-2 border-white" src="<?php echo htmlspecialchars($pic); ?>">
                                <?php endwhile; ?>
                            </div>
                            
                            <p class="text-gray-500 text-sm">
                                <strong class="text-gray-900"><?php echo $event['rsvp_count']; ?> people</strong> have registered.
                            </p>
                        </div>

                    </div>

                </div>
            </div>

            <?php include 'includes/footer_content.php'; ?>
        </div>
        
        <?php if($user_id > 0) include 'includes/sidebar.php'; ?>
    </div>
    
    <?php include 'includes/footer.php'; ?>

    <script>
        // Simple RSVP Logic (Same as Events page but reloads to update UI)
        function toggleRSVP(eventId, btn) {
            <?php if($user_id == 0): ?>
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
                    // Reload to update "Am I Going", Attendee Count, and Button State
                    location.reload(); 
                }
            });
        }
    </script>
    
    <script>
        function downloadICS() {
            const title = "<?php echo addslashes($event['title']); ?>";
            const desc = "<?php echo addslashes(substr(strip_tags($event['description']), 0, 150)); ?>...";
            const location = "<?php echo addslashes($event['location']); ?>";
            const start = "<?php echo date('Ymd\THis', $start_time); ?>";
            const end = "<?php echo date('Ymd\THis', $end_time); ?>";

            const icsContent = `BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//CryptoEvangelist//Events//EN
BEGIN:VEVENT
UID:${Date.now()}@sumilabec.com
DTSTAMP:${new Date().toISOString().replace(/[-:]/g, '').split('.')[0]}Z
DTSTART:${start}
DTEND:${end}
SUMMARY:${title}
DESCRIPTION:${desc}
LOCATION:${location}
END:VEVENT
END:VCALENDAR`;

            const blob = new Blob([icsContent], { type: 'text/calendar;charset=utf-8' });
            const link = document.createElement('a');
            link.href = window.URL.createObjectURL(blob);
            link.setAttribute('download', 'event-reminder.ics');
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }
    </script>

</body>
</html>