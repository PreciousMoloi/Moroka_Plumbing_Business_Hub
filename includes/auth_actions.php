<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * POST handlers for the pages that work without logging in:
 * login, setup (first owner account), forgot (owner recovery code) and reset (one-time link).
 * On success they redirect; on failure they set $error and the page is shown again.
 */

try {
    if ($page === 'login') {
        $email = post_str('email');
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $keys = throttle_keys('login', $email);
        if (is_throttled($pdo, $keys)) {
            fail('Too many failed login attempts. Please wait 15 minutes and try again.');
        }
        $user = check_credentials($pdo, $email, $password);
        if (!$user) {
            record_failure($pdo, $keys);
            fail('Email or password is incorrect.');
        }
        clear_failures($pdo, $keys);
        sign_in($user);
        log_action($pdo, 'User logged in', 'user', (int)$user['user_id']);
        redirect('index.php');
    }

    if ($page === 'setup') {
        $name = v_text('full_name', 'Full name', 120, true, 2);
        $email = v_staff_email($config, 'email_local');
        $password = v_new_password();

        $pdo->beginTransaction();
        if (db_driver($pdo) === 'mysql') {
            // Lock a row so two people can't both complete setup at the same moment.
            $pdo->query('SELECT setting_id FROM business_settings WHERE setting_id = 1 FOR UPDATE');
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
            $pdo->rollBack();
            flash('Setup has already been completed. Please log in.', 'warning');
            redirect('index.php?page=login');
        }
        $pdo->prepare("INSERT INTO users(full_name, email, password_hash, role) VALUES (?,?,?,'owner')")
            ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        $id = (int)$pdo->lastInsertId();
        $code = issue_recovery_code($pdo, $id);
        $pdo->commit();

        $user = require_row($pdo, 'SELECT * FROM users WHERE user_id = ?', [$id], 'Account not found.');
        sign_in($user);
        log_action($pdo, 'Initial owner account created', 'user', $id);
        show_once('Your recovery code', $code,
            'Write this down and keep it somewhere safe. It is the only way to reset your password if you forget it. It will not be shown again.');
        redirect('index.php');
    }

    if ($page === 'register') {
        if (rate_limited($pdo, 'register|' . client_ip(), 10, 3600)) {
            fail('Too many sign-up attempts from this connection. Please try again in an hour.');
        }
        $name = v_text('full_name', 'Full name', 120, true, 2);
        $email = v_email('email', 'Email address', true);
        if (is_staff_email($config, (string)$email)) {
            fail('Addresses ending in @' . staff_domain($config) . ' are for Moroka Plumbing staff. Please use your own email address.');
        }
        $phone = v_phone('phone', 'Phone number', true);
        $address = v_text('address', 'Address', 500, true, 5);
        $password = v_new_password();
        if (post_str('consent') !== '1') {
            fail('Please agree that we may use your details to provide our services.');
        }
        $exists = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = ?');
        $exists->execute([$email]);
        if ((int)$exists->fetchColumn() > 0) {
            fail('An account with this email address already exists. Log in instead, or ask us for a reset link.');
        }
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO customers(customer_name, phone, email, address, notes) VALUES (?,?,?,?,?)')
            ->execute([$name, $phone, $email, $address, 'Registered through the customer portal.']);
        $customerId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO users(full_name, email, password_hash, role, phone, customer_id) VALUES (?,?,?,'customer',?,?)")
            ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $phone, $customerId]);
        $userId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO audit_logs(user_id, action, entity_type, entity_id) VALUES (?, 'Customer registered', 'customer', ?)")
            ->execute([$userId, $customerId]);
        $pdo->commit();
        $_SESSION['login_email'] = $email;  // pre-fills the login form once
        $_SESSION['just_registered'] = true; // login page shows only the login form until they log in
        flash('Your account has been created, ' . explode(' ', $name)[0] . '. Please log in with your email address and password.');
        redirect('index.php?page=login');
    }

    if ($page === 'forgot') {
        $email = post_str('email');
        $keys = throttle_keys('recover', $email);
        if (is_throttled($pdo, $keys)) {
            fail('Too many attempts. Please wait 15 minutes and try again.');
        }
        $password = v_new_password();
        $s = $pdo->prepare("SELECT * FROM users WHERE email = ? AND role = 'owner' AND is_active = 1 AND recovery_hash IS NOT NULL");
        $s->execute([strtolower($email)]);
        $user = $s->fetch();
        $hash = $user['recovery_hash'] ?? '$2y$10$C8IaJJPd2ACnuayYCr6OM.L7DN0y56qAjYngr86EJFo69t6RIznMW';
        $code = normalise_recovery_code(post_str('recovery_code'));
        if (!password_verify($code, $hash) || !$user) {
            record_failure($pdo, $keys);
            fail('That email address and recovery code do not match.');
        }
        clear_failures($pdo, $keys);
        set_password($pdo, (int)$user['user_id'], $password);
        $newCode = issue_recovery_code($pdo, (int)$user['user_id']);
        $pdo->prepare("INSERT INTO audit_logs(user_id, action, entity_type, entity_id) VALUES (?, 'Password reset with recovery code', 'user', ?)")
            ->execute([$user['user_id'], $user['user_id']]);
        flash('Your password has been changed. Log in with your new password.');
        show_once('Your NEW recovery code', $newCode,
            'Your old recovery code no longer works. Write this new one down and keep it safe. It will not be shown again.');
        redirect('index.php?page=login');
    }

    if ($page === 'reset') {
        $token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
        $reset = find_reset_token($pdo, $token);
        if (!$reset) {
            fail('This reset link is invalid, has already been used, or has expired. Ask the owner for a new one.');
        }
        $password = v_new_password();
        set_password($pdo, (int)$reset['user_id'], $password); // also deletes the link so it can't be reused
        $pdo->prepare("INSERT INTO audit_logs(user_id, action, entity_type, entity_id) VALUES (?, 'Password set with reset link', 'user', ?)")
            ->execute([$reset['user_id'], $reset['user_id']]);
        if (current_user()) {
            sign_out();
        }
        flash('Your new password is set. You can now log in.');
        redirect('index.php?page=login');
    }
} catch (ValidationError $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $error = $ex->getMessage();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Moroka auth error: ' . $ex);
    $error = 'Something went wrong. Please try again.';
}
