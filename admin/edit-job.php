<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php'; // Ensures login & role check

// 1. GET JOB ID & VERIFY PERMISSION
if (!isset($_GET['id'])) {
    header("Location: jobs.php"); exit;
}

$job_id = intval($_GET['id']);
$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];
$is_admin = ($user_role === 'Admin');

// Scope: Admin sees all, Instructor sees only theirs
$scope_sql = $is_admin ? "1=1" : "user_id = ?";

// Use Prepared Statement for fetching job
$sql = "SELECT * FROM jobs WHERE id = ? AND $scope_sql";
$stmt = $conn->prepare($sql);

if ($is_admin) {
    $stmt->bind_param("i", $job_id);
} else {
    $stmt->bind_param("ii", $job_id, $user_id);
}

$stmt->execute();
$job = $stmt->get_result()->fetch_assoc();

if (!$job) {
    die("Access Denied or Job Not Found.");
}

$message = "";

// 2. FETCH CATEGORIES & COURSES
$cats_result = $conn->query("SELECT * FROM categories WHERE type = 'Job' ORDER BY title ASC");
$courses_result = $conn->query("SELECT id, title FROM courses WHERE status = 'Active' ORDER BY title ASC");

// 3. HANDLE UPDATE SUBMISSION
if ($_SERVER["REQUEST_METHOD"] == "POST") {
	$rec_course_id = !empty($_POST['recommended_course_id']) ? intval($_POST['recommended_course_id']) : null;
    
    // --- A. ROBUST INPUT CLEANING (Matches Add Job) ---
    $title = trim($_POST['title']);
    $company = trim($_POST['company_name']);
    $category = trim($_POST['category']);
    $job_type = trim($_POST['job_type']);
    $level = trim($_POST['experience_level']);
    
    // Description: Allow HTML (TinyMCE)
    $desc = $_POST['description']; 
    $deadline = $_POST['expires_at'];

    // --- B. SMART LINK HANDLER ---
    $raw_link = trim($_POST['application_link']);
    if (filter_var($raw_link, FILTER_VALIDATE_EMAIL)) {
        $apply_link = "mailto:" . $raw_link;
    } elseif (strpos($raw_link, 'http') !== 0) {
        $apply_link = "https://" . $raw_link;
    } else {
        $apply_link = $raw_link;
    }

    // --- C. SMART SALARY LOGIC ---
    $salary_min = floatval($_POST['salary_min']);
    $salary_max = floatval($_POST['salary_max']);
    
    // Force valid defaults to prevent "0" bug
    $currency = !empty($_POST['salary_currency']) ? $_POST['salary_currency'] : 'USD';
    $period = !empty($_POST['salary_period']) ? $_POST['salary_period'] : 'Year';

   // --- D. SMART LOCATION LOGIC (Safe Mode) ---
   $new_status = ($user_role === 'Admin') ? $job['status'] : 'Pending';
    // We use '??' to prevent "Undefined array key" errors if fields are missing
    $loc_type = $_POST['location_type'] ?? 'Remote'; // Default to Remote if missing
    
    $address = ""; $city = ""; $state = ""; $zip = ""; $country = ""; $scope = "";

    if ($loc_type == 'Remote') {
        $scope = trim($_POST['remote_scope'] ?? '');
        // Clear physical address fields
        $address = ""; $city = ""; $state = ""; $zip = ""; $country = "";
    } else {
        // Hybrid or OnSite -> Needs physical address
        // We use '?? ""' to ensure we don't get warnings if these are empty
        $address = trim($_POST['location_address'] ?? '');
        $city    = trim($_POST['location_city'] ?? '');
        $state   = trim($_POST['location_state'] ?? '');
        $zip     = trim($_POST['location_zip'] ?? '');
        $country = trim($_POST['location_country'] ?? '');
        $scope = ""; // Clear scope
    }
	

    // --- E. LOGO UPDATE (Secure Upload) ---
    $logo_path = $job['company_logo']; // Default to existing
    
    if (isset($_FILES['company_logo']) && $_FILES['company_logo']['error'] == 0) {
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        $ext = strtolower(pathinfo($_FILES["company_logo"]["name"], PATHINFO_EXTENSION));
        
        if (in_array($ext, $allowed)) {
            $target_dir = "../assets/images/jobs/";
            if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
            
            $filename = time() . "_" . uniqid() . "." . $ext;
            if (move_uploaded_file($_FILES["company_logo"]["tmp_name"], $target_dir . $filename)) {
                $logo_path = "assets/images/jobs/" . $filename;
            }
        }
    }

   // --- F. UPDATE DB (Corrected Count: 23 placeholders) ---
$sql = "UPDATE jobs SET 
        title=?, company_name=?, company_logo=?, description=?, application_link=?,
        job_type=?, experience_level=?, category=?,
        location_type=?, location_address=?, location_city=?, location_state=?, location_zip=?, location_country=?, remote_scope=?,
        salary_min=?, salary_max=?, salary_currency=?, salary_period=?,
        expires_at=?, status=?, recommended_course_id=? 
        WHERE id=?";

$update_stmt = $conn->prepare($sql);

/**
 * TYPE STRING BREAKDOWN (Total 23):
 * sssssssssssssss (15 strings: title through remote_scope)
 * dd              (2 doubles: salary_min, salary_max)
 * ssss            (4 strings: currency, period, deadline, status)
 * ii              (2 integers: recommended_course_id, job_id)
 */
$type_string = "sssssssssssssssddssssii";

$update_stmt->bind_param($type_string, 
    $title, $company, $logo_path, $desc, $apply_link,
    $job_type, $level, $category,
    $loc_type, $address, $city, $state, $zip, $country, $scope,
    $salary_min, $salary_max, $currency, $period,
    $deadline, $new_status, $rec_course_id, $job_id
);

    if ($update_stmt->execute()) {
        $message = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4">Job Updated Successfully!</div>';
        // Refresh data to show changes immediately
        $refresh_stmt = $conn->prepare("SELECT * FROM jobs WHERE id = ?");
        $refresh_stmt->bind_param("i", $job_id);
        $refresh_stmt->execute();
        $job = $refresh_stmt->get_result()->fetch_assoc();
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Database Error: ' . $update_stmt->error . '</div>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Edit Job - Admin</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="../assets/images/favicon.png" rel="icon">
    <link rel="stylesheet" href="../assets/css/icons.css">
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <!-- Rich Text Editor -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js"></script>
    <script>
        var isNight = localStorage.getItem('gmtNightMode');
        tinymce.init({ 
            selector: '.tiny-editor', height: 300, menubar: false,
            skin: isNight ? 'oxide-dark' : 'oxide',
            content_css: isNight ? 'dark' : 'default',
            plugins: 'lists link code',
            toolbar: 'bold italic | bullist numlist | link | code'
        });
        if (isNight) document.documentElement.className += ' night-mode';
    </script>

    <style>
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode input, html.night-mode select { background-color: #111827 !important; border-color: #374151 !important; color: white !important; }
        /* Toggle Button Styles */
        .loc-btn { cursor: pointer; padding: 0.5rem 1rem; border-radius: 0.375rem; font-size: 0.875rem; font-weight: 500; transition: all 0.2s; }
        .loc-btn-active { background-color: #2563eb; color: white; }
        .loc-btn-inactive { color: #4b5563; background-color: transparent; }
        .loc-btn-inactive:hover { background-color: #f3f4f6; }
    </style>
</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container max-w-4xl">
                
                <div class="flex items-center mb-6">
                    <a href="jobs.php" class="mr-4 bg-gray-100 p-2 rounded-full hover:bg-gray-200 transition"><ion-icon name="arrow-back" class="text-xl"></ion-icon></a>
                    <div>
                        <h3 class="text-2xl font-bold"> Edit Job Posting </h3>
                        <p class="text-sm text-gray-500">Updating: <?php echo htmlspecialchars($job['title']); ?></p>
                    </div>
                </div>

                <?php echo $message; ?>

                <div class="bg-white rounded-md shadow p-8">
                    <form method="POST" enctype="multipart/form-data" class="space-y-6">
                        
                        <!-- 1. COMPANY & TITLE -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label class="font-bold text-sm text-gray-700 block mb-1">Job Title</label>
                                <input type="text" name="title" value="<?php echo htmlspecialchars($job['title']); ?>" class="border rounded p-3 w-full shadow-sm" required>
                            </div>
                            <div>
                                <label class="font-bold text-sm text-gray-700 block mb-1">Company Name</label>
                                <input type="text" name="company_name" value="<?php echo htmlspecialchars($job['company_name']); ?>" class="border rounded p-3 w-full shadow-sm" required>
                            </div>
                        </div>

                        <!-- 2. CATEGORY & TYPE -->
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                            <div>
                                <label class="font-medium text-sm block mb-1">Category</label>
                                <select name="category" class="border rounded p-3 w-full shadow-sm bg-white" required>
                                    <?php if($cats_result->num_rows > 0): 
                                        $cats_result->data_seek(0);
                                        while($cat = $cats_result->fetch_assoc()): ?>
                                        <option value="<?php echo htmlspecialchars($cat['title']); ?>" <?php echo ($job['category'] == $cat['title']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($cat['title']); ?>
                                        </option>
                                    <?php endwhile; endif; ?>
                                </select>
                            </div>
                            <div>
                                <label class="font-medium text-sm block mb-1">Job Type</label>
                                <select name="job_type" class="border rounded p-3 w-full shadow-sm bg-white">
                                    <?php 
                                    $types = ['Full-time', 'Part-time', 'Contract', 'Freelance', 'Internship'];
                                    foreach($types as $t) {
                                        $sel = ($job['job_type'] == $t) ? 'selected' : '';
                                        echo "<option value='$t' $sel>$t</option>";
                                    }
                                    ?>
                                </select>
                            </div>
                            <div>
                                <label class="font-medium text-sm block mb-1">Experience</label>
                                <select name="experience_level" class="border rounded p-3 w-full shadow-sm bg-white">
                                    <?php 
                                    $levels = ['Entry Level', 'Mid Level', 'Senior', 'Executive'];
                                    foreach($levels as $l) {
                                        $sel = ($job['experience_level'] == $l) ? 'selected' : '';
                                        echo "<option value='$l' $sel>$l</option>";
                                    }
                                    ?>
                                </select>
                            </div>
							<div>
    <label class="font-bold text-sm text-blue-600 block mb-1">Recommended Upskill Course</label>
    <select name="recommended_course_id" class="border rounded p-3 w-full shadow-sm bg-blue-50 border-blue-200">
        <option value="">-- No specific course (Auto-match) --</option>
        <?php if($courses_result->num_rows > 0): 
            $courses_result->data_seek(0); // Reset pointer
            while($course_row = $courses_result->fetch_assoc()): 
                $selected = ($job['recommended_course_id'] == $course_row['id']) ? 'selected' : '';
        ?>
            <option value="<?php echo $course_row['id']; ?>" <?php echo $selected; ?>>
                <?php echo htmlspecialchars($course_row['title']); ?>
            </option>
        <?php endwhile; endif; ?>
    </select>
    <p class="text-[10px] text-gray-400 mt-1">Change the course linked to the 'Skill Gap Analysis'.</p>
</div>
                        </div>

                        <!-- 3. SMART LOCATION SETTINGS (3-Way Toggle like Add Job) -->
                        <div class="bg-blue-50 p-5 rounded border border-blue-100">
                            <div class="flex items-center justify-between mb-4">
                                <h4 class="font-bold text-blue-900 text-sm uppercase">Location Settings</h4>
                                
                                <!-- 3-Way Toggle -->
                                <div class="flex bg-white rounded-md p-1 border">
                                    <label class="loc-btn <?php echo ($job['location_type'] == 'Remote') ? 'loc-btn-active' : 'loc-btn-inactive'; ?>" id="btn-remote" onclick="toggleLocation('Remote')">
                                        <input type="radio" name="location_type" value="Remote" class="hidden" <?php echo ($job['location_type'] == 'Remote') ? 'checked' : ''; ?>> Remote
                                    </label>
                                    <label class="loc-btn <?php echo ($job['location_type'] == 'Hybrid') ? 'loc-btn-active' : 'loc-btn-inactive'; ?>" id="btn-hybrid" onclick="toggleLocation('Hybrid')">
                                        <input type="radio" name="location_type" value="Hybrid" class="hidden" <?php echo ($job['location_type'] == 'Hybrid') ? 'checked' : ''; ?>> Hybrid
                                    </label>
                                    <label class="loc-btn <?php echo ($job['location_type'] == 'OnSite') ? 'loc-btn-active' : 'loc-btn-inactive'; ?>" id="btn-onsite" onclick="toggleLocation('OnSite')">
                                        <input type="radio" name="location_type" value="OnSite" class="hidden" <?php echo ($job['location_type'] == 'OnSite') ? 'checked' : ''; ?>> On-Site
                                    </label>
                                </div>
                            </div>

                            <!-- A. REMOTE VIEW -->
                            <div id="view-remote" class="<?php echo ($job['location_type'] == 'Remote') ? '' : 'hidden'; ?>">
                                <label class="font-medium text-sm block mb-1">Hiring Scope</label>
                                <select name="remote_scope" class="border rounded p-2 w-full bg-white">
                                    <?php 
                                    $scopes = ['Worldwide', 'Nigeria Only', 'Africa Only', 'USA Only', 'Europe Only', 'Asia Only', 'UK Only'];
                                    foreach($scopes as $s) {
                                        $sel = ($job['remote_scope'] == $s) ? 'selected' : '';
                                        echo "<option value='$s' $sel>$s</option>";
                                    }
                                    ?>
                                </select>
                                <p class="text-xs text-gray-500 mt-1">Where can the candidate work from?</p>
                            </div>

                            <!-- B. PHYSICAL ADDRESS VIEW (Hybrid & OnSite) -->
                            <div id="view-physical" class="<?php echo ($job['location_type'] != 'Remote') ? '' : 'hidden'; ?> space-y-4">
                                <div>
                                    <label class="font-medium text-sm block mb-1">Street Address</label>
                                    <input type="text" name="location_address" value="<?php echo htmlspecialchars($job['location_address']); ?>" class="border rounded p-2 w-full" placeholder="e.g. 123 Tech Park Avenue">
                                </div>
                                
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <label class="font-medium text-sm block mb-1">Locality (City)</label>
                                        <input type="text" name="location_city" value="<?php echo htmlspecialchars($job['location_city']); ?>" class="border rounded p-2 w-full" placeholder="e.g. Ikeja">
                                    </div>
                                    <div>
                                        <label class="font-medium text-sm block mb-1">Region (State)</label>
                                        <input type="text" name="location_state" value="<?php echo htmlspecialchars($job['location_state']); ?>" class="border rounded p-2 w-full" placeholder="e.g. Lagos">
                                    </div>
                                </div>

                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <label class="font-medium text-sm block mb-1">Postal / Zip Code</label>
                                        <input type="text" name="location_zip" value="<?php echo htmlspecialchars($job['location_zip']); ?>" class="border rounded p-2 w-full" placeholder="e.g. 100001">
                                    </div>
                                    <div>
                                        <label class="font-medium text-sm block mb-1">Country</label>
                                        <input type="text" name="location_country" value="<?php echo htmlspecialchars($job['location_country']); ?>" class="border rounded p-2 w-full" placeholder="e.g. Nigeria">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 4. SALARY RANGE -->
                        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 bg-gray-50 p-4 rounded border border-gray-100">
                            <div class="col-span-2 md:col-span-4 font-bold text-sm text-gray-700">Salary Range</div>
                            <div>
                                <input type="number" name="salary_min" value="<?php echo $job['salary_min']; ?>" class="border rounded p-2 w-full" placeholder="Min">
                            </div>
                            <div>
                                <input type="number" name="salary_max" value="<?php echo $job['salary_max']; ?>" class="border rounded p-2 w-full" placeholder="Max">
                            </div>
                            <div>
                                <select name="salary_currency" class="border rounded p-2 w-full bg-white">
                                    <?php 
                                    $currs = ['USD', 'NGN', 'EUR', 'GBP', 'BTC', 'ETH'];
                                    foreach($currs as $c) {
                                        $sel = ($job['salary_currency'] == $c) ? 'selected' : '';
                                        echo "<option value='$c' $sel>$c</option>";
                                    }
                                    ?>
                                </select>
                            </div>
                            <div>
                                <select name="salary_period" class="border rounded p-2 w-full bg-white">
                                    <?php 
                                    $periods = ['Year', 'Month', 'Hour'];
                                    foreach($periods as $p) {
                                        $sel = ($job['salary_period'] == $p) ? 'selected' : '';
                                        echo "<option value='$p' $sel>per $p</option>";
                                    }
                                    ?>
                                </select>
                            </div>
                        </div>

                        <!-- 5. DESCRIPTION & APPLY -->
                        <div>
                            <label class="font-bold text-sm text-gray-700 block mb-2">Job Description</label>
                            <textarea name="description" class="tiny-editor"><?php echo $job['description']; ?></textarea>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label class="font-bold text-sm text-gray-700 block mb-1">Application Link / Email</label>
                                <input type="text" name="application_link" value="<?php echo htmlspecialchars($job['application_link']); ?>" class="border rounded p-3 w-full shadow-sm" required>
                            </div>
                            <div>
                                <label class="font-bold text-sm text-gray-700 block mb-1">Application Deadline</label>
                                <input type="date" name="expires_at" value="<?php echo date('Y-m-d', strtotime($job['expires_at'])); ?>" class="border rounded p-3 w-full shadow-sm" required>
                            </div>
                        </div>

                        <!-- 6. LOGO UPDATE -->
                        <div>
                            <label class="font-bold text-sm text-gray-700 block mb-2">Update Logo (Optional)</label>
                            <div class="flex items-center gap-4">
                                <?php if(!empty($job['company_logo']) && strpos($job['company_logo'], 'default') === false): ?>
                                    <img src="../<?php echo $job['company_logo']; ?>" class="w-16 h-16 object-contain border p-1 rounded">
                                <?php endif; ?>
                                <input type="file" name="company_logo" class="border p-2 w-full rounded">
                            </div>
                        </div>

                        <div class="text-right pt-4">
                            <button type="submit" class="bg-blue-600 text-white px-10 py-3 rounded-md font-bold shadow-lg hover:bg-blue-700 transition">
                                Update Job
                            </button>
                        </div>

                    </form>
                </div>

            </div>
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php include 'includes/sidebar.php'; ?>
    </div>
    <?php include 'includes/footer.php'; ?>

    <!-- TOGGLE LOGIC -->
    <script>
        function toggleLocation(type) {
            // 1. Reset buttons
            const btns = ['remote', 'hybrid', 'onsite'];
            btns.forEach(b => {
                const el = document.getElementById('btn-' + b);
                el.classList.remove('loc-btn-active');
                el.classList.add('loc-btn-inactive');
            });

            // 2. Activate clicked button
            const activeBtn = document.getElementById('btn-' + type.toLowerCase());
            activeBtn.classList.remove('loc-btn-inactive');
            activeBtn.classList.add('loc-btn-active');

            // 3. Show/Hide Forms
            const remoteView = document.getElementById('view-remote');
            const physicalView = document.getElementById('view-physical');

            if (type === 'Remote') {
                remoteView.classList.remove('hidden');
                physicalView.classList.add('hidden');
            } else {
                // Both Hybrid and OnSite use the Physical View
                remoteView.classList.add('hidden');
                physicalView.classList.remove('hidden');
            }
        }
    </script>

</body>
</html>