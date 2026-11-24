Moroka Plumbing Business Hub
A web app that runs the day-to-day admin of Moroka Plumbing, a plumbing business in
Benoni, Gauteng (owner: Andrew Radingwana, five plumbers): job requests, plumber
allocation, quotations, invoices, payments and customer communication, all in one place.

Live site: https://morokaplumbing.page.gd

The problem
From an in-person interview with the owner (24 November 2026, confirmed by email):

About 10 enquiries a week arrive by WhatsApp and phone, with no single list of
pending, ongoing and completed jobs.
Each quotation or invoice takes 15–30 minutes to type in Microsoft Word.
Payments are checked by hand against proof-of-payment screenshots.

This has cost the business real money:

A customer’s request was forgotten. She waited, then hired another plumber.
A finished job was never invoiced. By the time it was noticed, the customer refused to
pay.
Customers who wait too long for a quotation go to another plumber.

“The system is so thoughtful and efficient.” (Andrew Radingwana, owner)

The solution

Before                            With the Business Hub

Requests scattered across         One job register; customers can also request a plumber
WhatsApp and calls                online

                               New jobs are assigned to the plumber with the fewest

Owner decides who goes where
open jobs

Quotes and invoices typed in      Branded, numbered quotations and invoices, printable or
Word                              saved as PDF in one click

Payment screenshots checked       Customers upload proof; the office approves it and the
by hand                           invoice updates to Paid

                                Customers share their location in the job chat, and it

Phone calls to find the address
opens in Google Maps

No backup                         Automatic daily backups, each one restore-tested

Test accounts
Use a separate private/incognito window for each account, because one browser holds
one login at a time.

Role             Email                            Password             What to try

                                                                     Team accounts,

Owner            test.owner@moroka.co.za          Testowner123@        Business settings,
Backups

                                                                     Quotation requests,

Office
eunice.moloi@moroka.co.za        Eunice123@           invoices, approving
administrator
proofs of payment

                                                                     Assigned jobs, chat,

Plumber          walter.segwapa@moroka.co.za      Walter123@
Start / Complete job

                                                                     Same as above

Plumber          plumber1.sifiso@moroka.co.za     Sifiso123@           (shows automatic
allocation)

                                                                     Request a plumber or
                                                                     a quotation, chat,

Customer         test.customer@example.com        Refilwe123@
send proof of
payment

Suggested walkthrough (about 5 minutes)

1. Customer: Request a plumber → send a chat message → Share my current location.
2. Plumber: the job is already assigned → reply in the chat → Start job → Mark complete.
3. Office administrator: Invoices → New invoice for the test customer.
4. Customer: Invoices & payments → Send proof (any small PDF or image). The status

shows “Awaiting verification”.
5. Office administrator: Payments → Approve. The customer’s invoice now shows Paid.

All data in the live demo is made up. Banking and contact details are placeholders.

Who can do what

Role              Logs in with             Can do

                                        request a plumber or a quotation, chat and share
               their own email (self-
                                        their location, view their own invoices and

Customer          registration or an
quotations, upload proof of payment, update their
office invite link)
details

                                        see only the jobs assigned to them, update

Plumber            name@moroka.co.za       progress, chat with the customer, navigate to the
shared location

                                        customers, jobs, quotation requests, quotations,

Office
name@moroka.co.za       invoices, payments, verifying proofs of payment,
administrator
inviting customers

                                        everything above, plus team accounts, business

Owner              name@moroka.co.za
settings and backups

Features
Customers

Self-registration, then log in
Request a plumber by service (burst pipes, burst geysers, blocked drains, leaking pipes,
tiling, bathroom renovations), marked Normal, Urgent or Emergency, with step-by-step
progress tracking
Request a quotation: it goes only to the office (never to plumbers), and the customer
sees “Quotation ready” with a link once it’s done
Upload proof of payment: the invoice shows “Awaiting verification” until the office
approves or rejects it with a reason

Plumbers

Automatic allocation: each new job goes to the active plumber with the fewest open jobs

(ties go to whoever has waited longest). The office can reassign, and a deactivated
plumber’s open jobs move to the others.
Job cards with the customer’s phone number, address, urgency and a Navigate button

Office and owner

Customers (add, edit, search), jobs (create, edit, filter, quick status changes), quotation
request queue
Quotations (accept, reject, convert to an invoice; converted quotes are locked) and
invoices numbered with the prefixes set in Business settings, printable on one A4 page
Payments: full or partial, cent-accurate balances, and unpaid invoices past their due
date become Overdue automatically
Team accounts: staff must use @moroka.co.za ; deactivating someone logs them out
immediately
Automatic backups (database plus proof files) with automatic restore testing

Everyone

One job chat per job, shared by customer, plumber and office, updating every few
seconds, with location sharing and unread counts
My account: change name/phone, email (the current password is required) and
password

Tech stack
PHP 8.1+ (no framework), MySQL / MariaDB, plain HTML, CSS and JavaScript
Hosted on InfinityFree (free tier) with HTTPS
Chosen because it runs on free shared hosting, which the business can afford to keep
running

Project structure

index.php             Front controller: routing and role checks for every page
cron.php              Scheduled backup + restore test (web cron or command line)
includes/
bootstrap.php       Config, database connection, security headers, session
security.php        Login, rate limiting, CSRF, password resets, recovery codes
validation.php      Server-side validation helpers
actions.php         Every form action (create job, invoice, payment, …) with role
rules

auth_actions.php   Login, registration, setup, password recovery
portal.php         Roles, plumber allocation, job chat, customer proofs
uploads.php        Secure proof-of-payment uploads
backup.php         Backups, restore and verification
functions.php      Shared helpers (money, reference numbers, invoice status)
layout.php         Page shell, menu, icons, messages
pages/               One file per screen
assets/              style.css, app.js, icons.svg
schema.sql           Full database structure (fresh install)
upgrade_*.sql        Upgrades for older databases
tests/run.php        Automated test suite
bin/restore.php      Command-line disaster recovery

Running it locally (WampServer / XAMPP)

1. Use PHP 8.1 or newer.
2. Create a database and import schema.sql .
3. Copy config.php.example to config.php and enter the database details.
4. Open index.php in the browser. The first visit goes to setup to create the owner
account. Save the recovery code shown.

Deploying (InfinityFree)

1. Create two MySQL databases: one for the app and an empty one for restore testing.
2. Import schema.sql into the app database.
3. Upload assets/ , includes/ , pages/ , storage/.htaccess , .htaccess , index.php
and cron.php to htdocs . Do not upload tests/ , bin/ , SQL files or any local
config.php .
4. Create config.php on the server with the host, database names, user, password and
app_url (the https:// address).
5. Open the site and complete setup. Free subdomains get HTTPS automatically, and
location sharing needs HTTPS.

Security
Passwords hashed with password_hash ; reset tokens and recovery codes stored only as
hashes
CSRF token on every form; logging out requires POST

Login and recovery rate limiting (5 failures per email and IP in 15 minutes), plus limits on
sign-ups, chat, requests and uploads
Session ID renewed at login; HttpOnly, SameSite and Secure cookies; 2-hour idle
timeout
Role checks on every page and every action: customers only see their own jobs, chats,
invoices and proofs, and plumbers only their assigned jobs
Every request re-checks the account, so deactivation and password changes apply on
the next click
Server-side validation of every field; all output escaped; strict Content-Security-Policy
with no inline scripts
Uploads: file type checked from the content (not the name), random file names, private
storage, served with a sandbox
Customer proofs never mark an invoice paid by themselves: the office verifies each one
Code, config, SQL, backup and test files can’t be opened from the web

Backups
A backup ( .zip with database.sql , all proof files and a checksum manifest) is made
automatically every 24 hours. It’s triggered by the first page view after the interval, by a
free web cron calling cron.php?key=… , or by a server cron.
After each backup it is restored into a separate test database and every table and file is
checked. Results appear on the Backups page.
Disaster recovery: php bin/restore.php –file=NAME.zip –yes , or import
database.sql with phpMyAdmin.

Testing

php tests/run.php

396 automated checks run the app over HTTP like a browser does, using a throw-away
database. They cover every feature, role separation (for example, a plumber can’t open
another plumber’s job), validation, uploads, rate limits, backups and restore. I also tested
the full process by hand on the live site: request → allocation → chat → completion →
invoice → proof → approval.

Known limits

Reset links and portal invitations are shared by the office (for example on WhatsApp)
rather than emailed, because free hosting blocks outgoing email. @moroka.co.za
addresses are login names only.
The chat refreshes every few seconds rather than instantly (shared hosting has no
WebSockets).
No online payment gateway: payments are verified manually.
VAT is not calculated; to confirm with the business before real use.
Records can’t be deleted from the screens, on purpose, to keep a full history.

What I would build next
WhatsApp notifications (for example “Your plumber is on the way”) through the
WhatsApp Business API
An online payment option so customers can pay invoices directly
A plumber schedule/calendar view and route planning for the day
Photos of the work attached to a job (before and after)
Monthly income and job reports for the owner

How this was built
I built this with the help of AI coding tools, which the assignment allows. The research with
the business, the decisions about what to build, and the testing on the live site are my own.

Data and privacy
Only made-up test data is used. config.php , backups and uploaded files are never
committed (see .gitignore ).