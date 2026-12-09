<?php

// Shared email sender: every page that sends mail goes through sendEmail().

// Include config
require_once __DIR__ . '/config.php';

/**
 * Send email with improved security and error handling
 * 
 * @param string $to Recipient email address
 * @param string $fullname Recipient full name
 * @param string $subject Email subject
 * @param string $message Email message content (HTML supported)
 * @return array Returns array with 'success' boolean and 'message' or 'error' string
 */
function sendEmail($to, $fullname, $subject, $message) {
    global $mail_hostname, $mail_secure, $mail_port, $mail_username, $mail_password, 
           $admin_email, $site_name, $pdo;

    // Per-server config.php files drift from the template, so fall back to rmsettings
    // (shared with Polaris) for anything config.php did not set.
    $db = [];
    if ($pdo instanceof PDO) {
        try {
            $db = $pdo->query("SELECT vkey, data FROM rmsettings")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            error_log("Email settings lookup failed: " . $e->getMessage());
        }
    }

    // Configuration with defaults
    $config = [
        'mail_hostname' => $mail_hostname ?: ($db['mail_hostname'] ?? ''),
        'mail_secure' => $mail_secure ?: ($db['mail_secure'] ?? 'tls'),
        'mail_port' => $mail_port ?: ($db['mail_port'] ?? 587),
        'mail_username' => $mail_username ?: ($db['mail_username'] ?? ''),
        'mail_password' => $mail_password ?: ($db['mail_password'] ?? ''),
        'admin_email' => $admin_email ?: ($db['admin_email'] ?? ''),
        'site_name' => $site_name ?: ($db['site_name'] ?? 'Website'),
        'max_emails_per_hour' => 10
    ];

    // Polaris setup never stores admin_email; send from the SMTP account itself.
    if (empty($config['admin_email']) && filter_var($config['mail_username'], FILTER_VALIDATE_EMAIL)) {
        $config['admin_email'] = $config['mail_username'];
    }
    
    // Check for missing required config
    $missing = array_filter(['mail_hostname', 'mail_username', 'mail_password', 'admin_email'], function ($key) use ($config) {
        return empty($config[$key]);
    });
    if ($missing) {
        return ['success' => false, 'error' => 'Email configuration is incomplete (missing: ' . implode(', ', $missing) . ')'];
    }
    
    // Validate inputs
    $validation_result = validateEmailInputs($to, $fullname, $subject, $message);
    if (!$validation_result['valid']) {
        return ['success' => false, 'error' => $validation_result['error']];
    }
    
    // Credentials may go to any address; only the eduroam username is domain-checked.
    if (!class_exists('PHPMailer')) {
        require_once __DIR__ . '/class.phpmailer.php';
        require_once __DIR__ . '/class.smtp.php';
    }

    $mail = new PHPMailer();
    $mail->isSMTP();
    $mail->SMTPAuth   = true;
    $mail->Host       = $config['mail_hostname'];
    $mail->Port       = (int) $config['mail_port'];
    $mail->SMTPSecure = $config['mail_secure'] === 'none' ? '' : $config['mail_secure'];
    $mail->Username   = $config['mail_username'];
    $mail->Password   = $config['mail_password'];
    $mail->From       = $config['admin_email'];
    $mail->FromName   = $config['site_name'];
    $mail->addReplyTo($config['admin_email'], $config['site_name']);
    $mail->XMailer    = $config['site_name'];
    $mail->isHTML(true);
    $mail->addAddress($to, $fullname);
    $mail->Subject    = $subject;
    $mail->Body       = $message;

    if (!$mail->send()) {
        error_log("Email sending failed: " . $mail->ErrorInfo);
        return ['success' => false, 'error' => 'Failed to send email: ' . $mail->ErrorInfo];
    }
    return ['success' => true, 'message' => 'Email sent successfully'];
}

/**
 * Validate all email inputs
 */
function validateEmailInputs($to, $fullname, $subject, $message) {
    // Check if all required fields are present
    if (empty($to) || empty($fullname) || empty($subject) || empty($message)) {
        return ['valid' => false, 'error' => 'All fields are required'];
    }
    
    // Validate email format
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['valid' => false, 'error' => 'Invalid email format'];
    }
    
    // Check for reasonable length limits
    if (strlen($fullname) > 100) {
        return ['valid' => false, 'error' => 'Full name is too long (max 100 characters)'];
    }
    
    if (strlen($subject) > 200) {
        return ['valid' => false, 'error' => 'Subject is too long (max 200 characters)'];
    }
    
    if (strlen($message) > 10000) {
        return ['valid' => false, 'error' => 'Message is too long (max 10000 characters)'];
    }
    
    // Check for potential header injection
    if (preg_match('/[\r\n]/', $to) || preg_match('/[\r\n]/', $fullname) || preg_match('/[\r\n]/', $subject)) {
        return ['valid' => false, 'error' => 'Invalid characters detected in headers'];
    }
    
    return ['valid' => true];
}
