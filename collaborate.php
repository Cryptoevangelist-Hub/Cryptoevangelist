<?php
session_start();
require_once 'db.php'; // Adjust path if necessary

// Fetch Settings for Site Name/Logo
$settings = [];
$sql = "SELECT * FROM system_settings";
$result = $conn->query($sql);
while($row = $result->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$s = function($key) use ($settings) {
    return isset($settings[$key]) ? htmlspecialchars($settings[$key]) : '';
};
// --- FORM HANDLING LOGIC ---
$msg = "";
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['submit_collab'])) {
    
    // 1. Sanitize Inputs
    $fname = htmlspecialchars(trim($_POST['first_name']));
    $lname = htmlspecialchars(trim($_POST['last_name']));
    $email = htmlspecialchars(trim($_POST['email']));
    $phone = htmlspecialchars(trim($_POST['phone']));
    $company = htmlspecialchars(trim($_POST['company']));
    $pathway = htmlspecialchars(trim($_POST['pathway']));
    
    // 2. Prepare Email to Admin
    $to = $s('contact_email'); // Uses the email from your Admin Settings
    $subject = "New Collaboration Request: " . $company;
    
    $message = "
    <html>
    <head><title>New Partnership Request</title></head>
    <body>
        <h3>New Collaboration Request</h3>
        <p><strong>Name:</strong> $fname $lname</p>
        <p><strong>Email:</strong> $email</p>
        <p><strong>Phone:</strong> $phone</p>
        <p><strong>Organization:</strong> $company</p>
        <p><strong>Interested In:</strong> $pathway</p>
    </body>
    </html>
    ";

    // 3. Headers
    $headers = "MIME-Version: 1.0" . "\r\n";
    $headers .= "Content-type:text/html;charset=UTF-8" . "\r\n";
    $headers .= "From: " . $s('site_name') . " <noreply@cryptoevangelist.ai>" . "\r\n";

    // 4. Send
    if(mail($to, $subject, $message, $headers)) {
        $msg = '<div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-8 rounded">Request sent successfully! We will contact you soon.</div>';
    } else {
        $msg = '<div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-8 rounded">Error sending request. Please try again later.</div>';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Collaborate With Us - <?php echo $s('site_name'); ?></title>
    
    <!-- CSS Dependencies -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Custom Styles for Form Inputs to match screenshot */
        .form-input-custom {
            background-color: #f9fafb; /* Light gray bg */
            border: 1px solid #e5e7eb;
            padding: 1rem;
            border-radius: 0.375rem;
            width: 100%;
            outline: none;
            transition: border-color 0.3s;
        }
        .form-input-custom:focus {
            border-color: #f97316; /* Orange focus */
            background-color: #fff;
        }
        /* Hero Overlay */
        .hero-overlay {
            background: rgba(0, 0, 0, 0.7); /* Dark overlay for text readability */
        }
    </style>
</head>
<body class="bg-white">

    <div id="wrapper" class="horizontal">
        
        <!-- Header -->
        <?php include 'includes/header.php'; ?>

        <!-- 1. HERO SECTION (Starry Dark Background) -->
        <div class="relative bg-gray-900 h-96 flex items-center justify-center overflow-hidden">
            <!-- Background Image (Space/Stars) -->
            <div class="absolute inset-0 z-0">
                <img src="https://images.unsplash.com/photo-1534796636912-3b95b3ab5986?q=80&w=2072&auto=format&fit=crop" 
                     alt="Collaborate Background" 
                     class="w-full h-full object-cover opacity-60">
            </div>
            
            <!-- Text Content -->
            <div class="relative z-10 container px-6 text-center">
                <h1 class="text-3xl md:text-5xl font-bold text-white mb-4 leading-tight">
                    Collaborate with Us to empower students on <br>
                    <span class="text-orange-400">Web3 and Digital technologies</span>
                </h1>
                <p class="text-gray-300 text-lg md:text-xl font-light">
                    Build the next generation of top Web3 and Digital Technology Talents
                </p>
            </div>
        </div>

        <!-- 2. INTRODUCTION SECTION -->
        <div class="py-20 bg-white">
            <div class="container px-6 lg:px-32 text-center">
                <p class="text-xl md:text-2xl text-gray-700 leading-relaxed mb-8 font-medium">
                    Welcome to our "Collaborate with Us" initiative, an opportunity to partner and empower the young minds of today.
                </p>
                
                <div class="text-gray-600 leading-relaxed space-y-6 text-justify md:text-center max-w-4xl mx-auto">
                    <p>
                        Crypto Evangelist Hub collaborates with institutions, organisations, and industry partners who share a commitment to practical education, digital inclusion, and future-of-work readiness.
                    </p>
                    <p>
                        We work with partners to deliver accessible learning experiences, real-world exposure, and community-driven initiatives that help learners build skills that matter in today’s digital economy. Our collaboration model is simple, flexible, and impact-focused designed to support education without unnecessary complexity.
                    </p>
                </div>
            </div>
        </div>

       <!-- 3. PARTNERSHIP PATHWAYS (Mobile Optimized with Brackets & Timeline) -->
        <div class="py-24 bg-white overflow-visible">
            <div class="container px-6 lg:px-16">
                
                <h2 class="text-3xl md:text-5xl font-bold text-left md:text-center text-gray-900 mb-20 md:mb-24">Partnership Pathways</h2>

                <div class="grid grid-cols-1 lg:grid-cols-3 gap-20 lg:gap-12">
                    
                    <!-- CARD 1: Educational Partners (Pink/Red Theme) -->
                    <div class="relative group">
                        
                        <!-- Timeline Line (Top) -->
                        <div class="absolute -top-10 left-4 right-0 h-[2px] bg-gray-400"></div>
                        <!-- Timeline Dot (Left) -->
                        <div class="absolute -top-[45px] left-4 w-4 h-4 bg-gray-600 rounded-full border-2 border-white z-10"></div>

                        <!-- Card Body -->
                        <div class="relative bg-[#FFF0F0] rounded-[2rem] p-8 pb-12 pt-12 text-center h-full">
                            
                            <!-- Decor: Top Right Bracket (Light Accent) -->
                            <div class="absolute top-0 right-0 w-24 h-24 border-t-[8px] border-r-[8px] border-[#FECACA] rounded-tr-[2rem]"></div>
                            
                            <!-- Decor: Bottom Left Bracket (Strong Accent) -->
                            <div class="absolute bottom-6 -left-2 w-16 h-16 border-b-[8px] border-l-[8px] border-red-500 rounded-bl-[1rem]"></div>

                            <h3 class="text-2xl font-bold text-gray-900 mb-4">Educational Partners</h3>
                            
                            <div class="text-gray-700 leading-relaxed text-sm space-y-4">
                                <p>
                                    We collaborate with universities, schools, training institutions, and learning communities to support curriculum enrichment, campus workshops, student programs, and co-hosted learning initiatives.
                                </p>
                                <p>
                                    Educational partners work with us to expose students to Web3, blockchain, and modern digital skills in a practical, structured, and responsible way.
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- CARD 2: Internship & Industry Partners (Blue/Grey Theme) -->
                    <div class="relative group">
                        
                        <!-- Timeline Line (Top) -->
                        <div class="absolute -top-10 left-4 right-0 h-[2px] bg-gray-400"></div>
                        <!-- Timeline Dot (Left) -->
                        <div class="absolute -top-[45px] left-4 w-4 h-4 bg-gray-600 rounded-full border-2 border-white z-10"></div>

                        <!-- Card Body -->
                        <div class="relative bg-[#F0F5F9] rounded-[2rem] p-8 pb-12 pt-12 text-center h-full">
                            
                            <!-- Decor: Top Right Bracket (Light Accent) -->
                            <div class="absolute top-0 right-0 w-24 h-24 border-t-[8px] border-r-[8px] border-[#CBD5E1] rounded-tr-[2rem]"></div>
                            
                            <!-- Decor: Bottom Left Bracket (Strong Accent) -->
                            <div class="absolute bottom-6 -left-2 w-16 h-16 border-b-[8px] border-l-[8px] border-blue-500 rounded-bl-[1rem]"></div>

                            <h3 class="text-2xl font-bold text-gray-900 mb-4">Internship & <br>Industry Partners</h3>
                            
                            <div class="text-gray-700 leading-relaxed text-sm space-y-4">
                                <p>
                                    We work with companies, startups, and organisations to connect learners with internships, entry-level opportunities, project-based experience, and industry exposure.
                                </p>
                                <p>
                                    These partnerships help learners apply their skills in real-world settings while allowing partners to engage with motivated, early-stage talent.
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- CARD 3: Sponsorship & Community Partners (Orange/Peach Theme) -->
                    <div class="relative group">
                        
                        <!-- Timeline Line (Top) -->
                        <div class="absolute -top-10 left-4 right-0 h-[2px] bg-gray-400"></div>
                        <!-- Timeline Dot (Left) -->
                        <div class="absolute -top-[45px] left-4 w-4 h-4 bg-gray-600 rounded-full border-2 border-white z-10"></div>

                        <!-- Card Body -->
                        <div class="relative bg-[#FFF5EB] rounded-[2rem] p-8 pb-12 pt-12 text-center h-full">
                            
                            <!-- Decor: Top Right Bracket (Light Accent) -->
                            <div class="absolute top-0 right-0 w-24 h-24 border-t-[8px] border-r-[8px] border-[#FED7AA] rounded-tr-[2rem]"></div>
                            
                            <!-- Decor: Bottom Left Bracket (Strong Accent) -->
                            <div class="absolute bottom-6 -left-2 w-16 h-16 border-b-[8px] border-l-[8px] border-orange-500 rounded-bl-[1rem]"></div>

                            <h3 class="text-2xl font-bold text-gray-900 mb-4">Sponsorship & <br>Community Partners</h3>
                            
                            <div class="text-gray-700 leading-relaxed text-sm space-y-4">
                                <p>
                                    Sponsors and community partners support our free-first education model by enabling learning programs, campus outreach, workshops, and educational resources.
                                </p>
                                <p>
                                    In return, partners gain visibility within an engaged learning community and contribute directly to skills development and digital empowerment initiatives.
                                </p>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>

        <!-- 4. WHY COLLABORATE (Sleek Feature Grid) -->
        <div class="py-24 bg-gray-50">
            <div class="container px-6 lg:px-20">
                
                <div class="text-center max-w-3xl mx-auto mb-16">
                    <h2 class="text-3xl md:text-4xl font-bold text-gray-900 mb-4">Why Collaborate With Us?</h2>
                    <p class="text-gray-500">We prioritize meaningful partnerships that create real value for both our learners and our partners.</p>
                </div>

                <!-- Grid Layout -->
                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-6">
                    
                    <!-- Feature 1 -->
                    <div class="bg-white p-8 rounded-2xl shadow-sm hover:shadow-lg transition-all duration-300 border border-gray-100 group">
                        <div class="w-12 h-12 bg-orange-100 rounded-lg flex items-center justify-center text-orange-600 mb-6 group-hover:scale-110 transition-transform">
                            <ion-icon name="school" class="text-2xl"></ion-icon>
                        </div>
                        <h4 class="text-lg font-bold text-gray-900 mb-2">Practical Focus</h4>
                        <p class="text-gray-600 text-sm">We maintain an education-first approach, focusing on real skills rather than abstract theory.</p>
                    </div>

                    <!-- Feature 2 -->
                    <div class="bg-white p-8 rounded-2xl shadow-sm hover:shadow-lg transition-all duration-300 border border-gray-100 group">
                        <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center text-blue-600 mb-6 group-hover:scale-110 transition-transform">
                            <ion-icon name="people" class="text-2xl"></ion-icon>
                        </div>
                        <h4 class="text-lg font-bold text-gray-900 mb-2">Access to Talent</h4>
                        <p class="text-gray-600 text-sm">Direct connection to motivated students and early-career learners ready for the workforce.</p>
                    </div>

                    <!-- Feature 3 -->
                    <div class="bg-white p-8 rounded-2xl shadow-sm hover:shadow-lg transition-all duration-300 border border-gray-100 group">
                        <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center text-red-600 mb-6 group-hover:scale-110 transition-transform">
                            <ion-icon name="heart" class="text-2xl"></ion-icon>
                        </div>
                        <h4 class="text-lg font-bold text-gray-900 mb-2">Community Driven</h4>
                        <p class="text-gray-600 text-sm">Authentic engagement, not hype. We build trust through consistent value and community support.</p>
                    </div>

                    <!-- Feature 4 -->
                    <div class="bg-white p-8 rounded-2xl shadow-sm hover:shadow-lg transition-all duration-300 border border-gray-100 group md:col-span-1 lg:col-span-1.5 lg:col-start-1">
                        <!-- Note: On LG screens, we offset to center the bottom row if desired, or keep standard grid -->
                        <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center text-purple-600 mb-6 group-hover:scale-110 transition-transform">
                            <ion-icon name="git-network" class="text-2xl"></ion-icon>
                        </div>
                        <h4 class="text-lg font-bold text-gray-900 mb-2">Flexible Models</h4>
                        <p class="text-gray-600 text-sm">Our collaboration models are adaptable to suit different organizational goals and structures.</p>
                    </div>

                    <!-- Feature 5 -->
                    <div class="bg-white p-8 rounded-2xl shadow-sm hover:shadow-lg transition-all duration-300 border border-gray-100 group md:col-span-1 lg:col-span-1.5">
                        <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center text-green-600 mb-6 group-hover:scale-110 transition-transform">
                            <ion-icon name="trending-up" class="text-2xl"></ion-icon>
                        </div>
                        <h4 class="text-lg font-bold text-gray-900 mb-2">Long-term Impact</h4>
                        <p class="text-gray-600 text-sm">We focus on sustainable digital skills development that benefits the ecosystem for years to come.</p>
                    </div>

                </div>
            </div>
        </div>

        <!-- 5. CONTACT FORM SECTION (Modern Dark Theme) -->
        <div class="relative py-24 bg-gray-900 overflow-hidden">
            
            <!-- Background Decoration (Tech Grid Pattern) -->
            <div class="absolute inset-0 opacity-10" 
                 style="background-image: radial-gradient(#ffffff 1px, transparent 1px); background-size: 30px 30px;">
            </div>
            
            <!-- Glow Effect -->
            <div class="absolute top-0 right-0 w-96 h-96 bg-blue-500 rounded-full blur-[120px] opacity-20"></div>
            <div class="absolute bottom-0 left-0 w-96 h-96 bg-orange-500 rounded-full blur-[120px] opacity-20"></div>

            <div class="container relative z-10 px-6 lg:px-16">
                
                <!-- Display Success/Error Message from PHP -->
                <?php echo $msg; ?>

                <div class="grid lg:grid-cols-2 gap-16 items-start">
                    
                    <!-- LEFT COLUMN: Text & Contact Info -->
                    <div class="text-white space-y-8 mt-4">
                        
                        <div>
                            <h2 class="text-4xl lg:text-5xl font-bold mb-6 leading-tight">
                                Let’s Work <br><span class="text-orange-400">Together</span>
                            </h2>
                            <p class="text-gray-300 text-lg leading-relaxed">
                                Whether you’re an educational institution, company, community, or organisation, we’re open to meaningful collaborations that support learning, skill development, and opportunity.
                            </p>
                        </div>

                        <div class="border-t border-gray-700 pt-8 space-y-6">
                            
                            <!-- Email Option -->
                            <div class="flex items-start">
                                <div class="w-12 h-12 bg-gray-800 rounded-full flex items-center justify-center text-orange-400 flex-shrink-0">
                                    <ion-icon name="mail" class="text-2xl"></ion-icon>
                                </div>
                                <div class="ml-5">
                                    <h4 class="text-lg font-bold">Email Us</h4>
                                    <a href="mailto:support@cryptoevangelist.ai" class="text-gray-400 hover:text-white transition">support@cryptoevangelist.ai</a>
                                </div>
                            </div>

                            <!-- WhatsApp Option -->
                            <div class="flex items-start">
                                <div class="w-12 h-12 bg-gray-800 rounded-full flex items-center justify-center text-green-400 flex-shrink-0">
                                    <ion-icon name="chatbubbles" class="text-2xl"></ion-icon>
                                </div>
                                <div class="ml-5">
                                    <h4 class="text-lg font-bold">Quick Chat</h4>
                                    <p class="text-gray-400 mb-3">Chat directly with our representative.</p>
                                    
                                    <!-- Professional WhatsApp Button -->
                                    <a href="https://wa.me/+2347063396147" target="_blank" 
                                       class="inline-flex items-center bg-[#25D366] text-white px-6 py-2.5 rounded-full font-bold hover:bg-[#1ebc57] transition-all duration-300 shadow-lg hover:shadow-green-500/30">
                                        <ion-icon name="logo-whatsapp" class="mr-2 text-xl"></ion-icon>
                                        WhatsApp Chat
                                    </a>
                                </div>
                            </div>

                        </div>
                    </div>

                    <!-- RIGHT COLUMN: The Form Card -->
                    <div class="bg-white rounded-[2rem] p-8 md:p-10 shadow-2xl">
                        <h3 class="text-2xl font-bold text-gray-900 mb-6">Fill the form</h3>
                        
                        <form method="POST" class="space-y-5">
                            
                            <div class="grid md:grid-cols-2 gap-5">
                                <!-- First Name -->
                                <div>
                                    <label class="block text-xs font-bold text-gray-500 uppercase mb-1">First Name</label>
                                    <input type="text" name="first_name" required class="w-full bg-gray-50 border border-gray-200 rounded-lg p-3 focus:outline-none focus:border-orange-500 focus:bg-white transition-colors">
                                </div>
                                <!-- Last Name -->
                                <div>
                                    <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Last Name</label>
                                    <input type="text" name="last_name" required class="w-full bg-gray-50 border border-gray-200 rounded-lg p-3 focus:outline-none focus:border-orange-500 focus:bg-white transition-colors">
                                </div>
                            </div>

                            <div class="grid md:grid-cols-2 gap-5">
                                <!-- Email -->
                                <div>
                                    <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Email Address</label>
                                    <input type="email" name="email" required class="w-full bg-gray-50 border border-gray-200 rounded-lg p-3 focus:outline-none focus:border-orange-500 focus:bg-white transition-colors">
                                </div>
                                <!-- Phone -->
                                <div>
                                    <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Phone Number</label>
                                    <input type="text" name="phone" class="w-full bg-gray-50 border border-gray-200 rounded-lg p-3 focus:outline-none focus:border-orange-500 focus:bg-white transition-colors">
                                </div>
                            </div>

                            <!-- Company -->
                            <div>
                                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Company / Organization</label>
                                <input type="text" name="company" class="w-full bg-gray-50 border border-gray-200 rounded-lg p-3 focus:outline-none focus:border-orange-500 focus:bg-white transition-colors">
                            </div>

                            <!-- Dropdown -->
                            <div>
                                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">Partnership Pathway</label>
                                <div class="relative">
                                    <select name="pathway" required class="w-full bg-gray-50 border border-gray-200 rounded-lg p-3 appearance-none focus:outline-none focus:border-orange-500 focus:bg-white transition-colors cursor-pointer">
                                        <option value="" disabled selected>Select an option...</option>
                                        <option value="Sponsorship">Sponsorship & Community</option>
                                        <option value="Educational">Educational Partnership</option>
                                        <option value="Internship">Internship & Industry</option>
                                        <option value="Other">Other</option>
                                    </select>
                                    <!-- Custom Arrow Icon -->
                                    <div class="pointer-events-none absolute inset-y-0 right-0 flex items-center px-4 text-gray-500">
                                        <ion-icon name="chevron-down"></ion-icon>
                                    </div>
                                </div>
                            </div>

                            <!-- Submit Button -->
                            <div class="pt-4">
                                <button type="submit" name="submit_collab" class="w-full bg-gray-900 text-white font-bold py-4 rounded-lg hover:bg-orange-500 transition-colors duration-300 shadow-lg">
                                    Send Request
                                </button>
                            </div>

                        </form>
                    </div>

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