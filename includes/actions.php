<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * POST handlers for signed-in users. Each action validates its input, saves, writes the audit
 * log and redirects. If anything is wrong, $error is set and the same page is shown again
 * with the user's input still filled in.
 */

const JOB_STATUSES = ['Pending', 'In Progress', 'Completed', 'Cancelled'];
const PLUMBER_JOB_STATUSES = ['Pending', 'In Progress', 'Completed'];
const JOB_SOURCES = ['Phone call', 'WhatsApp', 'Customer portal', 'Other'];
const PAYMENT_METHODS = ['EFT', 'Cash', 'Card', 'Other'];
const QUOTE_STATUSES = ['Sent', 'Accepted', 'Rejected', 'Expired'];
const MAX_LINE_ITEMS = 50;

// Who may run each action. Anything not listed is refused.
const ACTION_ROLES = [
    'customer_save' => OFFICE_ROLES,
    'job_save' => OFFICE_ROLES,
    'job_status' => STAFF_ROLES,
    'document_create' => OFFICE_ROLES,
    'quote_status' => OFFICE_ROLES,
    'convert_quote' => OFFICE_ROLES,
    'payment_save' => OFFICE_ROLES,
    'payment_proof' => OFFICE_ROLES,
    'submission_review' => OFFICE_ROLES,
    'portal_invite' => OFFICE_ROLES,
    'portal_toggle' => OFFICE_ROLES,
    'message_send' => ALL_ROLES,
    'account_password' => ALL_ROLES,
    'profile_save' => ['customer'],
    'contact_save' => STAFF_ROLES,
    'email_change' => ALL_ROLES,
    'quote_request_create' => ['customer'],
    'quote_request_decline' => OFFICE_ROLES,
    'request_create' => ['customer'],
    'submission_create' => ['customer'],
    'recovery_regenerate' => ['owner'],
    'settings_save' => ['owner'],
    'user_save' => ['owner'],
    'user_toggle' => ['owner'],
    'reset_link' => ['owner'],
    'backup_create' => ['owner'],
    'restore_test' => ['owner'],
];

$action = post_str('action');
$storedProof = null; // a newly uploaded or copied file, deleted again if saving fails

if (isset(ACTION_ROLES[$action]) && !has_role(ACTION_ROLES[$action])) {
    if (wants_json()) {
        json_out(['ok' => false, 'error' => 'You do not have access to do that.'], 403);
    }
    http_response_code(403);
    exit('You do not have access to do that.');
}

try {
    switch ($action) {
        // ------------------------------------------------------------- customers
        case 'customer_save':
            $id = v_id('customer_id', 'customer', false);
            $values = [
                v_text('customer_name', 'Customer name', 150, true, 2),
                v_phone('phone', 'Phone number'),
                v_email('email', 'Email address'),
                v_text('address', 'Address', 500),
                v_text('notes', 'Notes', 1000),
            ];
            if ($id) {
                require_row($pdo, 'SELECT customer_id FROM customers WHERE customer_id = ?', [$id], 'Customer not found.');
                $pdo->prepare('UPDATE customers SET customer_name=?, phone=?, email=?, address=?, notes=? WHERE customer_id=?')
                    ->execute([...$values, $id]);
                log_action($pdo, 'Customer updated', 'customer', $id);
                flash('Customer updated.');
            } else {
                $pdo->prepare('INSERT INTO customers(customer_name, phone, email, address, notes) VALUES (?,?,?,?,?)')
                    ->execute($values);
                log_action($pdo, 'Customer created', 'customer', (int)$pdo->lastInsertId());
                flash('Customer added.');
            }
            redirect('index.php?page=customers');

        // ------------------------------------------------------------- jobs
        case 'job_save':
            $id = v_id('job_id', 'job', false);
            $customer = v_id('customer_id', 'customer');
            require_row($pdo, 'SELECT customer_id FROM customers WHERE customer_id = ?', [$customer], 'Choose a valid customer.');
            $service = post_str('service_type') === '' ? null : v_enum('service_type', 'service', array_keys(SERVICE_TYPES));
            $fields = [
                $customer,
                v_text('description', 'Job description', 2000, true, 3),
                v_text('job_address', 'Service address', 500),
                v_date('scheduled_date', 'Scheduled date'),
                v_enum('status', 'job status', JOB_STATUSES, 'Pending'),
                v_enum('source_channel', 'request channel', JOB_SOURCES, 'Other'),
                $service,
                v_enum('urgency', 'urgency', URGENCY_LEVELS, 'Normal'),
                v_text('notes', 'Notes', 1000),
            ];
            // assign: 'keep' (edit default), 'auto' (new-job default), 'none', or a plumber's user ID
            $assign = post_str('assign') ?: ($id ? 'keep' : 'auto');
            if (!in_array($assign, ['keep', 'auto', 'none'], true) && !ctype_digit($assign)) {
                fail('Choose a valid plumber.');
            }
            $pdo->beginTransaction();
            if ($id) {
                $old = require_row($pdo, 'SELECT job_id, status, assigned_to FROM jobs WHERE job_id = ?', [$id], 'Job not found.');
                $pdo->prepare('UPDATE jobs SET customer_id=?, description=?, job_address=?, scheduled_date=?, status=?,
                        source_channel=?, service_type=?, urgency=?, notes=?, updated_at=CURRENT_TIMESTAMP WHERE job_id=?')
                    ->execute([...$fields, $id]);
                if ($old['status'] !== $fields[4]) {
                    post_system_message($pdo, $id, "Status changed to {$fields[4]}.");
                }
                log_action($pdo, 'Job updated', 'job', $id, $fields[4]);
                $message = 'Job updated.';
            } else {
                $ref = next_ref($pdo, 'jobs', 'job_reference', 'JOB');
                $pdo->prepare('INSERT INTO jobs(customer_id, description, job_address, scheduled_date, status, source_channel,
                        service_type, urgency, notes, created_by, job_reference) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([...$fields, current_user()['user_id'], $ref]);
                $id = (int)$pdo->lastInsertId();
                $old = ['assigned_to' => null];
                log_action($pdo, 'Job created', 'job', $id, $ref);
                $message = "Job {$ref} created.";
            }
            if ($assign === 'auto') {
                assign_job($pdo, $id, pick_plumber($pdo));
            } elseif ($assign === 'none' && $old['assigned_to'] !== null) {
                assign_job($pdo, $id, null);
            } elseif (ctype_digit($assign) && (int)$assign !== (int)$old['assigned_to']) {
                assign_job($pdo, $id, (int)$assign);
            }
            $plumber = $pdo->prepare('SELECT u.full_name FROM jobs j JOIN users u ON u.user_id = j.assigned_to WHERE j.job_id = ?');
            $plumber->execute([$id]);
            $name = $plumber->fetchColumn();
            $pdo->commit();
            flash($message . ($name ? " Assigned to {$name}." : ' No plumber assigned yet.'));
            redirect('index.php?page=job_view&id=' . $id);

        case 'job_status':
            $id = v_id('job_id', 'job');
            $job = accessible_job($pdo, $id);
            if (!$job) {
                fail('Job not found.');
            }
            $status = v_enum('status', 'job status', role() === 'plumber' ? PLUMBER_JOB_STATUSES : JOB_STATUSES);
            if ($status !== $job['status']) {
                $pdo->prepare('UPDATE jobs SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE job_id = ?')->execute([$status, $id]);
                post_system_message($pdo, $id, "Status changed to {$status} by " . current_user()['full_name'] . '.');
                log_action($pdo, 'Job status changed', 'job', $id, $status);
            }
            flash("{$job['job_reference']} is now {$status}.");
            $back = post_str('return');
            if ($back === 'job_view') {
                redirect('index.php?page=job_view&id=' . $id);
            }
            if ($back === 'dashboard') {
                redirect('index.php');
            }
            $filter = post_str('filter');
            redirect('index.php?page=jobs' . (in_array($filter, ['open', 'unassigned', 'Completed', 'Cancelled'], true) ? '&status=' . rawurlencode($filter) : ''));

        // ------------------------------------------------------------- quotations and invoices
        case 'document_create':
            $type = v_enum('doc_type', 'document type', ['quotation', 'invoice']);
            $isQ = $type === 'quotation';
            $customer = v_id('customer_id', 'customer');
            require_row($pdo, 'SELECT customer_id FROM customers WHERE customer_id = ?', [$customer], 'Choose a valid customer.');
            $job = v_id('job_id', 'job', false);
            if ($job) {
                require_row($pdo, 'SELECT job_id FROM jobs WHERE job_id = ? AND customer_id = ?', [$job, $customer],
                    'The selected job belongs to a different customer.');
            }
            $issue = v_date('issue_date', 'Issue date', true);
            $endDate = $isQ ? v_date('valid_until', 'Valid until date') : v_date('due_date', 'Payment due date');
            if ($endDate !== null && $endDate < $issue) {
                fail(($isQ ? 'Valid until' : 'Payment due') . ' date cannot be before the issue date.');
            }
            $notes = v_text('notes', 'Notes', 1000);
            $quoteRequest = $isQ ? v_id('quote_request_id', 'quotation request', false) : null;
            if ($quoteRequest) {
                require_row($pdo, "SELECT request_id FROM quote_requests WHERE request_id = ? AND customer_id = ? AND status = 'New'",
                    [$quoteRequest, $customer], 'That quotation request has already been answered or belongs to another customer.');
            }
            $items = document_items_from_post();
            $totalCents = array_sum(array_column($items, 'cents'));
            if ($totalCents <= 0) {
                fail('The total must be more than R 0.00.');
            }
            $total = number_format($totalCents / 100, 2, '.', '');

            $s = settings($pdo);
            $pdo->beginTransaction();
            if ($isQ) {
                $ref = next_ref($pdo, 'quotations', 'quotation_number', (string)$s['quotation_prefix']);
                $pdo->prepare("INSERT INTO quotations(customer_id, job_id, quotation_number, issue_date, valid_until, subtotal, total,
                        status, notes, created_by) VALUES (?,?,?,?,?,?,?,'Sent',?,?)")
                    ->execute([$customer, $job, $ref, $issue, $endDate, $total, $total, $notes, current_user()['user_id']]);
                $itemSql = 'INSERT INTO quotation_items(quotation_id, description, quantity, unit_price, line_total) VALUES (?,?,?,?,?)';
            } else {
                $ref = next_ref($pdo, 'invoices', 'invoice_number', (string)$s['invoice_prefix']);
                $pdo->prepare("INSERT INTO invoices(customer_id, job_id, invoice_number, issue_date, due_date, subtotal, total,
                        amount_paid, balance_due, status, notes, created_by) VALUES (?,?,?,?,?,?,?,0,?,'Issued',?,?)")
                    ->execute([$customer, $job, $ref, $issue, $endDate, $total, $total, $total, $notes, current_user()['user_id']]);
                $itemSql = 'INSERT INTO invoice_items(invoice_id, description, quantity, unit_price, line_total) VALUES (?,?,?,?,?)';
            }
            $id = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare($itemSql);
            foreach ($items as $item) {
                $ins->execute([$id, $item['description'], $item['qty'], $item['price'], number_format($item['cents'] / 100, 2, '.', '')]);
            }
            if (!$isQ) {
                refresh_invoice_status($pdo, $id); // a back-dated due date makes it Overdue straight away
            }
            $docType = $isQ ? 'Quotation' : 'Invoice';
            $pdo->prepare('INSERT INTO documents(customer_id, job_id, document_type, document_reference, created_by) VALUES (?,?,?,?,?)')
                ->execute([$customer, $job, $docType, $ref, current_user()['user_id']]);
            log_action($pdo, $docType . ' created', $type, $id, $ref);
            if ($quoteRequest) {
                $upd = $pdo->prepare("UPDATE quote_requests SET status = 'Quoted', quotation_id = ?, handled_by = ?, handled_at = ?
                    WHERE request_id = ? AND status = 'New'");
                $upd->execute([$id, current_user()['user_id'], time(), $quoteRequest]);
                if ($upd->rowCount() !== 1) {
                    fail('That quotation request has already been answered.');
                }
                log_action($pdo, 'Quotation request answered', 'quote_request', $quoteRequest, $ref);
            }
            $pdo->commit();
            redirect('index.php?page=print&type=' . $type . '&id=' . $id);

        case 'quote_status':
            $id = v_id('quotation_id', 'quotation');
            $status = v_enum('status', 'quotation status', QUOTE_STATUSES);
            $quote = require_row($pdo, 'SELECT status FROM quotations WHERE quotation_id = ?', [$id], 'Quotation not found.');
            if ($quote['status'] === 'Converted') {
                fail('This quotation has already been converted to an invoice and can no longer change.');
            }
            $pdo->prepare('UPDATE quotations SET status = ? WHERE quotation_id = ?')->execute([$status, $id]);
            log_action($pdo, 'Quotation status changed', 'quotation', $id, $status);
            flash('Quotation status updated.');
            redirect('index.php?page=quotations');

        case 'convert_quote':
            $qid = v_id('quotation_id', 'quotation');
            $s = settings($pdo);
            $pdo->beginTransaction();
            $quote = require_row($pdo, "SELECT * FROM quotations WHERE quotation_id = ? AND status = 'Accepted'", [$qid],
                'Only accepted quotations can be converted.');
            // Mark it converted first: if two people click at once, only one update succeeds.
            $upd = $pdo->prepare("UPDATE quotations SET status = 'Converted' WHERE quotation_id = ? AND status = 'Accepted'");
            $upd->execute([$qid]);
            if ($upd->rowCount() !== 1) {
                fail('This quotation has already been converted.');
            }
            $ref = next_ref($pdo, 'invoices', 'invoice_number', (string)$s['invoice_prefix']);
            // Due date left empty = "Upon receipt", matching the standard payment terms.
            $pdo->prepare("INSERT INTO invoices(customer_id, job_id, quotation_id, invoice_number, issue_date, due_date, subtotal, total,
                    amount_paid, balance_due, status, created_by) VALUES (?,?,?,?,?,NULL,?,?,0,?,'Issued',?)")
                ->execute([$quote['customer_id'], $quote['job_id'], $qid, $ref, today(), $quote['subtotal'], $quote['total'],
                    $quote['total'], current_user()['user_id']]);
            $iid = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO invoice_items(invoice_id, description, quantity, unit_price, line_total)
                    SELECT ?, description, quantity, unit_price, line_total FROM quotation_items WHERE quotation_id = ? ORDER BY item_id')
                ->execute([$iid, $qid]);
            $pdo->prepare('INSERT INTO documents(customer_id, job_id, document_type, document_reference, created_by) VALUES (?,?,?,?,?)')
                ->execute([$quote['customer_id'], $quote['job_id'], 'Invoice', $ref, current_user()['user_id']]);
            log_action($pdo, 'Quotation converted to invoice', 'invoice', $iid, $ref);
            $pdo->commit();
            redirect('index.php?page=print&type=invoice&id=' . $iid);

        // ------------------------------------------------------------- payments
        case 'payment_save':
            $invoiceId = v_id('invoice_id', 'invoice');
            $amount = v_decimal_value(post_str('amount'), 'Amount received', 0.01, 100000000, false);
            $date = v_date('payment_date', 'Payment date', true);
            if ($date > today()) {
                fail('Payment date cannot be in the future.');
            }
            $method = v_enum('payment_method', 'payment method', PAYMENT_METHODS);
            $reference = v_text('reference', 'Payment reference', 100);
            $notes = v_text('notes', 'Notes', 1000);
            $storedProof = store_proof_upload($config, $_FILES['proof'] ?? null);

            $pdo->beginTransaction();
            $inv = require_row($pdo, "SELECT invoice_id, invoice_number, total FROM invoices WHERE invoice_id = ? AND status <> 'Cancelled'",
                [$invoiceId], 'Choose a valid invoice.');
            $sum = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?');
            $sum->execute([$invoiceId]);
            $balanceCents = to_cents($inv['total']) - to_cents($sum->fetchColumn());
            if ($balanceCents <= 0) {
                fail("{$inv['invoice_number']} is already fully paid.");
            }
            if (to_cents($amount) > $balanceCents) {
                fail('Payment cannot be more than the outstanding balance of ' . money($balanceCents / 100) . '.');
            }
            $pdo->prepare('INSERT INTO payments(invoice_id, recorded_by, amount, payment_date, payment_method, reference,
                    proof_file, proof_mime, proof_name, notes) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$invoiceId, current_user()['user_id'], $amount, $date, $method, $reference,
                    $storedProof['file'] ?? null, $storedProof['mime'] ?? null, $storedProof['name'] ?? null, $notes]);
            $pid = (int)$pdo->lastInsertId();
            refresh_invoice_status($pdo, $invoiceId);
            log_action($pdo, 'Payment recorded', 'payment', $pid, $inv['invoice_number'] . ' ' . $amount . ($storedProof ? ' (with proof)' : ''));
            $pdo->commit();
            flash('Payment of ' . money($amount) . " recorded against {$inv['invoice_number']}.");
            redirect('index.php?page=payments');

        case 'payment_proof':
            $pid = v_id('payment_id', 'payment');
            $payment = require_row($pdo, 'SELECT payment_id, proof_file FROM payments WHERE payment_id = ?', [$pid], 'Payment not found.');
            $storedProof = store_proof_upload($config, $_FILES['proof'] ?? null);
            if (!$storedProof) {
                fail('Choose a PDF, JPG or PNG file to attach.');
            }
            $pdo->prepare('UPDATE payments SET proof_file = ?, proof_mime = ?, proof_name = ? WHERE payment_id = ?')
                ->execute([$storedProof['file'], $storedProof['mime'], $storedProof['name'], $pid]);
            log_action($pdo, $payment['proof_file'] ? 'Proof of payment replaced' : 'Proof of payment attached', 'payment', $pid);
            delete_proof_file($config, $payment['proof_file']);
            flash('Proof of payment saved.');
            redirect('index.php?page=payments');

        // ------------------------------------------------------------- my account (everyone)
        case 'account_password':
            $me = require_row($pdo, 'SELECT * FROM users WHERE user_id = ?', [current_user()['user_id']], 'Account not found.');
            $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
            if (!password_verify($current, $me['password_hash'])) {
                fail('Your current password is incorrect.');
            }
            $new = v_new_password();
            set_password($pdo, (int)$me['user_id'], $new);
            // set_password logs out every session; keep this one logged in.
            $me = require_row($pdo, 'SELECT * FROM users WHERE user_id = ?', [$me['user_id']], 'Account not found.');
            sign_in($me);
            log_action($pdo, 'Password changed', 'user', (int)$me['user_id']);
            flash('Your password has been changed. Any other devices have been logged out.');
            redirect('index.php?page=account');

        case 'recovery_regenerate':
            require_owner();
            $me = require_row($pdo, 'SELECT * FROM users WHERE user_id = ?', [current_user()['user_id']], 'Account not found.');
            $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
            if (!password_verify($current, $me['password_hash'])) {
                fail('Your current password is incorrect.');
            }
            $code = issue_recovery_code($pdo, (int)$me['user_id']);
            log_action($pdo, 'Recovery code regenerated', 'user', (int)$me['user_id']);
            show_once('Your new recovery code', $code, 'Your previous recovery code no longer works. Keep this one somewhere safe. It will not be shown again.');
            redirect('index.php?page=account');

        // ------------------------------------------------------------- owner only
        case 'settings_save':
            require_owner();
            $quotePrefix = v_prefix('quotation_prefix', 'Quotation prefix');
            $invoicePrefix = v_prefix('invoice_prefix', 'Invoice prefix');
            if ($quotePrefix === $invoicePrefix) {
                fail('Quotation and invoice prefixes must be different.');
            }
            $account = v_text('account_number', 'Account number', 30);
            if ($account !== null && !preg_match('/^[0-9 ]{5,30}$/', $account)) {
                fail('Account number may only contain digits and spaces.');
            }
            $pdo->prepare('UPDATE business_settings SET business_name=?, tagline=?, contact_phone=?, business_email=?, business_address=?,
                    bank_name=?, account_name=?, account_number=?, payment_terms=?, footer_text=?, quotation_prefix=?, invoice_prefix=?,
                    updated_at=CURRENT_TIMESTAMP WHERE setting_id=1')
                ->execute([
                    v_text('business_name', 'Business name', 150, true, 2),
                    v_text('tagline', 'Tagline', 180) ?? '',
                    v_phone('contact_phone', 'Contact phone') ?? '',
                    v_email('business_email', 'Business email') ?? '',
                    v_text('business_address', 'Business address', 500),
                    v_text('bank_name', 'Bank name', 80) ?? '',
                    v_text('account_name', 'Account name', 120) ?? '',
                    $account ?? '',
                    v_text('payment_terms', 'Payment terms', 255) ?? '',
                    v_text('footer_text', 'Document footer', 255) ?? '',
                    $quotePrefix,
                    $invoicePrefix,
                ]);
            log_action($pdo, 'Business settings updated', 'settings', 1);
            flash('Business settings saved. New quotations and invoices will use them.');
            redirect('index.php?page=settings');

        case 'user_save':
            require_owner();
            $name = v_text('full_name', 'Full name', 120, true, 2);
            $email = v_staff_email($config, 'email_local');
            $phone = v_phone('phone', 'Phone number');
            $password = v_password('password', 'Temporary password');
            $role = v_enum('role', 'role', ['admin', 'plumber', 'owner']);
            $exists = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = ?');
            $exists->execute([$email]);
            if ((int)$exists->fetchColumn() > 0) {
                fail("{$email} is already used by another account.");
            }
            $pdo->prepare('INSERT INTO users(full_name, email, password_hash, role, phone) VALUES (?,?,?,?,?)')
                ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role, $phone]);
            log_action($pdo, 'Team account created', 'user', (int)$pdo->lastInsertId(), $role);
            flash("{$name} can now log in as {$email}. Ask them to change the temporary password in My account."
                . ($role === 'owner' ? ' They should also create a recovery code there.' : ''));
            redirect('index.php?page=users');

        case 'user_toggle':
            require_owner();
            $uid = v_id('user_id', 'account');
            $activate = post_str('active') === '1';
            $target = require_row($pdo, "SELECT * FROM users WHERE user_id = ? AND role <> 'customer'", [$uid], 'Account not found.');
            if ($uid === (int)current_user()['user_id']) {
                fail('You cannot deactivate your own account.');
            }
            if (!$activate && $target['role'] === 'owner') {
                $owners = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner' AND is_active = 1")->fetchColumn();
                if ($owners <= 1) {
                    fail('The business must keep at least one active owner account.');
                }
            }
            $pdo->beginTransaction();
            // Bumping session_version signs the person out everywhere immediately.
            $pdo->prepare('UPDATE users SET is_active = ?, session_version = session_version + 1 WHERE user_id = ?')
                ->execute([$activate ? 1 : 0, $uid]);
            $moved = 0;
            if (!$activate) {
                $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$uid]);
                if ($target['role'] === 'plumber') {
                    $moved = reassign_open_jobs($pdo, $uid);
                }
            }
            log_action($pdo, $activate ? 'Team account reactivated' : 'Team account deactivated', 'user', $uid);
            $pdo->commit();
            flash($target['full_name'] . ($activate ? ' can log in again.' : ' has been deactivated and logged out.')
                . ($moved ? " Their {$moved} open job(s) were reassigned." : ''));
            redirect('index.php?page=users');

        case 'reset_link':
            require_owner();
            $uid = v_id('user_id', 'account');
            $target = require_row($pdo, "SELECT * FROM users WHERE user_id = ? AND is_active = 1 AND role <> 'customer'", [$uid],
                'Reset links can only be created for active accounts.');
            if ($uid === (int)current_user()['user_id']) {
                fail('Change your own password in My account.');
            }
            $token = create_reset_token($pdo, $uid, (int)current_user()['user_id']);
            log_action($pdo, 'Password reset link created', 'user', $uid);
            show_once('One-time reset link for ' . $target['full_name'], app_url($config, 'index.php?page=reset&token=' . $token),
                'Send this link to them privately. It works once and expires in 1 hour. Creating a new link cancels this one.');
            redirect('index.php?page=users');

        // ------------------------------------------------------------- customer portal (office side)
        case 'portal_invite':
            $cid = v_id('customer_id', 'customer');
            $c = require_row($pdo, 'SELECT * FROM customers WHERE customer_id = ?', [$cid], 'Customer not found.');
            $u = $pdo->prepare("SELECT * FROM users WHERE customer_id = ? AND role = 'customer'");
            $u->execute([$cid]);
            $user = $u->fetch();
            if (!$user) {
                $email = strtolower(trim((string)$c['email']));
                if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    fail('Add a valid email address to this customer first. It becomes their login name.');
                }
                if (is_staff_email($config, $email)) {
                    fail('Customer accounts cannot use a staff email address.');
                }
                $taken = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = ?');
                $taken->execute([$email]);
                if ((int)$taken->fetchColumn() > 0) {
                    fail("{$email} is already used by another account.");
                }
                $pdo->prepare("INSERT INTO users(full_name, email, password_hash, role, phone, customer_id) VALUES (?,?,?,'customer',?,?)")
                    ->execute([$c['customer_name'], $email, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $c['phone'], $cid]);
                $user = ['user_id' => (int)$pdo->lastInsertId(), 'is_active' => 1];
                log_action($pdo, 'Customer portal account created', 'customer', $cid);
            } elseif ((int)$user['is_active'] !== 1) {
                fail('Portal access for this customer is switched off. Switch it on first.');
            }
            $token = create_reset_token($pdo, (int)$user['user_id'], (int)current_user()['user_id'], 7 * 86400);
            log_action($pdo, 'Customer portal link created', 'customer', $cid);
            show_once('Portal login link for ' . $c['customer_name'], app_url($config, 'index.php?page=reset&token=' . $token),
                'Send this link to the customer privately (for example on WhatsApp). They use it once to choose a password. It expires in 7 days.');
            redirect('index.php?page=customer_edit&id=' . $cid);

        case 'portal_toggle':
            $cid = v_id('customer_id', 'customer');
            $activate = post_str('active') === '1';
            $user = require_row($pdo, "SELECT * FROM users WHERE customer_id = ? AND role = 'customer'", [$cid], 'This customer has no portal account.');
            $pdo->prepare('UPDATE users SET is_active = ?, session_version = session_version + 1 WHERE user_id = ?')
                ->execute([$activate ? 1 : 0, $user['user_id']]);
            if (!$activate) {
                $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$user['user_id']]);
            }
            log_action($pdo, $activate ? 'Customer portal access restored' : 'Customer portal access removed', 'customer', $cid);
            flash($activate ? 'Portal access switched on.' : 'Portal access switched off. The customer has been logged out.');
            redirect('index.php?page=customer_edit&id=' . $cid);

        case 'submission_review':
            $sid = v_id('submission_id', 'proof of payment');
            $decision = v_enum('decision', 'decision', ['approve', 'reject']);
            $pdo->beginTransaction();
            $sub = require_row($pdo, "SELECT ps.*, i.invoice_number, i.total, i.status AS invoice_status FROM payment_submissions ps
                    JOIN invoices i ON i.invoice_id = ps.invoice_id WHERE ps.submission_id = ? AND ps.status = 'Pending'",
                [$sid], 'This proof of payment has already been reviewed.');
            $me = (int)current_user()['user_id'];
            if ($decision === 'reject') {
                $note = v_text('review_note', 'Reason for rejecting', 255, true, 3);
                $upd = $pdo->prepare("UPDATE payment_submissions SET status = 'Rejected', review_note = ?, reviewed_by = ?, reviewed_at = ?
                    WHERE submission_id = ? AND status = 'Pending'");
                $upd->execute([$note, $me, time(), $sid]);
                if ($upd->rowCount() !== 1) {
                    fail('This proof of payment has already been reviewed.');
                }
                log_action($pdo, 'Proof of payment rejected', 'invoice', (int)$sub['invoice_id'], $sub['invoice_number'] . ': ' . $note);
                $pdo->commit();
                flash("Proof for {$sub['invoice_number']} rejected. The customer can see your reason and send a new one.");
                redirect('index.php?page=payments');
            }
            if ($sub['invoice_status'] === 'Cancelled') {
                fail('This invoice has been cancelled.');
            }
            $amount = v_decimal_value(post_str('amount') !== '' ? post_str('amount') : (string)$sub['amount'], 'Amount', 0.01, 100000000, false);
            $sum = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?');
            $sum->execute([$sub['invoice_id']]);
            $balanceCents = to_cents($sub['total']) - to_cents($sum->fetchColumn());
            if (to_cents($amount) > $balanceCents) {
                fail('The amount is more than the outstanding balance of ' . money(max(0, $balanceCents) / 100) . '.');
            }
            $storedProof = ['file' => copy_proof_file($config, (string)$sub['proof_file'])];
            $pdo->prepare('INSERT INTO payments(invoice_id, recorded_by, amount, payment_date, payment_method, reference,
                    proof_file, proof_mime, proof_name, notes) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$sub['invoice_id'], $me, $amount, $sub['payment_date'], $sub['payment_method'], $sub['reference'],
                    $storedProof['file'], $sub['proof_mime'], $sub['proof_name'], "Verified from customer proof #{$sid}"]);
            $pid = (int)$pdo->lastInsertId();
            $upd = $pdo->prepare("UPDATE payment_submissions SET status = 'Approved', payment_id = ?, reviewed_by = ?, reviewed_at = ?,
                    review_note = ? WHERE submission_id = ? AND status = 'Pending'");
            $upd->execute([$pid, $me, time(), $amount !== number_format((float)$sub['amount'], 2, '.', '') ? 'Verified amount: ' . money($amount) : null, $sid]);
            if ($upd->rowCount() !== 1) {
                fail('This proof of payment has already been reviewed.');
            }
            refresh_invoice_status($pdo, (int)$sub['invoice_id']);
            log_action($pdo, 'Proof of payment approved', 'payment', $pid, $sub['invoice_number'] . ' ' . $amount);
            $pdo->commit();
            $storedProof = null;
            flash('Payment of ' . money($amount) . " verified and recorded against {$sub['invoice_number']}.");
            redirect('index.php?page=payments');

        // ------------------------------------------------------------- job chat (everyone with access to the job)
        case 'message_send':
            $jobId = v_id('job_id', 'job');
            $job = accessible_job($pdo, $jobId);
            if (!$job) {
                fail('Job not found.');
            }
            if ($job['status'] === 'Cancelled') {
                fail('This job has been cancelled, so the chat is closed.');
            }
            if (rate_limited($pdo, 'msg|' . current_user()['user_id'], 20, 60)) {
                fail('You are sending messages very quickly. Please wait a minute.');
            }
            $location = v_location();
            $text = v_text('body', 'Message', MESSAGE_MAX_LENGTH, $location === null);
            $mid = post_message($pdo, $jobId, $text, $location);
            mark_messages_read($pdo, $jobId);
            if (wants_json()) {
                json_out(['ok' => true, 'id' => $mid]);
            }
            redirect('index.php?page=job_view&id=' . $jobId . '#chat');

        // ------------------------------------------------------------- customer portal (customer side)
        case 'request_create':
            if (rate_limited($pdo, 'request|' . current_user()['user_id'], 10, 3600)) {
                fail('You have sent a lot of requests in the last hour. Please call us if it is urgent.');
            }
            $service = v_enum('service_type', 'service', array_keys(SERVICE_TYPES));
            $urgency = v_enum('urgency', 'urgency', URGENCY_LEVELS, 'Normal');
            $description = v_text('description', 'Description of the problem', 2000, true, 5);
            $address = v_text('job_address', 'Service address', 500, true, 5);
            $preferred = v_date('scheduled_date', 'Preferred date');
            if ($preferred !== null && $preferred < today()) {
                fail('The preferred date cannot be in the past.');
            }
            $location = v_location();
            $pdo->beginTransaction();
            $ref = next_ref($pdo, 'jobs', 'job_reference', 'JOB');
            $pdo->prepare("INSERT INTO jobs(customer_id, created_by, job_reference, source_channel, service_type, urgency, description,
                    job_address, scheduled_date, status) VALUES (?,?,?,'Customer portal',?,?,?,?,?,'Pending')")
                ->execute([my_customer_id(), current_user()['user_id'], $ref, $service, $urgency, $description, $address, $preferred]);
            $jobId = (int)$pdo->lastInsertId();
            post_system_message($pdo, $jobId, "Request {$ref} received: {$service} ({$urgency}).");
            if ($location) {
                post_message($pdo, $jobId, 'My location for this job.', $location);
            }
            assign_job($pdo, $jobId, pick_plumber($pdo));
            log_action($pdo, 'Service request submitted', 'job', $jobId, $ref);
            $pdo->commit();
            flash("Thank you. Your request {$ref} has been received. You can chat with us and your plumber below.");
            redirect('index.php?page=job_view&id=' . $jobId);

        case 'submission_create':
            $invoiceId = v_id('invoice_id', 'invoice');
            $inv = require_row($pdo, "SELECT * FROM invoices WHERE invoice_id = ? AND customer_id = ? AND status NOT IN ('Cancelled', 'Draft')",
                [$invoiceId, my_customer_id()], 'Invoice not found.');
            $sum = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?');
            $sum->execute([$invoiceId]);
            $balanceCents = to_cents($inv['total']) - to_cents($sum->fetchColumn());
            if ($balanceCents <= 0) {
                fail('This invoice is already paid in full.');
            }
            if (!empty(pending_submissions($pdo, my_customer_id())[$invoiceId])) {
                fail('You already sent proof of payment for this invoice. We will verify it shortly.');
            }
            $amount = v_decimal_value(post_str('amount'), 'Amount paid', 0.01, 100000000, false);
            if (to_cents($amount) > $balanceCents) {
                fail('The amount cannot be more than the balance due of ' . money($balanceCents / 100) . '.');
            }
            $date = v_date('payment_date', 'Payment date', true);
            if ($date > today()) {
                fail('Payment date cannot be in the future.');
            }
            $method = v_enum('payment_method', 'payment method', PAYMENT_METHODS, 'EFT');
            $reference = v_text('reference', 'Payment reference', 100);
            $notes = v_text('notes', 'Notes', 1000);
            if (rate_limited($pdo, 'proof|' . current_user()['user_id'], 10, 3600)) {
                fail('Too many uploads in the last hour. Please try again later.');
            }
            $storedProof = store_proof_upload($config, $_FILES['proof'] ?? null);
            if (!$storedProof) {
                fail('Attach your proof of payment (PDF, JPG or PNG, up to 5 MB).');
            }
            $pdo->prepare('INSERT INTO payment_submissions(invoice_id, customer_id, submitted_by, amount, payment_date, payment_method,
                    reference, proof_file, proof_mime, proof_name, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$invoiceId, my_customer_id(), current_user()['user_id'], $amount, $date, $method, $reference,
                    $storedProof['file'], $storedProof['mime'], $storedProof['name'], $notes]);
            log_action($pdo, 'Proof of payment submitted', 'invoice', $invoiceId, $inv['invoice_number'] . ' ' . $amount);
            $storedProof = null;
            flash("Thank you. Your proof of payment for {$inv['invoice_number']} was sent. The invoice shows \"Awaiting verification\" until we confirm it.");
            redirect('index.php?page=billing');

        case 'quote_request_create':
            if (rate_limited($pdo, 'quote|' . current_user()['user_id'], 10, 3600)) {
                fail('You have sent a lot of quotation requests in the last hour. Please call us if it is urgent.');
            }
            $service = v_enum('service_type', 'service', array_keys(SERVICE_TYPES));
            $description = v_text('description', 'Description of the work', 2000, true, 5);
            $address = v_text('job_address', 'Address where the work is needed', 500, true, 5);
            $preferred = v_date('preferred_date', 'Preferred date');
            if ($preferred !== null && $preferred < today()) {
                fail('The preferred date cannot be in the past.');
            }
            $pdo->prepare('INSERT INTO quote_requests(customer_id, submitted_by, service_type, description, job_address, preferred_date)
                    VALUES (?,?,?,?,?,?)')
                ->execute([my_customer_id(), current_user()['user_id'], $service, $description, $address, $preferred]);
            log_action($pdo, 'Quotation requested', 'quote_request', (int)$pdo->lastInsertId(), $service);
            flash('Thank you. Your quotation request has been sent to our office. Your quotation will appear here once it is ready.');
            redirect('index.php?page=quote_request');

        case 'quote_request_decline':
            $rid = v_id('request_id', 'quotation request');
            $note = v_text('office_note', 'Reason', 255, true, 3);
            $upd = $pdo->prepare("UPDATE quote_requests SET status = 'Declined', office_note = ?, handled_by = ?, handled_at = ?
                WHERE request_id = ? AND status = 'New'");
            $upd->execute([$note, current_user()['user_id'], time(), $rid]);
            if ($upd->rowCount() !== 1) {
                fail('This quotation request has already been answered.');
            }
            log_action($pdo, 'Quotation request declined', 'quote_request', $rid, $note);
            flash('Quotation request declined. The customer can see your reason.');
            redirect('index.php?page=quote_requests');

        // ------------------------------------------------------------- my account: contact details and email
        case 'contact_save':
            $phone = v_phone('phone', 'Phone number');
            $pdo->prepare('UPDATE users SET phone = ? WHERE user_id = ?')->execute([$phone, current_user()['user_id']]);
            log_action($pdo, 'Phone number changed', 'user', (int)current_user()['user_id']);
            flash('Your phone number has been saved.');
            redirect('index.php?page=account');

        case 'email_change':
            $me = require_row($pdo, 'SELECT * FROM users WHERE user_id = ?', [current_user()['user_id']], 'Account not found.');
            $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
            if ($me['role'] === 'customer') {
                $email = (string)v_email('email', 'New email address', true);
                if (is_staff_email($config, $email)) {
                    fail('Addresses ending in @' . staff_domain($config) . ' are for Moroka Plumbing staff.');
                }
            } else {
                $email = v_staff_email($config, 'email_local');
            }
            if (!password_verify($current, $me['password_hash'])) {
                fail('Your current password is incorrect, so the email address was not changed.');
            }
            if ($email === strtolower((string)$me['email'])) {
                fail('That is already your email address.');
            }
            $taken = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = ? AND user_id <> ?');
            $taken->execute([$email, $me['user_id']]);
            if ((int)$taken->fetchColumn() > 0) {
                fail("{$email} is already used by another account.");
            }
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE users SET email = ? WHERE user_id = ?')->execute([$email, $me['user_id']]);
            if ($me['role'] === 'customer') {
                $pdo->prepare('UPDATE customers SET email = ? WHERE customer_id = ?')->execute([$email, my_customer_id()]);
            }
            log_action($pdo, 'Email address changed', 'user', (int)$me['user_id'], $me['email'] . ' -> ' . $email);
            $pdo->commit();
            $_SESSION['user']['email'] = $email;
            flash("Your email address is now {$email}. Use it the next time you log in.");
            redirect('index.php?page=account');

        case 'profile_save':
            $name = v_text('full_name', 'Full name', 120, true, 2);
            $phone = v_phone('phone', 'Phone number', true);
            $address = v_text('address', 'Address', 500, true, 5);
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE customers SET customer_name = ?, phone = ?, address = ? WHERE customer_id = ?')
                ->execute([$name, $phone, $address, my_customer_id()]);
            $pdo->prepare('UPDATE users SET full_name = ?, phone = ? WHERE user_id = ?')->execute([$name, $phone, current_user()['user_id']]);
            log_action($pdo, 'Customer updated their profile', 'customer', my_customer_id());
            $pdo->commit();
            flash('Your details have been saved.');
            redirect('index.php?page=account');

        case 'backup_create':
            require_owner();
            $messages = run_scheduled_jobs($pdo, $config, true);
            log_action($pdo, 'Backup created manually', 'backup', null, implode(' ', $messages));
            flash(implode(' ', $messages), str_contains(implode(' ', $messages), 'FAILED') ? 'error' : 'success');
            redirect('index.php?page=backup');

        case 'restore_test':
            require_owner();
            $report = run_restore_test($pdo, $config);
            log_action($pdo, 'Restore test run', 'backup', null, $report['message']);
            flash($report['message'], $report['ok'] ? 'success' : 'error');
            redirect('index.php?page=backup');

        default:
            http_response_code(400);
            fail('Unknown action.');
    }
} catch (ValidationError $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    delete_proof_file($config, $storedProof['file'] ?? null);
    $error = $ex->getMessage();
    if (wants_json()) {
        json_out(['ok' => false, 'error' => $error], 422);
    }
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    delete_proof_file($config, $storedProof['file'] ?? null);
    error_log('Moroka action error (' . $action . '): ' . $ex);
    $error = 'Something went wrong and nothing was saved. Please check your entries and try again.';
    if (wants_json()) {
        json_out(['ok' => false, 'error' => $error], 500);
    }
}

/** Reads and validates the line items of a quotation or invoice form. */
function document_items_from_post(): array
{
    $descs = $_POST['item_description'] ?? [];
    $qtys = $_POST['item_qty'] ?? [];
    $prices = $_POST['item_price'] ?? [];
    if (!is_array($descs) || !is_array($qtys) || !is_array($prices)) {
        fail('Add at least one line item.');
    }
    $descs = array_values($descs);
    $qtys = array_values($qtys);
    $prices = array_values($prices);
    if (count($descs) > MAX_LINE_ITEMS) {
        fail('A document can have at most ' . MAX_LINE_ITEMS . ' line items.');
    }
    $items = [];
    $line = 0;
    foreach ($descs as $i => $desc) {
        $line++;
        $desc = is_string($desc) ? trim($desc) : '';
        $qty = is_string($qtys[$i] ?? null) ? trim($qtys[$i]) : '';
        $price = is_string($prices[$i] ?? null) ? trim($prices[$i]) : '';
        if ($desc === '' && ($qty === '' || $qty === '1') && ($price === '' || $price === '0')) {
            continue; // untouched empty row
        }
        if ($desc === '') {
            fail("Line {$line}: enter a description.");
        }
        if (mb_strlen($desc) > 255 || !mb_check_encoding($desc, 'UTF-8')) {
            fail("Line {$line}: the description must be 255 characters or fewer.");
        }
        $q = v_decimal_value($qty, "Line {$line} quantity", 0.01, 100000, false);
        $p = v_decimal_value($price, "Line {$line} unit price", 0, 10000000);
        $items[] = ['description' => $desc, 'qty' => $q, 'price' => $p, 'cents' => (int)round(to_cents($q) * to_cents($p) / 100)];
    }
    if (!$items) {
        fail('Add at least one line item.');
    }
    return $items;
}
