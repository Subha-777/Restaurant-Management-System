<?php
session_start();
require_once 'Configure.php';

$slot = (isset($_GET['slot']) && strtolower(trim($_GET['slot'])) === 'night') ? 'night' : 'day';
$slotLabel = $slot === 'night' ? 'Night Table (6:00 PM – 11:00 PM)' : 'Day Table (9:00 AM – 4:00 PM)';
$slotTimeWindow = $slot === 'night' ? '6:00 PM to 11:00 PM' : '9:00 AM to 4:00 PM';

function resolveTableImage(?string $path): string {
    $clean = trim((string)$path);
    if ($clean === '') {
        return '../assets/images/home.webp';
    }
    if (preg_match('#^(https?://|\.\./|/UG_PROJECT/)#i', $clean)) {
        return $clean;
    }
    $normalized = preg_replace('#^(?:\./|user/|assets/images/|table/)#i', '', $clean);
    return '../assets/images/' . ltrim($normalized, '/');
}

// Fetch all tables
$tables = [];
$result = $conn->query("SELECT * FROM book_tables ORDER BY id ASC");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $tables[] = $row;
    }
}

$is_logged_in = isset($_SESSION['user_id']);
$username = '';
if ($is_logged_in) {
    $uid = (int)$_SESSION['user_id'];
    $uStmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
    $uStmt->bind_param("i", $uid);
    $uStmt->execute();
    $uRow = $uStmt->get_result()->fetch_assoc();
    $username = $uRow['username'] ?? '';
    $uStmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Table Booking (<?= $slot === 'night' ? 'Night' : 'Day' ?>) — Delicious Bites</title>
    <style>
        :root {
            --bg: #12100e;
            --surface: #1b1714;
            --surface-2: #25201c;
            --text: #ffffff;
            --text-soft: #f5f2ed;
            --muted: #c2b8ae;
            --accent: #f59e0b;
            --accent-bright: #fbbf24;
            --accent-soft: rgba(245, 158, 11, 0.16);
            --success: #22c55e;
            --danger: #ef4444;
            --border: rgba(255, 255, 255, 0.11);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            background: radial-gradient(circle at top right, #2a1d12, var(--bg) 55%);
            color: var(--text-soft);
            line-height: 1.55;
            min-height: 100vh;
            padding-bottom: 48px;
        }

        .container {
            width: 100%;
            max-width: 1180px;
            margin: 0 auto;
            padding: 0 20px;
        }

        .hero {
            margin-top: 24px;
            border-radius: 20px;
            overflow: hidden;
            border: 1px solid var(--border);
            background:
                linear-gradient(180deg, rgba(18, 16, 14, 0.65), rgba(18, 16, 14, 0.9)),
                url('../assets/images/home.webp') center/cover no-repeat;
            padding: 54px 24px;
            text-align: center;
        }

        .hero h1 {
            font-size: clamp(1.8rem, 3.6vw, 2.6rem);
            color: #ffffff;
            margin-bottom: 8px;
        }

        .hero p {
            color: var(--muted);
            font-size: 1rem;
            margin-bottom: 20px;
        }

        .slot-switch {
            display: inline-flex;
            flex-wrap: wrap;
            gap: 10px;
            justify-content: center;
        }

        .slot-btn {
            padding: 10px 20px;
            border-radius: 999px;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.92rem;
            background: var(--surface);
            color: #ffffff;
            border: 1px solid var(--border);
            transition: all 0.2s ease;
        }

        .slot-btn.active,
        .slot-btn:hover {
            background: var(--accent);
            color: #14100c;
            border-color: var(--accent-bright);
        }

        .filter-row {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            margin: 28px 0 22px;
            background: var(--surface);
            border: 1px solid var(--border);
            padding: 14px 18px;
            border-radius: 14px;
        }

        .filter-row label {
            font-weight: 600;
            color: #ffffff;
            margin-right: 8px;
        }

        .filter-row select {
            padding: 9px 14px;
            font-size: 0.94rem;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: var(--surface-2);
            color: #ffffff;
            cursor: pointer;
            outline: none;
        }

        .table-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(270px, 1fr));
            gap: 20px;
        }

        .table-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 18px;
            text-align: center;
            display: flex;
            flex-direction: column;
            transition: transform 0.25s ease, border-color 0.25s ease, box-shadow 0.25s ease;
        }

        .table-card:hover {
            transform: translateY(-5px);
            border-color: rgba(251, 191, 36, 0.5);
            box-shadow: 0 16px 30px rgba(0, 0, 0, 0.36);
        }

        .table-card img {
            width: 100%;
            height: 175px;
            object-fit: cover;
            border-radius: 12px;
            margin-bottom: 12px;
        }

        .badge {
            display: inline-block;
            font-size: 0.75rem;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent-bright);
            margin-bottom: 8px;
        }

        .table-card h2 {
            color: #ffffff;
            font-size: 1.15rem;
            margin-bottom: 6px;
        }

        .meta { color: var(--muted); font-size: 0.9rem; margin-bottom: 6px; }
        .window-tag { color: var(--accent-bright); font-weight: 600; font-size: 0.9rem; margin-bottom: 8px; }
        .price { color: #ffffff; font-weight: 700; font-size: 1.05rem; margin-bottom: 14px; }

        .time-slots { margin-top: auto; }

        .btn-book {
            background: var(--accent);
            color: #14100c;
            border: none;
            padding: 11px 16px;
            border-radius: 10px;
            font-size: 0.95rem;
            font-weight: 700;
            width: 100%;
            cursor: pointer;
            transition: transform 0.2s ease, background-color 0.2s ease;
        }

        .btn-book:hover:not(:disabled) {
            background: var(--accent-bright);
            transform: translateY(-2px);
        }

        .btn-book:disabled {
            background: var(--surface-2);
            color: var(--muted);
            cursor: not-allowed;
        }

        .popup {
            display: none;
            position: fixed;
            width: 340px;
            max-width: 90vw;
            color: #ffffff;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 22px;
            text-align: center;
            box-shadow: 0 14px 34px rgba(0, 0, 0, 0.55);
            z-index: 1000;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
        }

        .popup p { font-size: 1rem; margin-bottom: 18px; }

        .popup-buttons { display: flex; justify-content: center; gap: 10px; }

        .popup button {
            padding: 9px 16px;
            font-size: 0.9rem;
            font-weight: 700;
            border-radius: 8px;
            border: none;
            cursor: pointer;
        }

        .popup .cancel-btn { background: var(--danger); color: #ffffff; }
        .popup .ok-btn { background: var(--success); color: #0f172a; }
    </style>
</head>
<body>
    <?php include 'sidenav.php'; ?>

    <div class="container">
        <div class="hero">
            <span class="badge"><?= htmlspecialchars($slotLabel) ?></span>
            <h1>Make a Table Reservation</h1>
            <p>Select daytime dining or nightlife seating and reserve your preferred table</p>
            <div class="slot-switch">
                <a href="reservation.php?slot=day" class="slot-btn <?= $slot === 'day' ? 'active' : '' ?>">☀️ Day Dining</a>
                <a href="reservation.php?slot=night" class="slot-btn <?= $slot === 'night' ? 'active' : '' ?>">🌙 Night Dining</a>
            </div>
        </div>

        <div class="filter-row">
            <div>
                <label for="tableFilter">Choose Table Type:</label>
                <select id="tableFilter" onchange="filterTables()">
                    <option value="all">All Tables</option>
                    <option value="Family Table">Family Table</option>
                    <option value="Couple Table">Couple Table</option>
                    <option value="Outdoor Table">Outdoor Table</option>
                </select>
            </div>
            <div class="meta">Active Window: <strong style="color:var(--accent-bright);"><?= htmlspecialchars($slotTimeWindow) ?></strong></div>
        </div>

        <div id="container" class="table-grid">
            <?php foreach ($tables as $row): ?>
                <?php
                    $booked_count = rand(5, 60);
                    $isAvailable = (($row['status'] ?? '') === 'available');
                    $button_text = $isAvailable ? "Book " . ucfirst($slot) . " Table" : "Not Available";
                    $tableType = htmlspecialchars($row['table_type'] ?? 'Table');
                    $tableImg = htmlspecialchars(resolveTableImage($row['table_image'] ?? ''));
                    $priceFormatted = number_format((float)($row['price'] ?? 0), 2);
                    $tableId = (int)($row['id'] ?? 0);
                ?>
                <div class="table-card" data-type="<?= $tableType ?>">
                    <img src="<?= $tableImg ?>" alt="<?= $tableType ?>">
                    <span class="badge"><?= $slot === 'night' ? 'Night Slot' : 'Day Slot' ?></span>
                    <h2><?= $tableType ?></h2>
                    <p class="meta">Booked <strong><?= $booked_count ?></strong> times today</p>
                    <p class="window-tag">Available at: <?= htmlspecialchars($slotTimeWindow) ?></p>
                    <p class="price">₹<?= $priceFormatted ?></p>
                    <div class="time-slots">
                        <?php if ($isAvailable): ?>
                            <?php if ($is_logged_in): ?>
                                <form action="booking.php" method="GET">
                                    <input type="hidden" name="table_id" value="<?= $tableId ?>">
                                    <input type="hidden" name="slot" value="<?= htmlspecialchars($slot) ?>">
                                    <button type="submit" class="btn-book"><?= htmlspecialchars($button_text) ?></button>
                                </form>
                            <?php else: ?>
                                <button type="button" onclick="checkLogin()" class="btn-book"><?= htmlspecialchars($button_text) ?></button>
                            <?php endif; ?>
                        <?php else: ?>
                            <button type="button" class="btn-book" disabled><?= htmlspecialchars($button_text) ?></button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div id="loginPopup" class="popup">
        <p>You need to log in first to reserve a table.</p>
        <div class="popup-buttons">
            <button type="button" class="cancel-btn" onclick="closePopup()">Cancel</button>
            <button type="button" class="ok-btn" onclick="window.location.href='login.php'">Login Here</button>
        </div>
    </div>

    <script>
        function filterTables() {
            const selectedType = document.getElementById("tableFilter").value;
            const tableCards = document.getElementsByClassName("table-card");

            for (let i = 0; i < tableCards.length; i++) {
                const tableType = tableCards[i].getAttribute("data-type");
                tableCards[i].style.display = (selectedType === "all" || tableType === selectedType) ? "flex" : "none";
            }
        }

        function checkLogin() {
            const isLoggedIn = <?= $is_logged_in ? 'true' : 'false'; ?>;
            if (!isLoggedIn) {
                document.getElementById('loginPopup').style.display = 'block';
                return false;
            }
            return true;
        }

        function closePopup() {
            document.getElementById('loginPopup').style.display = 'none';
        }
    </script>
    <?php include 'selection_banner.php'; ?>
</body>
</html>