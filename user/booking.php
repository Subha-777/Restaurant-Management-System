<?php
session_start();
require_once 'Configure.php';

$tableId = (int)($_POST['table_id'] ?? $_GET['table_id'] ?? 0);
$slot = strtolower(trim((string)($_POST['slot'] ?? $_GET['slot'] ?? 'day')));
$slot = $slot === 'night' ? 'night' : 'day';

$today = date('Y-m-d');
$errorMsg = '';
$table = null;

if ($tableId > 0) {
    $stmt = $conn->prepare(
        "SELECT id, table_name, table_image, table_type, price
         FROM book_tables
         WHERE id = ?
         LIMIT 1"
    );

    if ($stmt) {
        $stmt->bind_param('i', $tableId);
        $stmt->execute();
        $table = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
}

function bookingImageUrl(?string $path): string
{
    $clean = trim((string)$path);

    if ($clean === '') {
        return '../assets/images/home.webp';
    }

    if (preg_match('#^https?://#i', $clean)) {
        return $clean;
    }

    $clean = preg_replace('#^(?:\.\./|\.\/|user/|assets/images/|table/|food/)#i', '', $clean);

    return '../assets/images/' . ltrim($clean, '/');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim((string)($_POST['name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $specialRequests = trim((string)($_POST['special_request'] ?? ''));
    $bookingDate = trim((string)($_POST['date'] ?? ''));
    $bookingTime = trim((string)($_POST['time'] ?? ''));
    $guests = (int)($_POST['guests'] ?? 0);

    $parsedDate = DateTime::createFromFormat('Y-m-d', $bookingDate);
    $validDate = $parsedDate && $parsedDate->format('Y-m-d') === $bookingDate;

    if (!$table) {
        $errorMsg = 'Please choose a valid table before continuing.';
    } elseif ($name === '' || $email === '' || $phone === '') {
        $errorMsg = 'Please enter your name, email, and phone number.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = 'Please enter a valid email address.';
    } elseif (!$validDate || $bookingDate < $today) {
        $errorMsg = 'Please choose today or a future date.';
    } elseif (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $bookingTime)) {
        $errorMsg = 'Please choose a valid reservation time.';
    } elseif ($guests < 1 || $guests > 12) {
        $errorMsg = 'Party size must be between 1 and 12 guests.';
    } else {
        $_SESSION['booking_details'] = [
            'table_id' => (string)$table['id'],
            'table_name' => (string)$table['table_name'],
            'date' => $bookingDate,
            'time' => $bookingTime,
            'slot' => $slot,
            'guests' => (string)$guests,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'special_requests' => $specialRequests
        ];

        header('Location: booking_payment.php');
        exit();
    }
}

$tableName = $table['table_name'] ?? 'Choose a table';
$tableType = $table['table_type'] ?? 'Table reservation';
$tablePrice = (float)($table['price'] ?? 0);
$tableImage = bookingImageUrl($table['table_image'] ?? '');
$timeOptions = $slot === 'night'
    ? ['18:00', '18:30', '19:00', '19:30', '20:00', '20:30', '21:00', '21:30', '22:00']
    : ['09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00', '12:30', '13:00', '13:30', '14:00', '14:30', '15:00', '15:30'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Complete Your Reservation — Delicious Bites</title>
    <style>
  input:-webkit-autofill,
textarea:-webkit-autofill,
select:-webkit-autofill {
    -webkit-text-fill-color: var(--text-soft) !important;
    -webkit-box-shadow: 0 0 0 1000px var(--surface-2) inset !important;
    background-color: var(--surface-2) !important;
    caret-color: var(--text-soft);
}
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
            --danger-bg: rgba(239, 68, 68, 0.14);
            --danger-border: rgba(239, 68, 68, 0.4);
            --danger-text: #fca5a5;
            --border: rgba(255, 255, 255, 0.12);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            min-height: 100vh;
            padding-bottom: 40px;
            color: var(--text-soft);
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background:
                radial-gradient(circle at 85% 8%, rgba(245, 158, 11, 0.16), transparent 42%),
                var(--bg);
        }

        .page {
            width: min(1100px, calc(100% - 32px));
            margin: 32px auto;
        }

        .page-heading { margin-bottom: 20px; }
        .eyebrow {
            display: inline-block;
            margin-bottom: 8px;
            color: var(--accent-bright);
            font-size: .82rem;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
        }
        h1 { color: var(--text); font-size: clamp(1.7rem, 4vw, 2.35rem); }
        .page-heading p, .muted { color: var(--muted); }

        .layout {
    display: grid;
    grid-template-columns: minmax(0, 1.4fr) minmax(270px, .8fr);
    grid-template-rows: auto minmax(0, 1fr);
    grid-template-areas:
        "table form"
        "notes form";
    gap: 20px;
    align-items: start;
}

.layout > .card:first-child { grid-area: table; }
.layout > .form-card { grid-area: form; }
.layout > .notes { grid-area: notes; }
        .card {
            overflow: hidden;
            background: linear-gradient(175deg, rgba(37, 32, 28, .82), var(--surface) 60%);
            border: 1px solid var(--border);
            border-radius: 20px;
            box-shadow: 0 18px 42px rgba(0, 0, 0, .3);
        }

        .form-card { padding: 24px; }
        .table-image {
            display: block;
            width: 100%;
            height: 230px;
            object-fit: cover;
        }
        .table-details { padding: 20px; }
        .table-details h2 { color: var(--text); margin: 7px 0; }
        .badge {
            display: inline-block;
            padding: 5px 11px;
            border: 1px solid rgba(251, 191, 36, .35);
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent-bright);
            font-size: .8rem;
            font-weight: 700;
        }
        .price { margin-top: 14px; color: var(--text); font-size: 1.2rem; font-weight: 750; }

        .form-heading { margin-bottom: 18px; }
        .form-heading h2 { color: var(--text); font-size: 1.25rem; margin-bottom: 5px; }

        .alert-error {
            margin-bottom: 16px;
            padding: 12px 14px;
            border: 1px solid var(--danger-border);
            border-radius: 12px;
            background: var(--danger-bg);
            color: var(--danger-text);
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }
        .field { margin-bottom: 14px; }
        .field.full { grid-column: 1 / -1; }
        label {
            display: block;
            margin-bottom: 6px;
            color: var(--text);
            font-size: .9rem;
            font-weight: 650;
        }
        input, select, textarea {
            width: 100%;
            padding: 11px 13px;
            border: 1px solid var(--border);
            border-radius: 11px;
            outline: none;
            background: var(--surface-2);
            color: var(--text);
            font: inherit;
        }
        input:focus, select:focus, textarea:focus {
            border-color: var(--accent-bright);
            box-shadow: 0 0 0 3px rgba(251, 191, 36, .12);
        }
        textarea { min-height: 96px; resize: vertical; }

        .button {
            display: inline-flex;
            width: 100%;
            justify-content: center;
            padding: 13px 18px;
            border: 0;
            border-radius: 11px;
            background: linear-gradient(135deg, var(--accent-bright), var(--accent));
            color: #14100c;
            font: inherit;
            font-weight: 750;
            text-decoration: none;
            cursor: pointer;
        }
        .button:hover { filter: brightness(1.06); }
        .back-link {
            display: inline-block;
            margin-top: 15px;
            color: var(--accent-bright);
            text-decoration: none;
        }
        .notes { padding: 22px; }
        .notes h2 { color: var(--text); font-size: 1.1rem; margin-bottom: 12px; }
        .notes p { color: var(--muted); margin: 0 0 12px; font-size: .93rem; }

        @media (max-width: 760px) {
.layout {
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: auto auto auto;
    grid-template-areas:
        "table"
        "form"
        "notes";
}            .table-image { height: 190px; }
        }
        @media (max-width: 480px) {
            .page { width: min(100% - 22px, 1100px); margin: 20px auto; }
            .form-card, .notes { padding: 18px; }
            .form-grid { grid-template-columns: 1fr; gap: 0; }
            .field.full { grid-column: auto; }
        }
    </style>
</head>
<body>
    <?php if (is_file(__DIR__ . '/sidenav.php')) { include 'sidenav.php'; } ?>

    <main class="page">
        <header class="page-heading">
            <span class="eyebrow">Table reservation</span>
            <h1>Complete your booking</h1>
            <p>Choose a time and tell us how to reach you.</p>
        </header>

        <?php if (!$table): ?>
            <section class="card form-card">
                <h2>Table not found</h2>
                <p class="muted">Please return to the reservation page and choose an available table.</p>
                <a class="back-link" href="reservation.php">← Browse available tables</a>
            </section>
        <?php else: ?>
            <div class="layout">
                <section class="card">
                    <img class="table-image" src="<?= htmlspecialchars($tableImage, ENT_QUOTES, 'UTF-8') ?>"
                         alt="<?= htmlspecialchars($tableType, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="table-details">
                        <span class="badge"><?= $slot === 'night' ? 'Night dining' : 'Day dining' ?></span>
                        <h2><?= htmlspecialchars($tableName, ENT_QUOTES, 'UTF-8') ?></h2>
                        <p class="muted"><?= htmlspecialchars($tableType, ENT_QUOTES, 'UTF-8') ?></p>
                        <p class="price">₹<?= number_format($tablePrice, 2) ?></p>
                    </div>
                </section>

                <section class="card form-card">
                    <div class="form-heading">
                        <h2>Your reservation details</h2>
                        <p class="muted">Fields marked * are required.</p>
                    </div>

                    <?php if ($errorMsg !== ''): ?>
                        <div class="alert-error"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>

                    <form action="booking.php" method="POST">
                        <input type="hidden" name="table_id" value="<?= (int)$table['id'] ?>">
                        <input type="hidden" name="slot" value="<?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?>">

                        <div class="form-grid">
                            <div class="field">
                                <label for="booking-date">Date *</label>
                                <input id="booking-date" type="date" name="date"
                                       min="<?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>"
                                       value="<?= htmlspecialchars($_POST['date'] ?? $today, ENT_QUOTES, 'UTF-8') ?>"
                                       required>
                            </div>

                            <div class="field">
                                <label for="booking-time">Time *</label>
                                <select id="booking-time" name="time" required>
                                    <option value="">Choose a time</option>
                                    <?php foreach ($timeOptions as $time): ?>
                                        <?php $timeLabel = date('g:i A', strtotime($time)); ?>
                                        <option value="<?= htmlspecialchars($time, ENT_QUOTES, 'UTF-8') ?>"
                                            <?= (($_POST['time'] ?? '') === $time) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($timeLabel, ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="field">
                                <label for="guests">Number of guests *</label>
                                <select id="guests" name="guests" required>
                                    <?php for ($count = 1; $count <= 12; $count++): ?>
                                        <option value="<?= $count ?>"
                                            <?= (int)($_POST['guests'] ?? 2) === $count ? 'selected' : '' ?>>
                                            <?= $count ?> <?= $count === 1 ? 'guest' : 'guests' ?>
                                        </option>
                                    <?php endfor; ?>
                                </select>
                            </div>

                            <div class="field">
                                <label for="name">Name *</label>
                                <input id="name" type="text" name="name" maxlength="100"
                                       value="<?= htmlspecialchars($_POST['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>

                            <div class="field">
                                <label for="email">Email *</label>
                                <input id="email" type="email" name="email" maxlength="160"
                                       value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>

                            <div class="field">
                                <label for="phone">Phone *</label>
                                <input id="phone" type="tel" name="phone" maxlength="30"
                                       value="<?= htmlspecialchars($_POST['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>

                            <div class="field full">
                                <label for="special-request">Special requests</label>
                                <textarea id="special-request" name="special_request" maxlength="1000"
                                          placeholder="Dietary needs, celebrations, or seating preferences"><?= htmlspecialchars($_POST['special_request'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                            </div>
                        </div>

                        <button class="button" type="submit">Continue to booking confirmation</button>
                    </form>
                    <a class="back-link" href="reservation.php?slot=<?= urlencode($slot) ?>">← Back to tables</a>
                </section>

                <aside class="card notes">
                    <h2>Before you visit</h2>
                    <p>Please arrive close to your reserved time. Contact the restaurant if you expect to be delayed.</p>
                    <p>Let us know about allergies or dietary needs in the special requests field.</p>
                    <p>Your table charge, if applicable, will be shown on the next confirmation page.</p>
                </aside>
            </div>
        <?php endif; ?>
    </main>
</body>
</html>