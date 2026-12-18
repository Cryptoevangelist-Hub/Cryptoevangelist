<?php
session_start();
require_once '../db.php';
require_once 'includes/security.php'; // Ensures login & role check

// 1. SETUP USER CONTEXT
$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role']; 

$message = "";
// FETCH ACTIVE COURSES for the Skill Gap dropdown
$courses_list = $conn->query("SELECT id, title FROM courses WHERE status = 'Active' ORDER BY title ASC");

// 2. FETCH CATEGORIES
$cats_result = $conn->query("SELECT * FROM categories WHERE type = 'Job' ORDER BY title ASC");

// 3. HANDLE FORM SUBMISSION
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // --- 1. ROBUST INPUT CLEANING ---
    $title = trim($_POST['title']);
    $company = trim($_POST['company_name']);
    $category = trim($_POST['category']);
    $job_type = trim($_POST['job_type']);
    $level = trim($_POST['experience_level']);
    $desc = $_POST['description']; // Allow HTML (TinyMCE)

    // --- 2. SMART LINK HANDLER (Fixes broken Apply Buttons) ---
    $raw_link = trim($_POST['application_link']);
    if (filter_var($raw_link, FILTER_VALIDATE_EMAIL)) {
        // It's an email, add mailto:
        $apply_link = "mailto:" . $raw_link;
    } elseif (strpos($raw_link, 'http') !== 0) {
        // It's a URL missing protocol, add https://
        $apply_link = "https://" . $raw_link;
    } else {
        $apply_link = $raw_link;
    }

    // --- 3. DEADLINE VALIDATION (Prevents immediate expiry) ---
    $deadline = $_POST['expires_at'];
    if (strtotime($deadline) < time()) {
        // If user picks past date, default to +30 days
        $deadline = date('Y-m-d', strtotime('+30 days'));
    }

    // --- 4. SALARY DEFAULTS (Fixes "0" and Schema Warnings) ---
    $salary_min = floatval($_POST['salary_min']);
    $salary_max = floatval($_POST['salary_max']);
    
    // Force default 'USD' if empty
    $currency = !empty($_POST['salary_currency']) ? $_POST['salary_currency'] : 'USD';
    
    // Force default 'Year' if empty (Fixes Google Schema "unitText" error)
    $period = !empty($_POST['salary_period']) ? $_POST['salary_period'] : 'Year';

    // --- 5. LOCATION SANITIZATION (Keeps DB Clean) ---
    $loc_type = $_POST['location_type']; 
    $address = ""; $city = ""; $state = ""; $zip = ""; $country = ""; $scope = "";

    if ($loc_type == 'Remote') {
        $scope = trim($_POST['remote_scope']);
        // Force physical address empty so Schema doesn't get confused
        $address = ""; $city = ""; $state = ""; $zip = ""; $country = "";
    } else {
        // Hybrid/OnSite
        $address = trim($_POST['location_address']);
        $city = trim($_POST['location_city']);
        $state = trim($_POST['location_state']);
        $zip = trim($_POST['location_zip']);
        $country = trim($_POST['location_country']);
        $scope = ""; // Empty scope
    }

    // --- 6. SECURITY: ROLE-BASED STATUS (NEW) ---
    // Strict moderation: Only Admins can publish directly.
    // All other roles (Instructors) are set to 'Pending' for review.
    if ($user_role === 'Admin') {
        $status = 'Active';
    } else {
        $status = 'Pending';
    }

    // --- 7. SLUG GENERATION ---
    $slug_base = $title . '-' . $company;
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $slug_base)));
    $slug_stmt = $conn->prepare("SELECT id FROM jobs WHERE slug = ?");
    $slug_stmt->bind_param("s", $slug);
    $slug_stmt->execute();
    if ($slug_stmt->get_result()->num_rows > 0) $slug .= '-' . time();

    // --- 8. SECURE LOGO UPLOAD (Security Fix) ---
    $logo_path = "assets/images/jobs/default_company.png";
    if (isset($_FILES['company_logo']) && $_FILES['company_logo']['error'] == 0) {
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        $ext = strtolower(pathinfo($_FILES["company_logo"]["name"], PATHINFO_EXTENSION));
        
        // Only allow images, prevent PHP shell uploads
        if (in_array($ext, $allowed)) {
            $target_dir = "../assets/images/jobs/";
            if (!file_exists($target_dir)) mkdir($target_dir, 0777, true);
            $filename = time() . "_" . uniqid() . "." . $ext;
            
            if (move_uploaded_file($_FILES["company_logo"]["tmp_name"], $target_dir . $filename)) {
                $logo_path = "assets/images/jobs/" . $filename;
            }
        }
    }

    // Capture the Recommended Course ID from the form
$rec_course_id = !empty($_POST['recommended_course_id']) ? intval($_POST['recommended_course_id']) : null;

// --- 9. INSERT TO DB (UPDATED) ---
$sql = "INSERT INTO jobs (
    user_id, title, slug, company_name, company_logo, description, application_link,
    job_type, experience_level, category,
    location_type, location_address, location_city, location_state, location_zip, location_country, remote_scope,
    salary_min, salary_max, salary_currency, salary_period,
    status, expires_at, recommended_course_id, created_at
) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";

$stmt = $conn->prepare($sql);

/**
 * BIND PARAM BREAKDOWN:
 * i - user_id (1)
 * ssssssssssssssss - title to remote_scope (16)
 * dd - salary_min, salary_max (2)
 * ssss - currency, period, status, deadline (4)
 * i - recommended_course_id (1)
 * TOTAL: 24 parameters
 */
$stmt->bind_param("issssssssssssssssddssssi", 
    $user_id, $title, $slug, $company, $logo_path, $desc, $apply_link,
    $job_type, $level, $category,
    $loc_type, $address, $city, $state, $zip, $country, $scope,
    $salary_min, $salary_max, $currency, $period,
    $status, $deadline, $rec_course_id
);

    if ($stmt->execute()) {
        // --- 10. SUCCESS MESSAGING ---
        if ($status == 'Active') {
            $message = "<div class='bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-4'>
                            <strong>Success!</strong> Job has been published and is now live.
                        </div>";
        } else {
            $message = "<div class='bg-yellow-100 border-l-4 border-yellow-500 text-yellow-700 p-4 mb-4'>
                            <strong>Submitted!</strong> Your job post is currently <strong>Pending Review</strong>. 
                            An administrator will verify and approve it shortly.
                        </div>";
        }
    } else {
        $message = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-4">Database Error: ' . $stmt->error . '</div>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Post New Job - Admin</title>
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
        .hidden-field { display: none; }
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
                    <a href="dashboard.php" class="mr-4 bg-gray-100 p-2 rounded-full hover:bg-gray-200 transition"><ion-icon name="arrow-back" class="text-xl"></ion-icon></a>
                    <div>
                        <h3 class="text-2xl font-bold"> Post a Job </h3>
                        <p class="text-sm text-gray-500">Reach thousands of crypto talents.</p>
                    </div>
                </div>

                <?php echo $message; ?>

                <div class="bg-white rounded-md shadow p-8">
                    <form method="POST" enctype="multipart/form-data" class="space-y-6">
                        
                        <!-- 1. BASIC INFO -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label class="font-bold text-sm text-gray-700 block mb-1">Job Title</label>
                                <input type="text" name="title" class="border rounded p-3 w-full shadow-sm" placeholder="e.g. Senior Solidity Engineer" required>
                            </div>
                            <div>
                                <label class="font-bold text-sm text-gray-700 block mb-1">Company Name</label>
                                <input type="text" name="company_name" class="border rounded p-3 w-full shadow-sm" placeholder="e.g. Binance Labs" required>
                            </div>
                        </div>

                        <!-- 2. DETAILS -->
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                            <div>
                                <label class="font-medium text-sm block mb-1">Category</label>
                                <select name="category" class="border rounded p-3 w-full shadow-sm bg-white" required>
                                    <option value="" disabled selected>Select Category...</option>
                                    <?php if($cats_result->num_rows > 0): 
                                        while($cat = $cats_result->fetch_assoc()): ?>
                                        <option value="<?php echo htmlspecialchars($cat['title']); ?>"><?php echo htmlspecialchars($cat['title']); ?></option>
                                    <?php endwhile; endif; ?>
                                </select>
                            </div>
                            <div>
                                <label class="font-medium text-sm block mb-1">Job Type</label>
                                <select name="job_type" class="border rounded p-3 w-full shadow-sm bg-white">
                                    <option value="Full-time">Full-time</option>
                                    <option value="Part-time">Part-time</option>
                                    <option value="Contract">Contract</option>
                                    <option value="Freelance">Freelance</option>
                                    <option value="Internship">Internship</option>
                                </select>
                            </div>
							<div>
    <label class="font-medium text-sm block mb-1 text-blue-600">Recommended Upskill Course</label>
    <select name="recommended_course_id" class="border rounded p-3 w-full shadow-sm bg-blue-50 border-blue-200">
        <option value="">-- No specific course (Auto-match) --</option>
        <?php if($courses_list->num_rows > 0): 
            while($c = $courses_list->fetch_assoc()): ?>
            <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['title']); ?></option>
        <?php endwhile; endif; ?>
    </select>
    <p class="text-[10px] text-gray-400 mt-1">This course will appear in the 'Skill Gap Analysis' widget.</p>
</div>
                            <div>
                                <label class="font-medium text-sm block mb-1">Experience</label>
                                <select name="experience_level" class="border rounded p-3 w-full shadow-sm bg-white">
                                    <option value="Entry Level">Entry Level</option>
                                    <option value="Mid Level">Mid Level</option>
                                    <option value="Senior">Senior</option>
                                    <option value="Executive">Executive</option>
                                </select>
                            </div>
                        </div>
					

                        <!-- 3. SMART LOCATION (UPGRADED) -->
                        <div class="bg-blue-50 p-5 rounded border border-blue-100">
                            <div class="flex items-center justify-between mb-4">
                                <h4 class="font-bold text-blue-900 text-sm uppercase">Location Settings</h4>
                                
                                <!-- 3-Way Toggle -->
                                <div class="flex bg-white rounded-md p-1 border">
                                    <label class="loc-btn loc-btn-active" id="btn-remote" onclick="toggleLocation('Remote')">
                                        <input type="radio" name="location_type" value="Remote" class="hidden" checked> Remote
                                    </label>
                                    <label class="loc-btn loc-btn-inactive" id="btn-hybrid" onclick="toggleLocation('Hybrid')">
                                        <input type="radio" name="location_type" value="Hybrid" class="hidden"> Hybrid
                                    </label>
                                    <label class="loc-btn loc-btn-inactive" id="btn-onsite" onclick="toggleLocation('OnSite')">
                                        <input type="radio" name="location_type" value="OnSite" class="hidden"> On-Site
                                    </label>
                                </div>
                            </div>

                            <!-- A. REMOTE VIEW -->
                            <div id="view-remote">
                                <label class="font-medium text-sm block mb-1">Hiring Scope</label>
                                <select name="remote_scope" class="border rounded p-2 w-full bg-white">
                                    <option value="Worldwide">Worldwide</option>
                                    <option value="Nigeria Only">Nigeria Only</option>
                                    <option value="Africa Only">Africa Only</option>
                                    <option value="USA Only">USA Only</option>
                                    <option value="Europe Only">Europe Only</option>
                                    <option value="Asia Only">Asia Only</option>
                                    <option value="UK Only">UK Only</option>
                                </select>
                                <p class="text-xs text-gray-500 mt-1">Where can the candidate work from?</p>
                            </div>

                            <!-- B. PHYSICAL ADDRESS VIEW (Hybrid & OnSite) -->
                            <div id="view-physical" class="hidden space-y-4">
                                <div>
                                    <label class="font-medium text-sm block mb-1">Street Address</label>
                                    <input type="text" name="location_address" class="border rounded p-2 w-full" placeholder="e.g. 123 Tech Park Avenue">
                                </div>
                                
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <label class="font-medium text-sm block mb-1">Locality (City)</label>
                                        <input type="text" name="location_city" class="border rounded p-2 w-full" placeholder="e.g. Ikeja">
                                    </div>
                                    <div>
                                        <label class="font-medium text-sm block mb-1">Region (State/County)</label>
                                        <input type="text" name="location_state" class="border rounded p-2 w-full" placeholder="e.g. Lagos">
                                    </div>
                                </div>

                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <label class="font-medium text-sm block mb-1">Postal / Zip Code</label>
                                        <input type="text" name="location_zip" class="border rounded p-2 w-full" placeholder="e.g. 100001">
                                    </div>
                                    <div>
                                        <label class="font-medium text-sm block mb-1">Country</label>
                                        <input type="text" name="location_country" class="border rounded p-2 w-full" placeholder="e.g. Nigeria">
                                    </div>
                                </div>
                                <div class="text-xs text-gray-500 bg-white p-2 rounded border">
                                    <ion-icon name="information-circle"></ion-icon> Full address improves Google Jobs indexing.
                                </div>
                            </div>
                        </div>

                        <!-- 4. SALARY -->
                        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 bg-gray-50 p-4 rounded border border-gray-100">
                            <div class="col-span-2 md:col-span-4 font-bold text-sm text-gray-700">Salary Range</div>
                            <div><input type="number" name="salary_min" class="border rounded p-2 w-full" placeholder="Min"></div>
                            <div><input type="number" name="salary_max" class="border rounded p-2 w-full" placeholder="Max"></div>
                            <div>
                                <select name="salary_currency" class="border rounded p-2 w-full bg-white">
                                    <option value="USD">USD ($)</option>
                                    <option value="NGN">NGN (₦)</option>
                                    <option value="EUR">EUR (€)</option>
                                    <option value="BTC">BTC (₿)</option>
                                </select>
                            </div>
                            <div>
                                <select name="salary_period" class="border rounded p-2 w-full bg-white">
                                    <option value="Year">per Year</option>
                                    <option value="Month">per Month</option>
                                    <option value="Hour">per Hour</option>
                                </select>
                            </div>
                        </div>

                        <!-- 5. DESCRIPTION & APPLY -->
                        <div>
                            <label class="font-bold text-sm text-gray-700 block mb-2">Job Description</label>
                            <textarea name="description" class="tiny-editor"></textarea>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label class="font-bold text-sm text-gray-700 block mb-1">Application Link / Email</label>
                                <input type="text" name="application_link" class="border rounded p-3 w-full shadow-sm" placeholder="https://... or jobs@company.com" required>
                                <p class="text-xs text-gray-400 mt-1">We auto-detect if it's a URL or Email.</p>
                            </div>
                            <div>
                                <label class="font-bold text-sm text-gray-700 block mb-1">Deadline</label>
                                <input type="date" name="expires_at" class="border rounded p-3 w-full shadow-sm" required>
                            </div>
                        </div>

                        <!-- 6. LOGO -->
                        <div class="border-2 border-dashed border-gray-300 rounded-md p-6 text-center hover:bg-gray-50 transition relative">
                            <ion-icon name="cloud-upload-outline" class="text-4xl text-gray-400 mb-2"></ion-icon>
                            <p class="text-sm text-gray-500">Upload Company Logo (Square, PNG/JPG)</p>
                            <input type="file" name="company_logo" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer">
                        </div>

                        <div class="text-right pt-4">
                            <button type="submit" class="bg-blue-600 text-white px-10 py-3 rounded-md font-bold shadow-lg hover:bg-blue-700 transition">Post Job</button>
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
                el.classList.remove('loc-btn-active', 'bg-blue-600', 'text-white');
                el.classList.add('loc-btn-inactive', 'text-gray-600');
            });

            // 2. Activate clicked button
            const activeBtn = document.getElementById('btn-' + type.toLowerCase());
            activeBtn.classList.remove('loc-btn-inactive', 'text-gray-600');
            activeBtn.classList.add('loc-btn-active', 'bg-blue-600', 'text-white');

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