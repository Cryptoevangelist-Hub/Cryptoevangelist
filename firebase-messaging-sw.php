<?php
// firebase-messaging-sw.php
header("Content-Type: application/javascript");

// SMARTER FIX: Use the master database connection instead of hardcoding credentials
require_once __DIR__ . '/db.php';

$settings = [];
// Check if connection exists (safeguard)
if (isset($conn)) {
    $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'fb_%' OR setting_key LIKE 'pwa_%'");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
    }
}

// Determine Offline URL
$offline_page = !empty($settings['pwa_offline_page']) ? '/' . $settings['pwa_offline_page'] : '/offline.php';
?>

/* --- HYBRID SERVICE WORKER (PUSH + PWA CACHE) --- */

importScripts('https://www.gstatic.com/firebasejs/8.10.1/firebase-app.js');
importScripts('https://www.gstatic.com/firebasejs/8.10.1/firebase-messaging.js');

const CACHE_NAME = 'crypto-hub-cache-v1';
const OFFLINE_URL = '/offline.php';

// 1. INSTALL: Cache Critical Assets
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => {
            return cache.addAll([
                OFFLINE_URL,
                '/assets/css/style.css',
                '/assets/css/uikit.css',
                '/assets/js/uikit.js',
                '/assets/images/logo.png',
                '/assets/images/favicon.png'
            ]);
        })
    );
    self.skipWaiting();
});

// 2. FETCH: Smart Caching Strategy
self.addEventListener('fetch', (event) => {
    // Only cache GET requests
    if (event.request.method !== 'GET') return;

    event.respondWith(
        fetch(event.request)
        .then((response) => {
            // If online, return response AND cache a copy (Stale-while-revalidate)
            // But don't cache Admin pages or API calls to avoid security issues
            if(event.request.url.indexOf('/admin/') === -1 && event.request.url.indexOf('php') === -1) {
                const resClone = response.clone();
                caches.open(CACHE_NAME).then((cache) => {
                    cache.put(event.request, resClone);
                });
            }
            return response;
        })
        .catch(() => {
            // If offline, check cache
            return caches.match(event.request).then((response) => {
                if (response) {
                    return response;
                }
                // If not in cache and it's a page navigation, show Offline Page
                if (event.request.mode === 'navigate') {
                    return caches.match(OFFLINE_URL);
                }
            });
        })
    );
});

// 3. FIREBASE PUSH LOGIC
const firebaseConfig = {
    apiKey: "<?php echo $settings['fb_api_key'] ?? ''; ?>",
    projectId: "<?php echo $settings['fb_project_id'] ?? ''; ?>",
    messagingSenderId: "<?php echo $settings['fb_messaging_sender_id'] ?? ''; ?>",
    appId: "<?php echo $settings['fb_app_id'] ?? ''; ?>"
};

if (firebaseConfig.apiKey) {
    try {
        firebase.initializeApp(firebaseConfig);
        const messaging = firebase.messaging();

        messaging.onBackgroundMessage((payload) => {
            const notificationTitle = payload.notification.title;
            const notificationOptions = {
                body: payload.notification.body,
                icon: '/assets/images/favicon.png',
                data: { url: payload.data.url }
            };
            return self.registration.showNotification(notificationTitle, notificationOptions);
        });

    } catch(err) {
        console.error("SW Firebase Error:", err);
    }
}

self.addEventListener('notificationclick', function(event) {
    event.notification.close();
    let urlToOpen = event.notification.data.url || '/';
    event.waitUntil(clients.openWindow(urlToOpen));
});