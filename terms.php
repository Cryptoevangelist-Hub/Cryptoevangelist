<?php
session_start();
require_once 'db.php';

// 1. User State
$is_logged_in = isset($_SESSION['user_id']);

// 2. Fetch Settings (For Contact Email & Site Name)
$contact_email = "support@site.sumilabec.com"; 
$site_name = "Crypto Evangelist Hub";

if (isset($conn)) {
    $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('contact_email', 'site_name')");
    while ($row = $res->fetch_assoc()) {
        if ($row['setting_key'] == 'contact_email') $contact_email = $row['setting_value'];
        if ($row['setting_key'] == 'site_name') $site_name = $row['setting_value'];
    }
}

// Current Date for "Last Updated"
$current_date = date("F Y"); 
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Terms and Conditions - <?php echo htmlspecialchars($site_name); ?></title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="assets/images/favicon.png" rel="icon" type="image/png">
    
    <!-- CSS -->
    <link rel="stylesheet" href="assets/css/icons.css">
    <link rel="stylesheet" href="assets/css/uikit.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link href="https://unpkg.com/tailwindcss@^2/dist/tailwind.min.css" rel="stylesheet">
    
    <style>
        /* Typography Polish */
        .prose p { margin-bottom: 1.2em; line-height: 1.8; color: #4b5563; }
        .prose h2 { 
            font-weight: 800; 
            color: #111827; 
            margin-top: 2.5em; 
            margin-bottom: 1em; 
            font-size: 1.5rem; 
            scroll-margin-top: 120px; 
            display: flex; 
            align-items: center;
        }
        .prose h2 ion-icon { margin-right: 10px; color: #2563eb; font-size: 1.2em; }
        .prose ul { list-style: none; padding-left: 0; margin-bottom: 1.5em; }
        .prose li { margin-bottom: 0.8em; position: relative; padding-left: 25px; color: #4b5563; }
        .prose li::before {
            content: "•"; color: #2563eb; font-weight: bold; font-size: 1.5em; 
            position: absolute; left: 0; top: -5px;
        }
        
        /* Legal Callout Boxes */
        .legal-box { padding: 20px; border-radius: 8px; border-left: 4px solid; margin: 20px 0; }
        .box-warning { background: #fffbeb; border-color: #f59e0b; color: #92400e; }
        .box-danger { background: #fef2f2; border-color: #ef4444; color: #b91c1c; }
        .box-info { background: #eff6ff; border-color: #3b82f6; color: #1e40af; }
        
        /* Sticky Sidebar for Desktop */
        .sticky-toc { position: sticky; top: 100px; max-height: 80vh; overflow-y: auto; }
        .toc-link { display: block; padding: 6px 0; color: #6b7280; font-size: 0.85rem; transition: all 0.2s; border-left: 2px solid transparent; padding-left: 15px; }
        .toc-link:hover, .toc-link.uk-active { color: #2563eb; border-left-color: #2563eb; font-weight: 600; background: linear-gradient(90deg, #f3f4f6 0%, transparent 100%); }

        /* Dos and Donts Grid */
        .do-dont-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin: 20px 0; }
        .do-col { background: #f0fdf4; padding: 20px; border-radius: 8px; border: 1px solid #bbf7d0; }
        .dont-col { background: #fef2f2; padding: 20px; border-radius: 8px; border: 1px solid #fecaca; }
        @media (max-width: 768px) { .do-dont-grid { grid-template-columns: 1fr; } }

        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .prose p, html.night-mode .prose li { color: #d1d5db !important; }
        html.night-mode .prose h2 { color: #fff !important; }
        html.night-mode .toc-link { color: #9ca3af; }
        html.night-mode .toc-link:hover, html.night-mode .toc-link.uk-active { color: #60a5fa; border-left-color: #60a5fa; background: linear-gradient(90deg, #374151 0%, transparent 100%); }
        
        /* Night Mode Boxes */
        html.night-mode .box-warning { background: #451a03; border-color: #f59e0b; color: #fcd34d; }
        html.night-mode .box-danger { background: #450a0a; border-color: #ef4444; color: #fca5a5; }
        html.night-mode .box-info { background: #172554; border-color: #3b82f6; color: #93c5fd; }
        html.night-mode .do-col { background: #064e3b; border-color: #059669; color: #d1fae5; }
        html.night-mode .dont-col { background: #450a0a; border-color: #dc2626; color: #fecaca; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="<?php echo $is_logged_in ? 'is-verticle' : ''; ?>">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <div class="max-w-6xl mx-auto">
                    
                    <!-- Header -->
                    <div class="text-center mb-12 border-b pb-10">
                        <h1 class="text-4xl font-extrabold tracking-tight mb-4">Terms and Conditions</h1>
                        <p class="text-gray-500 bg-gray-100 inline-block px-4 py-1 rounded-full text-sm font-medium">Last Updated: <?php echo $current_date; ?></p>
                        <p class="mt-4 text-gray-600 max-w-2xl mx-auto">
                            These Terms govern your access to and use of the <strong><?php echo htmlspecialchars($site_name); ?></strong> website, platform, courses, and services. By accessing our platform, you agree to be bound by these Terms.
                        </p>
                    </div>

                    <div class="lg:flex lg:space-x-16">
                        
                        <!-- LEFT: Content -->
                        <div class="lg:w-3/4 prose">
                            
                            <div class="legal-box box-danger mb-8">
                                <strong>Important:</strong> If you do not agree with these Terms, please do not use the platform.
                            </div>

                            <h2 id="about"><ion-icon name="information-circle"></ion-icon> 1. About <?php echo htmlspecialchars($site_name); ?></h2>
                            <p><?php echo htmlspecialchars($site_name); ?> is an educational technology (EduTech) platform that provides free and paid educational content related to digital skills, including but not limited to Web3, blockchain, data analysis, cybersecurity, writing, and career development.</p>
                            <p>We are an education platform only. We do not provide financial advice, investment services, recruitment services, or employment guarantees.</p>

                            <h2 id="eligibility"><ion-icon name="checkmark-done-circle"></ion-icon> 2. Eligibility</h2>
                            <p>To use <?php echo htmlspecialchars($site_name); ?>, you must:</p>
                            <ul>
                                <li>Be at least 13 years old</li>
                                <li>Provide accurate and complete registration information</li>
                                <li>Use the platform for lawful purposes only</li>
                            </ul>
                            <p>If you are under the age of 18, you confirm that you have permission from a parent or guardian to use the platform.</p>

                            <h2 id="accounts"><ion-icon name="person"></ion-icon> 3. User Accounts</h2>
                            <p>To access certain features, you may need to create an account. You are responsible for:</p>
                            <ul>
                                <li>Maintaining the confidentiality of your login details</li>
                                <li>All activities that occur under your account</li>
                                <li>Not sharing or misusing platform access</li>
                            </ul>
                            <p>We reserve the right to suspend or terminate accounts that violate these Terms.</p>

                            <h2 id="disclaimer"><ion-icon name="warning"></ion-icon> 4. Educational Content Disclaimer</h2>
                            <div class="legal-box box-warning">
                                <p class="mb-0"><strong>Disclaimer:</strong> All content provided is for educational and informational purposes only.</p>
                                <ul class="mt-2 mb-0">
                                    <li>Courses do not constitute financial, legal, investment, or professional advice.</li>
                                    <li>Content is not a substitute for formal education or professional certification.</li>
                                    <li>We do not guarantee specific outcomes, income, employment, or career advancement.</li>
                                </ul>
                            </div>
                            <p>Learners are responsible for how they apply the knowledge gained.</p>

                            <h2 id="courses"><ion-icon name="school"></ion-icon> 5. Courses & Certificates</h2>
                            <ul>
                                <li>Some courses may be free, while others may be paid.</li>
                                <li>Course availability, structure, and content may change over time.</li>
                                <li>Certificates (where offered) indicate course completion only and do not represent professional accreditation or job guarantees.</li>
                            </ul>

                            <h2 id="jobs"><ion-icon name="briefcase"></ion-icon> 6. Job Listings & Career Info</h2>
                            <p><?php echo htmlspecialchars($site_name); ?> may share job, internship, or career opportunities for informational purposes only. We:</p>
                            <ul>
                                <li>Do not act as a recruitment agency</li>
                                <li>Do not verify or guarantee third-party job postings</li>
                                <li>Are not responsible for hiring decisions or outcomes</li>
                            </ul>
                            <p>Users engage with job listings at their own discretion and risk.</p>

                            <h2 id="use"><ion-icon name="shield"></ion-icon> 7. Acceptable Use</h2>
                            <p>You agree NOT to:</p>
                            <ul>
                                <li>Use the platform for unlawful, harmful, or misleading purposes</li>
                                <li>Post false, abusive, or offensive content (including in Forums)</li>
                                <li>Impersonate others or misrepresent your identity</li>
                                <li>Attempt to gain unauthorized access to the platform</li>
                                <li>Distribute spam, malware, or harmful code</li>
                            </ul>
                            <p>Violations may result in immediate account suspension or termination.</p>

                            <h2 id="ip"><ion-icon name="lock-closed"></ion-icon> 8. Intellectual Property</h2>
                            <p>All platform content (Courses, Text, Videos, Graphics, Logos, Code) are the intellectual property of <?php echo htmlspecialchars($site_name); ?> or its content partners.</p>
                            
                            <div class="do-dont-grid">
                                <div class="do-col">
                                    <h4 class="font-bold mb-2 text-green-700">✅ You May:</h4>
                                    <p class="text-sm">Access content for personal, non-commercial learning.</p>
                                </div>
                                <div class="dont-col">
                                    <h4 class="font-bold mb-2 text-red-700">❌ You May Not:</h4>
                                    <p class="text-sm">Reproduce, distribute, or resell content without permission. Use content for commercial purposes without authorization.</p>
                                </div>
                            </div>

                            <h2 id="thirdparty"><ion-icon name="link"></ion-icon> 9. Third-Party Links</h2>
                            <p>The platform may contain links to third-party websites or tools. We do not control third-party services and are not responsible for their content, policies, or practices. Use of third-party services is at your own risk.</p>

                            <h2 id="availability"><ion-icon name="server"></ion-icon> 10. Platform Availability</h2>
                            <p>We strive to keep the platform available and reliable, but we do not guarantee uninterrupted access. We may perform maintenance, update features, or temporarily suspend access without prior notice when necessary.</p>

                            <h2 id="liability"><ion-icon name="alert-circle"></ion-icon> 11. Limitation of Liability</h2>
                            <p>To the fullest extent permitted by law, <?php echo htmlspecialchars($site_name); ?> shall not be liable for:</p>
                            <ul>
                                <li>Loss of data</li>
                                <li>Loss of income or opportunity</li>
                                <li>Errors or omissions in educational content</li>
                                <li>Decisions made based on platform information</li>
                            </ul>

                            <h2 id="termination"><ion-icon name="close-circle"></ion-icon> 12. Termination</h2>
                            <p>We reserve the right to suspend or terminate accounts that violate these Terms or remove content that breaches platform guidelines. Users may stop using the platform at any time.</p>

                            <h2 id="privacy"><ion-icon name="eye"></ion-icon> 13. Privacy</h2>
                            <p>Your use of <?php echo htmlspecialchars($site_name); ?> is also governed by our <a href="privacy-policy.php" class="text-blue-600 underline">Privacy Policy</a>, which explains how we collect and use personal information.</p>

                            <h2 id="changes"><ion-icon name="refresh"></ion-icon> 14. Changes to Terms</h2>
                            <p>We may update these Terms from time to time. Updates will be posted on this page with a revised “Last updated” date. Continued use of the platform constitutes acceptance of the updated Terms.</p>

                            <h2 id="law"><ion-icon name="book"></ion-icon> 15. Governing Law</h2>
                            <p>These Terms shall be governed by and interpreted in accordance with applicable laws, without regard to conflict of law principles.</p>

                            <h2 id="contact"><ion-icon name="mail"></ion-icon> 16. Contact Information</h2>
                            <div class="legal-box box-info">
                                <p class="mb-1">If you have questions about these Terms, contact us at:</p>
                                <p class="text-xl font-bold"><a href="mailto:<?php echo htmlspecialchars($contact_email); ?>"><?php echo htmlspecialchars($contact_email); ?></a></p>
                            </div>

                        </div>

                        <!-- RIGHT: Navigation Sidebar (Hidden on Mobile) -->
                        <div class="lg:w-1/4 hidden lg:block">
                            <div class="sticky-toc">
                                <h4 class="font-bold text-gray-900 mb-4 uppercase text-xs tracking-wider">Table of Contents</h4>
                                <ul class="space-y-1" uk-scrollspy-nav="closest: li; scroll: true; offset: 120">
                                    <li><a href="#about" class="toc-link">1. About Us</a></li>
                                    <li><a href="#eligibility" class="toc-link">2. Eligibility</a></li>
                                    <li><a href="#accounts" class="toc-link">3. User Accounts</a></li>
                                    <li><a href="#disclaimer" class="toc-link">4. Disclaimer</a></li>
                                    <li><a href="#courses" class="toc-link">5. Courses & Certs</a></li>
                                    <li><a href="#jobs" class="toc-link">6. Job Listings</a></li>
                                    <li><a href="#use" class="toc-link">7. Acceptable Use</a></li>
                                    <li><a href="#ip" class="toc-link">8. Intellectual Property</a></li>
                                    <li><a href="#thirdparty" class="toc-link">9. Third-Party Links</a></li>
                                    <li><a href="#availability" class="toc-link">10. Availability</a></li>
                                    <li><a href="#liability" class="toc-link">11. Liability</a></li>
                                    <li><a href="#termination" class="toc-link">12. Termination</a></li>
                                    <li><a href="#privacy" class="toc-link">13. Privacy</a></li>
                                    <li><a href="#changes" class="toc-link">14. Changes</a></li>
                                    <li><a href="#law" class="toc-link">15. Governing Law</a></li>
                                    <li><a href="#contact" class="toc-link">16. Contact Us</a></li>
                                </ul>
                                
                                <div class="mt-8 pt-8 border-t">
                                    <a href="index.php" class="text-sm font-semibold text-gray-500 hover:text-blue-600 flex items-center transition">
                                        <ion-icon name="arrow-back-outline" class="mr-2"></ion-icon> Back to Home
                                    </a>
                                </div>
                            </div>
                        </div>

                    </div>

                </div>
            </div>
            
            <?php include 'includes/footer_content.php'; ?>
        </div>

        <?php if($is_logged_in) include 'includes/sidebar.php'; ?>
    </div>

    <?php include 'includes/footer.php'; ?>

</body>
</html>