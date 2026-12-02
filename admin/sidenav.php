<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$currentAdminPage = basename($_SERVER['PHP_SELF']);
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
        --danger: #ef4444;
        --border: rgba(255, 255, 255, 0.11);
    }

    .topbar {
        position: sticky;
        top: 0;
        z-index: 60;
        background: rgba(18, 16, 14, 0.92);
        backdrop-filter: blur(12px);
        border-bottom: 1px solid var(--border);
        padding: 14px 20px;
    }

    .topbar-inner {
        max-width: 1180px;
        margin: 0 auto;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
    }

    .topbar-left {
        display: flex;
        align-items: center;
        gap: 14px;
    }

    .hamburger-btn {
        width: 42px;
        height: 42px;
        border-radius: 11px;
        background: var(--surface-2);
        border: 1px solid var(--border);
        color: #ffffff;
        display: inline-flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 5px;
        cursor: pointer;
        transition: background-color 0.22s ease, border-color 0.22s ease, transform 0.22s ease;
    }

    .hamburger-btn:hover {
        background: #2f2823;
        border-color: rgba(251, 191, 36, 0.45);
        transform: translateY(-1px);
    }

    .hamburger-btn span {
        display: block;
        width: 19px;
        height: 2px;
        background: #ffffff;
        border-radius: 2px;
        transition: transform 0.28s ease, opacity 0.25s ease, background-color 0.22s ease;
    }

    .hamburger-btn:hover span {
        background: var(--accent-bright);
    }

    .hamburger-btn.is-open span:nth-child(1) {
        transform: translateY(7px) rotate(45deg);
    }

    .hamburger-btn.is-open span:nth-child(2) {
        opacity: 0;
    }

    .hamburger-btn.is-open span:nth-child(3) {
        transform: translateY(-7px) rotate(-45deg);
    }

    .brand-title {
        font-size: 1.3rem;
        font-weight: 700;
        color: var(--accent-bright);
        letter-spacing: 0.2px;
    }

    .admin-badge {
        font-size: 0.78rem;
        font-weight: 700;
        padding: 4px 10px;
        border-radius: 999px;
        background: var(--accent-soft);
        color: var(--accent-bright);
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
        width: 295px;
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
        font-size: 1.15rem;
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
        border-radius: 12px;
        color: #ffffff;
        text-decoration: none;
        font-size: 0.94rem;
        font-weight: 500;
        background: transparent;
        transition: background-color 0.22s ease, color 0.22s ease, padding-left 0.22s ease;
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
        font-size: 0.85rem;
        color: var(--muted);
    }
</style>

<div class="topbar">
    <div class="topbar-inner">
        <div class="topbar-left">
            <button type="button" class="hamburger-btn" id="adminDrawerToggle" aria-label="Toggle admin menu" aria-expanded="false">
                <span></span>
                <span></span>
                <span></span>
            </button>
            <span class="brand-title"><?= isset($adminPageHeading) ? htmlspecialchars($adminPageHeading) : 'Admin Panel' ?></span>
        </div>
        <span class="admin-badge">Admin</span>
    </div>
</div>

<div class="drawer-backdrop" id="adminDrawerBackdrop"></div>

<aside class="side-drawer" id="adminDrawer" aria-label="Admin Navigation">
    <div class="drawer-header">
        <h2>Admin Menu</h2>
        <button type="button" class="drawer-close" id="adminDrawerClose" aria-label="Close menu">&times;</button>
    </div>

    <a href="home.php" class="side-link <?= $currentAdminPage === 'home.php' ? 'active' : '' ?>">Dashboard <span>›</span></a>
    <a href="Manage_food.php" class="side-link <?= $currentAdminPage === 'Manage_food.php' ? 'active' : '' ?>">Manage Food Items <span>›</span></a>
    <a href="Manage_Orders.php" class="side-link <?= $currentAdminPage === 'Manage_Orders.php' ? 'active' : '' ?>">Manage Orders <span>›</span></a>
    <a href="Manage_Users.php" class="side-link <?= $currentAdminPage === 'Manage_Users.php' ? 'active' : '' ?>">Manage Users <span>›</span></a>
    <a href="manage_tables.php" class="side-link <?= $currentAdminPage === 'manage_tables.php' ? 'active' : '' ?>">Table Management <span>›</span></a>
    <a href="table_management.php" class="side-link <?= $currentAdminPage === 'table_management.php' ? 'active' : '' ?>">Reservation <span>›</span></a>
    <a href="admin_feedback.php" class="side-link <?= $currentAdminPage === 'admin_feedback.php' ? 'active' : '' ?>">Feedback <span>›</span></a>
    <a href="admin_profile.php" class="side-link <?= $currentAdminPage === 'admin_profile.php' ? 'active' : '' ?>">Admin Profile <span>›</span></a>
    <a href="profit.php" class="side-link <?= $currentAdminPage === 'profit.php' ? 'active' : '' ?>">Profit <span>›</span></a>
    <a href="alogin.php" class="side-link" style="color:#fca5a5;">Logout <span>›</span></a>

    <div class="drawer-footer">
        DineSphere Admin &bull; Tap outside or press Esc to close
    </div>
</aside>

<script>
    (function () {
        const toggleBtn = document.getElementById('adminDrawerToggle');
        const closeBtn = document.getElementById('adminDrawerClose');
        const drawer = document.getElementById('adminDrawer');
        const backdrop = document.getElementById('adminDrawerBackdrop');

        function setAdminDrawer(open) {
            drawer.classList.toggle('is-open', open);
            backdrop.classList.toggle('is-open', open);
            toggleBtn.classList.toggle('is-open', open);
            toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        if (toggleBtn && drawer && backdrop) {
            toggleBtn.addEventListener('click', () => {
                setAdminDrawer(!drawer.classList.contains('is-open'));
            });

            if (closeBtn) {
                closeBtn.addEventListener('click', () => setAdminDrawer(false));
            }

            backdrop.addEventListener('click', () => setAdminDrawer(false));

            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && drawer.classList.contains('is-open')) {
                    setAdminDrawer(false);
                }
            });
        }
    })();
</script>