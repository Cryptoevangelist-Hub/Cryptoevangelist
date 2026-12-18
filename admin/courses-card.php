<?php
session_start();
require_once '../db.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// Fetch All Courses for the list/card view
$sql = "SELECT * FROM courses ORDER BY created_at DESC";
$result = $conn->query($sql);

// Fetch Counts for Summary Cards
$total_courses_count = $conn->query("SELECT COUNT(*) as total FROM courses")->fetch_assoc()['total'];
$active_courses_count = $conn->query("SELECT COUNT(*) as total FROM courses WHERE status = 'Active'")->fetch_assoc()['total'];
$pending_courses_count = $conn->query("SELECT COUNT(*) as total FROM courses WHERE status = 'Pending'")->fetch_assoc()['total'];
$draft_courses_count = $conn->query("SELECT COUNT(*) as total FROM courses WHERE status = 'Draft'")->fetch_assoc()['total'];
$disabled_courses_count = $conn->query("SELECT COUNT(*) as total FROM courses WHERE status = 'Disabled'")->fetch_assoc()['total'];
?>
<!DOCTYPE html>
<html lang="en">

<head> 

    <!-- Basic Page Needs
    ================================================== -->
    <title>Courseplus Template</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Courseplus is - Professional A unique and beautiful collection of UI elements">

    <!-- Favicon -->
    <link href="../assets/images/favicon.png" rel="icon" type="image/png">

    <!-- icons
    ================================================== -->
    <link rel="stylesheet" href="../assets/css/icons.css">

    <!-- CSS
    ================================================== -->
    <link rel="stylesheet" href="../assets/css/uikit.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <!-- Night Mode Custom CSS -->
    <style>
        /* Base Backgrounds and Text */
        html.night-mode body, 
        html.night-mode .bg-white, 
        html.night-mode .main_content {
            background-color: #1f2937 !important; /* Dark Blue-Grey */
            color: #f3f4f6 !important; /* Light Text */
        }

        /* Form Inputs (Text, Select, Textarea) */
        html.night-mode input, 
        html.night-mode select, 
        html.night-mode textarea {
            background-color: #111827 !important; /* Very Dark Blue */
            color: #ffffff !important;
            border-color: #374151 !important; /* Dark Grey Border */
        }

        /* Cards and Containers */
        html.night-mode .shadow, 
        html.night-mode .rounded-md {
            box-shadow: none !important;
            border: 1px solid #374151 !important; /* Add border to replace shadow in dark mode */
        }

        /* Section Backgrounds (like SEO box) */
        html.night-mode .bg-gray-50, 
        html.night-mode .hover\:bg-gray-50:hover {
            background-color: #111827 !important;
            border-color: #374151 !important;
        }

        /* Text Colors */
        html.night-mode .text-gray-500, 
        html.night-mode .text-gray-600, 
        html.night-mode label {
            color: #9ca3af !important; /* Light Grey for labels */
        }
        
        /* Heading Colors */
        html.night-mode h3, 
        html.night-mode h4 {
            color: #ffffff !important;
        }
    </style>

</head>

<body>

    <div id="wrapper" class="is-verticle admin-panel">

        <!-- 1. Header Include -->
        <?php include 'includes/header.php'; ?>

        <!-- Main Contents -->
        <div class="main_content">
 
            <div class="container">

                <!--  breadcrumb -->
                <div class="breadcrumb-area justify-between py-0 sm:flex mb-8">
                    <div> 
                        <h3 class="md:text-2xl text-lg font-semibold mb-2"> Courses </h3>
                        <div class="breadcrumb">
                            <ul class="m-0">
                                <li><a href="dashboard.php">Dashboard</a></li> 
                                <li class="active"><a href="#">Courses List</a></li>
                            </ul> 
                        </div>
                    </div>
                    <div class="self-center">
                        <a href="create-new-course.php" class="bg-blue-600 text-white px-4 py-2 rounded-md font-semibold hover:text-white"> 
                            Add New Course 
                        </a>
                    </div>
                </div>

                <!-- Dynamic Summary Cards -->
                <div class="grid md:grid-cols-4 grid-cols-2 gap-5 mb-8" uk-scrollspy="target: > div; cls: uk-animation-scale-up; delay: 50">
                    <div class="bg-white flex p-4 rounded-md shadow sm:p-5 border-t-4 border-green-500">
                        <div class="flex-1 min-w-0">
                            <div class="text-sm"> Active Courses </div>
                            <div class="font-semibold md:text-2xl text-xl mt-3"> <?php echo $active_courses_count; ?> </div> 
                        </div>
                        <ion-icon name="checkmark-circle" class="text-3xl text-green-500"></ion-icon>
                    </div>
                    <div class="bg-white flex p-4 rounded-md shadow sm:p-5 border-t-4 border-yellow-500">
                        <div class="flex-1 min-w-0">
                            <div class="text-sm"> Pending Courses </div>
                            <div class="font-semibold md:text-2xl text-xl mt-3"> <?php echo $pending_courses_count; ?> </div> 
                        </div>
                        <ion-icon name="bookmark" class="text-3xl text-yellow-500"></ion-icon>
                    </div>
                    <div class="bg-white flex p-4 rounded-md shadow sm:p-5 border-t-4 border-blue-500">
                        <div class="flex-1 min-w-0">
                            <div class="text-sm"> Draft Courses </div>
                            <div class="font-semibold md:text-2xl text-xl mt-3"> <?php echo $draft_courses_count; ?> </div> 
                        </div>
                        <ion-icon name="save" class="text-3xl text-blue-500"></ion-icon>
                    </div>
                    <div class="bg-white flex p-4 rounded-md shadow sm:p-5 border-t-4 border-red-500">
                        <div class="flex-1 min-w-0">
                            <div class="text-sm"> Disabled Courses </div>
                            <div class="font-semibold md:text-2xl text-xl mt-3"> <?php echo $disabled_courses_count; ?> </div> 
                        </div>
                        <ion-icon name="stop" class="text-3xl text-red-500"></ion-icon>
                    </div>
                </div>
                
                <!-- Toggle Header -->
                <div class="flex items-center space-x-3 mb-6">
                    <h1 class="font-medium text-xl flex-1"> Manage Courses</h1> 
                    <div class="bg-gray-100 border inline-flex p-0.5 rounded-md text-lg self-center">
                        <a href="courses-card.php" class="py-1.5 px-2.5 rounded-md bg-white shadow" data-tippy-placement="top" title="Card View"> 
                            <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg"><path fill-rule="evenodd" d="M3 5a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 10a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 15a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1z" clip-rule="evenodd"></path></svg> 
                        </a>
                        <a href="courses.php" class="py-1.5 px-2.5 rounded-md" data-tippy-placement="top" title="List View"> 
                            <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg"><path d="M5 3a2 2 0 00-2 2v2a2 2 0 002 2h2a2 2 0 002-2V5a2 2 0 00-2-2H5zM5 11a2 2 0 00-2 2v2a2 2 0 002 2h2a2 2 0 002-2v-2a2 2 0 00-2-2H5zM11 5a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V5zM11 13a2 2 0 012-2h2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"></path></svg>
                        </a>
                    </div>
                </div>

                <!-- Grid Container (Real Data Loop) -->
                <div class="grid lg:grid-cols-3 md:grid-cols-2 gap-5">

                    <?php if ($result->num_rows > 0): ?>
                        <?php while($row = $result->fetch_assoc()): 
                            // Fetch enrollment count for EACH course
                            $enrol_stmt = $conn->prepare("SELECT COUNT(*) as total FROM enrollments WHERE course_id = ?");
                            $enrol_stmt->bind_param("i", $row['id']);
                            $enrol_stmt->execute();
                            $total_enrolled = $enrol_stmt->get_result()->fetch_assoc()['total'];
                        ?>
                            
                            <!-- Card Item -->
                            <div class="bg-white shadow-sm rounded-lg uk-transition-toggle">
                                
                                <!-- Card Image & Overlay -->
                                <div class="w-full h-40 overflow-hidden rounded-t-lg relative">
                                    <?php 
                                        $img = !empty($row['thumbnail']) ? "../" . $row['thumbnail'] : "../assets/images/courses/img-1.jpg"; 
                                    ?>
                                    <img src="<?php echo $img; ?>" class="w-full h-full absolute inset-0 object-cover" alt="">
                                    
                                    <!-- Overlay Menu -->
                                    <div class="absolute top-2 right-2">
                                        <a href="#" class="bg-white/60 p-1 rounded-full text-black hover:bg-white"> 
                                            <ion-icon name="ellipsis-horizontal" class="text-xl"></ion-icon>
                                        </a>
                                        <div class="bg-white w-56 shadow-md mx-auto p-2 mt-12 rounded-md text-gray-500 hidden border border-gray-100 uk-drop" uk-drop="mode: click;pos: bottom-right;animation: uk-animation-slide-bottom-small; offset:5">
                                            <ul class="space-y-1">
                                                <li> 
                                                    <a href="add-lesson.php?course_id=<?php echo $row['id']; ?>" class="flex items-center px-3 py-2 hover:bg-gray-100 hover:text-blue-600 rounded-md">
                                                       <ion-icon name="add-circle-outline" class="pr-2 text-lg"></ion-icon> Add Lessons
                                                    </a> 
                                                </li>
                                                <li> 
                                                    <a href="../course-details.php?id=<?php echo $row['id']; ?>" target="_blank" class="flex items-center px-3 py-2 hover:bg-gray-100 hover:text-gray-800 rounded-md">
                                                       <ion-icon name="eye-outline" class="pr-2 text-lg"></ion-icon> View Course
                                                    </a> 
                                                </li>
                                                <li> 
                                                    <a href="edit-course.php?id=<?php echo $row['id']; ?>" class="flex items-center px-3 py-2 hover:bg-gray-100 hover:text-gray-800 rounded-md">
                                                      <ion-icon name="create-outline" class="pr-2 text-xl"></ion-icon>  Edit
                                                    </a> 
                                                </li>
                                                <li><hr class="-mx-2 my-2"></li>
                                                <li> 
                                                    <a href="delete-course.php?id=<?php echo $row['id']; ?>" class="flex items-center px-3 py-2 text-red-500 hover:bg-red-50 hover:text-red-500 rounded-md" onclick="return confirm('Are you sure you want to delete this course?');">
                                                      <ion-icon name="trash-outline" class="pr-2 text-xl"></ion-icon>  Delete
                                                    </a> 
                                                </li>
                                            </ul>
                                        </div>
                                    </div>
                                </div>

                                <!-- Card Content -->
                                <div class="p-4">
                                    <h2 class="font-semibold line-clamp-2 text-lg mb-2"> 
                                        <?php echo htmlspecialchars($row['title']); ?> 
                                    </h2>
                                    
                                    <div class="flex space-x-2 items-center text-sm pt-1">
                                        <div class="text-blue-500 bg-blue-50 px-2 py-1 rounded"> <?php echo htmlspecialchars($row['category']); ?> </div>
                                        <div class="text-gray-500"> <?php echo htmlspecialchars($row['level']); ?> </div>
                                    </div>

                                    <div class="flex justify-between items-center pt-3 border-t mt-3">
                                        <div class="font-bold text-lg"> $<?php echo htmlspecialchars($row['price']); ?> </div>
                                        <div class="text-xs text-gray-400"> 
                                            Enrolled: <?php echo $total_enrolled; ?>
                                        </div>
                                    </div>
                                </div>

                            </div> 
                            <!-- End Card Item -->

                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="col-span-3 text-center p-10 text-gray-500">No courses found.</div>
                    <?php endif; ?>

                </div>

            </div>
        </div>

            
           
            <!-- 2. Footer Content Include -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

        <!-- 3. Sidebar Include -->
        <?php include 'includes/sidebar.php'; ?>
        
    </div>

    <!-- 4. Footer Scripts Include -->
    <?php include 'includes/footer.php'; ?>
 
</body>

</html>
