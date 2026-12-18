<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php';

// 1. Get Event ID & Validate
if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    header("Location: events.php");
    exit;
}
$event_id = intval($_GET['id']);

// 2. Fetch Existing Event Data
$stmt = $conn->prepare("SELECT * FROM events WHERE id = ?");
$stmt->bind_param("i", $event_id);
$stmt->execute();
$event = $stmt->get_result()->fetch_assoc();

if (!$event) {
    die("Event not found.");
}

// Decode JSON Data for Form Population
$current_speakers = !empty($event['speakers']) ? json_decode($event['speakers'], true) : [];
$current_agenda = !empty($event['agenda']) ? json_decode($event['agenda'], true) : [];

$message = "";

// 3. Handle Form Submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // A. Basic Fields
    $title = $conn->real_escape_string($_POST['title']);
    $type = $conn->real_escape_string($_POST['event_type']);
    $location = $conn->real_escape_string($_POST['location']);
    $map_embed = $_POST['google_map_embed'];
    $event_date = $_POST['event_date'];
    $link = $conn->real_escape_string($_POST['registration_link']);
    $desc = $conn->real_escape_string($_POST['description']);
    $max_seats = intval($_POST['max_seats']);

    // B. Handle Speakers (Complex Logic: Keep old image if no new upload)
    $speakers = [];
    if(isset($_POST['speaker_name'])) {
        foreach($_POST['speaker_name'] as $index => $name) {
            if(!empty($name)) {
                // Default to the existing image (passed via hidden input)
                $sp_img = $_POST['existing_speaker_image'][$index] ?? '';

                // Check if a NEW image was uploaded for this specific speaker
                if(isset($_FILES['speaker_image']['name'][$index]) && $_FILES['speaker_image']['error'][$index] == 0) {
                    $target = "../assets/images/speakers/";
                    if(!file_exists($target)) mkdir($target, 0777, true);
                    
                    $fname = "sp_" . time() . "_" . $index . ".jpg";
                    if(move_uploaded_file($_FILES['speaker_image']['tmp_name'][$index], $target . $fname)) {
                        $sp_img = "assets/images/speakers/" . $fname;
                    }
                }
                
                $speakers[] = [
                    'name' => $name,
                    'role' => $_POST['speaker_role'][$index],
                    'image' => $sp_img
                ];
            }
        }
    }
    $speakers_json = json_encode($speakers);

    // C. Handle Agenda
    $agenda = [];
    if(isset($_POST['agenda_time'])) {
        foreach($_POST['agenda_time'] as $index => $time) {
            if(!empty($_POST['agenda_title'][$index])) {
                $agenda[] = [
                    'time' => $time,
                    'title' => $_POST['agenda_title'][$index],
                    'desc' => $_POST['agenda_desc'][$index]
                ];
            }
        }
    }
    $agenda_json = json_encode($agenda);

    // D. Main Event Image (Update only if new file selected)
    $image = $event['image']; // Default to current DB value
    if (isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
        $target_dir = "../assets/images/events/";
        $filename = time() . "_" . basename($_FILES["image"]["name"]);
        if (move_uploaded_file($_FILES["image"]["tmp_name"], $target_dir . $filename)) {
            $image = "assets/images/events/" . $filename;
        }
    }

    // E. Update Database
    $update_stmt = $conn->prepare("UPDATE events SET title=?, event_type=?, location=?, google_map_embed=?, event_date=?, registration_link=?, description=?, image=?, max_seats=?, speakers=?, agenda=? WHERE id=?");
    $update_stmt->bind_param("ssssssssissi", $title, $type, $location, $map_embed, $event_date, $link, $desc, $image, $max_seats, $speakers_json, $agenda_json, $event_id);

    if ($update_stmt->execute()) {
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Event Updated Successfully! <a href="../event-details.php?id='.$event_id.'" target="_blank" class="underline font-bold">View Changes</a></div>';
        
        // Refresh Data
        $event = $conn->query("SELECT * FROM events WHERE id = $event_id")->fetch_assoc();
        $current_speakers = json_decode($event['speakers'], true);
        $current_agenda = json_decode($event['agenda'], true);
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Error: ' . $conn->error . '</div>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Edit Event - Admin</title>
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
                    <h3 class="text-2xl font-bold"> Edit Event: <span class="text-blue-600"><?php echo htmlspecialchars($event['title']); ?></span> </h3>
                </div>

                <?php echo $message; ?>

                <div class="bg-white rounded-lg shadow-lg overflow-hidden">
                    
                    <!-- Tabs Navigation -->
                    <div class="bg-gray-50 border-b border-gray-200">
                        <ul class="flex text-sm font-medium text-center text-gray-500" uk-switcher="connect: #event_tabs; animation: uk-animation-fade">
                            <li><a href="#" class="inline-block p-4 border-b-2 border-transparent hover:text-blue-600 hover:border-blue-300">Basic Info</a></li>
                            <li><a href="#" class="inline-block p-4 border-b-2 border-transparent hover:text-blue-600 hover:border-blue-300">Speakers</a></li>
                            <li><a href="#" class="inline-block p-4 border-b-2 border-transparent hover:text-blue-600 hover:border-blue-300">Agenda</a></li>
                            <li><a href="#" class="inline-block p-4 border-b-2 border-transparent hover:text-blue-600 hover:border-blue-300">Save Changes</a></li>
                        </ul>
                    </div>

                    <form method="POST" enctype="multipart/form-data" class="p-8">
                        <ul id="event_tabs" class="uk-switcher">
                            
                            <!-- TAB 1: BASIC INFO -->
                            <li class="space-y-6">
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div class="col-span-2">
                                        <label class="font-bold text-gray-700 block mb-2">Event Title</label>
                                        <input type="text" name="title" value="<?php echo htmlspecialchars($event['title']); ?>" class="border rounded p-3 w-full shadow-sm text-lg" required>
                                    </div>
                                    
                                    <div>
                                        <label class="font-medium mb-2 block">Event Type</label>
                                        <select name="event_type" class="border rounded p-3 w-full shadow-sm bg-white">
                                            <option value="Webinar" <?php echo ($event['event_type'] == 'Webinar') ? 'selected' : ''; ?>>Webinar (Online)</option>
                                            <option value="Meetup" <?php echo ($event['event_type'] == 'Meetup') ? 'selected' : ''; ?>>Meetup (Physical)</option>
                                            <option value="Workshop" <?php echo ($event['event_type'] == 'Workshop') ? 'selected' : ''; ?>>Workshop</option>
                                            <option value="Conference" <?php echo ($event['event_type'] == 'Conference') ? 'selected' : ''; ?>>Conference</option>
                                        </select>
                                    </div>
                                    
                                    <div>
                                        <label class="font-medium mb-2 block">Date & Time</label>
                                        <!-- Note: datetime-local needs Y-m-d\TH:i format -->
                                        <input type="datetime-local" name="event_date" value="<?php echo date('Y-m-d\TH:i', strtotime($event['event_date'])); ?>" class="border rounded p-3 w-full shadow-sm" required>
                                    </div>

                                    <div>
                                        <label class="font-medium mb-2 block">Location Name</label>
                                        <input type="text" name="location" value="<?php echo htmlspecialchars($event['location']); ?>" class="border rounded p-3 w-full shadow-sm">
                                    </div>
                                    
                                    <div>
                                        <label class="font-medium mb-2 block">Max Attendees</label>
                                        <input type="number" name="max_seats" value="<?php echo $event['max_seats']; ?>" class="border rounded p-3 w-full shadow-sm">
                                    </div>
                                </div>

                                <div>
                                    <label class="font-medium mb-2 block">Registration Link</label>
                                    <input type="url" name="registration_link" value="<?php echo htmlspecialchars($event['registration_link']); ?>" class="border rounded p-3 w-full shadow-sm" required>
                                </div>

                                <div>
                                    <label class="font-medium mb-2 block">Google Map Embed Code (Optional)</label>
                                    <textarea name="google_map_embed" rows="3" class="border rounded p-3 w-full text-xs font-mono"><?php echo htmlspecialchars($event['google_map_embed']); ?></textarea>
                                </div>

                                <div class="grid grid-cols-1 md:grid-cols-4 gap-4 items-center">
                                    <div class="col-span-1">
                                        <label class="text-xs font-bold text-gray-500 mb-1 block">Current Image</label>
                                        <img src="../<?php echo $event['image']; ?>" class="h-20 w-auto rounded border shadow-sm">
                                    </div>
                                    <div class="col-span-3">
                                        <div class="border-2 border-dashed border-gray-300 rounded-md p-4 text-center hover:bg-gray-50 transition relative">
                                            <ion-icon name="cloud-upload-outline" class="text-2xl text-blue-400 mb-1"></ion-icon>
                                            <p class="text-sm text-gray-500">Change Cover Image (Optional)</p>
                                            <input type="file" name="image" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer">
                                        </div>
                                    </div>
                                </div>

                                <div>
                                    <label class="font-medium mb-2 block">Full Description</label>
                                    <textarea name="description" class="tiny-editor"><?php echo htmlspecialchars(stripcslashes($event['description'])); ?></textarea>
                                </div>
                            </li>

                            <!-- TAB 2: SPEAKERS -->
                            <li>
                                <div id="speakers_wrapper" class="space-y-4">
                                    <?php 
                                    if(!empty($current_speakers)): 
                                        foreach($current_speakers as $idx => $sp): 
                                    ?>
                                    <div class="border p-4 rounded bg-gray-50 relative animate-fade">
                                        <button type="button" onclick="this.parentElement.remove()" class="absolute top-2 right-2 text-red-500 hover:bg-red-100 p-1 rounded"><ion-icon name="trash"></ion-icon></button>
                                        <h4 class="font-bold text-sm text-gray-500 mb-3">Speaker</h4>
                                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                            <div>
                                                <label class="text-xs font-bold block mb-1">Photo (Leave empty to keep)</label>
                                                <!-- HIDDEN INPUT TO KEEP EXISTING IMAGE -->
                                                <input type="hidden" name="existing_speaker_image[]" value="<?php echo htmlspecialchars($sp['image']); ?>">
                                                
                                                <div class="flex items-center gap-2">
                                                    <?php if(!empty($sp['image'])): ?>
                                                        <img src="../<?php echo htmlspecialchars($sp['image']); ?>" class="w-8 h-8 rounded-full border">
                                                    <?php endif; ?>
                                                    <input type="file" name="speaker_image[]" class="text-xs w-full bg-white border p-1 rounded">
                                                </div>
                                            </div>
                                            <div>
                                                <label class="text-xs font-bold block mb-1">Name</label>
                                                <input type="text" name="speaker_name[]" value="<?php echo htmlspecialchars($sp['name']); ?>" class="border rounded p-2 w-full text-sm">
                                            </div>
                                            <div>
                                                <label class="text-xs font-bold block mb-1">Role/Company</label>
                                                <input type="text" name="speaker_role[]" value="<?php echo htmlspecialchars($sp['role']); ?>" class="border rounded p-2 w-full text-sm">
                                            </div>
                                        </div>
                                    </div>
                                    <?php endforeach; endif; ?>
                                </div>
                                <button type="button" onclick="addSpeaker()" class="mt-4 flex items-center text-blue-600 font-bold hover:text-blue-800">
                                    <ion-icon name="add-circle" class="text-2xl mr-2"></ion-icon> Add Another Speaker
                                </button>
                            </li>

                            <!-- TAB 3: AGENDA -->
                            <li>
                                <div id="agenda_wrapper" class="space-y-4">
                                    <?php 
                                    if(!empty($current_agenda)): 
                                        foreach($current_agenda as $ag): 
                                    ?>
                                    <div class="flex gap-4 items-start border-b pb-4 animate-fade">
                                        <div class="w-24 flex-shrink-0">
                                            <label class="text-xs font-bold block mb-1">Time</label>
                                            <input type="text" name="agenda_time[]" value="<?php echo htmlspecialchars($ag['time']); ?>" class="border rounded p-2 w-full text-sm text-center">
                                        </div>
                                        <div class="flex-grow">
                                            <label class="text-xs font-bold block mb-1">Topic / Title</label>
                                            <input type="text" name="agenda_title[]" value="<?php echo htmlspecialchars($ag['title']); ?>" class="border rounded p-2 w-full text-sm font-bold mb-2">
                                            <input type="text" name="agenda_desc[]" value="<?php echo htmlspecialchars($ag['desc']); ?>" class="border rounded p-2 w-full text-xs text-gray-500">
                                        </div>
                                        <button type="button" onclick="this.parentElement.remove()" class="text-red-500 mt-6"><ion-icon name="trash-outline" class="text-xl"></ion-icon></button>
                                    </div>
                                    <?php endforeach; endif; ?>
                                </div>
                                <button type="button" onclick="addAgenda()" class="mt-4 flex items-center text-green-600 font-bold hover:text-green-800">
                                    <ion-icon name="add-circle" class="text-2xl mr-2"></ion-icon> Add Agenda Item
                                </button>
                            </li>

                            <!-- TAB 4: PUBLISH -->
                            <li>
                                <div class="max-w-md mx-auto text-center py-10">
                                    <ion-icon name="save-outline" class="text-6xl text-green-600 mb-4"></ion-icon>
                                    <h2 class="text-2xl font-bold mb-2">Save Updates?</h2>
                                    <p class="text-gray-500 mb-8">Changes will be reflected immediately on the live event page.</p>
                                    
                                    <button type="submit" class="bg-green-600 text-white w-full py-4 rounded-full font-bold text-lg hover:bg-green-700 shadow-xl transition transform hover:-translate-y-1">
                                        Update Event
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

    <!-- JAVASCRIPT (Same as add-event.php) -->
    <script>
        // 1. ADD SPEAKER LOGIC (Dynamic)
        function addSpeaker() {
            const wrapper = document.getElementById('speakers_wrapper');
            const html = `
            <div class="border p-4 rounded bg-gray-50 relative animate-fade">
                <button type="button" onclick="this.parentElement.remove()" class="absolute top-2 right-2 text-red-500 hover:bg-red-100 p-1 rounded"><ion-icon name="trash"></ion-icon></button>
                <h4 class="font-bold text-sm text-gray-500 mb-3">New Speaker</h4>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label class="text-xs font-bold block mb-1">Photo</label>
                        <input type="hidden" name="existing_speaker_image[]" value="">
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

        // 2. ADD AGENDA LOGIC (Dynamic)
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
                    <input type="text" name="agenda_desc[]" class="border rounded p-2 w-full text-xs text-gray-500" placeholder="Brief description...">
                </div>
                <button type="button" onclick="this.parentElement.remove()" class="text-red-500 mt-6"><ion-icon name="trash-outline" class="text-xl"></ion-icon></button>
            </div>`;
            wrapper.insertAdjacentHTML('beforeend', html);
        }
    </script>

</body>
</html>