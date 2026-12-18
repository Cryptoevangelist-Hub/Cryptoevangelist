<?php
// includes/pwa_banner.php
// Fetch Settings if not already available
if(!isset($settings['pwa_status'])) {
    $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'pwa_%'");
    while($row = $res->fetch_assoc()) $settings[$row['setting_key']] = $row['setting_value'];
}

// Only render if enabled
if (($settings['pwa_status'] ?? '0') === '1'):
    $position_class = ($settings['pwa_position'] == 'top') ? 'top-0 rounded-b-xl' : 'bottom-0 rounded-t-xl';
    $icon_path = $settings['pwa_icon_192'] ?? 'assets/images/logo.png';
?>

<!-- PWA BANNER UI -->
<div id="pwa-install-banner" class="fixed <?php echo $position_class; ?> left-0 right-0 bg-white shadow-2xl z-[9999] p-4 hidden transform transition-transform duration-300 md:w-96 md:left-auto md:right-4 md:rounded-xl md:bottom-4 md:top-auto border border-gray-100">
    <div class="flex items-center justify-between">
        <div class="flex items-center space-x-3">
            <img src="<?php echo $icon_path; ?>" class="w-12 h-12 rounded-lg shadow-sm">
            <div>
    <h4 class="font-bold text-gray-800 text-sm">Install <?php echo $settings['pwa_short_name']; ?></h4>
    <p class="text-xs text-gray-500"><?php echo !empty($settings['pwa_install_text']) ? htmlspecialchars($settings['pwa_install_text']) : 'Get the app for a better experience'; ?></p>
</div>
        </div>
        <div class="flex items-center space-x-2">
            <button id="pwa-close-btn" class="text-gray-400 hover:text-gray-600 p-2">
                <ion-icon name="close" class="text-xl"></ion-icon>
            </button>
            <button id="pwa-install-btn" class="bg-blue-600 text-white text-xs font-bold px-4 py-2 rounded-full shadow-md hover:bg-blue-700 transition">
                INSTALL
            </button>
        </div>
    </div>
</div>

<!-- IOS INSTRUCTION MODAL -->
<div id="ios-install-modal" class="fixed inset-0 bg-black bg-opacity-80 z-[10000] hidden flex items-center justify-center p-4">
    <div class="bg-white rounded-xl max-w-sm w-full p-6 text-center relative">
        <button onclick="document.getElementById('ios-install-modal').classList.add('hidden')" class="absolute top-3 right-3 text-gray-400">
            <ion-icon name="close-circle" class="text-2xl"></ion-icon>
        </button>
        
        <img src="<?php echo $icon_path; ?>" class="w-16 h-16 mx-auto rounded-xl shadow-lg mb-4">
        <h3 class="text-lg font-bold mb-2">Install for iPhone</h3>
        <p class="text-sm text-gray-600 mb-6"><?php echo !empty($settings['pwa_install_text']) ? htmlspecialchars($settings['pwa_install_text']) : 'Install this application on your home screen for quick and easy access.'; ?></p>
        
        <div class="space-y-4 text-left bg-gray-50 p-4 rounded-lg">
            <div class="flex items-center text-sm">
                <span class="w-6 font-bold text-blue-600">1</span>
                <span>Tap the <strong class="text-blue-600">Share</strong> button <ion-icon name="share-outline" class="align-middle"></ion-icon> below.</span>
            </div>
            <div class="flex items-center text-sm">
                <span class="w-6 font-bold text-blue-600">2</span>
                <span>Scroll down & select <strong class="text-gray-800">Add to Home Screen</strong> <ion-icon name="add-circle-outline" class="align-middle"></ion-icon>.</span>
            </div>
        </div>
        <div class="mt-4 text-xs text-gray-400">Tap arrow below to start</div>
        <div class="animate-bounce mt-2 text-blue-600 text-xl"><ion-icon name="arrow-down"></ion-icon></div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        let deferredPrompt;
        const banner = document.getElementById('pwa-install-banner');
        const installBtn = document.getElementById('pwa-install-btn');
        const closeBtn = document.getElementById('pwa-close-btn');
        const iosModal = document.getElementById('ios-install-modal');
        
        // Smart Check: Don't show if recently closed
        const isClosed = localStorage.getItem('pwa_banner_closed');
        if(isClosed && (new Date().getTime() - isClosed) < 86400000) { // 24 Hours
            return; 
        }

        // Detect iOS
        const isIos = /iphone|ipad|ipod/.test( window.navigator.userAgent.toLowerCase() );
        const isInStandaloneMode = ('standalone' in window.navigator) && (window.navigator.standalone);

        // LOGIC FOR ANDROID (Chrome/Edge)
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;
            banner.classList.remove('hidden'); // Show Banner
            
            installBtn.addEventListener('click', () => {
                banner.classList.add('hidden');
                deferredPrompt.prompt();
                deferredPrompt.userChoice.then((choiceResult) => {
                    if (choiceResult.outcome === 'accepted') {
                        console.log('User accepted the A2HS prompt');
                    }
                    deferredPrompt = null;
                });
            });
        });

        // LOGIC FOR IOS (Safari)
        if (isIos && !isInStandaloneMode) {
            banner.classList.remove('hidden');
            installBtn.addEventListener('click', () => {
                banner.classList.add('hidden');
                iosModal.classList.remove('hidden'); // Show iOS instructions
            });
        }

        // Close Handler
        closeBtn.addEventListener('click', () => {
            banner.classList.add('hidden');
            // Save current time to localStorage to hide for 24h
            localStorage.setItem('pwa_banner_closed', new Date().getTime());
        });

        // Hide if already installed (App Mode)
        if (window.matchMedia('(display-mode: standalone)').matches) {
            banner.classList.add('hidden');
        }
    });
</script>
<?php endif; ?>