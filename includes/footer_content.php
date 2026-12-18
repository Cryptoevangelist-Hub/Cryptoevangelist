<?php
// Fetch social links securely for the footer
$socials = [
    'social_youtube'   => '',
    'social_tiktok'    => '',
    'social_whatsapp'  => '',
    'social_instagram' => '',
    'social_x'         => '',
    'social_linkedin'  => ''
];

if (isset($conn)) {
    $soc_res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'social_%'");
    if ($soc_res) {
        while ($row = $soc_res->fetch_assoc()) {
            $socials[$row['setting_key']] = $row['setting_value'];
        }
    }
}
?>
<footer class="lg:mt-28 mt-10 bg-white border-t border-gray-100 pt-16 pb-8 px-6 lg:px-12">
    <div class="max-w-6xl mx-auto">
        <!-- Main Footer Grid -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-12 mb-16">
            
            <!-- Column 1: Brand -->
            <div class="space-y-4">
                <div class="flex items-center gap-2">
                     <img src="<?php echo (isset($site_logo) && !empty($site_logo)) ? htmlspecialchars($site_logo) : 'assets/images/logo.png'; ?>" alt="Logo" class="h-8 w-auto object-contain">
                </div>
                <p class="text-gray-500 text-sm leading-relaxed max-w-xs">
                    Practical Web3 and digital skills education designed to help you build real-world opportunities.
                </p>
            </div>

            <!-- Column 2: Learning -->
            <div>
                <h4 class="font-bold text-gray-900 mb-6">Learning</h4>
                <ul class="space-y-4 text-sm text-gray-500">
                    <li><a href="courses.php" class="hover:text-blue-600 transition">Courses</a></li>
                    <li><a href="courses.php?category=Web3+Careers" class="hover:text-blue-600 transition">Web3 Careers</a></li>
                    <li><a href="courses.php?category=earn+in+Crypto" class="hover:text-blue-600 transition">Earning in Web3</a></li>
                    <li><a href="all-paths.php" class="hover:text-blue-600 transition">Career Tracks</a></li>
                </ul>
            </div>

            <!-- Column 3: Platform -->
            <div>
                <h4 class="font-bold text-gray-900 mb-6">Platform</h4>
                <ul class="space-y-4 text-sm text-gray-500">
                    <li><a href="about-us.php" class="hover:text-blue-600 transition">About Us</a></li>
                    <li><a href="https://linktr.ee/cryptoevangelist.ai" target="_blank" class="hover:text-blue-600 transition">Community</a></li>
                    <li><a href="collaborate.php" class="hover:text-blue-600 transition">Collaborate With Us</a></li>
                    <li><a href="https://www.tiktok.com/@cryptoevangelist76?_r=1&_t=ZS-95MUGaz5FFF" target="_blank" class="hover:text-blue-600 transition">Events &amp; Workshops</a></li>
                </ul>
            </div>

            <!-- Column 4: Resources -->
            <div>
                <h4 class="font-bold text-gray-900 mb-6">Resources</h4>
                <ul class="space-y-4 text-sm text-gray-500">
                    <li><a href="articles.php" class="hover:text-blue-600 transition">Blog</a></li>
                    <!-- ✅ VERIFY CERTIFICATE PUBLIC LINK -->
                    <li><a href="verify-certificate.php" class="hover:text-blue-600 transition font-semibold text-blue-600 flex items-center gap-1.5"><ion-icon name="shield-checkmark-outline"></ion-icon> Verify Certificate</a></li>
                    <li><a href="index.php#faq" class="hover:text-blue-600 transition">FAQs</a></li>
                    <li><a href="terms.php" class="hover:text-blue-600 transition">Terms of Use</a></li>
                    <li><a href="privacy-policy.php" class="hover:text-blue-600 transition">Privacy Policy</a></li>
                    <li class="pt-2">
                        <a href="mailto:support@cryptoevangelist.ai" class="text-blue-600 font-medium hover:underline">
                            support@cryptoevangelist.ai
                        </a>
                    </li>
                </ul>
            </div>

        </div>

        <!-- Bottom Bar (With EzySwap Ownership) -->
        <div class="border-t border-gray-100 pt-8 flex flex-col md:flex-row justify-between items-center gap-6">
            <div class="text-sm text-gray-400 text-center md:text-left space-y-1">
                <p>&copy; <?php echo date('Y'); ?> Crypto Evangelist Hub. All rights reserved.</p>
                <p class="text-gray-600">A product of <strong class="text-gray-800 font-bold">EzySwap Solutions Limited</strong>.</p>
                <p class="text-gray-500 text-xs">Built for learners across emerging markets 🌍</p>
            </div>

            <!-- Social Icons -->
            <div class="flex items-center gap-6 text-gray-400">
                <?php if (!empty($socials['social_x'])): ?>
                    <a href="<?php echo htmlspecialchars($socials['social_x']); ?>" target="_blank" class="hover:text-gray-900 transition text-xl" title="X (Twitter)"><ion-icon name="logo-twitter"></ion-icon></a>
                <?php endif; ?>
                
                <?php if (!empty($socials['social_linkedin'])): ?>
                    <a href="<?php echo htmlspecialchars($socials['social_linkedin']); ?>" target="_blank" class="hover:text-gray-900 transition text-xl" title="LinkedIn"><ion-icon name="logo-linkedin"></ion-icon></a>
                <?php endif; ?>
                
                <?php if (!empty($socials['social_tiktok'])): ?>
                    <a href="<?php echo htmlspecialchars($socials['social_tiktok']); ?>" target="_blank" class="hover:text-gray-900 transition text-xl" title="TikTok"><ion-icon name="logo-tiktok"></ion-icon></a>
                <?php endif; ?>
                
                <?php if (!empty($socials['social_youtube'])): ?>
                    <a href="<?php echo htmlspecialchars($socials['social_youtube']); ?>" target="_blank" class="hover:text-gray-900 transition text-xl" title="YouTube"><ion-icon name="logo-youtube"></ion-icon></a>
                <?php endif; ?>
                
                <?php if (!empty($socials['social_whatsapp'])): ?>
                    <a href="<?php echo htmlspecialchars($socials['social_whatsapp']); ?>" target="_blank" class="hover:text-gray-900 transition text-xl" title="WhatsApp"><ion-icon name="logo-whatsapp"></ion-icon></a>
                <?php endif; ?>
                
                <?php if (!empty($socials['social_instagram'])): ?>
                    <a href="<?php echo htmlspecialchars($socials['social_instagram']); ?>" target="_blank" class="hover:text-gray-900 transition text-xl" title="Instagram"><ion-icon name="logo-instagram"></ion-icon></a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</footer>