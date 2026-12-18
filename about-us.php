<?php
session_start();
require_once 'db.php'; 

// Fetch Settings for the Dynamic Team Section
$settings = [];
$sql = "SELECT * FROM system_settings";
$result = $conn->query($sql);
while($row = $result->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$s = function($key) use ($settings) {
    return isset($settings[$key]) ? htmlspecialchars($settings[$key]) : '';
};

// --- DYNAMIC IMAGE VARIABLES WITH UNSPLASH FALLBACKS ---
$img_hero   = $s('about_hero_image') ?: 'https://images.unsplash.com/photo-1522202176988-66273c2fd55f?q=80&w=1471&auto=format&fit=crop';
$img_team   = $s('about_team_image') ?: 'https://images.unsplash.com/photo-1522071820081-009f0129c71c?q=80&w=1470&auto=format&fit=crop';
$img_drive1 = $s('about_drive_image_1') ?: 'https://images.unsplash.com/photo-1531482615713-2afd69097998?q=80&w=1470&auto=format&fit=crop';
$img_drive2 = $s('about_drive_image_2') ?: 'https://images.unsplash.com/photo-1639762681485-074b7f938ba0?q=80&w=1632&auto=format&fit=crop';
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>About Us - <?php echo $s('site_name'); ?></title>
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    <style>
        /* Custom Styles for About Page */
        .text-skin-base { color: #333; }
        .bg-skin-yellow { background-color: #FCD34D; } /* Matches screenshot yellow */
        .bg-skin-blue { background-color: #DBEAFE; }   /* Matches screenshot blue */
        .bg-skin-pink { background-color: #FCE7F3; }   /* Matches screenshot pink */
        .bg-skin-green { background-color: #D1FAE5; }  /* Matches screenshot green */
        
        .circle-mask {
            border-radius: 50%;
            overflow: hidden;
            aspect-ratio: 1/1;
            object-fit: cover;
        }
        .map-bg {
            background-image: url('assets/images/world-map.png'); /* Ensure you have a faint map image or remove this class */
            background-size: contain;
            background-repeat: no-repeat;
            background-position: center;
        }
    </style>
</head>
<body class="bg-white">

    <div id="wrapper" class="horizontal">
        
        <!-- Header -->
        <?php include 'includes/header.php'; ?>

<!-- 1. HERO SECTION (Modern & Responsive) -->
        <div class="container relative mx-auto px-6 lg:px-16 py-16 lg:py-24">
            
            <div class="grid lg:grid-cols-2 gap-16 items-center">
                
                <!-- Left Column: Image with Smart Decorations -->
                <div class="relative order-2 lg:order-1 mt-8 lg:mt-0">
                    
                    <!-- 1. The Salmon Box (Top Right) -->
                    <div class="absolute -top-6 -right-6 w-32 h-32 bg-orange-400 rounded-tr-3xl -z-10 opacity-90"></div>
                    
                    <!-- 2. The Pale Box (Bottom Left) -->
                    <div class="absolute -bottom-6 -left-6 w-40 h-40 bg-orange-100 rounded-bl-3xl -z-10"></div>

                    <!-- 3. The Tech Lines (The "Circuit" Effect from Screenshot) -->
                    <!-- Top Line -->
                    <div class="absolute -top-10 left-10 right-10 h-px bg-gray-300 hidden md:block">
                        <span class="absolute left-0 -top-1 w-2.5 h-2.5 bg-gray-400 rounded-full"></span>
                        <span class="absolute right-0 -top-1 w-2.5 h-2.5 bg-gray-400 rounded-full"></span>
                    </div>
                    <!-- Left Line -->
                    <div class="absolute top-10 bottom-10 -left-10 w-px bg-gray-300 hidden md:block">
                        <span class="absolute -left-1 top-0 w-2.5 h-2.5 bg-gray-400 rounded-full"></span>
                        <span class="absolute -left-1 bottom-0 w-2.5 h-2.5 bg-gray-400 rounded-full"></span>
                    </div>

                    <!-- 4. The Main Image -->
                    <div class="relative z-10 overflow-hidden rounded-tl-[4rem] rounded-br-[4rem] shadow-2xl border-4 border-white">
                        <img src="<?php echo $img_hero; ?>" alt="Students Collaborating" class="w-full h-auto object-cover transform transition duration-700 hover:scale-105">
                    </div>

                </div>

                <!-- Right Column: Text Content -->
                <div class="order-1 lg:order-2">
                    
                    <h1 class="text-4xl lg:text-5xl font-bold text-gray-900 mb-8 relative inline-block">
                        About Us
                        <!-- Small underline accent -->
                        <span class="absolute bottom-0 left-0 w-1/2 h-1 bg-orange-400 rounded-full"></span>
                    </h1>

                    <div class="space-y-6 text-gray-600 text-lg leading-relaxed text-justify lg:text-left">
                        
                        <p>
                            <span class="font-bold text-gray-900">Crypto Evangelist Hub</span> is a free-first education platform focused on helping learners develop future-ready digital skills.
                        </p>

                        <p>
                            We make Web3, blockchain, data, cybersecurity, and modern career skills clear, practical, and accessible, removing confusion and lowering barriers to entry for students and beginners, regardless of background or location.
                        </p>

                        <p>
                            Our learning approach is <span class="text-orange-500 font-medium">hands-on and career-focused</span>, designed to turn complex technologies into real, usable skills. Through structured courses, community learning, and campus-based initiatives, we help learners move from curiosity to confidence and prepare for the evolving world of work.
                        </p>

                        <p class="font-medium text-gray-800 italic border-l-4 border-orange-400 pl-4">
                            Crypto Evangelist Hub exists to empower the next generation of globally competitive digital talent through education that leads to opportunity.
                        </p>

                    </div>
                </div>

            </div>
        </div>

        <!-- 2. VISION & MISSION (Modernized with Map & Smart Effects) -->
        <div class="relative py-24 bg-white overflow-hidden">
            
            <!-- Background Map (Fixed SVG Pattern) -->
            <div class="absolute inset-0 z-0 flex items-center justify-center opacity-10 pointer-events-none">
                <img src="https://upload.wikimedia.org/wikipedia/commons/8/80/World_map_-_low_resolution.svg" 
                     alt="World Map" 
                     class="w-full h-full object-cover md:object-contain grayscale">
            </div>

            <div class="container relative z-10 px-6 lg:px-20">
                <div class="grid md:grid-cols-2 gap-16 lg:gap-24">
                    
                    <!-- VISION BOX -->
                    <div class="group relative p-8 md:p-10 transition-all duration-500 hover:-translate-y-2">
                        
                        <!-- Header -->
                        <h2 class="text-3xl md:text-4xl font-bold text-gray-900 mb-8 text-center">Our Vision</h2>
                        
                        <!-- Content -->
                        <div class="text-gray-600 leading-relaxed text-base md:text-lg space-y-6 text-justify md:text-left">
                            <p>
                                Crypto Evangelist Hub envisions a world where individuals in emerging markets have equal access to clear, practical Web3 and digital education, enabling them to compete confidently in the global digital economy.
                            </p>
                            <p>
                                We see a future where knowledge is not gated by geography, background, or privilege and where blockchain and decentralized technologies become tools for inclusion, innovation, and sustainable growth.
                            </p>
                        </div>

                        <!-- DECORATIVE BRACKETS (Vision Style: Top-Left & Bottom-Right) -->
                        <!-- Top Left Bracket (Orange) -->
                        <div class="absolute top-0 left-0 w-16 h-16 border-t-4 border-l-4 border-orange-400 rounded-tl-lg transition-all duration-500 group-hover:w-24 group-hover:h-24"></div>
                        <!-- Bottom Right Bracket (Orange) -->
                        <div class="absolute bottom-0 right-0 w-16 h-16 border-b-4 border-r-4 border-orange-200 rounded-br-lg transition-all duration-500 group-hover:w-24 group-hover:h-24"></div>
                    
                    </div>

                    <!-- MISSION BOX -->
                    <div class="group relative p-8 md:p-10 transition-all duration-500 hover:-translate-y-2">
                        
                        <!-- Header -->
                        <h2 class="text-3xl md:text-4xl font-bold text-gray-900 mb-8 text-center">Our Mission</h2>
                        
                        <!-- Content -->
                        <div class="text-gray-600 leading-relaxed text-base md:text-lg space-y-6 text-justify md:text-left">
                            <p>
                                Our mission is to educate, empower, and onboard the next generation of Web3 and digital talent through free, accessible, and practical learning resources.
                            </p>
                            <p>
                                Through structured education, community-driven learning, and real-world skill development, Crypto Evangelist Hub helps learners move from curiosity to capability one learner at a time.
                            </p>
                        </div>

                        <!-- DECORATIVE BRACKETS (Mission Style: Bottom-Left & Top-Right) -->
                        <!-- Bottom Left Bracket (Salmon/Pink) -->
                        <div class="absolute bottom-0 left-0 w-16 h-16 border-b-4 border-l-4 border-red-400 rounded-bl-lg transition-all duration-500 group-hover:w-24 group-hover:h-24"></div>
                        <!-- Top Right Bracket (Salmon/Pink) -->
                        <div class="absolute top-0 right-0 w-16 h-16 border-t-4 border-r-4 border-red-200 rounded-tr-lg transition-all duration-500 group-hover:w-24 group-hover:h-24"></div>

                    </div>

                </div>
            </div>
        </div>

        <!-- 3. STATS GRID (Hardcoded High Numbers) -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 h-auto lg:h-80">
            
            <!-- Box 1: Yellow -->
            <div class="bg-skin-yellow flex flex-col justify-center items-center text-center p-10">
                <h3 class="text-5xl font-bold text-gray-800 mb-2">15,000+</h3>
                <p class="text-gray-800 font-medium text-lg">Students Trained</p>
            </div>

            <!-- Box 2: Blue -->
            <div class="bg-skin-blue flex flex-col justify-center items-center text-center p-10">
                <h3 class="text-5xl font-bold text-gray-800 mb-2">50,000</h3>
                <p class="text-gray-800 font-medium text-lg">Community Members</p>
            </div>

            <!-- Box 3: Pink -->
            <div class="bg-skin-pink flex flex-col justify-center items-center text-center p-10">
                <h3 class="text-5xl font-bold text-gray-800 mb-2">120</h3>
                <p class="text-gray-800 font-medium text-lg">Learning Courses</p>
            </div>

            <!-- Box 4: Green -->
            <div class="bg-skin-green flex flex-col justify-center items-center text-center p-10">
                <h3 class="text-5xl font-bold text-gray-800 mb-2">95%</h3>
                <p class="text-gray-800 font-medium text-lg">Success rate of graduates</p>
            </div>

        </div>

<!-- 4. DYNAMIC TEAM SECTION -->
        <div class="py-24 bg-white overflow-hidden">
            <div class="container px-6 lg:px-20">
                
                <!-- PART A: Intro & Group Image (Matches Screenshot) -->
                <div class="grid lg:grid-cols-2 gap-16 items-center mb-24">
                    
                    <!-- Left: Text Content -->
                    <div class="order-2 lg:order-1">
                        <h2 class="text-4xl font-bold text-gray-900 mb-8">Our Team</h2>
                        
                        <div class="space-y-6 text-gray-600 text-lg leading-relaxed text-justify lg:text-left">
                            <p>
                                Our team is a collective of educators, technologists, and community builders committed to making Web3 education clear, practical, and accessible. United by a shared mission, we design learning experiences that help individuals develop real skills and confidently navigate the digital economy.
                            </p>
                            <p>
                                At <span class="font-semibold text-gray-900">Crypto Evangelist Hub</span>, collaboration sits at the core of how we operate. We work closely with students, universities, industry partners, and contributors to design learning experiences that are relevant, accessible, and grounded in real-world application.
                            </p>
                        </div>
                    </div>

                    <!-- Right: Group Image with Modern Decor (The Screenshot Style) -->
                    <div class="relative order-1 lg:order-2 mt-10 lg:mt-0">
                        
                        <!-- 1. Top Right Pink/Salmon Box -->
                        <div class="absolute -top-10 -right-10 w-40 h-40 bg-red-300 rounded-tr-3xl -z-10"></div>
                        
                        <!-- 2. Bottom Left Pale Box -->
                        <div class="absolute -bottom-10 -left-10 w-40 h-40 bg-orange-100 rounded-bl-3xl -z-10"></div>

                        <!-- 3. Circuit Lines & Dots -->
                        <!-- Horizontal Line (Top) -->
                        <div class="absolute -top-6 left-0 w-3/4 h-px bg-gray-400 hidden md:block">
                            <!-- Dot at start -->
                            <span class="absolute left-0 -top-1.5 w-3 h-3 bg-gray-500 rounded-full border-2 border-white"></span>
                            <!-- Dot at end -->
                            <span class="absolute right-0 -top-1.5 w-3 h-3 bg-gray-500 rounded-full border-2 border-white"></span>
                        </div>
                        
                        <!-- Vertical Line (Left) -->
                        <div class="absolute top-10 -left-6 h-3/4 w-px bg-gray-400 hidden md:block">
                            <!-- Dot at middle -->
                            <span class="absolute top-1/2 -left-1.5 w-3 h-3 bg-gray-500 rounded-full border-2 border-white"></span>
                        </div>

                        <!-- 4. The Group Image -->
                        <div class="relative z-10 rounded-tl-[3rem] rounded-br-[3rem] overflow-hidden shadow-2xl border-4 border-white">
                            <!-- Open Source Image of a Team -->
                            <img src="<?php echo $img_team; ?>" alt="Our Team Collaboration" class="w-full h-auto object-cover transform transition duration-500 hover:scale-105">
                        </div>

                    </div>
                </div>

                <!-- PART B: Core Team Grid (Dynamic from Admin) -->
                <div class="text-center mb-16">
                    <h3 class="text-3xl font-bold text-gray-900">Meet the Core Team</h3>
                    <p class="text-gray-500 mt-2">The minds behind the mission.</p>
                </div>

                <div class="flex flex-wrap justify-center gap-12">
                    
                    <?php 
                    // Loop to display team members from DB
                    $hasTeam = false;
                    for ($i = 1; $i <= 5; $i++): 
                        $tName = $s("team_name_" . $i);
                        $tRole = $s("team_role_" . $i);
                        $tImg  = $s("team_image_" . $i);

                        if (!empty($tName) && !empty($tImg)): 
                            $hasTeam = true;
                    ?>
                    
                    <!-- Individual Member Card -->
                    <div class="group text-center w-64">
                        <!-- Image Circle with Hover Border Effect -->
                        <div class="relative w-48 h-48 mx-auto mb-6 p-1 rounded-full border-2 border-dashed border-orange-300 group-hover:border-solid group-hover:border-orange-500 transition-all duration-300">
                            <div class="w-full h-full rounded-full overflow-hidden">
                                <img src="<?php echo $tImg; ?>" alt="<?php echo $tName; ?>" class="w-full h-full object-cover transform transition duration-500 group-hover:scale-110">
                            </div>
                        </div>
                        
                        <h4 class="text-xl font-bold text-gray-900 group-hover:text-orange-600 transition-colors"><?php echo $tName; ?></h4>
                        <p class="text-blue-600 font-medium text-sm uppercase tracking-wide mt-1"><?php echo $tRole; ?></p>
                    </div>

                    <?php endif; endfor; ?>

                    <?php if(!$hasTeam): ?>
                        <div class="w-full text-center py-10 bg-gray-50 rounded-lg border border-dashed border-gray-300">
                            <p class="text-gray-500 italic">Team members are being updated. Check back soon!</p>
                        </div>
                    <?php endif; ?>

                </div>
            </div>
        </div>

        <!-- 5. WHAT DRIVES US -->
        <div class="py-20 bg-gray-50">
            <div class="container px-6 lg:px-20">
                <h2 class="text-4xl font-bold text-gray-900 mb-12">What Drives Us</h2>
                
                <div class="grid lg:grid-cols-2 gap-16 items-center">
                    
                    <!-- Text List -->
                    <div class="space-y-10">
                        
                        <!-- Point 1 -->
                        <div class="flex items-start">
                            <div class="flex-shrink-0 mt-1">
                                <div class="flex items-center justify-center h-10 w-10 rounded-md bg-blue-600 text-white">
                                    <ion-icon name="school" class="text-xl"></ion-icon>
                                </div>
                            </div>
                            <div class="ml-4">
                                <h4 class="text-xl font-bold text-gray-900">Free, Practical Education</h4>
                                <p class="text-gray-600 mt-2 leading-relaxed">
                                    We believe access to future-ready skills should not be limited by cost, location, or background. Crypto Evangelist Hub is built on a free-first model that prioritises clarity, practicality, and real learning over hype or speculation.
                                </p>
                            </div>
                        </div>

                        <!-- Point 2 -->
                        <div class="flex items-start">
                            <div class="flex-shrink-0 mt-1">
                                <div class="flex items-center justify-center h-10 w-10 rounded-md bg-yellow-500 text-white">
                                    <ion-icon name="briefcase" class="text-xl"></ion-icon>
                                </div>
                            </div>
                            <div class="ml-4">
                                <h4 class="text-xl font-bold text-gray-900">Skills That Shape the Future of Work</h4>
                                <p class="text-gray-600 mt-2 leading-relaxed">
                                    The digital economy is changing how people work, earn, and create value. Our focus is on teaching skills that matter across Web3, data, cybersecurity, and digital careers so learners are prepared not just for today, but for the future of work.
                                </p>
                            </div>
                        </div>

                        <!-- Point 3 -->
                        <div class="flex items-start">
                            <div class="flex-shrink-0 mt-1">
                                <div class="flex items-center justify-center h-10 w-10 rounded-md bg-pink-500 text-white">
                                    <ion-icon name="bulb" class="text-xl"></ion-icon>
                                </div>
                            </div>
                            <div class="ml-4">
                                <h4 class="text-xl font-bold text-gray-900">Learning Without Confusion</h4>
                                <p class="text-gray-600 mt-2 leading-relaxed">
                                    Technology should empower, not overwhelm. We are driven by the need to simplify complex topics, remove unnecessary jargon, and guide learners through structured learning paths that build confidence step by step.
                                </p>
                            </div>
                        </div>

                        <!-- Point 4 -->
                        <div class="flex items-start">
                            <div class="flex-shrink-0 mt-1">
                                <div class="flex items-center justify-center h-10 w-10 rounded-md bg-green-500 text-white">
                                    <ion-icon name="rocket" class="text-xl"></ion-icon>
                                </div>
                            </div>
                            <div class="ml-4">
                                <h4 class="text-xl font-bold text-gray-900">Opportunity Through Capability</h4>
                                <p class="text-gray-600 mt-2 leading-relaxed">
                                    Real opportunity comes from real skills. By focusing on applied learning and career-relevant knowledge, we help learners move from curiosity to competence, unlocking pathways into meaningful work, collaboration, and long-term growth in the digital economy.
                                </p>
                            </div>
                        </div>

                    </div>

                   <!-- Right Image Section -->
                    <div class="relative mt-12 lg:mt-0">
                        
                        <!-- Image 1: Top Left (Writing/Study) -->
                        <div class="relative z-10 w-3/4">
                            <img src="<?php echo $img_drive1; ?>" alt="Practical Learning" class="rounded-[2rem] shadow-xl w-full object-cover h-64 sm:h-80 border-4 border-white">
                        </div>

                        <!-- Image 2: Bottom Right (VR/Tech) -->
                        <div class="relative z-20 w-3/4 ml-auto -mt-16 sm:-mt-24">
                            <img src="<?php echo $img_drive2; ?>" alt="Future Tech" class="rounded-[2rem] shadow-xl w-full object-cover h-64 sm:h-80 border-4 border-white">
                        </div>

                        <!-- Decorative Element (Optional dots/circle behind) -->
                        <div class="absolute top-1/2 left-1/2 transform -translate-x-1/2 -translate-y-1/2 w-full h-full -z-10 bg-blue-50 rounded-full blur-3xl opacity-50"></div>
                        
                    </div>

                </div>
            </div>
        </div>

        <!-- 6. COMMUNITY & SOCIALS -->
        <div class="py-16 bg-white text-center">
            <div class="container">
                <h3 class="text-2xl font-bold text-gray-900 mb-8">Explore Our Community & Social Channels</h3>
                <div class="flex flex-wrap justify-center gap-4">
                    
                    <?php if (!empty($s('social_youtube'))): ?>
                    <!-- YouTube -->
                    <a href="<?php echo $s('social_youtube'); ?>" target="_blank" class="flex items-center bg-red-600 text-white px-6 py-3 rounded-full hover:bg-red-700 transition shadow-sm">
                        <ion-icon name="logo-youtube" class="mr-2 text-xl"></ion-icon> YouTube
                    </a>
                    <?php endif; ?>
                    
                    <?php if (!empty($s('social_tiktok'))): ?>
                    <!-- TikTok -->
                    <a href="<?php echo $s('social_tiktok'); ?>" target="_blank" class="flex items-center bg-black text-white px-6 py-3 rounded-full hover:bg-gray-800 transition shadow-sm">
                        <ion-icon name="logo-tiktok" class="mr-2 text-xl"></ion-icon> TikTok
                    </a>
                    <?php endif; ?>
                    
                    <?php if (!empty($s('social_whatsapp'))): ?>
                    <!-- WhatsApp -->
                    <a href="<?php echo $s('social_whatsapp'); ?>" target="_blank" class="flex items-center bg-green-500 text-white px-6 py-3 rounded-full hover:bg-green-600 transition shadow-sm">
                        <ion-icon name="logo-whatsapp" class="mr-2 text-xl"></ion-icon> WhatsApp
                    </a>
                    <?php endif; ?>
                    
                    <?php if (!empty($s('social_instagram'))): ?>
                    <!-- Instagram -->
                    <a href="<?php echo $s('social_instagram'); ?>" target="_blank" class="flex items-center bg-gradient-to-r from-purple-500 via-pink-500 to-orange-500 text-white px-6 py-3 rounded-full hover:opacity-90 transition shadow-sm">
                        <ion-icon name="logo-instagram" class="mr-2 text-xl"></ion-icon> Instagram
                    </a>
                    <?php endif; ?>

                    <?php if (!empty($s('social_x'))): ?>
                    <!-- X (Twitter) -->
                    <a href="<?php echo $s('social_x'); ?>" target="_blank" class="flex items-center bg-gray-900 text-white px-6 py-3 rounded-full hover:bg-black transition shadow-sm">
                        <ion-icon name="logo-twitter" class="mr-2 text-xl"></ion-icon> X (Twitter)
                    </a>
                    <?php endif; ?>

                    <?php if (!empty($s('social_linkedin'))): ?>
                    <!-- LinkedIn -->
                    <a href="<?php echo $s('social_linkedin'); ?>" target="_blank" class="flex items-center bg-blue-700 text-white px-6 py-3 rounded-full hover:bg-blue-800 transition shadow-sm">
                        <ion-icon name="logo-linkedin" class="mr-2 text-xl"></ion-icon> LinkedIn
                    </a>
                    <?php endif; ?>
                    
                </div>
            </div>
        </div>

        <!-- Footer -->
            <?php include 'includes/footer_content.php'; ?>

        </div>

    <!-- Scripts -->
    <?php include 'includes/footer.php'; ?>

</body>
</html>