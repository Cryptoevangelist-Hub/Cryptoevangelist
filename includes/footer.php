<?php
// includes/footer.php
$is_admin_dir = (strpos($_SERVER['PHP_SELF'], '/admin/') !== false);
$path_prefix = $is_admin_dir ? '../' : '';

// FETCH FIREBASE CONFIG & VAPID KEY
$fb_config_js = "{}";
$vapid_key = "";

if (isset($conn)) {
    $fb_settings = [];
    $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'fb_%'");
    while ($row = $res->fetch_assoc()) {
        $fb_settings[$row['setting_key']] = $row['setting_value'];
    }

    if (!empty($fb_settings['fb_api_key'])) {
        $config_array = [
            'apiKey'            => $fb_settings['fb_api_key'] ?? '',
            'authDomain'        => $fb_settings['fb_auth_domain'] ?? '',
            'projectId'         => $fb_settings['fb_project_id'] ?? '',
            'storageBucket'     => $fb_settings['fb_storage_bucket'] ?? '',
            'messagingSenderId' => $fb_settings['fb_messaging_sender_id'] ?? '',
            'appId'             => $fb_settings['fb_app_id'] ?? ''
        ];
        $fb_config_js = json_encode($config_array);
        $vapid_key = $fb_settings['fb_vapid_key'] ?? '';
    }
}
?>

   <!-- ================================================== -->
    <!-- PUSH NOTIFICATION PROMPT UI                        -->
    <!-- ================================================== -->
    <style>
        .push-bell-float {
            position: fixed;
            bottom: 20px;
            left: 20px;
            z-index: 9990; /* Below PWA banner but above content */
            display: none; /* Hidden by default */
        }
        .push-btn {
            background: #2563eb;
            color: white;
            width: 56px;
            height: 56px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            box-shadow: 0 4px 15px rgba(37, 99, 235, 0.4);
            cursor: pointer;
            border: none;
            transition: transform 0.2s;
            animation: pulse-blue 2s infinite;
        }
        .push-btn:active { transform: scale(0.95); }
        
        @keyframes pulse-blue {
            0% { box-shadow: 0 0 0 0 rgba(37, 99, 235, 0.7); }
            70% { box-shadow: 0 0 0 10px rgba(37, 99, 235, 0); }
            100% { box-shadow: 0 0 0 0 rgba(37, 99, 235, 0); }
        }
    </style>

    <div id="push-permission-bell" class="push-bell-float">
        <button class="push-btn" onclick="manualRequestPermission()">
            <ion-icon name="notifications"></ion-icon>
        </button>
    </div>

    <!-- ================================================== -->
    <!-- CORE JAVASCRIPT LIBRARIES                          -->
    <!-- ================================================== -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="<?php echo $path_prefix; ?>assets/js/uikit.js"></script>
    <script src="<?php echo $path_prefix; ?>assets/js/tippy.all.min.js"></script>
    <script src="<?php echo $path_prefix; ?>assets/js/simplebar.js"></script>
    <script src="<?php echo $path_prefix; ?>assets/js/custom.js"></script>
    <script src="<?php echo $path_prefix; ?>assets/js/bootstrap-select.min.js"></script>
    <script src="https://unpkg.com/ionicons@5.2.3/dist/ionicons.js"></script>

    <!-- ================================================== -->
    <!-- NIGHT MODE LOGIC                                   -->
    <!-- ================================================== -->
    <script>
        (function (window, document, undefined) {
            'use strict';
            if (!('localStorage' in window)) return;
            
            var nightMode = localStorage.getItem('gmtNightMode');
            if (nightMode) { document.documentElement.className += ' night-mode'; }

            var nightModeBtn = document.querySelector('#night-mode');
            if (nightModeBtn) {
                nightModeBtn.addEventListener('click', function (event) {
                    event.preventDefault();
                    document.documentElement.classList.toggle('night-mode');
                    if (document.documentElement.classList.contains('night-mode')) {
                        localStorage.setItem('gmtNightMode', true);
                    } else {
                        localStorage.removeItem('gmtNightMode');
                    }
                });
            }
        })(window, document);
    </script>

    <!-- ================================================== -->
    <!-- FIREBASE & PWA ENGINE                              -->
    <!-- ================================================== -->
    <script src="https://www.gstatic.com/firebasejs/8.10.1/firebase-app.js"></script>
    <script src="https://www.gstatic.com/firebasejs/8.10.1/firebase-messaging.js"></script>

    <script>
        // Inject PWA Manifest
        var link = document.createElement('link');
        link.rel = 'manifest';
        link.href = '<?php echo $path_prefix; ?>manifest.php';
        document.head.appendChild(link);

        const firebaseConfig = <?php echo $fb_config_js; ?>;
        const vapidKey = "<?php echo $vapid_key; ?>";
        let messaging;

        // 1. Initialize App
        if (firebaseConfig.apiKey) {
            try {
                firebase.initializeApp(firebaseConfig);
                messaging = firebase.messaging();
                
                // Register Service Worker
                if ('serviceWorker' in navigator) {
                    navigator.serviceWorker.register('<?php echo $path_prefix; ?>firebase-messaging-sw.php')
                    .then(function(reg) {
                        messaging.useServiceWorker(reg);
                        // Once registered, check if we need to show the bell
                        checkPermissionStatus();
                    });
                }
            } catch (e) { console.error("Firebase Init Error:", e); }
        }

        // 2. Check Permission Logic
        function checkPermissionStatus() {
            if (Notification.permission === 'granted') {
                // Already allowed? Just ensure token is fresh
                hideBell();
                getAndSaveToken();
            } else if (Notification.permission === 'default') {
                // Not asked yet? Show the Floating Bell
                showBell();
            } else {
                // Denied? Hide bell (don't annoy them)
                hideBell();
            }
        }

        // 3. User Clicked the Bell
        function manualRequestPermission() {
            Notification.requestPermission().then((permission) => {
                if (permission === 'granted') {
                    hideBell();
                    getAndSaveToken();
                    // Show success feedback
                    UIkit.notification({message: 'Notifications Enabled!', status: 'success', pos: 'bottom-left'});
                } else {
                    alert("You blocked notifications. Please reset permissions in your browser settings to enable.");
                }
            });
        }

        // 4. Token Logic
        function getAndSaveToken() {
            if(messaging && vapidKey) {
                messaging.getToken({ vapidKey: vapidKey }).then((currentToken) => {
                    if (currentToken) {
                        saveTokenToDatabase(currentToken);
                    }
                }).catch((err) => console.log('Token Error:', err));
            }
        }

        function saveTokenToDatabase(token) {
            let formData = new FormData();
            formData.append('token', token);
            let saveUrl = '<?php echo $path_prefix; ?>includes/save-token';
            fetch(saveUrl, { method: 'POST', body: formData });
        }
        
        // 5. Foreground Message Handler
        if (messaging) {
            messaging.onMessage((payload) => {
                console.log('Foreground:', payload);
                const title = payload.notification.title;
                const options = {
                    body: payload.notification.body,
                    icon: '/assets/images/favicon.png',
                    image: payload.notification.image
                };
                
                // Try System Notification first (if allowed in OS)
                new Notification(title, options);

                // Fallback to In-App Bubble
                if (typeof UIkit !== 'undefined') {
                    UIkit.notification({
                        message: `<div class='flex items-start'><div class='mr-2 text-2xl'>🔔</div><div><div class='font-bold'>${title}</div><div class='text-sm'>${options.body}</div></div></div>`,
                        status: 'primary',
                        pos: 'top-right',
                        timeout: 7000
                    });
                }
            });
        }

        // UI Helpers
        function showBell() {
            document.getElementById('push-permission-bell').style.display = 'block';
        }
        function hideBell() {
            document.getElementById('push-permission-bell').style.display = 'none';
        }
    </script>
    
    <!-- Include PWA Install Banner -->
    <?php include 'includes/pwa_banner.php'; ?>
    
    <!-- Session Keep-Alive Script -->
    <script>
        // Ping the server every 5 minutes (300,000 ms) to keep session active
        setInterval(function() {
            fetch('<?php echo $path_prefix; ?>keep-alive.php')
                .then(response => {
                    // console.log("Session refreshed"); // Uncomment for debug
                })
                .catch(error => console.error("Keep-alive failed"));
        }, 300000); 
    </script>
	
	<!-- Google tag (gtag.js) -->
<script async src="https://www.googletagmanager.com/gtag/js?id=G-0DVTMXC03E"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());

  gtag('config', 'G-0DVTMXC03E');
</script>

<!-- Matomo -->
<script>
  var _paq = window._paq = window._paq || [];
  /* tracker methods like "setCustomDimension" should be called before "trackPageView" */
  _paq.push(['trackPageView']);
  _paq.push(['enableLinkTracking']);
  (function() {
    var u="//analytics.atuzal.com/";
    _paq.push(['setTrackerUrl', u+'matomo.php']);
    _paq.push(['setSiteId', '1']);
    var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0];
    g.async=true; g.src=u+'matomo.js'; s.parentNode.insertBefore(g,s);
  })();
</script>
<!-- End Matomo Code -->

<!-- EVA AI Chat Assistant -->
<script>
    window.RP_CHAT_ENDPOINT = "https://cryptoevangelist.ai/eva/chat.php";
    window.RP_CHAT_CONFIG = {
        whatsappUrl: "https://wa.me/2348110554568"
    };
</script>
<script src="https://cryptoevangelist.ai/eva/assets/chat.js?v=1" defer></script>
<!-- End EVA AI Chat Assistant -->
</body>
</html>