<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * POST handlers for signed-in users. Each action validates its input, saves, writes the audit
 * log and redirects. If anything is wrong, $error is set and the same page is shown again
 * with the user's input still filled in.
 */

const JOB_STATUSES = ['Pending', 'In Progress', 'Completed', 'Cancelled'];
const JOB_SOURCES = ['Phone call', 'WhatsApp', 'Other'];
const PAYMENT_METHODS = ['EFT', 'Cash', 'Card', 'Other'];
const QUOTE_STATUSES = ['Sent', 'Accepted', 'Rejected', 'Expired'];
const MAX_LINE_ITEMS = 50;

$action = post_str('action');
$storedProof = null; // a newly uploaded file, deleted again if saving fails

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
            $fields = [
                $customer,
                v_text('description', 'Job description', 2000, true, 3),
                v_text('job_address', 'Service address', 500),
                v_date('scheduled_date', 'Scheduled date'),
                v_enum('status', 'job status', JOB_STATUSES, 'Pending'),
                v_enum('source_channel', 'request channel', JOB_SOURCES, 'Other'),
                v_text('notes', 'Notes', 1000),
            ];
            if ($id) {
                require_row($pdo, 'SELECT job_id FROM jobs WHERE job_id = ?', [$id], 'Job not found.');
                $pdo->prepare('UPDATE jobs SET customer_id=?, description=?, job_address=?, scheduled_date=?, status=?,
                        source_channel=?, notes=?, updated_at=CURRENT_TIMESTAMP WHERE job_id=?')
                    ->execute([...$fields, $id]);
                log_action($pdo, 'Job updated', 'job', $id, $fields[4]);
                flash('Job updated.');
            } else {
                $pdo->beginTransaction();
                $ref = next_ref($pdo, 'jobs', 'job_reference', 'JOB');
                $pdo->prepare('INSERT INTO jobs(customer_id, description, job_address, scheduled_date, status, source_channel,
                        notes, created_by, job_reference) VALUES (?,?,?,?,?,?,?,?,?)')
                    ->execute([...$fields, current_user()['user_id'], $ref]);
                log_action($pdo, 'Job created', 'job', (int)$pdo->lastInsertId(), $ref);
                $pdo->commit();
                flash("Job {$ref} created.");
            }
            redirect('index.php?page=jobs');

        case 'job_status':
            $id = v_id('job_id', 'job');
            $status = v_enum('status', 'job status', JOB_STATUSES);
            $job = require_row($pdo, 'SELECT job_reference FROM jobs WHERE job_id = ?', [$id], 'Job not found.');
            $pdo->prepare('UPDATE jobs SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE job_id = ?')->execute([$status, $id]);
            log_action($pdo, 'Job status changed', 'job', $id, $status);
            flash("{$job['job_reference']} is now {$status}.");
            $back = post_str('filter');
            redirect('index.php?page=jobs' . (in_array($back, ['open', 'Completed', 'Cancelled'], true) ? '&status=' . rawurlencode($back) : ''));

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
            // set_password signs out every session; keep this one signed in.
            $me = require_row($pdo, 'SELECT * FROM users WHERE user_id = ?', [$me['user_id']], 'Account not found.');
            sign_in($me);
            log_action($pdo, 'Password changed', 'user', (int)$me['user_id']);
            flash('Your password has been changed. Any other devices have been signed out.');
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
            $email = v_email('email', 'Email', true);
            $password = v_password('password', 'Temporary password');
            $role = v_enum('role', 'role', ['admin', 'owner']);
            $exists = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = ?');
            $exists->execute([$email]);
            if ((int)$exists->fetchColumn() > 0) {
                fail('An account with that email address already exists.');
            }
            $pdo->prepare('INSERT INTO users(full_name, email, password_hash, role) VALUES (?,?,?,?)')
                ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
            log_action($pdo, 'Team account created', 'user', (int)$pdo->lastInsertId(), $role);
            flash("Account created for {$name}. Ask them to change the temporary password in My account."
                . ($role === 'owner' ? ' They should also create a recovery code there.' : ''));
            redirect('index.php?page=users');

        case 'user_toggle':
            require_owner();
            $uid = v_id('user_id', 'account');
            $activate = post_str('active') === '1';
            $target = require_row($pdo, 'SELECT * FROM users WHERE user_id = ?', [$uid], 'Account not found.');
            if ($uid === (int)current_user()['user_id']) {
                fail('You cannot deactivate your own account.');
            }
            if (!$activate && $target['role'] === 'owner') {
                $owners = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner' AND is_active = 1")->fetchColumn();
                if ($owners <= 1) {
                    fail('The business must keep at least one active owner account.');
                }
            }
            // Bumping session_version signs the person out everywhere immediately.
            $pdo->prepare('UPDATE users SET is_active = ?, session_version = session_version + 1 WHERE user_id = ?')
                ->execute([$activate ? 1 : 0, $uid]);
            if (!$activate) {
                $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$uid]);
            }
            log_action($pdo, $activate ? 'Team account reactivated' : 'Team account deactivated', 'user', $uid);
            flash($target['full_name'] . ($activate ? ' can sign in again.' : ' has been deactivated and signed out.'));
            redirect('index.php?page=users');

        case 'reset_link':
            require_owner();
            $uid = v_id('user_id', 'account');
            $target = require_row($pdo, 'SELECT * FROM users WHERE user_id = ? AND is_active = 1', [$uid],
                'Reset links can only be created for active accounts.');
            if ($uid === (int)current_user()['user_id']) {
                fail('Change your own password in My account.');
            }
            $token = create_reset_token($pdo, $uid, (int)current_user()['user_id']);
            log_action($pdo, 'Password reset link created', 'user', $uid);
            show_once('One-time reset link for ' . $target['full_name'], app_url($config, 'index.php?page=reset&token=' . $token),
                'Send this link to them privately. It works once and expires in 1 hour. Creating a new link cancels this one.');
            redirect('index.php?page=users');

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
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    delete_proof_file($config, $storedProof['file'] ?? null);
    error_log('Moroka action error (' . $action . '): ' . $ex);
    $error = 'Something went wrong and nothing was saved. Please check your entries and try again.';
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
