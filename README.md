# Moroka Plumbing Business Hub

A PHP/MySQL web app for a small plumbing business. Customer requests arrive by phone or WhatsApp, quotes and invoices used to be typed in Word, payments were matched by hand, and nothing was backed up off the phone. This app keeps one job register, makes branded quotes and invoices, tracks payments and balances, and backs everything up automatically.

## Features
- Owner and administrative staff accounts (owner-only: team, settings, backups)
- Customers: add, edit, search
- Jobs: create, edit, quick status update from the list, filter by open / completed / cancelled
- Quotations: create, accept/reject, convert to an invoice (converted quotes are locked)
- Invoices: printable A4 / Save as PDF, numbered with the prefixes set in Business settings
- Payments: full or partial, cent-accurate balances, unpaid invoices past their due date become **Overdue** automatically
- Proof of payment: PDF/JPG/PNG upload (max 5 MB), stored privately, viewable only when signed in
- Staff deactivation: signs the person out immediately and blocks sign-in
- Password recovery: owner recovery codes, and one-time reset links an owner creates for anyone
- Automatic backups (database + proof files) with automatic restore testing
- Automated test suite: 230 checks covering every feature, security and validation (`php tests/run.php`)

## Requirements
- PHP 8.1+ with `pdo_mysql`, `zip`, `fileinfo`, `mbstring` (all standard on free hosts)
- MySQL 5.7+ or MariaDB 10.4+
- HTTPS in production

## Install (new database)
1. Upload the project folder to your web root.
2. Create an empty database and import `schema.sql`.
3. Copy `config.php.example` to `config.php` and fill in the database details.
4. Open `index.php`. You will be sent to **setup** to create the owner account.
5. **Write down the recovery code shown after setup.** It is shown only once.
6. In **Business settings**, check the contact and banking details. The defaults are placeholders: keep them for the public demo unless the owner agrees to show the real ones.

Upgrading a version 1 database? Back it up, then import `upgrade_v1_to_v2.sql` once.

## Backups and restore testing
Each backup is a `.zip` in `storage/backups` holding `database.sql` (importable with phpMyAdmin), every proof-of-payment file, and `manifest.json` with a checksum for every table and file. The newest `backup_keep` backups are kept.

**When backups run.** A backup is made when the last one is older than `backup_interval_hours` (default 24). Three triggers, use any:
- **No setup:** the first page anyone opens after the interval runs the backup in the background.
- **Free web cron** (for example cron-job.org): set `cron_key` in `config.php` to 32+ random characters and call `https://your-site/cron.php?key=YOUR_KEY` hourly.
- **Server cron:** `php /path/to/cron.php` (add `--force` to back up now).

**Restore testing.** Create a second, empty database and put its name in `restore_test` in `config.php`. After every backup the app loads the backup into that database and checks every table's row count and checksum, plus every file's SHA-256. The result is shown on the **Backups** page. You can also run it with **Test restore of newest backup**.

**Disaster recovery.** Use `php bin/restore.php --list`, then `php bin/restore.php --file=NAME.zip --yes`. It saves a safety backup of the current data first. Without a command line, import `database.sql` from the zip in phpMyAdmin and upload the `proofs/` folder to `storage/proofs`.

Optional: set `backup_password` to encrypt backup zips with AES-256. Keep a copy of the password somewhere safe.

Download a backup regularly and keep it off the server.

## Password recovery
- **Staff:** the owner opens **Team accounts → Create password reset link** and sends the link privately (for example on WhatsApp). The link works once and expires after 1 hour.
- **Owners:** **Forgot your password?** on the sign-in page takes your email and recovery code. A new recovery code is issued each time. Create or replace your code in **My account**.
- Changing or resetting a password signs that account out on every other device.

## Security
- CSRF token on every form; sign-out needs POST
- Passwords hashed with `password_hash`; reset tokens and recovery codes stored only as hashes
- Sign-in and recovery rate limiting: 5 failures per email and IP address in 15 minutes
- Session ID renewed at sign-in; HttpOnly and SameSite cookies, Secure on HTTPS; 2-hour idle timeout
- Every request re-checks the account, so deactivation, role changes and password changes apply on the next click
- Server-side validation of every field (lengths, dates, amounts to 2 decimals, allowed values, linked records)
- All output escaped; strict Content-Security-Policy (no inline scripts), X-Frame-Options, nosniff
- Uploads: file type read from the content, not the name; images must decode; random file names; stored outside the web folder or behind deny rules; served with a fixed type and a sandbox
- Code, config, SQL, backup and test files can't be opened from the web (`.htaccess` plus PHP guards)

## Tests
```
php tests/run.php
```
Starts PHP's built-in server and uses the app over HTTP like a browser, with a throw-away SQLite database. To run the same tests against MySQL/MariaDB, point `--mysql=/path/to/test-config.php` at two **empty** databases whose names contain `test`. Every table in them is deleted.

## Known limits
- Customers, jobs and invoices can't be deleted or cancelled from the screens (by design, to keep history).
- Reset links are shared by the owner, not emailed (free hosts usually block email).
- No payment gateway: payments are recorded manually.
- VAT is not calculated. Confirm the business's tax requirements before live use.

## Data rules for the Samsung assessment
Use only made-up customer data. Never commit `config.php`, backups or uploaded files to Git (`.gitignore` already excludes them).
