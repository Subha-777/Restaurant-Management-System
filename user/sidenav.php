<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$isUserLoggedIn = isset($_SESSION['user_id']);
$navUsername = $_SESSION['username'] ?? 'Guest';
$currentUserPage = basename($_SERVER['PHP_SELF']);
$navBrandTitle = $navBrandTitle ?? 'DineSphere';
?>
<style>
    :root {
        --bg: #12100e;
        --surface: #1b1714;
        --surface-2: #25201c;
        --text: #f5f2ed;
        --muted: #c2b8ae;
        --accent: #f59e0b;
        --accent-bright: #fbbf24;
        --accent-soft: rgba(245, 158, 11, 0.16);
        --success: #22c55e;
        --danger: #ef4444;
        --border: rgba(255, 255, 255, 0.11);
    }

    html, body {
        max-width: 100%;
        overflow-x: hidden;
    }

    .topbar {
        position: sticky;
        top: 0;
        z-index: 60;
        width: 100%;
        background: rgba(18, 16, 14, 0.9);
        backdrop-filter: blur(14px);
        border-bottom: 1px solid var(--border);
        padding: 12px 0;
    }

    .topbar-inner {
        max-width: 1180px;
        margin: 0 auto;
        padding: 0 20px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
    }

    .topbar-left {
        display: flex;
        align-items: center;
        gap: 14px;
        min-width: 0;
    }

    .hamburger-btn {
        width: 40px;
        height: 40px;
        flex-shrink: 0;
        border-radius: 10px;
        background: var(--surface-2);
        border: 1px solid var(--border);
        display: inline-flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 4.5px;
        cursor: pointer;
        transition: background-color 0.22s ease, border-color 0.22s ease, transform 0.22s ease;
    }

    .hamburger-btn:hover {
        background: #2f2823;
        border-color: rgba(251, 191, 36, 0.5);
        transform: translateY(-1px);
    }

    .hamburger-btn span {
        display: block;
        width: 18px;
        height: 2px;
        background: #ffffff;
        border-radius: 2px;
        transition: transform 0.28s ease, opacity 0.22s ease, background-color 0.22s ease;
    }

    .hamburger-btn:hover span {
        background: var(--accent-bright);
    }

    .hamburger-btn.is-open span:nth-child(1) {
        transform: translateY(6.5px) rotate(45deg);
    }

    .hamburger-btn.is-open span:nth-child(2) {
        opacity: 0;
    }

    .hamburger-btn.is-open span:nth-child(3) {
        transform: translateY(-6.5px) rotate(-45deg);
    }

    .brand-title {
        font-size: 1.28rem;
        font-weight: 700;
        color: #ffffff;
        text-decoration: none;
        letter-spacing: 0.2px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .brand-title span {
        color: var(--accent-bright);
    }

    .topbar-status {
        font-size: 0.88rem;
        color: var(--muted);
        display: flex;
        align-items: center;
        gap: 12px;
        flex-shrink: 0;
    }

    .topbar-status strong { color: #ffffff; }

    .topbar-pill {
        padding: 7px 14px;
        border-radius: 9px;
        background: var(--surface-2);
        border: 1px solid var(--border);
        color: #ffffff;
        text-decoration: none;
        font-weight: 600;
        font-size: 0.86rem;
        transition: border-color 0.2s ease, color 0.2s ease, background-color 0.2s ease;
    }

    .topbar-pill:hover {
        border-color: rgba(251, 191, 36, 0.5);
        color: var(--accent-bright);
        background: #2d2621;
    }

    .drawer-backdrop {
        position: fixed;
        inset: 0;
        z-index: 90;
        background: rgba(0, 0, 0, 0.65);
        backdrop-filter: blur(3px);
        opacity: 0;
        visibility: hidden;
        transition: opacity 0.28s ease, visibility 0.28s ease;
    }

    .drawer-backdrop.is-open {
        opacity: 1;
        visibility: visible;
    }

    .side-drawer {
        position: fixed;
        top: 0;
        left: 0;
        z-index: 100;
        width: 288px;
        max-width: 85vw;
        height: 100vh;
        background: var(--surface);
        border-right: 1px solid var(--border);
        box-shadow: 16px 0 40px rgba(0, 0, 0, 0.55);
        padding: 22px 16px;
        display: flex;
        flex-direction: column;
        gap: 6px;
        overflow-y: auto;
        transform: translateX(-100%);
        transition: transform 0.32s cubic-bezier(0.22, 1, 0.36, 1);
    }

    .side-drawer.is-open {
        transform: translateX(0);
    }

    .drawer-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 0 6px 14px;
        margin-bottom: 6px;
        border-bottom: 1px solid var(--border);
    }

    .drawer-header h2 {
        font-size: 1.12rem;
        color: var(--accent-bright);
    }

    .drawer-close {
        width: 34px;
        height: 34px;
        border-radius: 9px;
        border: 1px solid var(--border);
        background: var(--surface-2);
        color: #ffffff;
        font-size: 1.1rem;
        cursor: pointer;
        transition: background-color 0.2s ease, color 0.2s ease;
    }

    .drawer-close:hover {
        background: var(--danger);
        color: #ffffff;
    }

    .side-link {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 11px 14px;
        border-radius: 11px;
        color: #ffffff;
        text-decoration: none;
        font-size: 0.95rem;
        font-weight: 500;
        transition: background-color 0.2s ease, color 0.2s ease, padding-left 0.2s ease;
    }

    .side-link:hover,
    .side-link.active {
        background: var(--accent-soft);
        color: var(--accent-bright);
        padding-left: 18px;
    }

    .drawer-footer {
        margin-top: auto;
        padding-top: 14px;
        border-top: 1px solid var(--border);
        font-size: 0.84rem;
        color: var(--muted);
    }

    .user-popup {
        display: none;
        position: fixed;
        inset: 0;
        z-index: 120;
        background: rgba(0, 0, 0, 0.7);
        justify-content: center;
        align-items: center;
    }

    .user-popup-box {
        background: var(--surface);
        color: #ffffff;
        border: 1px solid var(--border);
        padding: 24px;
        border-radius: 14px;
        text-align: center;
        width: 320px;
        box-shadow: 0 14px 32px rgba(0, 0, 0, 0.5);
    }

    .user-popup-box button {
        margin: 12px 6px 0;
        padding: 10px 18px;
        border: none;
        border-radius: 8px;
        font-weight: 700;
        cursor: pointer;
    }

    .user-popup-box .btn-login { background: var(--success); color: #0f172a; }
    .user-popup-box .btn-cancel { background: var(--danger); color: #ffffff; }
</style>

<div class="topbar">
    <div class="topbar-inner">
        <div class="topbar-left">
            <button type="button" class="hamburger-btn" id="drawerToggle" aria-label="Toggle navigation menu" aria-expanded="false">
                <span></span>
                <span></span>
                <span></span>
            </button>
            <a href="index.php" class="brand-title">Dine<span>Sphere</span></a>
        </div>
        <div class="topbar-status">
            <?php if ($isUserLoggedIn): ?>
                <span>Hi, <strong><?= htmlspecialchars($navUsername) ?></strong></span>
                <a href="logout.php" class="topbar-pill" style="color:#fca5a5;">Logout</a>
            <?php else: ?>
                <a href="login.php" class="topbar-pill">Login</a>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="drawer-backdrop" id="drawerBackdrop"></div>

<aside class="side-drawer" id="sideDrawer" aria-label="User Navigation">
    <div class="drawer-header">
        <h2>Menu</h2>
        <button type="button" class="drawer-close" id="drawerClose" aria-label="Close menu">&times;</button>
    </div>

    <a href="index.php" class="side-link <?= $currentUserPage === 'index.php' ? 'active' : '' ?>">Home <span>›</span></a>
    <a href="restaurant.php" class="side-link <?= $currentUserPage === 'restaurant.php' ? 'active' : '' ?>">Restaurants <span>›</span></a>
    <a href="index.php#popular-menu" class="side-link">Popular Menu <span>›</span></a>
    <a href="order.php" class="side-link <?= $currentUserPage === 'order.php' ? 'active' : '' ?>">Orders <span>›</span></a>
    <a href="mycart.php" class="side-link <?= $currentUserPage === 'mycart.php' ? 'active' : '' ?>">My Cart <span>›</span></a>
    <a href="reservation.php" class="side-link <?= $currentUserPage === 'reservation.php' ? 'active' : '' ?>">Reservation <span>›</span></a>
    <a href="index.php#about" class="side-link">About <span>›</span></a>
    <a href="index.php#contact" class="side-link">Contact <span>›</span></a>
    <a href="#" class="side-link" onclick="handleFeedbackClick(event)">Feedback <span>›</span></a>
    <?php if ($isUserLoggedIn): ?>
        <a href="myprofile.php" class="side-link <?= $currentUserPage === 'myprofile.php' ? 'active' : '' ?>">My Profile <span>›</span></a>
        <a href="logout.php" class="side-link" style="color:#fca5a5;">Logout <span>›</span></a>
    <?php endif; ?>

    <div class="drawer-footer">
        Tap outside or press Esc to close
    </div>
</aside>

<div id="userLoginPopup" class="user-popup">
    <div class="user-popup-box">
        <p>You need to log in first.</p>
        <button type="button" class="btn-login" onclick="window.location.href='login.php'">Login Here</button>
        <button type="button" class="btn-cancel" onclick="document.getElementById('userLoginPopup').style.display='none'">Cancel</button>
    </div>
</div>

<script>
    (function () {
        const toggleBtn = document.getElementById('drawerToggle');
        const closeBtn = document.getElementById('drawerClose');
        const drawer = document.getElementById('sideDrawer');
        const backdrop = document.getElementById('drawerBackdrop');

        function setDrawerState(open) {
            drawer.classList.toggle('is-open', open);
            backdrop.classList.toggle('is-open', open);
            toggleBtn.classList.toggle('is-open', open);
            toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        if (toggleBtn && drawer && backdrop) {
            toggleBtn.addEventListener('click', () => {
                setDrawerState(!drawer.classList.contains('is-open'));
            });
            if (closeBtn) closeBtn.addEventListener('click', () => setDrawerState(false));
            backdrop.addEventListener('click', () => setDrawerState(false));
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && drawer.classList.contains('is-open')) setDrawerState(false);
            });
            drawer.querySelectorAll('a').forEach(link => {
                link.addEventListener('click', () => setDrawerState(false));
            });
        }
    })();

    function handleFeedbackClick(event) {
        event.preventDefault();
        const isLoggedIn = <?= $isUserLoggedIn ? 'true' : 'false'; ?>;
        if (isLoggedIn) {
            window.location.href = 'feedback.php';
        } else {
            document.getElementById('userLoginPopup').style.display = 'flex';
        }
    }
</script>