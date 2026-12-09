<?php
// Interactive setup for a new or existing install: php scripts/setup.php
// Writes db.php and includes/config.php if missing, creates the tables, and stores
// every email setting (including the From address) in rmsettings. Safe to re-run.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from the command line: php scripts/setup.php\n");
}

$root = dirname(__DIR__);

function ask($question, $default = '', $secret = false)
{
    $hint = $default === '' ? '' : ($secret ? ' [keep current]' : " [$default]");
    echo $question . $hint . ': ';
    if ($secret) shell_exec('stty -echo 2>/dev/null');
    $line = fgets(STDIN);
    if ($line === false) exit("\nInput ended, nothing more saved.\n");
    $answer = trim($line);
    if ($secret) { shell_exec('stty echo 2>/dev/null'); echo "\n"; }
    return $answer === '' ? $default : $answer;
}

// Replace one line of a template with a PHP literal, without regex backreferences touching the value.
function setLine($template, $pattern, $code)
{
    return preg_replace_callback($pattern, function () use ($code) { return $code; }, $template, 1);
}

function askValid($question, $default, $isValid, $secret = false)
{
    while (true) {
        $answer = ask($question, $default, $secret);
        if ($isValid($answer)) return $answer;
        echo "  Not valid, try again.\n";
    }
}

$notEmpty = function ($v) { return $v !== ''; };
$isEmail = function ($v) { return (bool) filter_var($v, FILTER_VALIDATE_EMAIL); };

// 1. Database: eduroam must use Polaris's database, because both read rmsettings.
$dbFile = "$root/db.php";
if (!file_exists($dbFile)) {
    $polaris = [];
    $polarisConfig = dirname($root) . '/polaris/includes/config.php';
    if (is_readable($polarisConfig)) {
        preg_match_all('/define\(\s*([\'"])RAD_DB_(HOST|NAME|USER|PASS)\1\s*,\s*([\'"])((?:\\\\.|(?!\3).)*)\3/', file_get_contents($polarisConfig), $m, PREG_SET_ORDER);
        foreach ($m as $row) $polaris[$row[2]] = stripslashes($row[4]);
        echo "Using Polaris database settings from $polarisConfig as defaults.\n";
    }
    $values = [
        'dbHost' => ask('Database host', $polaris['HOST'] ?? 'localhost'),
        'dbName' => ask('Database name (same as Polaris)', $polaris['NAME'] ?? 'radius'),
        'dbUser' => ask('Database user', $polaris['USER'] ?? 'root'),
        'dbPass' => isset($polaris['PASS']) ? ask('Database password', $polaris['PASS'], true) : ask('Database password', '', true),
    ];
    $template = file_get_contents("$root/db.example.php");
    foreach ($values as $var => $value) {
        $template = setLine($template, '/^\$' . $var . '\s*=.*;$/m', '$' . $var . ' = ' . var_export($value, true) . ';');
    }
    file_put_contents($dbFile, $template);
    echo "Wrote db.php\n";
}

require $dbFile;
if (!isset($pdo)) exit("\nCould not connect to the database. Fix db.php and run again.\n");

// 2. Site config: only the URL and allowed username domains differ per institution.
$configFile = "$root/includes/config.php";
if (!file_exists($configFile)) {
    $host = basename(dirname($root));
    $isHost = strpos($host, '.') !== false; // /var/www/<host>/eduroam layout
    $guessDomain = $isHost ? preg_replace(['/^idp-/', '/\.nren\.net\.np$/'], '', $host) . '.edu.np' : '';
    $url = rtrim(askValid('Site URL', $isHost ? "https://$host" : '', $notEmpty), '/') . '/';
    $domains = array_filter(array_map('trim', explode(',', askValid('Allowed username domains, comma separated', $guessDomain, $notEmpty))));
    $template = file_get_contents("$root/includes/config.example.php");
    $template = setLine($template, '/^\$site_baseurl\s*=.*;$/m', '$site_baseurl = ' . var_export($url, true) . ';');
    $template = setLine($template, '/\$allowed_domains = \[.*?\];/s', '$allowed_domains = ' . var_export(array_values($domains), true) . ';');
    file_put_contents($configFile, $template);
    echo "Wrote includes/config.php\n";
}

// 3. Tables: rmsettings (Polaris schema, normally already there) and eduroam's own tables.
$pdo->exec("CREATE TABLE IF NOT EXISTS rmsettings (
    settingid INT PRIMARY KEY AUTO_INCREMENT,
    vkey VARCHAR(255) NOT NULL UNIQUE,
    data LONGTEXT DEFAULT NULL
)");
// init.php ends with exit, so run it as its own process.
shell_exec('cd ' . escapeshellarg("$root/includes") . ' && ' . escapeshellarg(PHP_BINARY) . ' init.php 2>&1');
foreach (['eduroam_request', 'password_reset'] as $table) {
    if (!$pdo->query("SHOW TABLES LIKE '$table'")->rowCount()) exit("Table $table is missing; check includes/init.php.\n");
}
echo "Tables ready.\n\n";

// 4. Email settings, shared with Polaris. Enter keeps the current value.
$current = $pdo->query("SELECT vkey, data FROM rmsettings")->fetchAll(PDO::FETCH_KEY_PAIR);
$get = function ($key, $default = '') use ($current) {
    return isset($current[$key]) && $current[$key] !== '' ? $current[$key] : $default;
};

$settings = [];
$settings['site_name'] = askValid('Site name', $get('site_name'), $notEmpty);
$settings['mail_send'] = askValid('Mail sending (enable/disable)', $get('mail_send', 'enable'), function ($v) { return in_array($v, ['enable', 'disable'], true); });
$settings['mail_hostname'] = askValid('SMTP host', $get('mail_hostname', 'smtp.gmail.com'), $notEmpty);
$settings['mail_port'] = askValid('SMTP port', $get('mail_port', '587'), 'ctype_digit');
$settings['mail_secure'] = askValid('SMTP security (tls/ssl/none)', $get('mail_secure', 'tls'), function ($v) { return in_array($v, ['tls', 'ssl', 'none'], true); });
$settings['mail_username'] = askValid('SMTP username', $get('mail_username'), $notEmpty);
$settings['mail_password'] = askValid('SMTP password (app password for Gmail)', $get('mail_password'), $notEmpty, true);
$defaultFrom = $get('admin_email', $isEmail($settings['mail_username']) ? $settings['mail_username'] : '');
$settings['admin_email'] = askValid('From email address (with Gmail, the SMTP username)', $defaultFrom, $isEmail);

$upsert = $pdo->prepare("INSERT INTO rmsettings (vkey, data) VALUES (:vkey, :data) ON DUPLICATE KEY UPDATE data = VALUES(data)");
foreach ($settings as $key => $value) {
    $upsert->execute([':vkey' => $key, ':data' => $value]);
}
echo "Email settings saved.\n\n";

// 5. Optional real test through the same sender the app uses.
$testTo = ask('Send a test email to (blank to skip)');
if ($testTo !== '') {
    require_once "$root/includes/email.php";
    foreach ($settings as $key => $value) $GLOBALS[$key] = $value;
    $result = sendEmail($testTo, 'Test', $settings['site_name'] . ' test email', 'Email from the eduroam setup script works.');
    echo $result['success'] ? "Test email sent to $testTo\n" : 'Test email failed: ' . $result['error'] . "\n";
}

echo "\nAdd these cron jobs (crontab -e) if not already there:\n";
echo "*/10 * * * * /usr/bin/php $root/scripts/collect_radius_auth_stats.php >/dev/null 2>&1\n";
echo "55 23 * * * /usr/bin/php $root/scripts/backup_radius_log.php >/dev/null 2>&1\n";
