<?php
session_start();
require_once 'db.php';

// --- SMART GATEKEEPER LOGIC ---
if (isset($_SESSION['user_id'])) {
    $uid = $_SESSION['user_id'];

    // 1. Fetch Role from Database to ensure accuracy
    $stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $user_data = $result->fetch_assoc();
        $role = $user_data['role'];

        // 2. Redirect based on Role
        if ($role === 'Admin' || $role === 'Instructor') {
            // Send Admins/Instructors to their panel
            header("Location: admin/index.php"); 
            exit;
        } else {
            // Send Students to their dashboard
            header("Location: student-dashboard.php");
            exit;
        }
    }
}

// 2. Fetch System Settings (For Guests)
$settings = [];
$set_res = $conn->query("SELECT * FROM system_settings");
while ($row = $set_res->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

// 3. Dynamic Hero Images
$hero_img_1 = !empty($settings['home_image_1']) ? str_replace("../", "", $settings['home_image_1']) : 'assets/images/avatars/avatar-1.jpg';
$hero_img_2 = !empty($settings['home_image_2']) ? str_replace("../", "", $settings['home_image_2']) : 'assets/images/avatars/avatar-2.jpg';
$hero_img_3 = !empty($settings['home_image_3']) ? str_replace("../", "", $settings['home_image_3']) : 'assets/images/avatars/avatar-3.jpg';

// 4. Fetch Partners
$partners = [];
for($i=1; $i<=8; $i++) {
    $key = "partner_logo_" . $i;
    if (!empty($settings[$key])) {
        $partners[] = str_replace("../", "", $settings[$key]);
    }
}

// 5. Fetch Testimonials (Featured first, then by date, adhering to the limit)
$testimonial_limit = !empty($settings['testimonial_limit']) ? (int)$settings['testimonial_limit'] : 8;
$testimonials = [];
$t_res = $conn->query("SELECT * FROM testimonials ORDER BY is_featured DESC, date_posted DESC, created_at DESC LIMIT $testimonial_limit");
if ($t_res && $t_res->num_rows > 0) {
    while ($row = $t_res->fetch_assoc()) {
        $testimonials[] = $row;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head> 
    <title>Crypto Evangelist Hub - Future Skills Education</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Free Future-Skills Education for the Digital Economy. Learn Web3, Data, and Cybersecurity.">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Custom Styling to match Brand */
        .hero-section {
            background-color: #fff9f5;
            padding-top: 5rem;
            padding-bottom: 5rem;
            overflow: hidden;
        }
        .hero-title {
            font-family: 'Inter', sans-serif;
            font-size: 3.5rem;
            line-height: 1.1;
            font-weight: 800;
            color: #1f2937;
        }
        .highlight-text { color: #d97706; }
        
        /* Floating Images (Admin Controlled) */
        .hero-images-wrapper { position: relative; height: 500px; width: 100%; }
        .hero-bubble {
            position: absolute; border-radius: 50%; object-fit: cover;
            border: 4px solid white; box-shadow: 0 10px 25px rgba(0,0,0,0.1);
            transition: transform 0.3s ease;
        }
        .hero-bubble:hover { transform: scale(1.05); }
        .img-1 { top: 0; right: 10%; width: 180px; height: 180px; z-index: 2; }
        .img-2 { top: 35%; left: 5%; width: 160px; height: 160px; z-index: 1; }
        .img-3 { bottom: 0; right: 20%; width: 220px; height: 220px; z-index: 3; }

        /* Track Cards */
        .track-card {
            transition: all 0.3s ease; border: 1px solid #f3f4f6;
        }
        .track-card:hover {
            transform: translateY(-5px); box-shadow: 0 10px 30px rgba(0,0,0,0.08); border-color: #dbeafe;
        }

        /* =======================================================
           MASTER NIGHT MODE OVERRIDES FOR HOMEPAGE (INDEX.PHP)
           ======================================================= */
        
        /* 1. Base Backgrounds (Fixes the white gaps between sections & FAQ) */
        html.night-mode body, 
        html.night-mode #wrapper,
        html.night-mode .hero-section { 
            background-color: #0f172a !important; /* Deep dark slate */
        }
        html.night-mode .bg-white { background-color: #1e293b !important; }
        html.night-mode .bg-gray-50, 
        html.night-mode .bg-gray-100 { background-color: #0f172a !important; }
        
        /* 2. Text Colors (Fixes invisible text, headings, and FAQ text) */
        html.night-mode .text-gray-900, 
        html.night-mode .text-gray-800,
        html.night-mode .hero-title,
        html.night-mode h1, html.night-mode h2, html.night-mode h3, html.night-mode h4 { 
            color: #f8fafc !important; /* Crisp White */
        }
        html.night-mode .text-gray-700 { color: #e2e8f0 !important; }
        html.night-mode .text-gray-600, 
        html.night-mode .text-gray-500 { color: #94a3b8 !important; }

        /* 3. Borders */
        html.night-mode .border-gray-50,
        html.night-mode .border-gray-100,
        html.night-mode .border-gray-200,
        html.night-mode .track-card { 
            border-color: #334155 !important; 
        }

        /* 4. Fix Hero Glass Badge (The "Beginner-Friendly" popup) */
        html.night-mode .glass-badge { 
            background: rgba(30, 41, 59, 0.85) !important; 
            border-color: #334155 !important; 
            box-shadow: 0 10px 25px rgba(0,0,0,0.5) !important;
        }
        html.night-mode .glass-badge .bg-blue-100 {
            background-color: rgba(37, 99, 235, 0.2) !important;
            color: #60a5fa !important;
        }

        /* 5. Colored Icons & Badges (Matches brand colors to dark mode) */
        html.night-mode .bg-blue-50 { background-color: rgba(37, 99, 235, 0.15) !important; border-color: #1e3a8a !important; }
        html.night-mode .bg-green-50 { background-color: rgba(34, 197, 94, 0.15) !important; }
        html.night-mode .bg-purple-50 { background-color: rgba(168, 85, 247, 0.15) !important; }
        html.night-mode .bg-orange-50 { background-color: rgba(249, 115, 22, 0.15) !important; }
        html.night-mode .bg-yellow-50 { background-color: rgba(234, 179, 8, 0.15) !important; }
        
        html.night-mode .bg-blue-100 { background-color: rgba(37, 99, 235, 0.25) !important; }
        
        /* Colored Text inside Badges */
        html.night-mode .text-blue-600 { color: #60a5fa !important; }
        html.night-mode .text-blue-700 { color: #93c5fd !important; }
        html.night-mode .text-green-600 { color: #4ade80 !important; }
        html.night-mode .text-purple-600 { color: #c084fc !important; }
        html.night-mode .text-orange-600 { color: #fb923c !important; }
        html.night-mode .text-yellow-600, html.night-mode .text-yellow-800 { color: #facc15 !important; }

        /* 6. FAQ Accordion specific fixes */
        html.night-mode .uk-accordion-title span { color: #f8fafc !important; }
        html.night-mode .uk-accordion-content p { color: #cbd5e1 !important; }
        
        /* 7. Hero Image Bubbles */
        html.night-mode .hero-bubble { 
            border-color: #1e293b !important; 
            box-shadow: 0 20px 40px -10px rgba(0,0,0,0.7) !important; 
        }
    </style>
    <script>
        if (localStorage.getItem('gmtNightMode')) { document.documentElement.className += ' night-mode'; }
    </script>
</head>

<body>

<div id="wrapper" class="horizontal">

        <!-- Header -->
        <?php include 'includes/header.php'; ?>
            
            <!-- 1. HERO SECTION (Final Content & Design) -->
            <style>
                .hero-section {
                    /* Premium Soft Gradient Background */
                    background: radial-gradient(70% 80% at 50% 10%, #f0fdf4 0%, #fff 40%, #eff6ff 100%);
                    padding-top: 4rem;
                    padding-bottom: 6rem;
                    overflow: hidden;
                    position: relative;
                }
                
                /* Modern Typography */
                .hero-title {
                    font-family: 'Inter', sans-serif;
                    letter-spacing: -0.03em;
                    line-height: 1.1;
                    color: #111827;
                }
                
                .highlight-text {
                    /* Modern Gradient Text */
                    background: linear-gradient(135deg, #2563eb 0%, #059669 100%);
                    -webkit-background-clip: text;
                    -webkit-text-fill-color: transparent;
                }

                /* --- ANIMATED IMAGE LAYOUT --- */
                .hero-images-wrapper { 
                    position: relative; 
                    width: 100%; 
                    perspective: 1000px;
                }

                .hero-bubble {
                    position: absolute; 
                    border-radius: 50%; 
                    object-fit: cover;
                    border: 4px solid rgba(255, 255, 255, 0.9); 
                    box-shadow: 0 25px 50px -12px rgba(0,0,0,0.15);
                    transition: all 0.5s ease-out;
                    animation: float-hero 6s ease-in-out infinite;
                }
                
                /* Hover effect for bubbles */
                .hero-bubble:hover {
                    z-index: 10;
                    transform: scale(1.1) !important;
                    box-shadow: 0 30px 60px -10px rgba(37, 99, 235, 0.3);
                    border-color: #fff;
                }

                /* Mobile Layout (Compact & Clean) */
                @media (max-width: 1023px) {
                    .hero-section { padding-top: 3rem; padding-bottom: 3rem; }
                    .hero-images-wrapper { height: 300px; margin-top: 3rem; }
                    .img-1 { top: 0; right: 5%; width: 120px; height: 120px; z-index: 2; animation-delay: 0s; }
                    .img-2 { top: 35%; left: 5%; width: 90px; height: 90px; z-index: 1; animation-delay: 1.5s; }
                    .img-3 { bottom: 0; right: 25%; width: 140px; height: 140px; z-index: 3; animation-delay: 3s; }
                    .hero-title { font-size: 2.25rem; }
                }

                /* Desktop Layout (Spacious & Grand) */
                @media (min-width: 1024px) {
                    .hero-images-wrapper { height: 550px; }
                    .img-1 { top: 5%; right: 0%; width: 240px; height: 240px; z-index: 2; animation-delay: 0s; }
                    .img-2 { top: 35%; left: 0%; width: 180px; height: 180px; z-index: 1; animation-delay: 1.5s; }
                    .img-3 { bottom: 5%; right: 25%; width: 260px; height: 260px; z-index: 3; animation-delay: 3s; }
                    .hero-title { font-size: 3.75rem; }
                }

                @keyframes float-hero {
                    0% { transform: translateY(0px); }
                    50% { transform: translateY(-12px); }
                    100% { transform: translateY(0px); }
                }

                /* Glass Badge */
                .glass-badge {
                    position: absolute;
                    bottom: 20%;
                    left: 10%;
                    background: rgba(255, 255, 255, 0.8);
                    backdrop-filter: blur(12px);
                    border: 1px solid rgba(255, 255, 255, 0.6);
                    padding: 12px 20px;
                    border-radius: 16px;
                    box-shadow: 0 15px 35px rgba(0, 0, 0, 0.05);
                    z-index: 4;
                    display: flex;
                    align-items: center;
                    gap: 12px;
                    animation: float-hero 7s ease-in-out infinite reverse;
                }
                
                /* Night Mode Fixes */
                html.night-mode .hero-section { background: #0f172a !important; }
                html.night-mode .hero-title { color: #fff !important; }
                html.night-mode .text-gray-600 { color: #94a3b8 !important; }
                html.night-mode .text-gray-800 { color: #e2e8f0 !important; }
                html.night-mode .hero-bubble { border-color: #1e293b; box-shadow: 0 20px 40px -10px rgba(0,0,0,0.5); }
                html.night-mode .glass-badge { background: rgba(30, 41, 59, 0.8); border-color: #334155; color: white; }
                html.night-mode .bg-blue-50 { background-color: rgba(37, 99, 235, 0.2); color: #60a5fa; border: 1px solid #1e3a8a; }
            </style>

            <div class="hero-section">
    <div class="w-full max-w-[1800px] mx-auto px-4 lg:px-8 relative z-10">
        <div class="lg:flex items-center gap-16">
            
            <!-- Left: Text Content -->
            <div class="relative z-10 w-full lg:w-1/2">
                
                <!-- 🟦 Tag -->
                <div class="inline-flex items-center gap-2 bg-blue-50 text-blue-700 px-3 py-1.5 rounded-full text-xs font-bold mb-6 uppercase tracking-wider border border-blue-100 shadow-sm">
                    <span class="w-2 h-2 rounded-full bg-blue-600 animate-pulse"></span>
                    FREE WEB3 SKILLS TRAINING
                </div>
                
                <!-- 🧠 Headline -->
                <h1 class="hero-title font-extrabold mb-5">
                    Build Real Web3 Skills <br>
                    <span class="highlight-text">That Open Doors</span>
                </h1>
                
                <!-- 💡 Subheadline -->
                <h2 class="text-xl font-bold text-gray-800 mb-4 leading-snug">
                    Practical training in Web3, Data, Cybersecurity, and digital careers — designed for beginners and future professionals.
                </h2>
                
                <!-- 🧾 Body -->
                <p class="text-base text-gray-600 mb-8 leading-relaxed max-w-lg">
                    Crypto Evangelist Hub helps you go from zero to confident with structured learning paths, real-world skills, and clear direction.
                    No noise. No confusion. Just skills that actually move you forward.
                </p>
                
                <!-- 🔘 CTA SECTION -->
                <div class="flex flex-col sm:flex-row gap-4 mb-4">
                    <?php if (!isset($_SESSION['user_id'])): ?>
                        <!-- Primary: Start Learning for Free -->
                        <a href="register.php" class="bg-blue-600 text-white px-8 py-4 rounded-full font-bold hover:bg-blue-700 transition shadow-lg shadow-blue-200 transform hover:-translate-y-1 text-center">Start Learning for Free</a>
                    <?php else: ?>
                        <a href="student-dashboard.php" class="bg-blue-600 text-white px-8 py-4 rounded-full font-bold hover:bg-blue-700 transition shadow-lg shadow-blue-200 transform hover:-translate-y-1 text-center">Go to Dashboard</a>
                    <?php endif; ?>
                    
                    <!-- Secondary: Explore Web3 Learning Paths -->
                    <a href="courses.php" class="group bg-white border border-gray-200 text-gray-700 px-8 py-4 rounded-full font-bold hover:bg-gray-50 transition flex justify-center items-center gap-2 shadow-sm">
                        <ion-icon name="compass-outline" class="text-blue-500 text-xl group-hover:rotate-45 transition duration-300"></ion-icon> Explore Learning Paths
                    </a>
                </div>

                <!-- ⚡ Micro-guidance -->
                <div class="flex items-center gap-2 text-xs text-gray-400 ml-4 mb-8">
                    <span class="font-bold text-gray-500 uppercase tracking-tighter">Start with:</span>
                    <a href="courses.php?category=Web3+Basics" class="hover:text-blue-600 transition">Web3 Basics</a>
                    <span class="opacity-30">•</span>
                    <a href="courses.php?category=earn+in+Crypto" class="hover:text-blue-600 transition">Airdrops</a>
                    <span class="opacity-30">•</span>
                    <a href="courses.php?category=Web3+Careers" class="hover:text-blue-600 transition">Career Paths</a>
                </div>
                
                <!-- 🧠 Social Proof -->
                <div class="mt-8 flex items-center gap-4 text-sm text-gray-500">
                    <div class="flex -space-x-3">
                        <img class="w-9 h-9 rounded-full border-2 border-white shadow-sm" src="assets/images/avatars/avatar-1.jpg" alt="">
                        <img class="w-9 h-9 rounded-full border-2 border-white shadow-sm" src="assets/images/avatars/avatar-2.jpg" alt="">
                        <img class="w-9 h-9 rounded-full border-2 border-white shadow-sm" src="assets/images/avatars/avatar-3.jpg" alt="">
                        <div class="w-9 h-9 rounded-full border-2 border-white bg-gray-100 flex items-center justify-center text-xs font-bold text-gray-600 shadow-sm">+1k</div>
                    </div>
                    <p class="font-medium">Join <strong>1,000+ learners</strong> building real Web3 and digital skills</p>
                </div>
            </div>

            <!-- Right: Dynamic Images -->
            <div class="lg:w-1/2 relative">
                <div class="hero-images-wrapper">
                    <!-- 🏷 Trust Badge / Positioning -->
                    <div class="glass-badge hidden md:flex">
                        <div class="bg-blue-100 p-2.5 rounded-full text-blue-600 shadow-inner">
                            <ion-icon name="sparkles" class="text-xl"></ion-icon>
                        </div>
                        <div>
                            <div class="font-bold text-gray-800 text-sm">Beginner-Friendly</div>
                            <div class="text-[10px] text-gray-500 uppercase tracking-wide">No Experience Needed</div>
                        </div>
                    </div>

                    <img src="<?php echo htmlspecialchars($hero_img_1); ?>" class="hero-bubble img-1" alt="Crypto Learning">
                    <img src="<?php echo htmlspecialchars($hero_img_2); ?>" class="hero-bubble img-2" alt="Web3 Skills">
                    <img src="<?php echo htmlspecialchars($hero_img_3); ?>" class="hero-bubble img-3" alt="Blockchain">
                </div>
            </div>

        </div>
    </div>
</div>


                <!-- 2. WHO THIS IS FOR (OPTIMIZED FOR CONVERSION) -->
<div class="py-20 bg-white w-full max-w-[1440px] mx-auto px-6 lg:px-12">
    
    <!-- Section Header -->
    <div class="text-center mb-16 max-w-3xl mx-auto px-4">
        <h2 class="text-3xl md:text-4xl font-extrabold text-gray-900 mb-4 tracking-tight">
            Built for People Ready to Start and Grow in Web3
        </h2>
        <p class="text-lg text-gray-600 leading-relaxed">
            No experience needed. Just a clear path to real skills, opportunities, and growth.
        </p>
    </div>

    <!-- Segments Grid -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-8 px-2">
        
        <!-- 🎓 University Students -->
        <div class="p-8 rounded-2xl border border-gray-100 hover:border-blue-200 hover:bg-gray-50 transition duration-300 group">
            <div class="w-14 h-14 bg-blue-50 text-blue-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:scale-110 transition duration-300">
                <ion-icon name="school-outline"></ion-icon>
            </div>
            <h4 class="font-bold text-gray-900 text-xl mb-3">University Students</h4>
            <p class="text-gray-500 text-sm leading-relaxed">
                Start early and build real-world skills before graduation. Get ahead with practical Web3 and digital experience.
            </p>
        </div>

        <!-- 🚀 Beginners -->
        <div class="p-8 rounded-2xl border border-gray-100 hover:border-green-200 hover:bg-gray-50 transition duration-300 group">
            <div class="w-14 h-14 bg-green-50 text-green-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:scale-110 transition duration-300">
                <ion-icon name="rocket-outline"></ion-icon>
            </div>
            <h4 class="font-bold text-gray-900 text-xl mb-3">Beginners</h4>
            <p class="text-gray-500 text-sm leading-relaxed">
                Start from zero with clear, step-by-step learning. Understand Web3, avoid mistakes, and build confidence fast.
            </p>
        </div>

        <!-- 💼 Young Professionals -->
        <div class="p-8 rounded-2xl border border-gray-100 hover:border-purple-200 hover:bg-gray-50 transition duration-300 group">
            <div class="w-14 h-14 bg-purple-50 text-purple-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:scale-110 transition duration-300">
                <ion-icon name="briefcase-outline"></ion-icon>
            </div>
            <h4 class="font-bold text-gray-900 text-xl mb-3">Young Professionals</h4>
            <p class="text-gray-500 text-sm leading-relaxed">
                Switch into Web3 or upgrade your skills for better opportunities. Learn what’s actually needed in today’s digital economy.
            </p>
        </div>

        <!-- 🌍 Emerging Markets -->
        <div class="p-8 rounded-2xl border border-gray-100 hover:border-orange-200 hover:bg-gray-50 transition duration-300 group">
            <div class="w-14 h-14 bg-orange-50 text-orange-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:scale-110 transition duration-300">
                <ion-icon name="globe-outline"></ion-icon>
            </div>
            <h4 class="font-bold text-gray-900 text-xl mb-3">Emerging Markets</h4>
            <p class="text-gray-500 text-sm leading-relaxed">
                Access high-quality, free education and real opportunities—without barriers. Learn, earn, and grow from anywhere.
            </p>
        </div>

    </div>

    <!-- ⚡ Dynamic Path Connector -->
    <div class="mt-16 text-center">
        <div class="inline-flex flex-wrap items-center justify-center gap-2 md:gap-4 bg-gray-50 border border-gray-100 px-6 py-4 rounded-full shadow-sm text-sm md:text-base font-medium text-gray-700">
            <span class="text-blue-600 font-bold">Start with beginner-friendly paths</span>
            <ion-icon name="arrow-forward-outline" class="text-gray-400"></ion-icon>
            <span class="text-green-600 font-bold">move into earning</span>
            <ion-icon name="arrow-forward-outline" class="text-gray-400"></ion-icon>
            <span class="text-purple-600 font-bold">grow into Web3 careers</span>
        </div>
    </div>

</div>

<!-- 3. WHAT YOU'LL LEARN (PATH-BASED TRACKS) -->
<div class="py-24 bg-gray-50 relative">
    
    <div class="absolute top-0 left-0 w-full h-full opacity-30 pointer-events-none" 
         style="background-image: radial-gradient(#cbd5e1 1px, transparent 1px); background-size: 24px 24px;"></div>

    <div class="w-full max-w-[1440px] mx-auto relative z-10 px-6 lg:px-12">
        
        <!-- Section Header -->
        <div class="text-center mb-16 max-w-3xl mx-auto">
            <div class="inline-block px-3 py-1 mb-4 text-xs font-bold tracking-wider text-blue-600 uppercase bg-blue-100 rounded-full">
                Structured Curriculum
            </div>
            <h2 class="text-3xl md:text-4xl font-extrabold text-gray-900 mb-4 tracking-tight">
                Choose Your Path — <span class="text-blue-600">From Learning to Earning</span> in Web3
            </h2>
            <p class="text-lg text-gray-600">
                Follow structured learning paths designed to take you from beginner → earning → career-ready.
            </p>
        </div>

        <!-- TRACKS CONTAINER: Added 'flex' and 'flex-nowrap' for mobile -->
        <div class="flex flex-nowrap md:grid md:grid-cols-2 lg:grid-cols-3 gap-6 overflow-x-auto pb-10 md:pb-0 snap-x snap-mandatory scrollbar-hide px-2">

            <!-- 🟣 Track 1: Web3 Foundations -->
            <div class="flex-shrink-0 w-[85vw] md:w-auto bg-white p-8 rounded-2xl shadow-sm border border-gray-100 snap-center hover:shadow-xl hover:-translate-y-1 transition duration-300 group">
                <div class="w-14 h-14 bg-purple-50 text-purple-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:bg-purple-600 group-hover:text-white transition">
                    <ion-icon name="cube-outline"></ion-icon>
                </div>
                <h3 class="text-xl font-bold text-gray-900 mb-2">Web3 Foundations</h3>
                <p class="text-sm text-gray-500 mb-5">Understand how Web3 actually works without confusion or hype.</p>
                <ul class="space-y-3 text-sm text-gray-600">
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-purple-500 mr-2 mt-0.5"></ion-icon> Blockchain & Web3 fundamentals</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-purple-500 mr-2 mt-0.5"></ion-icon> Wallets, security & on-chain safety</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-purple-500 mr-2 mt-0.5"></ion-icon> DeFi, NFTs & real-world use cases</li>
                </ul>
            </div>

            <!-- 🟡 Track 2: Earning in Web3 -->
            <div class="flex-shrink-0 w-[85vw] md:w-auto bg-white p-8 rounded-2xl shadow-md border-2 border-yellow-100 snap-center hover:shadow-xl hover:-translate-y-1 transition duration-300 group relative overflow-hidden">
                <div class="absolute top-0 right-0 bg-yellow-400 text-black text-[10px] font-black px-3 py-1 uppercase tracking-widest rounded-bl-lg">Hot Path</div>
                <div class="w-14 h-14 bg-yellow-50 text-yellow-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:bg-yellow-500 group-hover:text-white transition">
                    <ion-icon name="cash-outline"></ion-icon>
                </div>
                <h3 class="text-xl font-bold text-gray-900 mb-2">Earning in Web3</h3>
                <p class="text-sm text-gray-500 mb-5">Learn practical ways to start earning even as a beginner.</p>
                <ul class="space-y-3 text-sm text-gray-600">
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-yellow-500 mr-2 mt-0.5"></ion-icon> Airdrop strategies & opportunities</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-yellow-500 mr-2 mt-0.5"></ion-icon> DeFi earning basics</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-yellow-500 mr-2 mt-0.5"></ion-icon> Earning without coding</li>
                </ul>
            </div>

            <!-- 🔵 Track 3: Web3 Careers -->
            <div class="flex-shrink-0 w-[85vw] md:w-auto bg-white p-8 rounded-2xl shadow-sm border border-gray-100 snap-center hover:shadow-xl hover:-translate-y-1 transition duration-300 group">
                <div class="w-14 h-14 bg-blue-50 text-blue-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:bg-blue-600 group-hover:text-white transition">
                    <ion-icon name="briefcase-outline"></ion-icon>
                </div>
                <h3 class="text-xl font-bold text-gray-900 mb-2">Web3 Careers</h3>
                <p class="text-sm text-gray-500 mb-5">Turn your skills into real opportunities in the space.</p>
                <ul class="space-y-3 text-sm text-gray-600">
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-blue-500 mr-2 mt-0.5"></ion-icon> Crypto writing & content creation</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-blue-500 mr-2 mt-0.5"></ion-icon> Community management</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-blue-500 mr-2 mt-0.5"></ion-icon> Customer support roles</li>
                </ul>
            </div>

            <!-- 🟢 Track 4: Building in Web3 -->
            <div class="flex-shrink-0 w-[85vw] md:w-auto bg-white p-8 rounded-2xl shadow-sm border border-gray-100 snap-center hover:shadow-xl hover:-translate-y-1 transition duration-300 group">
                <div class="w-14 h-14 bg-green-50 text-green-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:bg-green-600 group-hover:text-white transition">
                    <ion-icon name="code-slash-outline"></ion-icon>
                </div>
                <h3 class="text-xl font-bold text-gray-900 mb-2">Building in Web3</h3>
                <p class="text-sm text-gray-500 mb-5">Go beyond using Web3 start building and creating.</p>
                <ul class="space-y-3 text-sm text-gray-600">
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-green-500 mr-2 mt-0.5"></ion-icon> Smart contract fundamentals</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-green-500 mr-2 mt-0.5"></ion-icon> Solidity & Rust basics</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-green-500 mr-2 mt-0.5"></ion-icon> Developer pathways</li>
                </ul>
            </div>

            <!-- 🟠 Track 5: AI & Productivity -->
            <div class="flex-shrink-0 w-[85vw] md:w-auto bg-white p-8 rounded-2xl shadow-sm border border-gray-100 snap-center hover:shadow-xl hover:-translate-y-1 transition duration-300 group">
                <div class="w-14 h-14 bg-orange-50 text-orange-600 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:bg-orange-600 group-hover:text-white transition">
                    <ion-icon name="flash-outline"></ion-icon>
                </div>
                <h3 class="text-xl font-bold text-gray-900 mb-2">AI & Productivity</h3>
                <p class="text-sm text-gray-500 mb-5">Work faster, smarter, and more efficiently using AI tools.</p>
                <ul class="space-y-3 text-sm text-gray-600">
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-orange-500 mr-2 mt-0.5"></ion-icon> Using AI for research & analysis</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-orange-500 mr-2 mt-0.5"></ion-icon> AI for content creation</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-orange-500 mr-2 mt-0.5"></ion-icon> Automation tools for workflows</li>
                </ul>
            </div>

            <!-- 🟤 Track 6: Core Digital Skills -->
            <div class="flex-shrink-0 w-[85vw] md:w-auto bg-white p-8 rounded-2xl shadow-sm border border-gray-100 snap-center hover:shadow-xl hover:-translate-y-1 transition duration-300 group">
                <div class="w-14 h-14 bg-yellow-900/10 text-yellow-900 rounded-xl flex items-center justify-center text-3xl mb-6 group-hover:bg-yellow-900 group-hover:text-white transition">
                    <ion-icon name="settings-outline"></ion-icon>
                </div>
                <h3 class="text-xl font-bold text-gray-900 mb-2">Digital Skills</h3>
                <p class="text-sm text-gray-500 mb-5">Build the foundation layer that supports any tech career.</p>
                <ul class="space-y-3 text-sm text-gray-600">
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-yellow-800 mr-2 mt-0.5"></ion-icon> Data & analytics fundamentals</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-yellow-800 mr-2 mt-0.5"></ion-icon> Cybersecurity basics</li>
                    <li class="flex items-start"><ion-icon name="checkmark-circle" class="text-yellow-800 mr-2 mt-0.5"></ion-icon> Writing & communication</li>
                </ul>
            </div>

        </div>

        <!-- Mobile Scroll Indicator -->
        <div class="flex justify-center mt-6 md:hidden text-gray-400 text-sm font-medium animate-pulse">
             Swipe to explore your learning paths <ion-icon name="arrow-forward" class="ml-1 mt-0.5"></ion-icon>
        </div>

    </div>
</div>

        <!-- Footer Badge -->
        <div class="mt-16 text-center">
            <div class="inline-flex items-center gap-2 bg-white border border-gray-200 px-6 py-4 rounded-xl shadow-sm text-sm text-gray-700">
                <ion-icon name="checkmark-done-circle" class="text-green-600 text-xl"></ion-icon>
                <span>Everything is built for <strong>real-world application</strong>—no fluff, no theory overload. Just practical skills you can use immediately.</span>
            </div>
        </div>


                <!-- 4. WHY CHOOSE US (OUTCOME-FOCUSED) -->
<div class="py-24 bg-white w-full max-w-[1440px] mx-auto px-6 lg:px-12 border-t border-gray-50">
    
    <!-- Section Header -->
    <div class="text-center mb-20 max-w-3xl mx-auto px-4">
        <h2 class="text-3xl md:text-4xl font-extrabold text-gray-900 mb-4 tracking-tight">
            Learn Skills That Pay — <span class="text-blue-600">Not Just Theory</span>
        </h2>
        <p class="text-lg text-gray-600 leading-relaxed">
            No fluff. No confusion. Just practical skills you can use in the real world.
        </p>
    </div>

    <!-- Why Grid -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-12">

        <!-- 📘 Simplified Learning -->
        <div class="text-center group">
            <div class="w-16 h-16 bg-blue-50 text-blue-600 rounded-2xl flex items-center justify-center text-3xl mb-6 mx-auto group-hover:bg-blue-600 group-hover:text-white transition-all duration-300 shadow-sm">
                <ion-icon name="reader-outline"></ion-icon>
            </div>
            <h4 class="font-bold text-gray-900 text-lg mb-3">Simplified Learning</h4>
            <p class="text-sm text-gray-500 leading-relaxed">
                No jargon. No overwhelm. Just clarity. We break complex concepts into simple, structured lessons you can actually understand and apply.
            </p>
        </div>

        <!-- 👥 Real-World Practitioners -->
        <div class="text-center group">
            <div class="w-16 h-16 bg-green-50 text-green-600 rounded-2xl flex items-center justify-center text-3xl mb-6 mx-auto group-hover:bg-green-600 group-hover:text-white transition-all duration-300 shadow-sm">
                <ion-icon name="people-outline"></ion-icon>
            </div>
            <h4 class="font-bold text-gray-900 text-lg mb-3">Real World Practitioners</h4>
            <p class="text-sm text-gray-500 leading-relaxed">
                Learn from people doing the work not just teaching it. Our facilitators bring real industry experience, so you’re learning what actually works today.
            </p>
        </div>

        <!-- 🛠 Practical, Hands-On Learning -->
        <div class="text-center group">
            <div class="w-16 h-16 bg-purple-50 text-purple-600 rounded-2xl flex items-center justify-center text-3xl mb-6 mx-auto group-hover:bg-purple-600 group-hover:text-white transition-all duration-300 shadow-sm">
                <ion-icon name="construct-outline"></ion-icon>
            </div>
            <h4 class="font-bold text-gray-900 text-lg mb-3">Hands On Learning</h4>
            <p class="text-sm text-gray-500 leading-relaxed">
                You won’t just watch you’ll do. Every lesson is built around real examples, guided exercises, and practical application.
            </p>
        </div>

        <!-- 💼 Built for Outcomes -->
        <div class="text-center group">
            <div class="w-16 h-16 bg-orange-50 text-orange-600 rounded-2xl flex items-center justify-center text-3xl mb-6 mx-auto group-hover:bg-orange-600 group-hover:text-white transition-all duration-300 shadow-sm">
                <ion-icon name="briefcase-outline"></ion-icon>
            </div>
            <h4 class="font-bold text-gray-900 text-lg mb-3">Built for Outcomes</h4>
            <p class="text-sm text-gray-500 leading-relaxed">
                Everything leads somewhere. Whether it’s earning, freelancing, or landing a role, our paths are designed to move you toward real opportunities.
            </p>
        </div>

    </div>

    <!-- 🚀 Positioning Line -->
    <div class="mt-20 pt-10 border-t border-gray-100 text-center">
        <p class="text-sm font-extrabold text-gray-400 uppercase tracking-[0.2em] italic">
            “Most platforms teach content. We focus on <span class="text-blue-600">outcomes</span>.”
        </p>
    </div>

</div>

               <!-- 5. REAL-WORLD IMPACT (SPLIT SECTION) -->
<div class="py-24 bg-white overflow-hidden">
    <div class="w-full max-w-[1440px] mx-auto px-6 lg:px-12">
        <div class="flex flex-col lg:flex-row items-center gap-16">
            
            <!-- Left: Text Content -->
            <div class="lg:w-1/2">
                <!-- New Label -->
                <div class="text-xs font-bold text-blue-600 mb-4 uppercase tracking-[0.2em]">
                    Real-World Impact
                </div>
                
                <!-- New Headline -->
                <h2 class="text-3xl md:text-5xl font-extrabold text-gray-900 mb-6 leading-tight">
                    Learning That Goes <br> <span class="text-blue-600">Beyond the Screen</span>
                </h2>
                
                <!-- Rewritten Body -->
                <p class="text-lg text-gray-600 leading-relaxed mb-6">
                    Crypto Evangelist Hub combines online learning with real world access. We run hands-on sessions in universities, community programs, and student-led initiatives that bring Web3 education directly to where people are.
                </p>
                <p class="text-gray-500 mb-8 italic leading-relaxed">
                    Because real learning doesn’t just happen on a screen it happens through action, collaboration, and experience.
                </p>

                <!-- Intentional Bullets -->
                <ul class="space-y-4 mb-10">
                    <li class="flex items-center gap-3">
                        <div class="flex-shrink-0 w-6 h-6 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center">
                            <ion-icon name="checkmark-sharp" class="text-sm"></ion-icon>
                        </div>
                        <span class="font-bold text-gray-800">Hands-on sessions in universities</span>
                    </li>
                    <li class="flex items-center gap-3">
                        <div class="flex-shrink-0 w-6 h-6 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center">
                            <ion-icon name="checkmark-sharp" class="text-sm"></ion-icon>
                        </div>
                        <span class="font-bold text-gray-800">Learning through real engagement</span>
                    </li>
                    <li class="flex items-center gap-3">
                        <div class="flex-shrink-0 w-6 h-6 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center">
                            <ion-icon name="checkmark-sharp" class="text-sm"></ion-icon>
                        </div>
                        <span class="font-bold text-gray-800">Building local Web3 leaders</span>
                    </li>
                </ul>

                <!-- Strong Closing & Proof -->
                <div class="pt-8 border-t border-gray-100">
                    <p class="text-xl font-black text-gray-900 mb-2 uppercase tracking-tighter">
                        We don’t just teach skills. <span class="text-blue-600">We build ecosystems.</span>
                    </p>
                    <p class="text-sm text-gray-400">
                        Across campuses and communities, we’re helping learners move from <span class="font-bold text-gray-600">curiosity → confidence → opportunity.</span>
                    </p>
                </div>
            </div>

            <!-- Right: Dynamic Image Composition -->
            <div class="lg:w-1/2 relative">
                <div class="relative group">
                    <!-- Subtle Glow Background -->
                    <div class="absolute -inset-4 bg-blue-500/10 rounded-full blur-3xl opacity-0 group-hover:opacity-100 transition duration-700"></div>
                    
                    <img src="<?php echo htmlspecialchars($hero_img_2); ?>" 
                         class="relative rounded-2xl shadow-2xl transform rotate-2 hover:rotate-0 transition duration-500 w-full h-[400px] md:h-[500px] object-cover border-4 border-white"
                         alt="Impact in action">
                    
                    <!-- Floating Stat Badge -->
                    <div class="absolute -bottom-6 -left-6 bg-white p-5 rounded-2xl shadow-xl border border-gray-100 hidden md:block">
                        <div class="flex items-center gap-3">
                            <div class="bg-blue-600 text-white w-10 h-10 rounded-full flex items-center justify-center">
                                <ion-icon name="people" class="text-xl"></ion-icon>
                            </div>
                            <div>
                                <div class="text-xl font-black text-gray-900 leading-none">1,000+</div>
                                <div class="text-[10px] font-bold text-gray-400 uppercase tracking-widest mt-1">Learners Engaged</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>
               <!-- 9. PARTNERSHIP & ECOSYSTEM GROWTH (RE-STYLED) -->
<div class="py-24 bg-white relative overflow-hidden">
    
    <!-- Decorative Background element -->
    <div class="absolute top-0 right-0 w-64 h-64 bg-blue-50 rounded-full blur-3xl opacity-50 -mr-20 -mt-20"></div>

    <div class="w-full max-w-[1440px] mx-auto px-6 lg:px-12 relative z-10">
        <div class="flex flex-col lg:flex-row items-center gap-16">

            <!-- Left: Text Content -->
            <div class="lg:w-1/2 relative z-30">
                <h2 class="text-4xl md:text-5xl font-extrabold text-gray-900 mb-6 leading-tight">
                    Partner With Us to Build the <br> 
                    <span class="text-blue-600">Next Generation of Web3 Talent</span>
                </h2>
                
                <p class="text-lg text-gray-600 mb-6 leading-relaxed">
                    Crypto Evangelist Hub connects education with real-world opportunity. We work with partners to deliver practical Web3 education, reach high-potential learners in emerging markets, and build talent pipelines for the future of digital work.
                </p>

                <p class="text-gray-500 mb-8 leading-relaxed">
                    If you’re looking to educate, recruit, or grow your ecosystem, we provide the platform, community, and distribution to make it happen.
                </p>

                <div class="bg-gray-50 p-8 rounded-2xl border-l-4 border-blue-600 mb-8 shadow-sm">
                    <h4 class="font-bold text-gray-800 mb-5 uppercase text-xs tracking-wider">How we collaborate:</h4>
                    <ul class="space-y-4 text-gray-700">
                        <li class="flex items-start">
                            <div class="w-6 h-6 rounded-full bg-blue-100 flex items-center justify-center text-blue-600 mr-3 mt-0.5"><ion-icon name="school" class="text-sm"></ion-icon></div>
                            <div><strong class="text-gray-900">Universities & student organisations</strong> — Access to motivated learners</div>
                        </li>
                        <li class="flex items-start">
                            <div class="w-6 h-6 rounded-full bg-purple-100 flex items-center justify-center text-purple-600 mr-3 mt-0.5"><ion-icon name="business" class="text-sm"></ion-icon></div>
                            <div><strong class="text-gray-900">Web3 & technology companies</strong> — Talent, education, ecosystem growth</div>
                        </li>
                        <li class="flex items-start">
                            <div class="w-6 h-6 rounded-full bg-green-100 flex items-center justify-center text-green-600 mr-3 mt-0.5"><ion-icon name="globe" class="text-sm"></ion-icon></div>
                            <div><strong class="text-gray-900">NGOs & education initiatives</strong> — Scalable digital skills programs</div>
                        </li>
                        <li class="flex items-start">
                            <div class="w-6 h-6 rounded-full bg-yellow-100 flex items-center justify-center text-yellow-600 mr-3 mt-0.5"><ion-icon name="rocket" class="text-sm"></ion-icon></div>
                            <div><strong class="text-gray-900">Sponsors & partners</strong> — High-impact visibility + community reach</div>
                        </li>
                    </ul>
                </div>

                <!-- Quote Box (Authroritative) -->
                <div class="relative p-6 bg-blue-600 rounded-xl shadow-lg mb-10 text-white overflow-hidden">
                    <div class="relative z-10 flex gap-4">
                        <ion-icon name="quote" class="text-4xl text-blue-400 opacity-50"></ion-icon>
                        <p class="font-bold italic leading-relaxed text-base md:text-lg">
                            “We don’t just teach Web3 — we build the pipeline of people who will shape it.”
                        </p>
                    </div>
                    <div class="absolute -bottom-4 -right-4 w-20 h-20 bg-blue-500 rounded-full opacity-50"></div>
                </div>

                <div class="flex flex-col sm:flex-row items-center gap-6">
                    <a href="collaborate.php" class="inline-block bg-black text-white px-10 py-4 rounded-xl font-bold text-lg hover:bg-gray-800 transition shadow-xl transform hover:-translate-y-1 w-full sm:w-auto text-center">
                        Partner With Us
                    </a>
                    <p class="text-xs text-gray-400 font-medium max-w-[200px] leading-tight">
                        Trusted by universities, communities, and ecosystem partners across emerging markets.
                    </p>
                </div>
            </div>

            <!-- Right: Image Composition (Stacked Depth) -->
            <div class="lg:w-1/2 relative w-full mt-20 lg:mt-0 h-[400px] lg:h-auto lg:min-h-[550px] z-10">
                <!-- Back Image -->
                <div class="absolute top-0 right-0 w-4/5 h-72 lg:h-[450px] z-0">
                    <img src="<?php echo htmlspecialchars($hero_img_2); ?>" 
                         class="rounded-3xl shadow-xl w-full h-full object-cover transform rotate-3 border border-gray-100 opacity-80" 
                         alt="Collaboration">
                </div>

                <!-- Front Image -->
                <div class="absolute bottom-0 left-0 w-4/5 h-64 lg:h-96 z-20">
                    <img src="<?php echo htmlspecialchars($hero_img_3); ?>" 
                         class="rounded-3xl shadow-2xl border-8 border-white w-full h-full object-cover transform -rotate-3 hover:rotate-0 transition duration-500" 
                         alt="Future Talent">
                    <!-- Subtle Glow -->
                    <div class="absolute inset-0 bg-gradient-to-tr from-blue-600/20 to-transparent opacity-40 rounded-3xl pointer-events-none"></div>
                </div>
            </div>

        </div>
    </div>
</div>

                <!-- 6. PARTNERS & TRUST (Infinite Marquee) -->
                <?php if (!empty($partners)): ?>
                <div class="py-12 bg-white text-center border-t border-gray-100 overflow-hidden">
                    <div class="container mb-8">
                        <h4 class="text-sm font-bold text-gray-400 uppercase tracking-widest">Trusted by Ecosystem Partners</h4>
                    </div>
                    
                    <style>
                        /* Infinite Scroll Animation */
                        .marquee-wrapper {
                            display: flex;
                            overflow: hidden;
                            user-select: none;
                            gap: 2rem;
                            mask-image: linear-gradient(to right, transparent, black 10%, black 90%, transparent);
                            -webkit-mask-image: linear-gradient(to right, transparent, black 10%, black 90%, transparent);
                        }
                        .marquee-content {
                            flex-shrink: 0;
                            display: flex;
                            justify-content: space-around;
                            align-items: center;
                            gap: 3rem; /* Space between logos */
                            min-width: 100%;
                            animation: scroll 25s linear infinite;
                        }
                        @keyframes scroll {
                            from { transform: translateX(0); }
                            to { transform: translateX(-100%); }
                        }
                        /* Mobile Speed Adjustment */
                        @media (max-width: 768px) {
                            .marquee-content { animation-duration: 15s; gap: 2rem; }
                            .logo-item { height: 40px !important; }
                        }
                        /* Hover to Pause (Optional - Good UX) */
                        .marquee-wrapper:hover .marquee-content {
                            animation-play-state: paused;
                        }
                    </style>

                    <div class="marquee-wrapper">
                        <!-- Loop 1: Original Set -->
                        <div class="marquee-content">
                            <?php foreach($partners as $logo): ?>
                                <img src="<?php echo htmlspecialchars($logo); ?>" class="logo-item h-16 w-auto object-contain" alt="Partner">
                            <?php endforeach; ?>
                        </div>
                        
                        <!-- Loop 2: Duplicate Set (For Seamless Infinity Effect) -->
                        <div class="marquee-content" aria-hidden="true">
                            <?php foreach($partners as $logo): ?>
                                <img src="<?php echo htmlspecialchars($logo); ?>" class="logo-item h-16 w-auto object-contain" alt="Partner">
                            <?php endforeach; ?>
                        </div>
                    </div>

                </div>
                <?php endif; ?>
				
				<!-- 6.5 SOCIAL PROOF (TESTIMONIALS) -->
<?php if (!empty($testimonials)): ?>
<style>
    /* Custom CSS to bypass Tailwind v2 CDN limitations */
    .testimonial-section {
        background-color: #051b3b; /* Deep premium blue from your screenshot */
    }
    .masonry-grid {
        column-count: 1; /* Mobile friendly: 1 column */
        column-gap: 1.5rem;
    }
    @media (min-width: 768px) {
        .masonry-grid { column-count: 2; } /* Tablet: 2 columns */
    }
    @media (min-width: 1024px) {
        .masonry-grid { column-count: 4; } /* Desktop: 4 columns */
    }
    .masonry-card {
        break-inside: avoid; /* Prevents card from splitting in half */
        page-break-inside: avoid;
        margin-bottom: 1.5rem;
        background-color: #ffffff;
        display: inline-block;
        width: 100%;
    }
</style>

<div class="py-20 md:py-28 testimonial-section">
    <div class="w-full max-w-[1440px] mx-auto px-6 lg:px-12">
        
        <!-- Section Header -->
        <div class="mb-12">
            <h2 class="text-3xl md:text-5xl font-extrabold mb-3 tracking-tight" style="color: #ffffff;">
                Learners say we know our onions
            </h2>
            <p class="text-sm md:text-base font-medium" style="color: #93c5fd;">
                No jokes - See proof here!
            </p>
        </div>

        <!-- Masonry Grid (Handles both Mobile and Desktop automatically) -->
        <div class="masonry-grid">
            <?php foreach($testimonials as $t): ?>
                <div class="masonry-card p-6 rounded-xl shadow-lg border border-gray-100 relative hover:shadow-2xl hover:-translate-y-1 transition duration-300">
                    
                    <?php if($t['is_featured']): ?>
                        <!-- Featured Star Pin -->
                        <div class="absolute -top-3 -right-3 bg-yellow-400 text-white w-7 h-7 rounded-full flex items-center justify-center shadow-lg border-2 border-white" title="Featured">
                            <ion-icon name="star" class="text-[12px]"></ion-icon>
                        </div>
                    <?php endif; ?>

                    <!-- Card Header (Avatar, Name, Date) -->
                    <div class="flex justify-between items-start mb-4">
                        <div class="flex items-center gap-3">
                            <img src="<?php echo htmlspecialchars($t['avatar']); ?>" class="w-10 h-10 rounded-full object-cover border border-gray-200">
                            <div>
                                <h4 class="font-bold text-gray-900 text-[14px] leading-tight">
                                    <?php echo htmlspecialchars($t['name']); ?>
                                </h4>
                                <p class="text-[11px] font-medium text-blue-600 mt-0.5">
                                    <?php echo htmlspecialchars($t['handle_role']); ?>
                                </p>
                            </div>
                        </div>
                        <?php if(!empty($t['date_posted'])): ?>
                            <span class="text-[10px] text-gray-400 font-medium shrink-0 ml-2">
                                <?php echo date('M j, Y', strtotime($t['date_posted'])); ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <!-- Card Body (The Review) -->
                    <div class="text-[13px] text-gray-800 leading-relaxed mb-6">
                        <?php echo nl2br(htmlspecialchars($t['content'])); ?>
                    </div>

                    <!-- Card Footer (Platform Icon with all 5 Platforms) -->
                    <div class="mt-auto border-t border-gray-50 pt-3">
                        <?php if($t['platform'] == 'LinkedIn'): ?>
                            <span class="flex items-center text-[#0a66c2] font-bold text-[12px] gap-1">
                                <ion-icon name="logo-linkedin" class="text-lg"></ion-icon> LinkedIn
                            </span>
                        <?php elseif($t['platform'] == 'Facebook'): ?>
                            <span class="flex items-center text-[#1877F2] font-bold text-[12px] gap-1">
                                <ion-icon name="logo-facebook" class="text-lg"></ion-icon> Facebook
                            </span>
                        <?php elseif($t['platform'] == 'Instagram'): ?>
                            <span class="flex items-center text-[#E4405F] font-bold text-[12px] gap-1">
                                <ion-icon name="logo-instagram" class="text-lg"></ion-icon> Instagram
                            </span>
                        <?php elseif($t['platform'] == 'TikTok'): ?>
                            <span class="flex items-center text-gray-900 font-bold text-[12px] gap-1">
                                <ion-icon name="logo-tiktok" class="text-lg"></ion-icon> TikTok
                            </span>
                        <?php else: ?>
                            <span class="flex items-center text-gray-900 font-black text-[12px] gap-1">
                                <svg viewBox="0 0 24 24" class="w-3.5 h-3.5 fill-current"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 22.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.008 5.93H5.078z"></path></svg> 
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

    </div>
</div>
<?php endif; ?>

                <!-- 7. FAQ (RE-ALIGNED & MOBILE FRIENDLY) -->
<div id="faq" class="py-16 px-4 max-w-3xl mx-auto">
    <!-- Center the header -->
    <div class="text-center mb-12">
        <h2 class="text-3xl md:text-4xl font-extrabold text-gray-900 tracking-tight">
            Frequently Asked Questions
        </h2>
        <p class="text-gray-500 mt-3 text-sm md:text-base">
            Everything you need to know about starting your Web3 journey.
        </p>
    </div>

    <!-- UIkit Accordion -->
    <ul uk-accordion="multiple: true" class="space-y-4">
        
        <!-- Question 1 -->
        <li class="bg-white border border-gray-100 rounded-xl shadow-sm transition hover:shadow-md">
            <a class="uk-accordion-title group flex items-center text-left px-5 py-4 md:px-6 md:py-5" href="#">
                <span class="text-base md:text-lg font-bold text-gray-800 pr-8">
                    Are the courses beginner-friendly?
                </span>
            </a>
            <div class="uk-accordion-content px-5 pb-5 md:px-6 md:pb-6 mt-0 border-t border-gray-50 pt-4">
                <p class="text-gray-600 text-sm md:text-base leading-relaxed">
                    Yes. Everything is designed for complete beginners. You don’t need any prior experience in Web3, tech, or finance. We break concepts down step-by-step and focus on practical understanding, not theory.
                </p>
            </div>
        </li>
        
        <!-- Question 2 -->
        <li class="bg-white border border-gray-100 rounded-xl shadow-sm transition hover:shadow-md">
            <a class="uk-accordion-title group flex items-center text-left px-5 py-4 md:px-6 md:py-5" href="#">
                <span class="text-base md:text-lg font-bold text-gray-800 pr-8">
                    Are the courses free?
                </span>
            </a>
            <div class="uk-accordion-content px-5 pb-5 md:px-6 md:pb-6 mt-0 border-t border-gray-50 pt-4">
                <p class="text-gray-600 text-sm md:text-base leading-relaxed">
                    Yes — our core learning experience is free. We’re a free-first platform focused on accessibility. Some advanced programs or partnerships may introduce premium features later, but you can start learning at no cost.
                </p>
            </div>
        </li>

        <!-- Question 3 -->
        <li class="bg-white border border-gray-100 rounded-xl shadow-sm transition hover:shadow-md">
            <a class="uk-accordion-title group flex items-center text-left px-5 py-4 md:px-6 md:py-5" href="#">
                <span class="text-base md:text-lg font-bold text-gray-800 pr-8">
                    Do I need technical knowledge?
                </span>
            </a>
            <div class="uk-accordion-content px-5 pb-5 md:px-6 md:pb-6 mt-0 border-t border-gray-50 pt-4">
                <p class="text-gray-600 text-sm md:text-base leading-relaxed">
                    No. Most of our courses are built for non-technical learners. You can start from zero and gradually build confidence before moving into more advanced topics if you choose.
                </p>
            </div>
        </li>

        <!-- Question 4 -->
        <li class="bg-white border border-gray-100 rounded-xl shadow-sm transition hover:shadow-md">
            <a class="uk-accordion-title group flex items-center text-left px-5 py-4 md:px-6 md:py-5" href="#">
                <span class="text-base md:text-lg font-bold text-gray-800 pr-8">
                    Is there a learning community?
                </span>
            </a>
            <div class="uk-accordion-content px-5 pb-5 md:px-6 md:pb-6 mt-0 border-t border-gray-50 pt-4">
                <p class="text-gray-600 text-sm md:text-base leading-relaxed">
                    Yes. You’ll be part of a growing community of learners, builders, and professionals sharing opportunities, insights, and support. This is where learning becomes real — through collaboration and exposure.
                </p>
            </div>
        </li>

        <!-- Question 5 -->
        <li class="bg-white border border-gray-100 rounded-xl shadow-sm transition hover:shadow-md">
            <a class="uk-accordion-title group flex items-center text-left px-5 py-4 md:px-6 md:py-5" href="#">
                <span class="text-base md:text-lg font-bold text-gray-800 pr-8">
                    Do I get a certificate?
                </span>
            </a>
            <div class="uk-accordion-content px-5 pb-5 md:px-6 md:pb-6 mt-0 border-t border-gray-50 pt-4">
                <p class="text-gray-600 text-sm md:text-base leading-relaxed">
                    Yes — selected courses include certificates of completion. More importantly, we focus on helping you build real skills and <strong>proof of work</strong>, which matters more than certificates alone.
                </p>
            </div>
        </li>

    </ul>
</div>

<!-- Added CSS fix specifically for UIkit Accordion chevrons -->
<style>
    /* Put the arrow on the right side and make it blue */
    .uk-accordion-title::before {
        content: "";
        float: right;
        width: 1.5em;
        height: 1.5em;
        margin-left: 10px;
        background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg%20width%3D%2214%22%20height%3D%229%22%20viewBox%3D%220%200%2014%209%22%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%3E%3Cpolyline%20fill%3D%22none%22%20stroke%3D%22%232563eb%22%20stroke-width%3D%222%22%20points%3D%221%201%207%207%2013%201%22%20%2F%3E%3C%2Fsvg%3E");
        background-repeat: no-repeat;
        background-position: 50% 50%;
    }
    .uk-open > .uk-accordion-title::before {
        transform: rotate(180deg);
    }
</style>

                <!-- 8. FINAL CTA (HIGH-CONVERSION UPGRADE) -->
                <div class="py-16 w-full max-w-[1440px] mx-auto px-6 lg:px-12">
                    <div class="relative isolate overflow-hidden bg-gray-900 px-6 py-24 text-center shadow-2xl sm:rounded-3xl sm:px-16">
                        
                        <!-- Decorative Gradient -->
                        <svg viewBox="0 0 1024 1024" class="absolute left-1/2 top-1/2 -z-10 h-[64rem] w-[64rem] -translate-x-1/2 [mask-image:radial-gradient(closest-side,white,transparent)]" aria-hidden="true">
                            <circle cx="512" cy="512" r="512" fill="url(#final-cta-gradient)" fill-opacity="0.7" />
                            <defs>
                                <radialGradient id="final-cta-gradient">
                                    <stop stop-color="#3b82f6" />
                                    <stop offset="1" stop-color="#1d4ed8" />
                                </radialGradient>
                            </defs>
                        </svg>

                        <!-- Content -->
                        <h2 class="mx-auto max-w-2xl text-3xl font-black tracking-tight text-white sm:text-5xl">
                            Start Learning Skills That <br> <span class="text-blue-400">Actually Lead to Income</span>
                        </h2>
                        
                        <p class="mx-auto mt-6 max-w-xl text-lg leading-8 text-gray-300">
                            Build practical, job-ready skills in Web3, data, and digital careers — without needing prior experience. Learn at your own pace. Apply what you learn. Start creating real opportunities.
                        </p>
                        
                        <div class="mt-10 flex flex-col items-center justify-center gap-y-4">
                            <div class="flex items-center justify-center gap-x-6 flex-col sm:flex-row gap-y-4">
                                <!-- Dynamic Primary CTA -->
                                <?php if (!isset($_SESSION['user_id'])): ?>
                                    <a href="register.php" class="rounded-xl bg-white px-10 py-4 text-base font-bold text-gray-900 shadow-sm hover:bg-gray-100 transition transform hover:-translate-y-1 flex items-center justify-center min-w-[240px]">
                                        Create Free Account
                                    </a>
                                <?php else: ?>
                                    <a href="student-dashboard.php" class="rounded-xl bg-white px-10 py-4 text-base font-bold text-gray-900 shadow-sm hover:bg-gray-100 transition transform hover:-translate-y-1 flex items-center justify-center min-w-[240px]">
                                        Go to Dashboard
                                    </a>
                                <?php endif; ?>

                                <!-- Secondary CTA -->
                                <a href="https://linktr.ee/cryptoevangelist.ai" target="_blank" class="relative z-10 rounded-xl bg-white/10 px-10 py-4 text-base font-semibold text-white shadow-sm hover:bg-white/20 ring-1 ring-inset ring-white/20 transition flex items-center justify-center min-w-[240px] backdrop-blur-sm">
                                    <ion-icon name="people-outline" class="mr-2 text-xl"></ion-icon> 
                                    <span>Join Learning Community</span>
                                </a>
                            </div>

                            <!-- 🔥 Trust Trigger Line -->
                            <p class="text-blue-300/80 text-xs font-bold uppercase tracking-widest mt-2">
                                Free to start • No experience required • Beginner-friendly
                            </p>
                        </div>

                        <!-- Trusted Indicator -->
                        <div class="mt-12 flex justify-center items-center space-x-2 text-gray-400 text-xs font-medium uppercase tracking-[0.2em] opacity-80">
                            <ion-icon name="heart-circle" class="text-lg text-blue-400"></ion-icon>
                            <span>Trusted by learners, communities & ecosystem partners</span>
                        </div>

                    </div>
                </div>
            

            <!-- Footer -->
            <?php include 'includes/footer_content.php'; ?>


    <!-- Scripts -->
    <?php include 'includes/footer.php'; ?>

</body>
</html>