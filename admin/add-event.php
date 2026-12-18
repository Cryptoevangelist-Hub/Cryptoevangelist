<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';
require_once '../includes/fcm_engine.php'; 

$message = "";

// --- HELPER: CLEAN INPUT DATA (The Fix) ---
function clean_text($string) {
    if (empty($string)) return "";
    
    // 1. Force UTF-8 Encoding
    if (!mb_check_encoding($string, 'UTF-8')) {
        $string = mb_convert_encoding($string, 'UTF-8', 'auto');
    }

    // 2. REMOVE ZERO WIDTH SPACES & JUNK (The Fix for \xE2\x80\x8B)
    $junk_chars = [
        "\xE2\x80\x8B", // Zero width space
        "\xE2\x80\x8C", // Zero width non-joiner
        "\xE2\x80\x8D", // Zero width joiner
        "\xEF\xBB\xBF"  // Byte Order Mark (BOM)
    ];
    $string = str_replace($junk_chars, '', $string);
    
    // 3. Remove invisible control characters
    $string = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $string);
    
    // 4. Fix MS Word smart quotes
    $search = [chr(145), chr(146), chr(147), chr(148), chr(151)];
    $replace = ["'", "'", '"', '"', '-'];
    $string = str_replace($search, $replace, $string);

    return trim($string);
}

// --- HELPER: SPECIFIC URL CLEANER ---
function clean_url($url) {
    if (empty($url)) return "";
    
    // 1. Remove all invisible control characters (The Crashers)
    $url = preg_replace('/[\x00-\x1F\x7F]/', '', $url);
    
    // 2. Remove all whitespace (Tabs, spaces, newlines)
    $url = preg_replace('/\s+/', '', $url);
    
    // 3. Sanitize using PHP's built-in URL filter
    $url = filter_var($url, FILTER_SANITIZE_URL);
    
    // 4. Force HTTPS if user forgot it
    if (!preg_match("~^(?:f|ht)tps?://~i", $url)) {
        $url = "https://" . $url;
    }
    
    return $url;
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // 1. Basic Fields (REMOVED real_escape_string)
    // We use clean_text() instead. Prepared statements handle the security.
    $title = clean_text($_POST['title']);
    $type = clean_text($_POST['event_type']);
    $location = clean_text($_POST['location']);
    $map_embed = $_POST['google_map_embed']; // Don't clean map code too aggressively
    $event_date = $_POST['event_date'];
   $link = clean_url($_POST['registration_link']);
    $desc = $_POST['description']; // Allow HTML, but handled by Prepared Statement
    $max_seats = intval($_POST['max_seats']);
    $send_push = isset($_POST['send_push']) ? true : false;

    // 2. Handle Dynamic Speakers (Clean Names)
    $speakers = [];
    if(isset($_POST['speaker_name'])) {
        for($i=0; $i < count($_POST['speaker_name']); $i++) {
            if(!empty($_POST['speaker_name'][$i])) {
                $sp_img = "";
                if(isset($_FILES['speaker_image']['name'][$i]) && $_FILES['speaker_image']['error'][$i] == 0) {
                    $target = "../assets/images/speakers/";
                    if(!file_exists($target)) mkdir($target, 0777, true);
                    $fname = "sp_" . time() . "_" . $i . ".jpg";
                    if(move_uploaded_file($_FILES['speaker_image']['tmp_name'][$i], $target . $fname)) {
                        $sp_img = "assets/images/speakers/" . $fname;
                    }
                }
                
                $speakers[] = [
                    'name' => clean_text($_POST['speaker_name'][$i]),
                    'role' => clean_text($_POST['speaker_role'][$i]),
                    'image' => $sp_img
                ];
            }
        }
    }
    // Encode with Flags to prevent JSON crashing on bad characters
    $speakers_json = json_encode($speakers, JSON_INVALID_UTF8_IGNORE);

    // 3. Handle Agenda (Clean Text)
    $agenda = [];
    if(isset($_POST['agenda_time'])) {
        for($i=0; $i < count($_POST['agenda_time']); $i++) {
            if(!empty($_POST['agenda_title'][$i])) {
                $agenda[] = [
                    'time' => clean_text($_POST['agenda_time'][$i]),
                    'title' => clean_text($_POST['agenda_title'][$i]),
                    'desc' => clean_text($_POST['agenda_desc'][$i])
                ];
            }
        }
    }
    $agenda_json = json_encode($agenda, JSON_INVALID_UTF8_IGNORE);

    // 4. Main Event Image
    $image = "assets/images/events/default.jpg";
    if (isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
        $target_dir = "../assets/images/events/";
        if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
        $filename = time() . "_" . basename($_FILES["image"]["name"]);
        if (move_uploaded_file($_FILES["image"]["tmp_name"], $target_dir . $filename)) {
            $image = "assets/images/events/" . $filename;
        }
    }

    // 5. Insert into Database
    $stmt = $conn->prepare("INSERT INTO events (title, event_type, location, google_map_embed, event_date, registration_link, description, image, max_seats, speakers, agenda) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssssssssiss", $title, $type, $location, $map_embed, $event_date, $link, $desc, $image, $max_seats, $speakers_json, $agenda_json);

    if ($stmt->execute()) {
        $event_id = $stmt->insert_id;
        $msg_text = "Event Created Successfully!";

        // 6. Push Notification
        if ($send_push) {
            $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http");
            $full_image_url = $protocol . "://" . $_SERVER['HTTP_HOST'] . "/" . str_replace("../", "", $image);
            
            $t_res = $conn->query("SELECT DISTINCT token FROM user_fcm_tokens");
            $tokens = [];
            while($r = $t_res->fetch_assoc()) { if(!empty($r['token'])) $tokens[] = $r['token']; }

            if (count($tokens) > 0) {
                send_broadcast_to_tokens(
                    $tokens, 
                    "New Event: " . $title, 
                    "Join us on " . date("M d", strtotime($event_date)), 
                    $protocol . "://" . $_SERVER['HTTP_HOST'] . "/event-details.php?id=" . $event_id, 
                    $full_image_url
                );
                $msg_text .= " & Push Sent.";
            }
        }

        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">' . $msg_text . '</div>';
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Error: ' . $conn->error . '</div>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Create Event - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js"></script>
    <script>
        var isNight = localStorage.getItem('gmtNightMode');
        tinymce.init({ 
            selector: '.tiny-editor', height: 300, menubar: false,
            skin: isNight ? 'oxide-dark' : 'oxide', content_css: isNight ? 'dark' : 'default',
            plugins: 'link lists image code', toolbar: 'undo redo | bold italic | bullist numlist | link code'
        });
        if (isNight) { document.documentElement.className += ' night-mode'; }
    </script>
    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode select, html.night-mode textarea { background-color: #111827 !important; border-color: #374151 !important; color: white !important; }
        html.night-mode .border-gray-200 { border-color: #374151 !important; }
    </style>
</head>
<body>

    <div id="wrapper" class="is-verticle admin-panel">
        <?php include 'includes/header.php'; ?>
        <div class="main_content">
            <div class="container max-w-4xl">
                
                <div class="flex items-center mb-6">
                    <a href="events.php" class="mr-4 bg-gray-100 p-2 rounded-full hover:bg-gray-200 transition"><ion-icon name="arrow-back" class="text-xl"></ion-icon></a>
                    <h3 class="text-2xl font-bold"> Create Premium Event </h3>
                </div>

                <?php echo $message; ?>

                <div class="bg-white rounded-lg shadow-lg overflow-hidden">
                    
                    <!-- Tabs Navigation -->
                    <div class="bg-gray-50 border-b border-gray-200">
                        <ul class="flex text-sm font-medium text-center text-gray-500" uk-switcher="connect: #event_tabs; animation: uk-animation-fade">
                            <li><a href="#" class="inline-block p-4 border-b-2 border-transparent hover:text-blue-600 hover:border-blue-300">Basic Info</a></li>
                            <li><a href="#" class="inline-block p-4 border-b-2 border-transparent hover:text-blue-600 hover:border-blue-300">Speakers</a></li>
                            <li><a href="#" class="inline-block p-4 border-b-2 border-transparent hover:text-blue-600 hover:border-blue-300">Agenda</a></li>
                            <li><a href="#" class="inline-block p-4 border-b-2 border-transparent hover:text-blue-600 hover:border-blue-300">Review & Publish</a></li>
                        </ul>
                    </div>

                    <form method="POST" enctype="multipart/form-data" class="p-8">
                        <ul id="event_tabs" class="uk-switcher">
                            
                            <!-- TAB 1: BASIC INFO -->
                            <li class="space-y-6">
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div class="col-span-2">
                                        <label class="font-bold text-gray-700 block mb-2">Event Title</label>
                                        <input type="text" name="title" class="border rounded p-3 w-full shadow-sm text-lg" placeholder="e.g. Web3 Global Summit" required>
                                    </div>
                                    
                                    <div>
                                        <label class="font-medium mb-2 block">Event Type</label>
                                        <select name="event_type" class="border rounded p-3 w-full shadow-sm bg-white">
                                            <option value="Webinar">Webinar (Online)</option>
                                            <option value="Meetup">Meetup (Physical)</option>
                                            <option value="Workshop">Workshop</option>
                                            <option value="Conference">Conference</option>
                                        </select>
                                    </div>
                                    
                                    <div>
                                        <label class="font-medium mb-2 block">Date & Time</label>
                                        <input type="datetime-local" name="event_date" class="border rounded p-3 w-full shadow-sm" required>
                                    </div>

                                    <div>
                                        <label class="font-medium mb-2 block">Location Name</label>
                                        <input type="text" name="location" class="border rounded p-3 w-full shadow-sm" placeholder="e.g. Zoom / Eko Hotel">
                                    </div>
                                    
                                    <div>
                                        <label class="font-medium mb-2 block">Max Attendees</label>
                                        <input type="number" name="max_seats" class="border rounded p-3 w-full shadow-sm" value="0" placeholder="0 = Unlimited">
                                    </div>
                                </div>

                                <div>
                                    <label class="font-medium mb-2 block">Registration Link</label>
                                    <input type="url" name="registration_link" class="border rounded p-3 w-full shadow-sm" placeholder="https://zoom.us/..." required>
                                </div>

                                <div>
                                    <label class="font-medium mb-2 block">Google Map Embed Code (Optional)</label>
                                    <textarea name="google_map_embed" rows="3" class="border rounded p-3 w-full text-xs font-mono" placeholder='<iframe src="https://www.google.com/maps/embed...'></iframe>'></textarea>
                                </div>

                                <div class="border-2 border-dashed border-gray-300 rounded-md p-8 text-center hover:bg-gray-50 transition relative">
                                    <ion-icon name="cloud-upload-outline" class="text-5xl text-blue-400 mb-2"></ion-icon>
                                    <p class="font-bold text-gray-700">Upload Cover Image</p>
                                    <p class="text-xs text-gray-500">JPG, PNG (1200x600 recommended)</p>
                                    <input type="file" name="image" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer">
                                </div>

                                <div>
                                    <label class="font-medium mb-2 block">Full Description</label>
                                    <textarea name="description" class="tiny-editor"></textarea>
                                </div>
                            </li>

                            <!-- TAB 2: SPEAKERS -->
                            <li>
                                <div id="speakers_wrapper" class="space-y-4">
                                    <!-- Dynamic Rows will be added here -->
                                </div>
                                <button type="button" onclick="addSpeaker()" class="mt-4 flex items-center text-blue-600 font-bold hover:text-blue-800">
                                    <ion-icon name="add-circle" class="text-2xl mr-2"></ion-icon> Add Another Speaker
                                </button>
                            </li>

                            <!-- TAB 3: AGENDA -->
                            <li>
                                <div id="agenda_wrapper" class="space-y-4">
                                    <!-- Dynamic Rows will be added here -->
                                </div>
                                <button type="button" onclick="addAgenda()" class="mt-4 flex items-center text-green-600 font-bold hover:text-green-800">
                                    <ion-icon name="add-circle" class="text-2xl mr-2"></ion-icon> Add Agenda Item
                                </button>
                            </li>

                            <!-- TAB 4: PUBLISH -->
                            <li>
                                <div class="max-w-md mx-auto text-center py-10">
                                    <ion-icon name="rocket" class="text-6xl text-blue-600 mb-4"></ion-icon>
                                    <h2 class="text-2xl font-bold mb-2">Ready to Launch?</h2>
                                    <p class="text-gray-500 mb-8">Review your details. Once published, students will be able to see and register for this event.</p>
                                    
                                    <div class="bg-blue-50 border border-blue-200 p-4 rounded text-left mb-8 flex items-center justify-between">
                                        <div>
                                            <h4 class="font-bold text-blue-800">Push Notification</h4>
                                            <p class="text-xs text-blue-600">Notify all students immediately.</p>
                                        </div>
                                        <label class="switch">
                                            <input type="checkbox" name="send_push" checked>
                                            <span class="switch-button"></span>
                                        </label>
                                    </div>

                                    <button type="submit" class="bg-blue-600 text-white w-full py-4 rounded-full font-bold text-lg hover:bg-blue-700 shadow-xl transition transform hover:-translate-y-1">
                                        Publish Event Now
                                    </button>
                                </div>
                            </li>

                        </ul>
                    </form>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>
        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>

    <!-- JAVASCRIPT FOR DYNAMIC FIELDS -->
    <script>
        // 1. ADD SPEAKER LOGIC
        function addSpeaker() {
            const wrapper = document.getElementById('speakers_wrapper');
            const index = wrapper.children.length + 1;
            
            const html = `
            <div class="border p-4 rounded bg-gray-50 relative animate-fade">
                <button type="button" onclick="this.parentElement.remove()" class="absolute top-2 right-2 text-red-500 hover:bg-red-100 p-1 rounded"><ion-icon name="trash"></ion-icon></button>
                <h4 class="font-bold text-sm text-gray-500 mb-3">Speaker #${index}</h4>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label class="text-xs font-bold block mb-1">Photo</label>
                        <input type="file" name="speaker_image[]" class="text-xs w-full bg-white border p-1 rounded">
                    </div>
                    <div>
                        <label class="text-xs font-bold block mb-1">Name</label>
                        <input type="text" name="speaker_name[]" class="border rounded p-2 w-full text-sm" placeholder="e.g. John Doe">
                    </div>
                    <div>
                        <label class="text-xs font-bold block mb-1">Role/Company</label>
                        <input type="text" name="speaker_role[]" class="border rounded p-2 w-full text-sm" placeholder="e.g. CEO, Binace">
                    </div>
                </div>
            </div>`;
            wrapper.insertAdjacentHTML('beforeend', html);
        }

        // 2. ADD AGENDA LOGIC
        function addAgenda() {
            const wrapper = document.getElementById('agenda_wrapper');
            
            const html = `
            <div class="flex gap-4 items-start border-b pb-4 animate-fade">
                <div class="w-24 flex-shrink-0">
                    <label class="text-xs font-bold block mb-1">Time</label>
                    <input type="text" name="agenda_time[]" class="border rounded p-2 w-full text-sm text-center" placeholder="10:00 AM">
                </div>
                <div class="flex-grow">
                    <label class="text-xs font-bold block mb-1">Topic / Title</label>
                    <input type="text" name="agenda_title[]" class="border rounded p-2 w-full text-sm font-bold mb-2" placeholder="Opening Keynote">
                    <input type="text" name="agenda_desc[]" class="border rounded p-2 w-full text-xs text-gray-500" placeholder="Brief description of this session...">
                </div>
                <button type="button" onclick="this.parentElement.remove()" class="text-red-500 mt-6"><ion-icon name="trash-outline" class="text-xl"></ion-icon></button>
            </div>`;
            wrapper.insertAdjacentHTML('beforeend', html);
        }

        // Add first slots on load
        document.addEventListener('DOMContentLoaded', function() {
            addSpeaker();
            addAgenda();
        });
    </script>

</body>
</html>