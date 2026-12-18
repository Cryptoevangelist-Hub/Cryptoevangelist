<?php
session_start();
require_once 'db.php';

// 1. User State
$is_logged_in = isset($_SESSION['user_id']);

// 2. Fetch Settings (For Contact Email)
$contact_email = "support@site.sumilabec.com"; // Default
if (isset($conn)) {
    $res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contact_email'");
    if ($res->num_rows > 0) $contact_email = $res->fetch_row()[0];
}
?>

<!DOCTYPE html>
<html lang="en">
<head> 
    <title>Privacy Policy - Crypto Evangelist Hub</title>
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
        .prose p { margin-bottom: 1.2em; line-height: 1.7; color: #4b5563; }
        .prose h2 { font-weight: 700; color: #111827; margin-top: 2.5em; margin-bottom: 0.8em; font-size: 1.5rem; scroll-margin-top: 100px; }
        .prose h3 { font-weight: 600; color: #374151; margin-top: 1.5em; margin-bottom: 0.5em; font-size: 1.1rem; }
        .prose ul { list-style: disc; padding-left: 1.5em; margin-bottom: 1.5em; color: #4b5563; }
        .prose li { margin-bottom: 0.5em; }
        
        /* Sticky Sidebar for Desktop */
        .sticky-toc { position: sticky; top: 100px; }
        .toc-link { display: block; padding: 6px 0; color: #6b7280; font-size: 0.9rem; transition: all 0.2s; border-left: 2px solid transparent; padding-left: 15px; }
        .toc-link:hover, .toc-link.uk-active { color: #2563eb; border-left-color: #2563eb; font-weight: 500; }

        /* Night Mode */
        html.night-mode body, html.night-mode .bg-white { background-color: #1f2937 !important; color: #f3f4f6 !important; }
        html.night-mode .prose p, html.night-mode .prose ul { color: #d1d5db !important; }
        html.night-mode .prose h2, html.night-mode .prose h3 { color: #fff !important; }
        html.night-mode .toc-link { color: #9ca3af; }
        html.night-mode .toc-link:hover, html.night-mode .toc-link.uk-active { color: #60a5fa; border-left-color: #60a5fa; }
    </style>
    <script>if(localStorage.getItem('gmtNightMode')) document.documentElement.className += ' night-mode';</script>
</head>

<body>

    <div id="wrapper" class="<?php echo $is_logged_in ? 'is-verticle' : ''; ?>">

        <?php include 'includes/header.php'; ?>

        <div class="main_content">
            <div class="container">

                <div class="max-w-5xl mx-auto">
                    
                    <!-- Header -->
                    <div class="text-center mb-12 border-b pb-10">
                        <h1 class="text-4xl font-extrabold tracking-tight mb-4">Privacy Policy</h1>
                        <p class="text-gray-500">Last Updated: <?php echo date("F d, Y"); ?></p>
                    </div>

                    <div class="lg:flex lg:space-x-12">
                        
                        <!-- LEFT: Content -->
                        <div class="lg:w-3/4 prose">
                            
                            <p class="text-lg leading-relaxed">
                                <strong>Crypto Evangelist Hub</strong> (“we,” “our,” or “us”) is committed to protecting your privacy. This Privacy Policy explains how we collect, use, disclose, and safeguard your information when you visit or use our website, platform, courses, and services (collectively, the “Services”).
                            </p>
                            <p>
                                By accessing or using Crypto Evangelist Hub, you agree to the collection and use of information in accordance with this Privacy Policy.
                            </p>

                            <h2 id="collect">1. Information We Collect</h2>
                            <p>We collect information to provide and improve our educational services.</p>
                            
                            <h3>a. Personal Information</h3>
                            <p>We may collect personal information that you voluntarily provide, including:</p>
                            <ul>
                                <li>Name</li>
                                <li>Email address</li>
                                <li>Username or profile information</li>
                                <li>Educational interests</li>
                                <li>Account login credentials</li>
                                <li>Communication preferences</li>
                            </ul>

                            <h3>b. Usage and Technical Information</h3>
                            <p>When you use our platform, we may automatically collect:</p>
                            <ul>
                                <li>IP address</li>
                                <li>Browser type and version</li>
                                <li>Device information</li>
                                <li>Pages visited and time spent</li>
                                <li>Referring URLs</li>
                                <li>Cookies and similar technologies</li>
                            </ul>

                            <h3>c. Course and Learning Data</h3>
                            <p>We may collect information related to your learning activity, such as:</p>
                            <ul>
                                <li>Courses enrolled in</li>
                                <li>Progress and completion status</li>
                                <li>Assessments or submitted content (if applicable)</li>
                            </ul>

                            <h2 id="usage">2. How We Use Your Information</h2>
                            <p>We use collected information for the following purposes:</p>
                            <ul>
                                <li>To provide access to courses and educational content</li>
                                <li>To manage user accounts and platform functionality</li>
                                <li>To improve our platform, content, and user experience</li>
                                <li>To communicate updates, announcements, or support responses</li>
                                <li>To monitor usage and prevent abuse or misuse</li>
                                <li>To comply with legal obligations</li>
                            </ul>
                            <p><strong>We do not sell personal data to third parties.</strong></p>

                            <h2 id="cookies">3. Cookies and Tracking Technologies</h2>
                            <p>Crypto Evangelist Hub uses cookies and similar technologies to:</p>
                            <ul>
                                <li>Understand how users interact with the platform</li>
                                <li>Improve site performance and functionality</li>
                                <li>Enable analytics and reporting</li>
                            </ul>
                            <p>You can control or disable cookies through your browser settings. However, some features may not function properly without cookies.</p>

                            <h2 id="third-party">4. Google Analytics and Third-Party Services</h2>
                            <p>We may use third-party services such as:</p>
                            <ul>
                                <li>Google Analytics</li>
                                <li>Hosting and infrastructure providers</li>
                                <li>Email communication tools</li>
                            </ul>
                            <p>These services may collect information in accordance with their own privacy policies. Crypto Evangelist Hub does not control how third-party services process data once collected. Google’s use of data collected through Google Analytics is governed by Google’s Privacy Policy.</p>

                            <h2 id="sharing">5. Data Sharing and Disclosure</h2>
                            <p>We may share information only in the following situations:</p>
                            <ul>
                                <li>With service providers who assist in operating the platform</li>
                                <li>When required by law, regulation, or legal process</li>
                                <li>To protect the rights, safety, and security of users or the platform</li>
                            </ul>
                            <p>We do not share data for advertising profiling or financial targeting.</p>

                            <h2 id="disclaimer">6. Educational and Job Listings Disclaimer</h2>
                            <p>Crypto Evangelist Hub provides educational content and shares job or internship opportunities for informational purposes only. We:</p>
                            <ul>
                                <li>Do not act as a recruitment agency</li>
                                <li>Do not guarantee employment</li>
                                <li>Are not responsible for third-party job postings or hiring outcomes</li>
                            </ul>

                            <h2 id="security">7. Data Security</h2>
                            <p>We take reasonable measures to protect your information, including secure servers, access controls, and regular platform monitoring. However, no method of transmission over the internet is completely secure, and we cannot guarantee absolute security.</p>

                            <h2 id="retention">8. Data Retention</h2>
                            <p>We retain personal information only as long as necessary to provide educational services, meet legal or regulatory requirements, and resolve disputes or enforce agreements. Users may request deletion of their data.</p>

                            <h2 id="children">9. Children’s Privacy</h2>
                            <p>Crypto Evangelist Hub is not intended for children under the age of 13. We do not knowingly collect personal data from children. If you believe a child has provided us with personal information, please contact us for removal.</p>

                            <h2 id="rights">10. Your Rights</h2>
                            <p>Depending on your location, you may have rights to:</p>
                            <ul>
                                <li>Access your personal data</li>
                                <li>Correct inaccurate information</li>
                                <li>Request deletion of your data</li>
                                <li>Withdraw consent for data processing</li>
                            </ul>
                            <p>To exercise these rights, contact us at the email address below.</p>

                            <h2 id="changes">11. Changes to This Privacy Policy</h2>
                            <p>We may update this Privacy Policy periodically. Any changes will be posted on this page with an updated “Last updated” date. Continued use of the platform after changes constitutes acceptance of the revised policy.</p>

                            <h2 id="contact">12. Contact Information</h2>
                            <p>If you have questions or concerns about this Privacy Policy, please contact us at:</p>
                            <div class="bg-gray-100 p-6 rounded-md border-l-4 border-blue-600 mt-4">
                                <p class="mb-1 font-bold text-gray-800">Crypto Evangelist Hub Support</p>
                                <p class="text-blue-600"><a href="mailto:<?php echo htmlspecialchars($contact_email); ?>"><?php echo htmlspecialchars($contact_email); ?></a></p>
                            </div>

                        </div>

                        <!-- RIGHT: Navigation Sidebar (Hidden on Mobile) -->
                        <div class="lg:w-1/4 hidden lg:block">
                            <div class="sticky-toc">
                                <h4 class="font-bold text-gray-900 mb-4">On this page</h4>
                                <ul class="space-y-1" uk-scrollspy-nav="closest: li; scroll: true; offset: 120">
                                    <li><a href="#collect" class="toc-link">1. Information Collection</a></li>
                                    <li><a href="#usage" class="toc-link">2. How We Use Info</a></li>
                                    <li><a href="#cookies" class="toc-link">3. Cookies & Tracking</a></li>
                                    <li><a href="#third-party" class="toc-link">4. Third-Party Services</a></li>
                                    <li><a href="#sharing" class="toc-link">5. Data Sharing</a></li>
                                    <li><a href="#disclaimer" class="toc-link">6. Job Disclaimer</a></li>
                                    <li><a href="#security" class="toc-link">7. Data Security</a></li>
                                    <li><a href="#retention" class="toc-link">8. Data Retention</a></li>
                                    <li><a href="#rights" class="toc-link">10. Your Rights</a></li>
                                    <li><a href="#contact" class="toc-link">12. Contact Us</a></li>
                                </ul>
                                
                                <div class="mt-8 pt-8 border-t">
                                    <a href="index.php" class="text-sm font-semibold text-gray-500 hover:text-blue-600 flex items-center">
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