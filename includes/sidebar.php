<?php
// includes/sidebar.php

// 1. Ensure Session is Started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 2. VISIBILITY CHECK: If user is NOT logged in, stop here.
if (!isset($_SESSION['user_id'])) {
    return; 
}

// 3. Get Current Page for Active Menu Highlighting
$current_page = basename($_SERVER['PHP_SELF']);

// Check for new Badges (unread notifications about badges)
$new_badge_count = 0;
if (isset($conn) && isset($_SESSION['user_id'])) {
    $uid = (int)$_SESSION['user_id'];
    $nb_res = $conn->query("SELECT COUNT(*) FROM notifications WHERE user_id = $uid AND is_read = 0 AND title LIKE 'New Badge%'");
    if ($nb_res) {
        $new_badge_count = (int)$nb_res->fetch_row()[0];
    }
}

// 4. Profile card data (name + avatar). Falls back gracefully if a column doesn't exist.
$side_name   = 'My account';
$side_avatar = 'assets/images/avatars/placeholder.png';
if (isset($conn)) {
    $side_uid = (int)$_SESSION['user_id'];
    $su = $conn->prepare("SELECT * FROM users WHERE id = ?");
    if ($su) {
        $su->bind_param("i", $side_uid);
        $su->execute();
        $side_user = $su->get_result()->fetch_assoc();
        $su->close();
        if (is_array($side_user)) {
            foreach (['full_name', 'fullname', 'name', 'username', 'first_name'] as $k) {
                if (!empty($side_user[$k])) { $side_name = $side_user[$k]; break; }
            }
            if (!empty($side_user['avatar'])) { $side_avatar = $side_user['avatar']; }
        }
    }
}
?>

<div class="sidebar">
    <div class="sidebar_inner" data-simplebar>
        
        <ul>
            <!-- Profile card -->
            <li class="side-profile">
                <a href="profile.php" class="side-profile-link" title="<?php echo htmlspecialchars($side_name); ?>">
                    <img src="<?php echo htmlspecialchars($side_avatar); ?>" alt="" class="side-avatar"
                         onerror="this.onerror=null;this.src='assets/images/avatars/placeholder.png';">
                    <span class="side-profile-text">
                        <strong><?php echo htmlspecialchars($side_name); ?></strong>
                        <small>View profile</small>
                    </span>
                </a>
            </li>

            <!-- ══════════════════════════════════════════
                 1. MY LEARNING
            ══════════════════════════════════════════ -->
            <li class="side-section-header">My Learning</li>

            <!-- Dashboard -->
            <li class="<?php echo ($current_page == 'student-dashboard.php' || $current_page == 'index.php') ? 'active' : ''; ?>">
                <a href="student-dashboard.php" title="Dashboard">
                    <ion-icon name="grid-outline" class="side-icon"></ion-icon>
                    <span> Dashboard </span>
                </a>
            </li>

            <!-- My Roadmap -->
            <li class="<?php echo ($current_page == 'my-path.php' || $current_page == 'learning-path.php') ? 'active' : ''; ?>">
                <a href="my-path.php" title="My Roadmap">
                    <ion-icon name="map-outline" class="side-icon"></ion-icon>
                    <span> My Roadmap </span>
                </a>
            </li>

            <!-- Explore Courses -->
            <li class="<?php echo ($current_page == 'courses.php' || $current_page == 'course-details.php') ? 'active' : ''; ?>">
                <a href="courses.php" title="Explore Courses">
                    <ion-icon name="book-outline" class="side-icon"></ion-icon>
                    <span> Explore Courses </span>
                </a>
            </li>

            <!-- My Courses -->
            <li class="<?php echo ($current_page == 'my-courses.php' || $current_page == 'course-watch.php') ? 'active' : ''; ?>">
                <a href="my-courses.php" title="My Courses">
                    <ion-icon name="play-circle-outline" class="side-icon"></ion-icon>
                    <span> My Courses </span>
                </a> 
            </li>

            <!-- Career Tracks -->
            <li class="<?php echo ($current_page == 'all-paths.php' || $current_page == 'path-setup.php') ? 'active' : ''; ?>">
                <a href="all-paths.php" title="Career Tracks">
                    <ion-icon name="trail-sign-outline" class="side-icon"></ion-icon>
                    <span> Career Tracks </span>
                </a>
            </li>

            <!-- ══════════════════════════════════════════
                 2. RESOURCES & OPPORTUNITIES
            ══════════════════════════════════════════ -->
            <li class="side-section-header">Resources &amp; Opportunities</li>

            <!-- Library -->
            <li class="<?php echo ($current_page == 'books.php' || $current_page == 'book-details.php') ? 'active' : ''; ?>">
                <a href="books.php" title="Library">
                    <ion-icon name="library-outline" class="side-icon"></ion-icon>
                    <span> Library </span>
                </a>
            </li>

            <!-- Earn & Grow -->
            <li class="<?php echo ($current_page == 'articles.php' || $current_page == 'article-read.php') ? 'active' : ''; ?>">
                <a href="articles.php" title="Earn &amp; Grow">
                    <ion-icon name="trending-up-outline" class="side-icon"></ion-icon>
                    <span> Earn &amp; Grow </span>
                </a>
            </li>
            
            <!-- Job Board -->
            <li class="<?php echo ($current_page == 'career.php' || $current_page == 'jobs.php') ? 'active' : ''; ?>">
                <a href="career.php" title="Job Board">
                    <ion-icon name="briefcase-outline" class="side-icon"></ion-icon>
                    <span> Job Board </span>
                </a>
            </li>
        
            <!-- Events & Meetups -->
            <li class="<?php echo ($current_page == 'events.php') ? 'active' : ''; ?>">
                <a href="events.php" title="Events &amp; Meetups">
                    <ion-icon name="calendar-outline" class="side-icon"></ion-icon>
                    <span> Events &amp; Meetups </span>
                </a>
            </li>

            <!-- ══════════════════════════════════════════
                 3. SAVED & COMMUNITY
            ══════════════════════════════════════════ -->
            <li class="side-section-header">Saved &amp; Community</li>

            <?php 
                $is_saved_active = in_array($current_page, ['my-wishlist.php', 'my-bookmarks.php', 'my-jobs.php', 'my-likes.php']); 
            ?>
            <li class="<?php echo $is_saved_active ? 'active-submenu' : ''; ?>">
                <a href="my-wishlist.php" title="My Saved Items">
                    <ion-icon name="bookmark-outline" class="side-icon"></ion-icon>
                    <span> My Saved Items </span>
                </a>
                <ul>
                    <li class="<?php echo ($current_page == 'my-wishlist.php') ? 'active' : ''; ?>">
                        <a href="my-wishlist.php">Saved Courses</a>
                    </li>
                    <li class="<?php echo ($current_page == 'my-jobs.php') ? 'active' : ''; ?>">
                        <a href="my-jobs.php">Saved Jobs</a>
                    </li>
                    <li class="<?php echo ($current_page == 'my-bookmarks.php') ? 'active' : ''; ?>">
                        <a href="my-bookmarks.php">Saved Articles</a>
                    </li>
					
					
                </ul>
            </li>

            <!-- Forum -->
            <li class="<?php echo ($current_page == 'forum.php' || $current_page == 'forum-thread.php' || $current_page == 'forum-create.php') ? 'active' : ''; ?>">
                <a href="forum.php" title="Forum">
                    <ion-icon name="chatbubbles-outline" class="side-icon"></ion-icon>
                    <span> Forum </span>
                </a>
            </li>

            <!-- ══════════════════════════════════════════
                 4. PREFERENCES & SUPPORT
            ══════════════════════════════════════════ -->
            <li class="side-section-header">Account &amp; Support</li>

            <!-- Profile & Badges -->
            <li class="<?php echo ($current_page == 'profile.php') ? 'active' : ''; ?>">
                <a href="profile.php" class="relative" title="Profile">
                    <ion-icon name="person-outline" class="side-icon"></ion-icon>
                    <span> Profile </span>
                    <?php if ($new_badge_count > 0): ?>
                        <span class="side-new-badge">New badge</span>
                    <?php endif; ?>
                </a>
            </li>

            <!-- Settings -->
            <li class="<?php echo ($current_page == 'setting.php') ? 'active' : ''; ?>">
                <a href="setting.php" title="Settings">
                    <ion-icon name="settings-outline" class="side-icon"></ion-icon>
                    <span> Settings </span>
                </a>
            </li>
            
            <!-- Help & Support -->
            <li class="<?php echo ($current_page == 'messages.php') ? 'active' : ''; ?>">
                <a href="messages.php" title="Help &amp; Support">
                    <ion-icon name="help-buoy-outline" class="side-icon"></ion-icon>
                    <span> Help &amp; Support </span>
                </a>
            </li>
        </ul>
        
        <ul class="side_links" data-sub-title="">
            <!-- Dark mode switch -->
            <li>
                <a href="#" id="sideNightToggle" role="switch" aria-checked="false" title="Dark mode">
                    <ion-icon name="moon-outline" class="side-icon"></ion-icon>
                    <span> Dark mode </span>
                    <i class="side-switch" aria-hidden="true"></i>
                </a>
            </li>
            <li class="side-logout">
                <a href="logout.php" title="Logout">
                    <ion-icon name="log-out-outline" class="side-icon"></ion-icon>
                    <span> Logout </span>
                </a>
            </li>
        </ul>

    </div>

    <!-- Mobile Overlay -->
    <div class="side_overly" uk-toggle="target: #wrapper ; cls: is-collapse is-active"></div>
</div>

<!-- ═══════════════════════════════════════════════════════════════
     MOBILE BOTTOM NAVIGATION (phones / small tablets only)
     - hidden on laptops via media query (see CSS)
     - slides away on scroll down, returns on scroll up
     - keeps the "Ask Eva" button from covering "More"
════════════════════════════════════════════════════════════════ -->
<nav class="mobile-bottom-nav" id="mobileBottomNav" aria-label="Main navigation">
    <!-- 1. Home -->
    <?php $is_home = in_array($current_page, ['student-dashboard.php', 'index.php']); ?>
    <a href="student-dashboard.php" class="mobile-nav-item <?php echo $is_home ? 'active' : ''; ?>" <?php echo $is_home ? 'aria-current="page"' : ''; ?>>
        <span class="nav-ico"><ion-icon name="<?php echo $is_home ? 'home' : 'home-outline'; ?>"></ion-icon></span>
        <span class="nav-label">Home</span>
    </a>

    <!-- 2. Courses -->
    <?php $is_courses = in_array($current_page, ['courses.php', 'course-details.php', 'my-courses.php', 'course-watch.php']); ?>
    <a href="courses.php" class="mobile-nav-item <?php echo $is_courses ? 'active' : ''; ?>" <?php echo $is_courses ? 'aria-current="page"' : ''; ?>>
        <span class="nav-ico"><ion-icon name="<?php echo $is_courses ? 'book' : 'book-outline'; ?>"></ion-icon></span>
        <span class="nav-label">Courses</span>
    </a>

    <!-- 3. Library -->
    <?php $is_library = in_array($current_page, ['books.php', 'book-details.php']); ?>
    <a href="books.php" class="mobile-nav-item <?php echo $is_library ? 'active' : ''; ?>" <?php echo $is_library ? 'aria-current="page"' : ''; ?>>
        <span class="nav-ico"><ion-icon name="<?php echo $is_library ? 'library' : 'library-outline'; ?>"></ion-icon></span>
        <span class="nav-label">Library</span>
    </a>

    <!-- 4. Grow (Earn & Opportunities) -->
    <?php $is_grow = in_array($current_page, ['articles.php', 'article-read.php', 'career.php', 'jobs.php']); ?>
    <a href="articles.php" class="mobile-nav-item <?php echo $is_grow ? 'active' : ''; ?>" <?php echo $is_grow ? 'aria-current="page"' : ''; ?>>
        <span class="nav-ico"><ion-icon name="<?php echo $is_grow ? 'trending-up' : 'trending-up-outline'; ?>"></ion-icon></span>
        <span class="nav-label">Grow</span>
    </a>

    <!-- 5. More (opens the full sidebar drawer) -->
    <button type="button" class="mobile-nav-item" id="mobileMoreBtn"
            uk-toggle="target: #wrapper ; cls: is-active"
            aria-expanded="false" aria-label="More menu">
        <span class="nav-ico">
            <ion-icon name="menu-outline"></ion-icon>
            <?php if ($new_badge_count > 0): ?><i class="nav-dot" aria-hidden="true"></i><?php endif; ?>
        </span>
        <span class="nav-label">More</span>
    </button>
</nav>

<style>
    /* ═════════════════════════════════════════════
       Tokens
    ═════════════════════════════════════════════ */
    .sidebar, .mobile-bottom-nav {
        --sb-ink: #0f172a;
        --sb-muted: #64748b;
        --sb-faint: #94a3b8;
        --sb-line: #e8ecf2;
        --sb-soft: #f1f5f9;
        --sb-accent: #2563eb;
        --sb-accent-soft: rgba(37, 99, 235, 0.09);
        --sb-bar: #ffffff;
    }
    html.night-mode .sidebar, html.night-mode .mobile-bottom-nav {
        --sb-ink: #f3f4f6;
        --sb-muted: #9ca3af;
        --sb-faint: #6b7280;
        --sb-line: #374151;
        --sb-soft: #374151;
        --sb-accent: #60a5fa;
        --sb-accent-soft: rgba(96, 165, 250, 0.15);
        --sb-bar: #111827;
    }
    html.night-mode .sidebar {
        background-color: #1f2937 !important;
        border-right: 1px solid #374151 !important;
    }

    /* ═════════════════════════════════════════════
       Sidebar (desktop rail + mobile drawer)
    ═════════════════════════════════════════════ */

    /* Section titles */
    .side-section-header {
        font-size: 11.5px !important;
        font-weight: 700 !important;
        letter-spacing: 0.01em !important;
        text-transform: none !important;
        color: var(--sb-faint) !important;
        padding: 18px 24px 6px !important;
        list-style: none !important;
        pointer-events: none !important;
    }

    /* Menu items */
    .sidebar .sidebar_inner ul li > a {
        position: relative;
        display: flex !important;
        align-items: center;
        gap: 12px;
        margin: 2px 12px !important;
        padding: 9px 12px !important;
        border-radius: 10px !important;
        font-size: 13.5px;
        font-weight: 600;
        line-height: 1.3;
        color: var(--sb-muted) !important;
        text-decoration: none !important;
        transition: background-color .15s ease, color .15s ease;
    }
    .sidebar .sidebar_inner ul li > a .side-icon {
        font-size: 20px;
        flex-shrink: 0;
        color: inherit !important;
    }
    .sidebar .sidebar_inner ul li > a:hover {
        background: var(--sb-soft) !important;
        color: var(--sb-ink) !important;
    }

    /* Active item: tinted pill + accent bar on the edge */
    .sidebar .sidebar_inner ul li.active > a,
    .sidebar .sidebar_inner ul li.active-submenu > a {
        background: var(--sb-accent-soft) !important;
        color: var(--sb-accent) !important;
    }
    .sidebar .sidebar_inner ul li.active > a::before,
    .sidebar .sidebar_inner ul li.active-submenu > a::before {
        content: "";
        position: absolute;
        left: -12px;
        top: 22%;
        bottom: 22%;
        width: 3px;
        border-radius: 0 3px 3px 0;
        background: var(--sb-accent);
    }

    /* Submenu */
    .sidebar ul li ul {
        margin: 2px 0 4px 30px !important;
        padding-left: 0 !important;
        border-left: 1px solid var(--sb-line);
    }
    .sidebar .sidebar_inner ul li ul li > a {
        margin: 1px 12px 1px 8px !important;
        padding: 6px 12px !important;
        font-size: 12.5px !important;
        font-weight: 600;
    }
    .sidebar .sidebar_inner ul li ul li.active > a::before { display: none; }

    /* New-badge pill on Profile */
    .side-new-badge {
        margin-left: auto;
        background: #ef4444;
        color: #fff;
        font-size: 10px;
        font-weight: 700;
        line-height: 1;
        padding: 4px 7px;
        border-radius: 9999px;
    }

    /* Profile card */
    .sidebar .sidebar_inner ul li.side-profile > a.side-profile-link {
        margin: 8px 12px 4px !important;
        padding: 10px !important;
        gap: 12px;
        border: 1px solid var(--sb-line);
        background: transparent;
    }
    .sidebar .sidebar_inner ul li.side-profile > a.side-profile-link:hover { background: var(--sb-soft) !important; }
    .side-avatar {
        width: 38px; height: 38px;
        border-radius: 9999px;
        object-fit: cover;
        flex-shrink: 0;
        background: var(--sb-soft);
    }
    .side-profile-text { display: flex; flex-direction: column; min-width: 0; line-height: 1.25; }
    .side-profile-text strong {
        font-size: 13.5px; font-weight: 700; color: var(--sb-ink);
        white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    }
    .side-profile-text small { font-size: 11.5px; font-weight: 500; color: var(--sb-muted); }

    /* Footer links (dark mode + logout) */
    .sidebar .side_links {
        margin-top: 12px;
        padding-top: 8px;
        border-top: 1px solid var(--sb-line);
    }
    .sidebar .side_links li.side-logout > a:hover {
        background: rgba(239, 68, 68, 0.1) !important;
        color: #ef4444 !important;
    }
    .side-switch {
        margin-left: auto;
        position: relative;
        width: 32px; height: 18px;
        border-radius: 9999px;
        background: var(--sb-line);
        flex-shrink: 0;
        transition: background-color .2s ease;
    }
    .side-switch::after {
        content: "";
        position: absolute;
        top: 2px; left: 2px;
        width: 14px; height: 14px;
        border-radius: 9999px;
        background: #fff;
        box-shadow: 0 1px 2px rgba(0, 0, 0, .25);
        transition: transform .2s ease;
    }
    #sideNightToggle[aria-checked="true"] .side-switch { background: var(--sb-accent); }
    #sideNightToggle[aria-checked="true"] .side-switch::after { transform: translateX(14px); }

    /* Collapsed icon rail on laptops: headers become dividers, extras hide */
    @media (min-width: 1024px) {
        #wrapper.is-collapse .side-section-header {
            font-size: 0 !important;
            line-height: 0 !important;
            padding: 0 !important;
            height: 1px;
            margin: 12px 20px !important;
            background: var(--sb-line);
            overflow: hidden;
        }
        #wrapper.is-collapse .sidebar .sidebar_inner ul li > a {
            justify-content: center;
            margin: 2px 12px !important;
            padding: 10px 0 !important;
        }
        #wrapper.is-collapse .sidebar .sidebar_inner ul li.active > a::before,
        #wrapper.is-collapse .sidebar .sidebar_inner ul li.active-submenu > a::before { left: -12px; }
        #wrapper.is-collapse .side-profile-text,
        #wrapper.is-collapse .side-switch,
        #wrapper.is-collapse .side-new-badge { display: none !important; }
        #wrapper.is-collapse .sidebar .sidebar_inner ul li.side-profile > a.side-profile-link {
            border-color: transparent;
            padding: 6px 0 !important;
        }
    }

    /* ═════════════════════════════════════════════
       Mobile bottom navigation
    ═════════════════════════════════════════════ */
    .mobile-bottom-nav {
        box-sizing: border-box;
        position: fixed;
        left: 0; right: 0; bottom: 0;
        z-index: 999;
        display: flex;
        align-items: stretch;
        justify-content: space-around;
        height: calc(64px + env(safe-area-inset-bottom, 0px));
        padding: 0 4px env(safe-area-inset-bottom, 0px);
        background: rgba(255, 255, 255, 0.9);
        -webkit-backdrop-filter: saturate(180%) blur(14px);
        backdrop-filter: saturate(180%) blur(14px);
        border-top: 1px solid var(--sb-line);
        box-shadow: 0 -6px 20px rgba(15, 23, 42, 0.06);
        transition: transform .28s cubic-bezier(.2, .8, .2, 1), box-shadow .28s ease;
        will-change: transform;
    }
    .mobile-bottom-nav.is-hidden {
        transform: translateY(calc(100% + 12px));
        box-shadow: none;
    }

    .mobile-nav-item {
        position: relative;
        flex: 1;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 3px;
        padding: 6px 0 4px;
        border: 0;
        background: transparent;
        color: var(--sb-muted);
        font-family: inherit;
        font-size: 11px;
        font-weight: 600;
        line-height: 1.1;
        text-decoration: none !important;
        cursor: pointer;
        -webkit-tap-highlight-color: transparent;
        transition: color .15s ease;
    }
    .mobile-nav-item .nav-ico {
        position: relative;
        display: flex;
        align-items: center;
        justify-content: center;
        width: 54px; height: 30px;
        border-radius: 15px;
        transition: background-color .2s ease, transform .15s ease;
    }
    .mobile-nav-item .nav-ico ion-icon { font-size: 22px; }
    .mobile-nav-item:active .nav-ico { transform: scale(.9); }
    .mobile-nav-item.active { color: var(--sb-accent); font-weight: 700; }
    .mobile-nav-item.active .nav-ico { background: var(--sb-accent-soft); }
    .mobile-nav-item.active ion-icon { color: var(--sb-accent); }
    .mobile-nav-item:focus-visible { outline: 2px solid var(--sb-accent); outline-offset: -4px; border-radius: 12px; }

    .nav-dot {
        position: absolute;
        top: 1px; right: 11px;
        width: 9px; height: 9px;
        border-radius: 9999px;
        background: #ef4444;
        box-shadow: 0 0 0 2px var(--sb-bar);
    }

    html.night-mode .mobile-bottom-nav {
        background: rgba(17, 24, 39, 0.9) !important;
        box-shadow: 0 -6px 24px rgba(0, 0, 0, 0.45);
    }

    /* Phones / small tablets: show bar and leave room so content isn't covered */
    @media (max-width: 1023.98px) {
        body { padding-bottom: calc(72px + env(safe-area-inset-bottom, 0px)) !important; }
    }
    /* Laptops and desktops: no bottom bar at all */
    @media (min-width: 1024px) {
        .mobile-bottom-nav { display: none !important; }
    }

    @media (prefers-reduced-motion: reduce) {
        .mobile-bottom-nav, .mobile-nav-item, .nav-ico, .side-switch, .side-switch::after { transition: none !important; }
    }
</style>

<script>
(function () {
    'use strict';

    /* ── Dark mode switch (works with the site's existing night-mode flag) ── */
    var nightBtn = document.getElementById('sideNightToggle');
    if (nightBtn) {
        nightBtn.setAttribute('aria-checked', document.documentElement.classList.contains('night-mode') ? 'true' : 'false');
        nightBtn.addEventListener('click', function (e) {
            e.preventDefault();
            var on = document.documentElement.classList.toggle('night-mode');
            try {
                if (on) localStorage.setItem('gmtNightMode', 'true');
                else localStorage.removeItem('gmtNightMode');
            } catch (err) {}
            nightBtn.setAttribute('aria-checked', on ? 'true' : 'false');
        });
    }

    var nav = document.getElementById('mobileBottomNav');
    if (!nav) return;

    /* If "Ask Eva" isn't auto-detected, put its CSS selector here, e.g. '#eva-launcher' */
    var EVA_SELECTOR = '';

    var wrapper = document.getElementById('wrapper');
    var moreBtn = document.getElementById('mobileMoreBtn');
    var mq = window.matchMedia('(max-width: 1023.98px)');
    var hidden = false;
    var eva = null;

    /* ── Keep the "Ask Eva" button above the bar (and drop it when the bar hides) ── */
    function applyLift() {
        var lift = (mq.matches && !hidden) ? Math.round(nav.getBoundingClientRect().height) : 0;
        document.documentElement.style.setProperty('--bnav-offset', lift + 'px'); // also usable from your own CSS
        if (eva) eva.style.setProperty('translate', '0 ' + (-lift) + 'px');
    }

    function fixedAncestor(el) {
        while (el && el !== document.body && el !== document.documentElement) {
            if (window.getComputedStyle(el).position === 'fixed') return el;
            el = el.parentElement;
        }
        return null;
    }

    // Finds whatever floating widget is physically sitting on top of the bar.
    // Works with any selector, iframes and shadow DOM, because it asks the browser
    // "what is on top at the centre of each tab?" instead of searching for text.
    function findEva() {
        if (EVA_SELECTOR) return document.querySelector(EVA_SELECTOR);
        if (!mq.matches || hidden || !document.elementsFromPoint) return null;
        if (wrapper && wrapper.classList.contains('is-active')) return null; // drawer open

        var navRect = nav.getBoundingClientRect();
        var y = navRect.top + 26;
        var items = nav.querySelectorAll('.mobile-nav-item');

        for (var i = 0; i < items.length; i++) {
            var r = items[i].getBoundingClientRect();
            var stack = document.elementsFromPoint(r.left + r.width / 2, y);
            for (var j = 0; j < stack.length; j++) {
                var el = stack[j];
                if (nav.contains(el)) break;                       // reached the bar: nothing covers this tab
                if (el.closest('.sidebar, .side_overly')) continue; // never touch the drawer
                var fx = fixedAncestor(el);
                if (!fx || nav.contains(fx)) continue;
                var b = fx.getBoundingClientRect();
                if (b.width > window.innerWidth * 0.8 || b.height > window.innerHeight * 0.5) continue; // skip modals/overlays
                return fx;
            }
        }
        return null;
    }

    function bindEva() {
        var found = findEva();
        if (!found) return false;
        eva = found;
        var t = window.getComputedStyle(eva).transition;
        eva.style.transition = ((t && !/^all 0s/.test(t)) ? t + ', ' : '') + 'translate .28s cubic-bezier(.2,.8,.2,1)';
        applyLift();
        return true;
    }

    // Eva lives in a shadow DOM (#rp-eva-host), so page CSS can't reach it. CSS variables DO cross
    // the shadow boundary, so we inject one rule into its shadow root that reads --bnav-offset.
    var shadowBound = false;
    function bindEvaShadow() {
        if (shadowBound) return true;
        var host = document.getElementById('rp-eva-host');
        if (!host || !host.shadowRoot) return false;
        var st = document.createElement('style');
        st.setAttribute('data-bnav', '');
        st.textContent =
            '.rp-launcher{translate:0 calc(var(--bnav-offset,0px) * -1);' +
            'transition:translate .28s cubic-bezier(.2,.8,.2,1),transform .2s ease,box-shadow .2s ease,background-color .2s ease;}' +
            '.rp-root[data-open="true"] .rp-launcher{translate:0 0;}';
        host.shadowRoot.appendChild(st);
        shadowBound = true;
        applyLift();
        return true;
    }
    function bindAny() { return !!eva || bindEvaShadow() || bindEva(); }

    // The chat widget loads after this script, so keep looking for ~20 seconds
    var tries = 0;
    (function poll() {
        if (bindAny() || ++tries > 40) return;
        setTimeout(poll, 500);
    })();
    window.addEventListener('load', bindAny);
    window.addEventListener('pageshow', bindAny);

    /* ── Hide on scroll down, show on scroll up / near top / near bottom ── */
    function setHidden(h) {
        if (h === hidden) return;
        hidden = h;
        nav.classList.toggle('is-hidden', h);
        applyLift();
    }

    var lastY = window.pageYOffset || 0;
    var ticking = false;
    var THRESHOLD = 10;

    window.addEventListener('scroll', function () {
        if (ticking || !mq.matches) return;
        ticking = true;
        window.requestAnimationFrame(function () {
            var y = Math.max(0, window.pageYOffset || 0);
            var nearBottom = y + window.innerHeight >= document.documentElement.scrollHeight - 80;
            var dy = y - lastY;
            if (y <= 10 || nearBottom) {
                setHidden(false);
                lastY = y;
            } else if (Math.abs(dy) > THRESHOLD) {
                setHidden(dy > 0);
                lastY = y;
            }
            ticking = false;
        });
    }, { passive: true });

    /* ── Tuck the bar away while typing so it never floats over the keyboard ── */
    var fieldSel = 'input, textarea, select, [contenteditable="true"]';
    document.addEventListener('focusin', function (e) {
        if (mq.matches && e.target.matches && e.target.matches(fieldSel)) setHidden(true);
    });
    document.addEventListener('focusout', function () {
        setTimeout(function () {
            var a = document.activeElement;
            if (!(a && a.matches && a.matches(fieldSel))) setHidden(false);
        }, 120);
    });

    /* ── "More" reflects drawer state; Escape closes the drawer ── */
    function syncDrawer() {
        var open = mq.matches && wrapper && wrapper.classList.contains('is-active');
        if (moreBtn) {
            moreBtn.classList.toggle('active', !!open);
            moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }
    if (wrapper) {
        new MutationObserver(syncDrawer).observe(wrapper, { attributes: true, attributeFilter: ['class'] });
    }
    syncDrawer();

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && mq.matches && wrapper && wrapper.classList.contains('is-active')) {
            var overlay = document.querySelector('.side_overly');
            if (overlay) overlay.click();
        }
    });

    function onViewportChange() {
        if (!mq.matches) setHidden(false);
        applyLift();
        syncDrawer();
    }
    window.addEventListener('resize', onViewportChange);
    window.addEventListener('orientationchange', onViewportChange);

    applyLift();
})();
</script>