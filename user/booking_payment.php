<?php
session_start();
require_once 'Configure.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php?redirect=reservation.php');
    exit();
}

if (empty($_SESSION['booking_details']) || !is_array($_SESSION['booking_details'])) {
    header('Location: reservation.php');
    exit();
}

$userId = (int)$_SESSION['user_id'];
$booking = $_SESSION['booking_details'];
$tableId = (int)($booking['table_id'] ?? 0);
$errorMsg = '';
$paymentComplete = false;
$selectedMethod = (string)($_POST['payment_method'] ?? '');
$allowedMethods = ['Card Payment', 'UPI Payment'];

if ($tableId < 1) {
    header('Location: reservation.php');
    exit();
}

$stmt = $conn->prepare(
    "SELECT id, table_name, table_type, table_image, price
     FROM book_tables
     WHERE id = ?
     LIMIT 1"
);

$table = null;
if ($stmt) {
    $stmt->bind_param('i', $tableId);
    $stmt->execute();
    $table = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

if (!$table) {
    header('Location: reservation.php');
    exit();
}

if (empty($_SESSION['booking_payment_token'])) {
    $_SESSION['booking_payment_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['token'] ?? '');
    $sessionToken = (string)($_SESSION['booking_payment_token'] ?? '');

    if ($sessionToken === '' || !hash_equals($sessionToken, $postedToken)) {
        $errorMsg = 'Your session expired. Please reload and try again.';
    } elseif (!in_array($selectedMethod, $allowedMethods, true)) {
        $errorMsg = 'Please select Card or UPI.';
    } else {
        $dateValue = (string)($booking['date'] ?? '');
        $timeValue = (string)($booking['time'] ?? '');
        $dateTime = DateTime::createFromFormat('Y-m-d H:i', $dateValue . ' ' . $timeValue);

        $customerName = trim((string)($booking['name'] ?? ''));
        $customerEmail = trim((string)($booking['email'] ?? ''));
        $customerPhone = trim((string)($booking['phone'] ?? ''));
        $specialRequests = trim((string)($booking['special_requests'] ?? ''));

        if (!$dateTime || $dateTime->format('Y-m-d H:i') !== $dateValue . ' ' . $timeValue) {
            $errorMsg = 'The reservation date or time is invalid. Please edit your booking.';
        } elseif (
            $customerName === '' ||
            !filter_var($customerEmail, FILTER_VALIDATE_EMAIL) ||
            $customerPhone === ''
        ) {
            $errorMsg = 'Some reservation details are missing. Please edit your booking.';
        } else {
            $reservationDate = $dateTime->format('Y-m-d H:i:s');
            $reservationTime = $dateTime->format('H:i:s');
            $guestCount = max(1, (int)($booking['guests'] ?? 1));
            $tableName = (string)$table['table_name'];
            $price = (float)$table['price'];
            $status = 'reserved';
            $transactionId = 'PENDING-' . strtoupper(bin2hex(random_bytes(5)));
            $cardName = 'Gateway';
            $cvvValue = 'N/A';

            try {
                $conn->begin_transaction();

                $insert = $conn->prepare(
                    "INSERT INTO reservation
                     (user_id, table_name, name, email, phone, date, time, num_guests,
                      special_requests, status, price, payment_method, transaction_id, cart_name, cvv)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );

                if (!$insert) {
                    throw new RuntimeException('Could not prepare the reservation.');
                }

                $insert->bind_param(
                    'issssssissdssss',
                    $userId,
                    $tableName,
                    $customerName,
                    $customerEmail,
                    $customerPhone,
                    $reservationDate,
                    $reservationTime,
                    $guestCount,
                    $specialRequests,
                    $status,
                    $price,
                    $selectedMethod,
                    $transactionId,
                    $cardName,
                    $cvvValue
                );

                if (!$insert->execute()) {
                    throw new RuntimeException('Could not save the reservation.');
                }
                $insert->close();

                $update = $conn->prepare(
                    "UPDATE book_tables
                     SET status = 'reserved'
                     WHERE id = ? AND status = 'available'"
                );

                if (!$update) {
                    throw new RuntimeException('Could not update the table status.');
                }

                $update->bind_param('i', $tableId);
                $update->execute();
                $tableUpdated = ($update->affected_rows === 1);
                $update->close();

                if (!$tableUpdated) {
                    throw new RuntimeException('This table is no longer available.');
                }

                $conn->commit();

                unset(
                    $_SESSION['booking_details'],
                    $_SESSION['booking_payment_token']
                );

                $paymentComplete = true;
            } catch (Throwable $exception) {
                $conn->rollback();

                $errorMsg = $exception->getMessage() === 'This table is no longer available.'
                    ? 'This table is no longer available. Please choose another table.'
                    : 'We could not save the reservation. Please try again.';
            }
        }
    }
}

function paymentImageUrl(?string $path): string
{
    $clean = trim((string)$path);

    if ($clean === '') {
        return '../assets/images/home.webp';
    }

    if (preg_match('#^https?://#i', $clean)) {
        return $clean;
    }

    $clean = preg_replace(
        '#^(?:\.\./|\.\/|user/|assets/images/|table/|food/)#i',
        '',
        $clean
    );

    return '../assets/images/' . ltrim($clean, '/');
}

$tableName = (string)($table['table_name'] ?? 'Your table');
$tableType = (string)($table['table_type'] ?? 'Table reservation');
$tableImage = paymentImageUrl($table['table_image'] ?? '');
$tablePrice = (float)($table['price'] ?? 0);

$bookingDate = (string)($booking['date'] ?? '');
$bookingTime = (string)($booking['time'] ?? '');
$dateObject = DateTime::createFromFormat('Y-m-d', $bookingDate);
$timeObject = DateTime::createFromFormat('H:i', $bookingTime);
$dateLabel = $dateObject ? $dateObject->format('D, j M Y') : $bookingDate;
$timeLabel = $timeObject ? $timeObject->format('g:i A') : $bookingTime;
$guestCount = max(1, (int)($booking['guests'] ?? 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Complete Your Reservation — Delicious Bites</title>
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
            --accent-soft: rgba(245, 158, 11, .16);
            --border: rgba(255, 255, 255, .12);
            --danger: #fca5a5;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            min-height: 100vh;
            padding-bottom: 36px;
            color: var(--text-soft);
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background:
                radial-gradient(circle at 85% 8%, rgba(245, 158, 11, .16), transparent 42%),
                var(--bg);
        }

        .page { width: min(100% - 34px, 1320px); margin: 30px auto; }
        .page-heading { margin-bottom: 20px; }
        .eyebrow {
            display: inline-block;
            margin-bottom: 7px;
            color: var(--accent-bright);
            font-size: .8rem;
            font-weight: 750;
            letter-spacing: .1em;
            text-transform: uppercase;
        }
        h1 { color: var(--text); font-size: clamp(1.6rem, 3vw, 2.2rem); }
        .page-heading p { margin-top: 5px; color: var(--muted); }

        .checkout-layout {
            display: grid;
            grid-template-columns: minmax(0, 60fr) minmax(330px, 40fr);
            gap: 20px;
            align-items: start;
            transition: grid-template-columns .55s cubic-bezier(.2, .8, .2, 1);
        }
        .checkout-layout.has-method {
            grid-template-columns: minmax(0, 65fr) minmax(330px, 35fr);
        }

        .panel {
            min-width: 0;
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: linear-gradient(175deg, rgba(37, 32, 28, .86), var(--surface) 60%);
            box-shadow: 0 18px 42px rgba(0, 0, 0, .3);
        }

        .reservation-photo {
            display: block;
            width: 100%;
            height: 250px;
            object-fit: cover;
        }
        .reservation-content { padding: 22px; }
        .table-type {
            display: inline-block;
            padding: 5px 11px;
            border: 1px solid rgba(251, 191, 36, .35);
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent-bright);
            font-size: .8rem;
            font-weight: 700;
        }
        .reservation-content h2 { margin: 10px 0 4px; color: var(--text); font-size: 1.45rem; }
        .muted { color: var(--muted); }

        .booking-details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
            margin: 18px 0;
        }
        .detail {
            min-width: 0;
            padding: 12px 13px;
            border: 1px solid var(--border);
            border-radius: 11px;
            background: rgba(255, 255, 255, .025);
        }
        .detail span { display: block; color: var(--muted); font-size: .8rem; }
        .detail strong {
            display: block;
            overflow-wrap: anywhere;
            margin-top: 4px;
            color: var(--text);
            font-size: .94rem;
        }
        .detail.full { grid-column: 1 / -1; }

        .payment-panel { padding: 21px; }
        .payment-panel h2 { margin-bottom: 5px; color: var(--text); font-size: 1.18rem; }
        .panel-subtitle { margin-bottom: 17px; color: var(--muted); font-size: .9rem; }

        .method-list { display: grid; gap: 10px; }
        .method-option {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 13px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--surface-2);
            color: var(--text-soft);
            text-align: left;
            cursor: pointer;
            transition: border-color .2s ease, background .2s ease, transform .2s ease;
        }
        .method-option:hover { transform: translateY(-1px); border-color: rgba(251, 191, 36, .55); }
        .method-option.selected {
            border-color: var(--accent-bright);
            background: var(--accent-soft);
        }
        .method-icon {
            display: grid;
            width: 40px;
            height: 40px;
            flex: 0 0 40px;
            place-items: center;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: rgba(0, 0, 0, .15);
            color: var(--accent-bright);
            font-size: 1.1rem;
        }
        .method-option strong { display: block; color: var(--text); }
        .method-option small { display: block; margin-top: 2px; color: var(--muted); }

        .payment-form { display: none; margin-top: 17px; }
        .payment-form.visible { display: block; animation: panelIn .38s ease both; }
        @keyframes panelIn {
            from { opacity: 0; transform: translateX(18px); }
            to { opacity: 1; transform: translateX(0); }
        }

        .payment-form h3 { margin-bottom: 13px; color: var(--text); font-size: 1rem; }
        .field { margin-bottom: 12px; }
        .field label { display: block; margin-bottom: 6px; color: var(--text-soft); font-size: .84rem; font-weight: 650; }
        .field input {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
            outline: none;
            background: var(--surface-2);
            color: var(--text);
            font: inherit;
        }
        .field input:focus { border-color: var(--accent-bright); box-shadow: 0 0 0 3px rgba(251, 191, 36, .12); }
        .field input::placeholder { color: #8d837a; }
        .field-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }

        .card-preview {
            position: relative;
            min-height: 150px;
            overflow: hidden;
            margin-bottom: 15px;
            padding: 17px;
            border: 1px solid rgba(251, 191, 36, .35);
            border-radius: 15px;
            background:
                radial-gradient(circle at 90% 10%, rgba(255, 255, 255, .2), transparent 34%),
                linear-gradient(135deg, #5b310e, #b87919 52%, #372113);
            box-shadow: 0 12px 24px rgba(0, 0, 0, .24);
        }
        .card-brand { text-align: right; color: #fff4d5; font-size: .85rem; font-weight: 800; letter-spacing: .12em; }
        .card-chip {
            width: 35px;
            height: 26px;
            margin-top: 14px;
            border: 1px solid rgba(255, 255, 255, .55);
            border-radius: 6px;
            background: linear-gradient(135deg, #f5d58b, #b98a3d);
        }
        .card-number-preview { margin-top: 12px; color: #fff; font-size: 1rem; letter-spacing: .14em; }
        .card-holder-preview { margin-top: 8px; color: #ffebc2; font-size: .78rem; letter-spacing: .07em; text-transform: uppercase; }

        .upi-box { text-align: center; }
        .upi-qr {
            display: block;
            width: min(100%, 190px);
            aspect-ratio: 1;
            object-fit: contain;
            margin: 0 auto 12px;
            padding: 9px;
            border-radius: 12px;
            background: #fff;
        }
        .upi-box p { color: var(--muted); font-size: .88rem; line-height: 1.45; }

        .amount-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            margin: 17px 0;
            padding-top: 15px;
            border-top: 1px solid var(--border);
            color: var(--text);
        }
        .amount-row strong { color: var(--accent-bright); font-size: 1.12rem; }

        .pay-button {
            width: 100%;
            padding: 13px 15px;
            border: 0;
            border-radius: 11px;
            background: linear-gradient(135deg, var(--accent-bright), var(--accent));
            color: #14100c;
            font: inherit;
            font-weight: 800;
            cursor: pointer;
            transition: filter .2s ease, transform .2s ease;
        }
        .pay-button:hover { filter: brightness(1.06); transform: translateY(-1px); }
        .change-method {
            display: block;
            width: 100%;
            margin-top: 10px;
            padding: 8px;
            border: 0;
            background: transparent;
            color: var(--accent-bright);
            font: inherit;
            cursor: pointer;
        }

        .error {
            margin-bottom: 14px;
            padding: 11px 13px;
            border: 1px solid rgba(239, 68, 68, .4);
            border-radius: 10px;
            background: rgba(239, 68, 68, .14);
            color: var(--danger);
        }

        .success-screen {
            position: fixed;
            inset: 0;
            z-index: 300;
            display: grid;
            place-items: center;
            padding: 20px;
            background: rgba(10, 9, 8, .94);
            backdrop-filter: blur(10px);
        }
        .success-card {
            width: min(100%, 430px);
            padding: 34px 26px;
            border: 1px solid rgba(251, 191, 36, .3);
            border-radius: 22px;
            background: linear-gradient(160deg, #241c13, var(--surface));
            text-align: center;
            box-shadow: 0 25px 70px rgba(0, 0, 0, .5);
            animation: successIn .5s cubic-bezier(.2, .8, .2, 1) both;
        }
        @keyframes successIn {
            from { opacity: 0; transform: translateY(18px) scale(.95); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .tick-circle {
            display: grid;
            width: 86px;
            height: 86px;
            place-items: center;
            margin: 0 auto 18px;
            border: 2px solid var(--accent-bright);
            border-radius: 50%;
            color: var(--accent-bright);
            font-size: 2.7rem;
            animation: tickPop .55s .12s cubic-bezier(.2, .8, .2, 1) both;
        }
        @keyframes tickPop {
            from { opacity: 0; transform: scale(.4) rotate(-18deg); }
            to { opacity: 1; transform: scale(1) rotate(0); }
        }
        .success-card h2 { margin-bottom: 7px; color: var(--text); font-size: 1.55rem; }
        .success-card p { margin-bottom: 20px; color: var(--muted); }
        .profile-link {
            display: inline-block;
            padding: 11px 18px;
            border-radius: 10px;
            background: linear-gradient(135deg, var(--accent-bright), var(--accent));
            color: #14100c;
            font-weight: 750;
            text-decoration: none;
        }

        @media (max-width: 850px) {
            .checkout-layout,
            .checkout-layout.has-method {
                grid-template-columns: minmax(0, 1fr);
            }
        }
        @media (max-width: 520px) {
            .page { width: min(100% - 22px, 1320px); margin: 20px auto; }
            .reservation-photo { height: 195px; }
            .reservation-content, .payment-panel { padding: 17px; }
            .booking-details { grid-template-columns: 1fr; }
            .detail.full { grid-column: auto; }
        }
        .change-method[hidden] {
    display: none;
}
    </style>
</head>
<body>
    <?php if (!$paymentComplete && is_file(__DIR__ . '/sidenav.php')) { include 'sidenav.php'; } ?>

    <?php if ($paymentComplete): ?>
        <section class="success-screen" aria-live="polite">
            <div class="success-card">
                <div class="tick-circle" aria-hidden="true">✓</div>
                <h2>Payment successful</h2>
                <p>Your table reservation is confirmed.</p>
                <a class="profile-link" href="myprofile.php">View my reservation</a>
            </div>
        </section>
    <?php else: ?>
        <main class="page">
            <header class="page-heading">
                <span class="eyebrow">Reservation checkout</span>
                <h1>Review and pay</h1>
                <p>Confirm your table details and choose how you want to pay.</p>
            </header>

            <?php if ($errorMsg !== ''): ?>
                <div class="error"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

                <input type="hidden" name="token"
                       value="<?= htmlspecialchars($_SESSION['booking_payment_token'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="payment_method" id="selectedPaymentMethod"
                       value="<?= htmlspecialchars($selectedMethod, ENT_QUOTES, 'UTF-8') ?>">

                <div class="checkout-layout" id="checkoutLayout">
                    <section class="panel">
                        <img class="reservation-photo"
                             src="<?= htmlspecialchars($tableImage, ENT_QUOTES, 'UTF-8') ?>"
                             alt="<?= htmlspecialchars($tableType, ENT_QUOTES, 'UTF-8') ?>">

                        <div class="reservation-content">
                            <span class="table-type"><?= htmlspecialchars($tableType, ENT_QUOTES, 'UTF-8') ?></span>
                            <h2><?= htmlspecialchars($tableName, ENT_QUOTES, 'UTF-8') ?></h2>

                            <div class="booking-details">
                                <div class="detail">
                                    <span>Date</span>
                                    <strong><?= htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                                <div class="detail">
                                    <span>Time</span>
                                    <strong><?= htmlspecialchars($timeLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                                <div class="detail">
                                    <span>Guests</span>
                                    <strong><?= $guestCount ?> <?= $guestCount === 1 ? 'guest' : 'guests' ?></strong>
                                </div>
                                <div class="detail">
                                    <span>Name</span>
                                    <strong><?= htmlspecialchars((string)($booking['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                                <div class="detail">
                                    <span>Email</span>
                                    <strong><?= htmlspecialchars((string)($booking['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                                <div class="detail">
                                    <span>Phone</span>
                                    <strong><?= htmlspecialchars((string)($booking['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                                <?php if (trim((string)($booking['special_requests'] ?? '')) !== ''): ?>
                                    <div class="detail full">
                                        <span>Special request</span>
                                        <strong><?= nl2br(htmlspecialchars((string)$booking['special_requests'], ENT_QUOTES, 'UTF-8')) ?></strong>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>

                    <aside class="panel payment-panel">
                        <h2>Payment method</h2>
                        <p class="panel-subtitle">Choose Card or UPI to continue.</p>

                        <div class="method-list">
                            <button class="method-option" type="button" data-method="Card Payment">
                                <span class="method-icon">▰</span>
                                <span><strong>Card payment</strong><small>Credit or debit card</small></span>
                            </button>
                            <button class="method-option" type="button" data-method="UPI Payment">
                                <span class="method-icon">⌗</span>
                                <span><strong>UPI payment</strong><small>Scan and pay with UPI</small></span>
                            </button>
                        </div>

                        <div class="payment-form" id="cardForm">
                            <h3>Card details</h3>
                            <div class="card-preview">
                                <div class="card-brand">VISA&nbsp;&nbsp;••••</div>
                                <div class="card-chip"></div>
                                <div class="card-number-preview">•••• &nbsp;•••• &nbsp;•••• &nbsp;••••</div>
                                <div class="card-holder-preview">CARDHOLDER NAME</div>
                            </div>

                            <div id="cardFields">
                                    <div class="field">
                                    <label for="cardholder">Name on card</label>
                                    <input id="cardholder" type="text" autocomplete="cc-name" placeholder="Cardholder name" required>
                                </div>
                                <div class="field">
                                    <label for="cardnumber">Card number</label>
                                    <input id="cardnumber" type="text" inputmode="numeric" autocomplete="cc-number"
                                           placeholder="1234 5678 9012 3456" maxlength="23" required>
                                </div>
                                <div class="field-row">
                                    <div class="field">
                                        <label for="expiry">Expiry</label>
                                        <input id="expiry" type="text" autocomplete="cc-exp" placeholder="MM/YY" maxlength="5" required>
                                    </div>
                                    <div class="field">
                                        <label for="security-code">Security code</label>
                                        <input id="security-code" type="password" inputmode="numeric"
                                               autocomplete="cc-csc" placeholder="CVV" maxlength="4" required>
                                    </div>
                                </div>
                            </div>

                            <div class="amount-row">
                                <span>Amount to pay</span>
                                <strong>₹<?= number_format($tablePrice, 2) ?></strong>
                            </div>
                            <button class="pay-button" type="button" id="cardPayButton">
                                Pay ₹<?= number_format($tablePrice, 2) ?>
                            </button>
                        </div>

                        <div class="payment-form" id="upiForm">
                            <h3>Pay using UPI</h3>
                            <div class="upi-box">
                                <img class="upi-qr" src="../assets/images/QR.jpg" alt="Restaurant UPI QR code">
                                <p>Scan the QR code using your UPI app, then select “I have paid” below.</p>
                            </div>
                            <div class="amount-row">
                                <span>Amount to pay</span>
                                <strong>₹<?= number_format($tablePrice, 2) ?></strong>
                            </div>
                            <button class="pay-button" type="button" id="upiPayButton">
                                I have paid ₹<?= number_format($tablePrice, 2) ?>
                            </button>
                        </div>

                        <button class="change-method" type="button" id="changeMethod" hidden>
                            ← Choose another payment method
                        </button>
                    </aside>
                </div>
                <form id="paymentSubmit" method="POST" action="booking_payment.php">
    <input type="hidden" name="token"
           value="<?= htmlspecialchars($_SESSION['booking_payment_token'], ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="payment_method" id="selectedPaymentMethod"
           value="<?= htmlspecialchars($selectedMethod, ENT_QUOTES, 'UTF-8') ?>">
</form>
        </main>
    <?php endif; ?>

    <script>
        const layout = document.getElementById('checkoutLayout');
const paymentSubmit = document.getElementById('paymentSubmit');
const methodInput = paymentSubmit.querySelector('input[name="payment_method"]');
const methodButtons = document.querySelectorAll('.method-option');
const cardForm = document.getElementById('cardForm');
const upiForm = document.getElementById('upiForm');
const changeMethod = document.getElementById('changeMethod');

function selectMethod(method) {
    layout.classList.add('has-method');
    methodInput.value = method;

    methodButtons.forEach(button => {
        button.classList.toggle('selected', button.dataset.method === method);
    });

    cardForm.classList.toggle('visible', method === 'Card Payment');
    upiForm.classList.toggle('visible', method === 'UPI Payment');
    changeMethod.hidden = false;
}

methodButtons.forEach(button => {
    button.addEventListener('click', () => selectMethod(button.dataset.method));
});

changeMethod.addEventListener('click', () => {
    layout.classList.remove('has-method');
    methodInput.value = '';
    methodButtons.forEach(button => button.classList.remove('selected'));
    cardForm.classList.remove('visible');
    upiForm.classList.remove('visible');
    changeMethod.hidden = true;
});

if (methodInput.value) {
    selectMethod(methodInput.value);
}

document.getElementById('cardPayButton').addEventListener('click', () => {
    const inputs = [...document.querySelectorAll('#cardFields input')];
    const invalidInput = inputs.find(input => !input.checkValidity());

    if (invalidInput) {
        invalidInput.reportValidity();
        return;
    }

    methodInput.value = 'Card Payment';
    paymentSubmit.requestSubmit();
});

document.getElementById('upiPayButton').addEventListener('click', () => {
    methodInput.value = 'UPI Payment';
    paymentSubmit.requestSubmit();
});
    </script>
</body>
</html>