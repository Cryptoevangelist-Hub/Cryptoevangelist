<?php
// admin/includes/sidebar.php

// 1. Determine Role & Active Page
$current_page = basename($_SERVER['PHP_SELF']);
$user_role = $_SESSION['role'] ?? 'Student';
$is_admin = ($user_role === 'Admin');

// Monetization subpages array for parent menu active state
$monetization_pages = ['orders.php', 'payment-settings.php', 'coupons.php', 'customers.php', 'revenue-analytics.php'];
?>

<div class="sidebar">
    <div class="sidebar_inner" data-simplebar>
        
        <ul>
            <!-- 1. DASHBOARD -->
            <li class="<?php echo ($current_page == 'dashboard.php') ? 'active' : ''; ?>">
                <a href="dashboard.php">
                    <ion-icon name="home-outline" class="side-icon"></ion-icon>
                    <span> Dashboard </span>
                </a>
            </li>

            <!-- 2. ANALYTICS (Admin Only) -->
            <?php if($is_admin): ?>
            <li class="<?php echo ($current_page == 'analytics.php') ? 'active' : ''; ?>">
                <a href="analytics.php">
                    <ion-icon name="stats-chart-outline" class="side-icon"></ion-icon>
                    <span> Platform Analytics </span>
                </a>
            </li>
            <?php endif; ?>

            <!-- 3. LEARNING PATHS (Admin Only) -->
            <?php if($is_admin): ?>
            <li class="<?php echo in_array($current_page, ['manage-paths.php', 'edit-path.php', 'manage-recommendations.php', 'onboarding-manager.php']) ? 'active-submenu' : ''; ?>">
                <a href="#">
                    <ion-icon name="map-outline" class="side-icon"></ion-icon>
                    <span> Learning Paths</span>
                </a>
                <ul>
                    <li class="<?php echo ($current_page == 'manage-paths.php') ? 'active' : ''; ?>">
                        <a href="manage-paths.php"> All Roadmaps </a>
                    </li> 
                    <li class="<?php echo ($current_page == 'edit-path.php' && !isset($_GET['id'])) ? 'active' : ''; ?>">
                        <a href="edit-path.php"> Create New Path </a>
                    </li> 
                    <li class="<?php echo ($current_page == 'manage-recommendations.php') ? 'active' : ''; ?>">
                        <a href="manage-recommendations.php"> Recommendation Rules </a>
                    </li> 
                    <li class="<?php echo ($current_page == 'onboarding-manager.php') ? 'active' : ''; ?>">
                        <a href="onboarding-manager.php"> Onboarding Manager </a>
                    </li> 
                </ul>
            </li>
            <?php endif; ?>

            <!-- 4. COURSES (Everyone) -->
            <li class="<?php echo in_array($current_page, ['courses.php', 'create-new-course.php', 'edit-course.php', 'add-lesson.php']) ? 'active-submenu' : ''; ?>">
                <a href="#">
                    <ion-icon name="play-circle-outline" class="side-icon"></ion-icon>
                    <span> Courses</span>
                </a>
                <ul>
                    <li class="<?php echo ($current_page == 'courses.php') ? 'active' : ''; ?>">
                        <a href="courses.php"> Manage Courses</a>
                    </li> 
                    <li class="<?php echo ($current_page == 'create-new-course.php') ? 'active' : ''; ?>">
                        <a href="create-new-course.php"> Add New Course </a>
                    </li> 
                </ul>
            </li>

            <!-- 5. LIFECYCLE HUB / CRM (Admin Only) -->
            <?php if($is_admin): ?>
            <li class="<?php echo in_array($current_page, ['communications-hub.php', 'manage-audiences.php', 'manage-campaigns.php', 'email-campaigns.php', 'manage-workflows.php', 'email-templates.php']) ? 'active-submenu' : ''; ?>">
                <a href="#">
                    <ion-icon name="mail-unread-outline" class="side-icon"></ion-icon>
                    <span> Lifecycle CRM </span>
                </a>
                <ul>
                    <li class="<?php echo ($current_page == 'communications-hub.php') ? 'active' : ''; ?>">
                        <a href="communications-hub.php"> Comm. Dashboard </a>
                    </li>
                    <li class="<?php echo ($current_page == 'manage-audiences.php') ? 'active' : ''; ?>">
                        <a href="manage-audiences.php"> Saved Audiences </a>
                    </li>
                    <li class="<?php echo ($current_page == 'manage-campaigns.php') ? 'active' : ''; ?>">
                        <a href="manage-campaigns.php"> Send Campaigns </a>
                    </li>
                    <li class="<?php echo ($current_page == 'email-campaigns.php') ? 'active' : ''; ?>">
                        <a href="email-campaigns.php"> Segment & Export </a>
                    </li>
                    <li class="<?php echo ($current_page == 'manage-workflows.php') ? 'active' : ''; ?>">
                        <a href="manage-workflows.php"> Automations </a>
                    </li>
                    <li class="<?php echo ($current_page == 'email-templates.php') ? 'active' : ''; ?>">
                        <a href="email-templates.php"> Message Templates </a>
                    </li>
                </ul>
            </li>
            <?php endif; ?>
            
            <!-- 6. MONETIZATION & COMMERCE HUB (Admin Only - Replaces Raw Orders) -->
            <?php if($is_admin): ?>
            <li class="<?php echo in_array($current_page, $monetization_pages) ? 'active-submenu' : ''; ?>">
                <a href="#">
                    <ion-icon name="wallet-outline" class="side-icon"></ion-icon>
                    <span> Monetization </span>
                </a>
                <ul>
                    <li class="<?php echo ($current_page == 'orders.php') ? 'active' : ''; ?>">
                        <a href="orders.php"> Orders Book </a>
                    </li>
                    <li class="<?php echo ($current_page == 'payment-settings.php') ? 'active' : ''; ?>">
                        <a href="payment-settings.php"> Payment Settings </a>
                    </li>
                    <li class="<?php echo ($current_page == 'coupons.php') ? 'active' : ''; ?>">
                        <a href="coupons.php"> Coupons </a>
                    </li>
                    <li class="<?php echo ($current_page == 'customers.php') ? 'active' : ''; ?>">
                        <a href="customers.php"> Customers </a>
                    </li>
                    <li class="<?php echo ($current_page == 'revenue-analytics.php') ? 'active' : ''; ?>">
                        <a href="revenue-analytics.php"> Revenue Analytics </a>
                    </li>
                </ul>
            </li>
            <?php endif; ?>

            <!-- 7. JOB BOARD -->
            <li class="<?php echo in_array($current_page, ['jobs.php', 'add-job.php', 'edit-job.php']) ? 'active' : ''; ?>">
                <a href="jobs.php">
                    <ion-icon name="briefcase-outline" class="side-icon"></ion-icon>
                    <span> Job Board </span>
                </a>
            </li>

            <!-- 8. EVENTS -->
            <li class="<?php echo ($current_page == 'events.php' || $current_page == 'add-event.php') ? 'active' : ''; ?>">
                <a href="events.php">
                    <ion-icon name="calendar-outline" class="side-icon"></ion-icon>
                    <span> Manage Events </span>
                </a>
            </li>

            <!-- 9. USERS / STUDENTS -->
            <li class="<?php echo ($current_page == 'students.php') ? 'active' : ''; ?>">
                <a href="students.php">
                    <ion-icon name="people-outline" class="side-icon"></ion-icon>
                    <span> Users & Students </span>
                </a>
            </li>

            <!-- TESTIMONIALS -->
            <?php if($is_admin): ?>
            <li class="<?php echo ($current_page == 'testimonials.php') ? 'active' : ''; ?>">
                <a href="testimonials.php">
                    <ion-icon name="chatbubbles-outline" class="side-icon"></ion-icon>
                    <span> Testimonials </span>
                </a>
            </li>
            <?php endif; ?>

            <!-- 10. INSTRUCTORS (Admin Only) -->
            <?php if($is_admin): ?>
            <li class="<?php echo ($current_page == 'instructors.php') ? 'active' : ''; ?>">
                <a href="instructors.php">
                    <ion-icon name="people-circle-outline" class="side-icon"></ion-icon>
                    <span> Manage Instructors </span>
                </a>
            </li>
            <?php endif; ?>

            <!-- 11. LIBRARY / BOOKS -->
            <li class="<?php echo ($current_page == 'books.php') ? 'active' : ''; ?>">
                <a href="books.php">
                    <ion-icon name="book-outline" class="side-icon"></ion-icon>
                    <span> Library Resources </span>
                </a>
            </li>

            <!-- 12. MESSAGES -->
            <li class="<?php echo ($current_page == 'messages.php') ? 'active' : ''; ?>">
                <a href="messages.php">
                    <ion-icon name="chatbox-ellipses-outline" class="side-icon"></ion-icon>
                    <span> Messages </span>
                </a>
            </li>

            <!-- 13. SYSTEM ADMINISTRATION (Admin Only) -->
            <?php if($is_admin): ?>
            <li class="side-list-title text-gray-400 mt-5 mb-2 px-4 text-[10px] font-black uppercase tracking-widest">System Admin</li>
            
            <li class="<?php echo ($current_page == 'categories.php') ? 'active' : ''; ?>">
                <a href="categories.php">
                    <ion-icon name="albums-outline" class="side-icon"></ion-icon>
                    <span> Categories </span>
                </a>
            </li>
            <li class="<?php echo ($current_page == 'articles.php') ? 'active' : ''; ?>">
                <a href="articles.php">
                    <ion-icon name="newspaper-outline" class="side-icon"></ion-icon>
                    <span> News & Blog </span>
                </a>
            </li>
            <li class="<?php echo ($current_page == 'badges.php') ? 'active' : ''; ?>">
                <a href="badges.php">
                    <ion-icon name="trophy-outline" class="side-icon"></ion-icon>
                    <span> Gamification </span>
                </a>
            </li>
            <li class="<?php echo ($current_page == 'setting.php') ? 'active-submenu' : ''; ?>">
                <a href="setting.php">
                    <ion-icon name="settings-outline" class="side-icon"></ion-icon>
                    <span> System Settings</span>
                </a>
                <ul>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="setting.php#0" class="py-1.5 text-xs"> Website Identity </a>
                    </li>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="setting.php#10" class="py-1.5 text-xs"> Partner Logos </a>
                    </li>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="setting.php#5" class="py-1.5 text-xs"> Welcome & Templates </a>
                    </li>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="setting.php#4" class="py-1.5 text-xs"> Email & SMTP </a>
                    </li>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="payment-settings.php" class="py-1.5 text-xs text-blue-500 font-bold"> Payment Gateway </a>
                    </li>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="setting.php#6" class="py-1.5 text-xs"> Firebase & Push </a>
                    </li>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="setting.php#8" class="py-1.5 text-xs"> PWA & Mobile </a>
                    </li>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="setting.php#2" class="py-1.5 text-xs"> News Automation </a>
                    </li>
                    <li class="border-l border-gray-100 ml-4">
                        <a href="setting.php#3" class="py-1.5 text-xs"> Social Auth </a>
                    </li>
                </ul>
            </li>
            <?php endif; ?>
            
            <!-- 14. PUBLIC TOOLS -->
            <li class="side-list-title text-gray-400 mt-5 mb-2 px-4 text-[10px] font-black uppercase tracking-widest">Tools</li>
            <li class="<?php echo ($current_page == 'verify-certificates.php') ? 'active' : ''; ?>">
                <a href="verify-certificates.php">
                    <ion-icon name="shield-checkmark-outline" class="side-icon"></ion-icon>
                    <span> Verify Certs </span>
                </a>
            </li>
            <li>
                <a href="../forum.php" target="_blank">
                    <ion-icon name="chatbubbles-outline" class="side-icon"></ion-icon>
                    <span> Community Forum </span>
                </a>
            </li>

            <!-- 15. PERSONAL -->
            <li class="mt-5 <?php echo ($current_page == 'personal-profile.php') ? 'active' : ''; ?>">
                <a href="personal-profile.php">
                    <ion-icon name="person-outline" class="side-icon"></ion-icon>
                    <span> My Account </span>
                </a>
            </li>

        </ul>

        <ul class="side_links mt-10">
            <li>
                <a href="../logout.php">
                    <ion-icon name="log-out-outline" class="side-icon"></ion-icon>
                    <span> Logout </span>
                </a>
            </li>
        </ul>

    </div>

    <div class="side_overly" uk-toggle="target: #wrapper ; cls: is-collapse is-active"></div>

    <!-- Night Mode Fix for Sidebar -->
    <style>
        /* 1. Main Sidebar Background */
        html.night-mode .sidebar {
            background-color: #1f2937 !important;
            border-right: 1px solid #374151 !important;
        }

        /* 2. Text Color for Links */
        html.night-mode .sidebar ul li a {
            color: #9ca3af !important;
        }

        /* 3. Hover State */
        html.night-mode .sidebar ul li a:hover,
        html.night-mode .sidebar ul li.active a,
        html.night-mode .sidebar ul li.active-submenu > a {
            background-color: #374151 !important;
            color: #ffffff !important;
        }

        /* 4. Icons */
        html.night-mode .sidebar ion-icon {
            color: #d1d5db !important;
        }
        
        /* 5. Submenu specific */
        html.night-mode .sidebar ul li ul li a {
            color: #9ca3af !important;
        }
        html.night-mode .sidebar ul li ul li a:hover,
        html.night-mode .sidebar ul li ul li.active a {
            color: #60a5fa !important;
            background-color: transparent !important;
        }
    </style>
</div>