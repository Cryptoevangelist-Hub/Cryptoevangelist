<?php
session_start();
require_once 'db.php';

// 1. Security Check
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// 2. Fetch User Data (For Sidebar consistency)
$u_stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$u_stmt->bind_param("i", $user_id);
$u_stmt->execute();
$current_user = $u_stmt->get_result()->fetch_assoc();

// 3. Fetch SAVED JOBS
$sql = "SELECT j.* 
        FROM job_bookmarks jb 
        JOIN jobs j ON jb.job_id = j.id 
        WHERE jb.user_id = ? 
        ORDER BY jb.created_at DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Saved Jobs - Crypto Evangelist Hub</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Night Mode Overrides */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .text-gray-500, html.night-mode .text-gray-900 { color: #e5e7eb !important; }
        html.night-mode .border-gray-200 { border-color: #374151 !important; }
    </style>
    <script>
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
</head>

<body>

    <div id="wrapper" class="is-verticle">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
            <div class="container">

                <div class="flex justify-between items-center mb-6">
                    <div>
                        <h3 class="text-2xl font-semibold"> Saved Jobs </h3>
                        <p class="text-sm text-gray-500 mt-1"> Opportunities you are interested in. </p>
                    </div>
                    <a href="career.php" class="bg-blue-600 text-white px-4 py-2 rounded-md font-medium hover:bg-blue-700 transition">Browse More</a>
                </div>

                <!-- Job Grid -->
                <div class="grid lg:grid-cols-2 gap-6">

                    <?php if ($result->num_rows > 0): ?>
                        <?php while($job = $result->fetch_assoc()): 
                             $logo = !empty($job['company_logo']) ? str_replace("../", "", $job['company_logo']) : 'assets/images/jobs/default_company.png';
                             $is_expired = (strtotime($job['expires_at']) < time()) || ($job['status'] == 'Closed');
                             
                             // Salary Display Logic
                             $salary = "Competitive";
                             if ($job['salary_min'] > 0) {
                                 // Smart Shortener (e.g. 50k)
                                 $min = ($job['salary_min'] >= 1000) ? round($job['salary_min']/1000).'k' : $job['salary_min'];
                                 $max = ($job['salary_max'] >= 1000) ? round($job['salary_max']/1000).'k' : $job['salary_max'];
                                 
                                 // Symbol Map
                                 $curr_map = ['USD'=>'$', 'NGN'=>'₦', 'EUR'=>'€', 'GBP'=>'£'];
                                 $sym = $curr_map[$job['salary_currency']] ?? $job['salary_currency'];
                                 
                                 $salary = "$sym$min - $sym$max";
                             }
                        ?>
                        
                        <!-- Single Job Card -->
                        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-5 hover:shadow-md transition relative group">
                            
                            <!-- Remove Button (Top Right) -->
                            <button onclick="removeJob(<?php echo $job['id']; ?>, this)" class="absolute top-4 right-4 text-gray-400 hover:text-red-500 transition p-2 rounded-full hover:bg-red-50">
                                <ion-icon name="trash-outline" class="text-xl"></ion-icon>
                            </button>

                            <div class="flex items-start gap-4">
                                <img src="<?php echo htmlspecialchars($logo); ?>" class="w-14 h-14 rounded-lg object-contain border p-1">
                                
                                <div class="flex-1 min-w-0 pr-8">
                                    <h4 class="font-bold text-gray-900 text-lg leading-tight mb-1">
                                        <a href="job-details.php?slug=<?php echo $job['slug']; ?>" class="hover:text-blue-600 transition">
                                            <?php echo htmlspecialchars($job['title']); ?>
                                        </a>
                                    </h4>
                                    <p class="text-sm text-gray-500 font-medium mb-3"><?php echo htmlspecialchars($job['company_name']); ?></p>
                                    
                                    <div class="flex flex-wrap gap-3 text-xs font-semibold text-gray-500">
                                        <span class="flex items-center"><ion-icon name="location-outline" class="mr-1"></ion-icon> <?php echo $job['location_type']; ?></span>
                                        <span class="flex items-center"><ion-icon name="wallet-outline" class="mr-1"></ion-icon> <?php echo $salary; ?></span>
                                        <span class="flex items-center"><ion-icon name="time-outline" class="mr-1"></ion-icon> <?php echo $job['job_type']; ?></span>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-5 pt-4 border-t border-gray-100 flex justify-between items-center">
                                <?php if($is_expired): ?>
                                    <span class="text-xs font-bold text-red-500 bg-red-50 px-2 py-1 rounded">CLOSED</span>
                                <?php else: ?>
                                    <span class="text-xs text-green-600 font-medium">Actively Hiring</span>
                                <?php endif; ?>
                                
                                <a href="job-details.php?slug=<?php echo $job['slug']; ?>" class="text-blue-600 font-bold text-sm hover:underline">View Details</a>
                            </div>
                        </div>
                        <!-- End Card -->

                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-2 text-center py-20 bg-white rounded-md border border-dashed border-gray-300">
                            <div class="mb-4 text-5xl text-gray-200"><ion-icon name="briefcase-outline"></ion-icon></div>
                            <h3 class="text-xl font-semibold text-gray-600">No saved jobs</h3>
                            <p class="text-gray-500 mb-6">Jobs you bookmark will appear here.</p>
                            <a href="career.php" class="bg-blue-600 text-white px-6 py-2.5 rounded-md font-medium hover:bg-blue-700 transition">Find Jobs</a>
                        </div>
                    <?php endif; ?>

                </div>
                
            </div>
           
            <!-- Footer -->
            <?php include 'includes/footer_content.php'; ?>

        </div>
 
        <!-- Sidebar -->
        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- Scripts -->
    <?php include 'includes/footer.php'; ?>

    <script>
        function removeJob(jobId, btn) {
            if(!confirm('Remove this job from your saved list?')) return;

            let formData = new FormData();
            formData.append('action', 'toggle_job_save');
            formData.append('job_id', jobId);

            fetch('includes/ajax_actions.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if(data.status === 'success' && !data.saved) {
                    // Remove card visually
                    const card = btn.closest('.bg-white');
                    card.style.opacity = '0';
                    setTimeout(() => card.remove(), 300);
                    UIkit.notification({message: 'Job removed.', status: 'danger', pos: 'top-right'});
                }
            });
        }
    </script>
 
</body>
</html>