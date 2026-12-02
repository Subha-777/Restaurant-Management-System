# Delicious Bites – Restaurant Management System

PHP + MySQL. Customers: register (email OTP), login (email/password, Google, GitHub), forgot password (OTP), menu, cart, orders, table booking. Admin: foods, orders, tables, users, profit, feedback.

## Run locally (XAMPP)
1. Import `db.sql` in phpMyAdmin.
2. Copy `.env.example` to `.env` and fill values (`APP_URL=http://localhost/Restaurant`).
3. Open `http://localhost/Restaurant/user/index.php`.

## Deploy (Render + hosted MySQL)
See the step-by-step in the chat / below: create a MySQL DB (Aiven or TiDB Cloud), import `db_hosted.sql`, create a Render *Web Service* from this repo (Docker), add the env vars from `.env.example`.

**Default admin:** `admin@restie.local` / `admin123` – change it immediately after first login.
