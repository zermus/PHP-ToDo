<?php

declare(strict_types=1);

use App\App;
use App\Auth;
use App\Controllers\AuthController;
use App\Controllers\SettingsController;
use App\Controllers\TaskController;
use App\Controllers\AdminController;
use App\Database;
use App\Installer\Installer;
use App\Installer\Migrator;
use App\Mailer;
use App\Sanitizer;
use PHPMailer\PHPMailer\PHPMailer;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? '') === '--installer') {
    $data = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
    session_save_path(dirname(__DIR__) . '/var/regression');
    session_start();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REMOTE_ADDR'] = $data['ip'];
    $_SESSION['csrf_token'] = 'test-csrf';
    if (!empty($data['authorized'])) {
        $_SESSION['setup_key_hash'] = hash('sha256', 'local-fixture');
    }
    $_POST = $data['post'];
    ob_start();
    register_shutdown_function(static function (): void {
        $body = ob_get_clean();
        echo json_encode(['status' => http_response_code() ?: 200, 'authorized' => isset($_SESSION['setup_key_hash']),
            'completed' => str_contains($body, 'Installation Complete') || str_contains($body, 'Upgrade Complete')]);
    });
    require dirname(__DIR__) . '/public/install.php';
    exit;
}
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/vendor/autoload.php';

function check(bool $condition, string $name): void
{
    if (!$condition) {
        throw new RuntimeException($name);
    }
    echo "PASS: {$name}\n";
}

$runtime = APP_ROOT . '/var/regression';
@mkdir($runtime, 0700, true);
App::init(['base_url' => 'http://localhost', 'mail' => [
    'transport' => 'log', 'log_path' => $runtime . '/mail.log',
]]);
if (in_array('--database', $argv, true) || in_array($argv[1] ?? '', ['--action', '--migration'], true)) {
    if (!getenv('DB_DSN')) {
        throw new RuntimeException('Use a disposable database and explicitly set DB_DSN, DB_USER and DB_PASSWORD.');
    }
    $pdo = new PDO(getenv('DB_DSN'), getenv('DB_USER'), getenv('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);
}
if (($argv[1] ?? '') === '--migration') {
    $migration = require APP_ROOT . '/migrations/004_token_hashes.php';
    $migration['up']($pdo, new Migrator($pdo));
    exit;
}
if (($argv[1] ?? '') === '--action') {
    $data = json_decode(base64_decode($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    session_save_path($runtime);
    session_start();
    $_SESSION = $data['session'] ?? [];
    $_SESSION['csrf_token'] = 'regression-csrf';
    $_POST = $data['post'] ?? [];
    $_GET = $data['get'] ?? [];
    $_COOKIE = $data['cookies'] ?? [];
    $_SERVER['REMOTE_ADDR'] = $data['ip'] ?? '127.0.0.1';
    if (!isset($data['no_csrf'])) {
        $_POST['csrf_token'] = 'regression-csrf';
    }
    ob_start();
    register_shutdown_function(static function (): void {
        $body = ob_get_clean();
        echo json_encode(['body' => $body, 'session' => $_SESSION, 'status' => http_response_code() ?: 200]);
    });
    [$class, $method] = explode(':', $data['call']);
    (new $class())->$method();
    exit;
}

function action(string $call, array $post = [], array $session = [], array $extra = []): array
{
    $payload = base64_encode(json_encode(['call' => $call, 'post' => $post, 'session' => $session] + $extra));
    $process = proc_open([PHP_BINARY, __FILE__, '--action', $payload], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0 || $errors !== '') {
        throw new RuntimeException('Controller process failed: ' . $errors);
    }
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function installer_action(array $data, string $config): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--installer', json_encode($data)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
        null, ['PHPTODO_CONFIG' => $config]);
    $result = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== '') {
        throw new RuntimeException('Installer subprocess failed.');
    }
    return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
}

$assetUrl = parse_url(asset('/js/tasks.js'));
check($assetUrl['path'] === '/assets/js/tasks.js' && preg_match('/^v=' . preg_quote(App::VERSION, '/') . '-[a-f0-9]{12}$/', $assetUrl['query'] ?? ''), 'asset URL includes release and content version');
check(password_meets_policy('Abcdef1 '), 'space symbol accepted');
check(password_meets_policy('Ab1!' . str_repeat('x', 68)), '72 bytes accepted');
check(!password_meets_policy('Ab1!' . str_repeat('x', 69)), '73 bytes rejected');
check(password_meets_policy('Ab1!' . str_repeat('é', 34)), '72 UTF-8 bytes accepted');
check(!password_meets_policy('Ab1!' . str_repeat('é', 35)), 'multibyte byte ceiling');
check(!password_meets_policy("Abcdef1\0"), 'NUL rejected');
check(old_strings(['x' => ['bad'], 'y' => 'ok']) === ['y' => 'ok'], 'old arrays discarded');
check(within_character_limit(str_repeat('é', 255), 255) && !within_character_limit(str_repeat('é', 256), 255), 'VARCHAR character boundaries');
check(str_contains(file_get_contents(APP_ROOT . '/build-release.sh'), 'VERSION="' . App::VERSION . '"')
    && str_contains(file_get_contents(APP_ROOT . '/README.md'), 'Version **' . App::VERSION . '**')
    && is_file(APP_ROOT . '/releases/release-notes-' . App::VERSION . '.md')
    && Migrator::TARGET_VERSION === 5, 'release versions agree');
check(!str_contains(Sanitizer::html('<p>safe<script>alert(1)</script></p>'), '<script'), 'real sanitizer');
check(Sanitizer::html('<p class="ql-align-center ql-indent-1 evil">text</p>') === '<p class="ql-align-center ql-indent-1">text</p>', 'only approved block classes retained');
check(user_timezone('')->getName() === 'UTC' && user_timezone('invalid')->getName() === 'UTC', 'invalid timezones fall back');
check(str_contains(timezone_options('Asia/Tokyo'), 'value="Asia/Tokyo" selected'), 'unlisted active timezone retained');
App::init(['trusted_proxies' => ['2001:0db8::2', '2001:db8::1']]);
$_SERVER['REMOTE_ADDR'] = '2001:db8::2';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.5, 2001:0db8::3, 2001:0db8::1';
check(request_client_ip() === '2001:db8::3', 'trusted proxy chain skips normalized proxy addresses');
unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
App::init(['base_url' => 'http://localhost', 'mail' => ['transport' => 'log', 'log_path' => $runtime . '/mail.log']]);
$mail = new PHPMailer(true);
$mail->CharSet = PHPMailer::CHARSET_UTF8;
$mail->setFrom('test@example.test', 'Test');
$mail->addAddress('recipient@example.test', 'Recipient');
$mail->Subject = 'Regression';
$mail->Body = 'Test message';
check($mail->preSend() && str_contains($mail->getSentMIMEMessage(), 'Test message'), 'updated PHPMailer MIME execution');
check(Mailer::send('test@example.test', 'Test', 'Regression', 'Test message'), 'application log transport');
foreach ([1, 2, 3] as $version) {
    $html = \App\View::render('install/upgrade', ['title' => 'Upgrade', 'fromVersion' => $version, 'toVersion' => 4, 'appVersion' => App::VERSION]);
    check(str_contains($html, 'name="cleanup_legacy"') === ($version === 1)
        && !str_contains($html, 'value="1" checked'), "cleanup visibility schema {$version}");
}
check(str_contains(file_get_contents(APP_ROOT . '/public/install.php'), '$version === 1 && !empty($_POST[\'cleanup_legacy\'])'), 'server cleanup guard');
if (!in_array('--database', $argv, true)) {
    echo "SKIP: database checks (use --database with an empty disposable DB_DSN).\n";
    exit;
}
check($pdo->query('SHOW TABLES')->fetchAll() === [], 'database is empty before destructive fixtures');
$installConfig = tempnam($runtime, 'installer-');
$parts = [];
foreach (explode(';', substr(getenv('DB_DSN'), strlen('mysql:'))) as $entry) {
    [$key, $value] = array_pad(explode('=', $entry, 2), 2, null);
    $parts[$key] = $value;
}
$installHost = isset($parts['unix_socket']) ? 'localhost;unix_socket=' . $parts['unix_socket'] : ($parts['host'] ?? 'localhost');
file_put_contents($installConfig, '<?php return ' . var_export([
    'db' => ['host' => $installHost, 'port' => $parts['port'] ?? 3306, 'name' => $parts['dbname'],
        'user' => getenv('DB_USER'), 'pass' => getenv('DB_PASSWORD')],
    'setup_key' => 'local-fixture', 'mail' => ['transport' => 'log', 'log_path' => $runtime . '/mail.log'],
], true) . ';');
register_shutdown_function(static fn () => unlink($installConfig));
$setupIp = '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2));
$badCsrf = installer_action(['ip' => $setupIp, 'authorized' => true, 'post' => ['setup_key' => 'wrong']], $installConfig);
check($badCsrf['status'] === 403 && $badCsrf['authorized'], 'setup POST checks CSRF before clearing authorization');
for ($i = 1; $i <= 6; ++$i) {
    $attempt = installer_action(['ip' => $setupIp, 'post' => ['setup_key' => 'wrong', 'csrf_token' => 'test-csrf']], $installConfig);
    check($attempt['status'] === ($i < 6 ? 403 : 429), "setup throttle attempt {$i}");
}
$m = new Migrator($pdo);
foreach ([1, 2, 4] as $fixtureVersion) {
    foreach (glob(APP_ROOT . '/migrations/*.php') as $file) {
        $definition = require $file;
        if ($definition['version'] <= $fixtureVersion) {
            $definition['up']($pdo, $m);
            $m->setVersion($definition['version']);
        }
    }
    if ($fixtureVersion === 4) {
        $pdo->exec("INSERT INTO settings (name, value) VALUES ('fixture', 'old'), ('fixture', 'new')");
        $upgrade = installer_action(['ip' => $setupIp, 'authorized' => true, 'post' => ['action' => 'upgrade', 'csrf_token' => 'test-csrf']], $installConfig);
        check($upgrade['completed'] && !$upgrade['authorized'], 'successful upgrade revokes setup authorization');
        check($pdo->query("SELECT value FROM settings WHERE name='fixture'")->fetchAll(PDO::FETCH_COLUMN) === ['new'], 'settings deduplication retains newest value');
    } else {
        $m->migrate();
    }
    check($m->currentVersion() === 5, "baseline fixture schema {$fixtureVersion} upgrades to 5");
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
$m->migrate();
check($m->currentVersion() === 5 && $m->migrate() === [], 'fresh and repeat migrations');
$installer = new Installer();
$install = installer_action(['ip' => $setupIp, 'authorized' => true, 'post' => ['action' => 'install', 'csrf_token' => 'test-csrf',
    'adminName' => 'Admin', 'adminUsername' => 'admin', 'adminEmail' => 'admin@example.test', 'adminTimezone' => 'America/Chicago',
    'adminPassword' => 'Abcdef1 ', 'verifyPassword' => 'Abcdef1 ']], $installConfig);
check($install['completed'] && !$install['authorized'], 'fresh installation creates administrator and revokes setup authorization');
check($pdo->query("SELECT value FROM settings WHERE name='user_registration'")->fetchColumn() === '0', 'fresh registration disabled');
check($installer->createAdmin($pdo, str_repeat('x', 256), 'bad', 'bad@example.test', 'America/Chicago', 'Abcdef1 ', 'Abcdef1 ') !== null, 'installer name bounds');
$pdo->exec("UPDATE settings SET value='1' WHERE name='user_registration'");
$pdo->prepare("INSERT INTO users (name, username, email, password, timezone, email_verified) VALUES ('User', 'user', 'user@example.test', ?, 'America/Chicago', 1)")
    ->execute([password_hash('Abcdef1 ', PASSWORD_BCRYPT, ['cost' => 10])]);
$id = (int) $pdo->lastInsertId();
$raw = str_repeat('a', 64);
foreach ([1, 2, 3] as $version) {
    $pdo->prepare('UPDATE users SET verification_token=?, reset_token=?, new_email_token=?, verification_token_expiry=DATE_ADD(NOW(), INTERVAL 1 DAY), reset_token_expiry=DATE_ADD(NOW(), INTERVAL 1 HOUR), new_email_token_expiry=DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id=?')->execute([$raw, $raw, $raw, $id]);
    $m->setVersion($version);
    $m->migrate();
    $row = $pdo->query("SELECT * FROM users WHERE id={$id}")->fetch();
    check($row['verification_token'] === hash('sha256', $raw) && $row['reset_token'] === hash('sha256', $raw) && $row['new_email_token'] === hash('sha256', $raw), "synthetic schema {$version} tokens preserved");
    $migration = require APP_ROOT . '/migrations/004_token_hashes.php';
    $migration['up']($pdo, $m);
    check($pdo->query("SELECT reset_token FROM users WHERE id={$id}")->fetchColumn() === hash('sha256', $raw), 'migration body once-only');
}
$pdo->prepare('UPDATE users SET verification_token=?,reset_token=?,new_email_token=? WHERE id=?')->execute([$raw, $raw, $raw, $id]);
$expiry = $pdo->query("SELECT reset_token_expiry FROM users WHERE id={$id}")->fetchColumn();
$m->setVersion(3);
$pdo->beginTransaction();
$pdo->query("SELECT value FROM settings WHERE name='schema_version' FOR UPDATE");
$workers = [];
for ($i = 0; $i < 2; ++$i) {
    $workers[] = proc_open([PHP_BINARY, __FILE__, '--migration'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
}
usleep(200000);
$pdo->commit();
foreach ($workers as $worker) {
    check(proc_close($worker) === 0, 'concurrent migration worker completes');
}
check($pdo->query("SELECT reset_token FROM users WHERE id={$id}")->fetchColumn() === hash('sha256', $raw)
    && $pdo->query("SELECT reset_token_expiry FROM users WHERE id={$id}")->fetchColumn() === $expiry
    && $pdo->query("SELECT reset_token FROM users WHERE username='admin'")->fetchColumn() === null, 'concurrent migration hashes once and preserves expiry and NULL');
$pdo->exec("UPDATE users SET email_verified=0, new_email='changed@example.test' WHERE id={$id}");
$changedToken = hash('sha256', 'replacement fixture');
check(str_contains(action(AuthController::class . ':verifyEmailForm', [], [], ['get' => ['token' => $raw]])['body'], 'Confirm Email'), 'verification GET displays confirmation');
check(str_contains(action(SettingsController::class . ':verifyNewEmailForm', [], [], ['get' => ['token' => $raw]])['body'], 'Confirm Email'), 'email-change GET displays confirmation');
check(action(AuthController::class . ':verifyEmail', ['token' => $raw], [], ['no_csrf' => true])['status'] === 403, 'verification confirmation requires CSRF');
check(action(SettingsController::class . ':verifyNewEmail', ['token' => $raw], [], ['no_csrf' => true])['status'] === 403, 'email-change confirmation requires CSRF');
$pdo->prepare('UPDATE users SET verification_token = ?, new_email_token = ?, reset_token = ? WHERE id = ?')
    ->execute([$changedToken, $changedToken, $changedToken, $id]);
check(str_contains(action(AuthController::class . ':verifyEmail', ['token' => $raw])['body'], 'already been used'), 'superseded verification token refused');
check(str_contains(action(SettingsController::class . ':verifyNewEmail', ['token' => $raw])['body'], 'invalid or has expired'), 'superseded email change token refused');
check(str_contains(action(AuthController::class . ':resetPassword', ['token' => $raw, 'password' => 'Resetpass1 ', 'confirmPassword' => 'Resetpass1 '])['body'], 'Invalid or expired'), 'superseded reset token refused');
$pdo->prepare('UPDATE users SET verification_token = ?, new_email_token = ?, reset_token = ? WHERE id = ?')
    ->execute([hash('sha256', $raw), hash('sha256', $raw), hash('sha256', $raw), $id]);
check(str_contains(action(AuthController::class . ':verifyEmail', ['token' => $raw])['body'], 'successfully verified'), 'pre-upgrade verification link works');
check(str_contains(action(AuthController::class . ':verifyEmail', ['token' => $raw])['body'], 'already been used'), 'verification link single-use');
check(str_contains(action(SettingsController::class . ':verifyNewEmail', ['token' => $raw])['body'], 'updated successfully'), 'pre-upgrade email change works');
check(str_contains(action(SettingsController::class . ':verifyNewEmail', ['token' => $raw])['body'], 'invalid or has expired'), 'email change single-use');
$pdo->exec("UPDATE users SET email='user@example.test' WHERE id={$id}");
check(str_contains(action(AuthController::class . ':resetPasswordForm', [], [], ['get' => ['token' => $raw]])['body'], 'New Password'), 'pre-upgrade reset link works');
$pdo->exec("UPDATE users SET reset_token_expiry=DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id={$id}");
check(str_contains(action(AuthController::class . ':resetPasswordForm', [], [], ['get' => ['token' => $raw]])['body'], 'Invalid or expired'), 'expired reset refused');
check($pdo->query("SELECT value FROM settings WHERE name='user_registration'")->fetchColumn() === '1', 'upgrade registration preserved');
$login = action(AuthController::class . ':login', ['username' => 'user', 'password' => 'Abcdef1 ']);
$session = $login['session'];
$hash = $pdo->query("SELECT password FROM users WHERE id={$id}")->fetchColumn();
check(!password_needs_rehash($hash, PASSWORD_DEFAULT) && $session['password_fingerprint'] === Auth::passwordFingerprint($hash), 'cost-10 login rehash and fingerprint');
check(!isset($session['csrf_token']), 'pre-authentication CSRF token discarded');
$mismatch = action(SettingsController::class . ':save', ['newPassword' => 'Changed1 ', 'verifyPassword' => 'Typo123!','currentPassword' => 'Abcdef1 ', 'urgency_green' => '1440', 'urgency_critical' => '240'], $session);
check(str_contains($mismatch['body'], 'New passwords do not match') && $pdo->query("SELECT password FROM users WHERE id={$id}")->fetchColumn() === $hash, 'settings rejects mismatched confirmation');
$second = action(AuthController::class . ':login', ['username' => 'user', 'password' => 'Abcdef1 '])['session'];
$pendingEmailToken = str_repeat('e', 64);
$seedPendingChanges = $pdo->prepare("UPDATE users SET reset_token = ?, reset_token_expiry = DATE_ADD(NOW(), INTERVAL 1 HOUR),
    new_email = 'pending@example.test', new_email_token = ?, new_email_token_expiry = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = ?");
$pendingChanges = $pdo->prepare('SELECT reset_token, reset_token_expiry, new_email, new_email_token, new_email_token_expiry FROM users WHERE id = ?');
$seedPendingChanges->execute([hash('sha256', $raw), hash('sha256', $pendingEmailToken), $id]);
$settings = action(SettingsController::class . ':save', ['email' => 'another@example.test', 'newPassword' => 'Changed1 ', 'verifyPassword' => 'Changed1 ', 'currentPassword' => 'Abcdef1 ', 'urgency_green' => '1440', 'urgency_critical' => '240'], $session);
check(str_contains($settings['body'], 'Password updated successfully'), 'own password updated');
check(str_contains($settings['body'], 'Submit the new email address separately.')
    && !str_contains($settings['body'], 'A verification email has been sent'), 'combined submission does not start a new email change');
$pendingChanges->execute([$id]);
check($pendingChanges->fetch(PDO::FETCH_NUM) === array_fill(0, 5, null), 'password change clears pending account changes');
check(str_contains(action(AuthController::class . ':resetPasswordForm', [], [], ['get' => ['token' => $raw]])['body'], 'Invalid or expired'), 'password change invalidates the previous reset link');
check(str_contains(action(SettingsController::class . ':form', [], $settings['session'])['body'], 'User Settings'), 'current session remains');
check(action(SettingsController::class . ':form', [], $second)['body'] === '', 'second independent session rejected');
$pdo->prepare('INSERT INTO user_remember_tokens (user_id,selector,token_hash,expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))')->execute([$id, str_repeat('b', 24), hash('sha256', 'validator')]);
$remember = ['phptodo_remember' => str_repeat('b', 24) . ':validator'];
check(action(SettingsController::class . ':form', [], [], ['cookies' => $remember])['session']['password_fingerprint'] === $settings['session']['password_fingerprint'], 'remember-only login fingerprint');
check(action(SettingsController::class . ':form', [], $second, ['cookies' => $remember])['body'] === '', 'invalid session cannot fall back to remember');
$seedPendingChanges->execute([hash('sha256', $raw), hash('sha256', $pendingEmailToken), $id]);
action(AuthController::class . ':resetPassword', ['token' => $raw, 'password' => 'Resetpass1 ', 'confirmPassword' => 'Resetpass1 ']);
$pendingChanges->execute([$id]);
check($pendingChanges->fetch(PDO::FETCH_NUM) === array_fill(0, 5, null), 'password reset clears pending account changes');
check(action(SettingsController::class . ':form', [], $settings['session'])['body'] === '' && (int) $pdo->query('SELECT COUNT(*) FROM user_remember_tokens')->fetchColumn() === 0, 'reset ends sessions and persistent clients');
check(str_contains(action(AuthController::class . ':resetPasswordForm', [], [], ['get' => ['token' => $raw]])['body'], 'Invalid or expired'), 'reset token cannot be reused');
$pdo->exec('DELETE FROM auth_attempts');
$generic = [];
foreach (['admin', 'admin@example.test', 'missing', 'user'] as $identifier) {
    $generic[] = action(AuthController::class . ':requestVerification', ['identifier' => $identifier])['body'];
}
check(count(array_unique($generic)) === 1, 'generic recovery for unknown verified unverified and limited requests');
$pdo->exec('DELETE FROM auth_attempts');
$adminId = (int) $pdo->query("SELECT id FROM users WHERE username='admin'")->fetchColumn();
for ($i = 1; $i <= 4; ++$i) {
    $before = $pdo->query("SELECT verification_token FROM users WHERE id={$adminId}")->fetchColumn();
    action(AuthController::class . ':requestVerification', ['identifier' => $i % 2 ? 'admin' : 'admin@example.test'], [], ['ip' => '127.0.0.' . $i]);
    $after = $pdo->query("SELECT verification_token FROM users WHERE id={$adminId}")->fetchColumn();
    check(($before !== $after) === ($i <= 3), "canonical account quota request {$i}");
}
$pdo->exec('DELETE FROM auth_attempts');
for ($i = 1; $i <= 3; ++$i) {
    action(AuthController::class . ':forgotPassword', ['email' => 'admin@example.test']);
}
$before = $pdo->query("SELECT verification_token FROM users WHERE id={$adminId}")->fetchColumn();
action(AuthController::class . ':requestVerification', ['identifier' => 'admin']);
check($before !== $pdo->query("SELECT verification_token FROM users WHERE id={$adminId}")->fetchColumn(), 'resends have a separate IP quota');
check(action(AuthController::class . ':requestVerification', ['identifier' => 'admin'], [], ['no_csrf' => true])['status'] === 403, 'recovery CSRF required');
$pdo->exec('DELETE FROM auth_attempts');
$pdo->exec("UPDATE users SET email_verified=1 WHERE id={$adminId}");
$admin = action(AuthController::class . ':login', ['username' => 'admin', 'password' => 'Abcdef1 '])['session'];
$pdo->exec("UPDATE users SET email_verified=0 WHERE id={$id}");
$invalidSession = action(AuthController::class . ':loginForm', [], $session);
check(str_contains($invalidSession['body'], 'To Do Login Page') && !isset($invalidSession['session']['user_id']), 'unverified active session is cleared and login form renders');
$listing = action(AdminController::class . ':users', [], $admin)['body'];
check(substr_count($listing, 'value="resend_verification"') === 1, 'admin button only for unverified target');
check(action(AdminController::class . ':handleActions', ['action' => 'resend_verification', 'user_id' => $id], $admin, ['no_csrf' => true])['status'] === 403, 'admin resend CSRF');
action(AdminController::class . ':handleActions', ['action' => 'resend_verification', 'user_id' => $id, 'email' => 'other@example.test'], $admin);
$log = file_get_contents($runtime . '/mail.log');
check(str_contains($log, '<user@example.test>') && !str_contains($log, '<other@example.test>'), 'admin sends only to stored address');
for ($i = 0; $i < 3; ++$i) {
    action(AuthController::class . ':forgotPassword', ['email' => 'user@example.test']);
}
$lastToken = null;
for ($i = 0; $i < 4; ++$i) {
    action(AdminController::class . ':handleActions', ['action' => 'resend_verification', 'user_id' => $id], $admin);
    $nextToken = $pdo->query("SELECT verification_token FROM users WHERE id={$id}")->fetchColumn();
    check($nextToken !== null && $nextToken !== $lastToken, 'admin resend independent of exhausted reset quota');
    $lastToken = $nextToken;
}
$pdo->exec("UPDATE users SET role='admin',email_verified=1 WHERE id={$id}");
$regularAdmin = action(AuthController::class . ':login', ['username' => 'user', 'password' => 'Resetpass1 '])['session'];
$pdo->exec("UPDATE users SET email_verified=0 WHERE id={$adminId}");
$before = $pdo->query("SELECT verification_token FROM users WHERE id={$adminId}")->fetchColumn();
action(AdminController::class . ':handleActions', ['action' => 'resend_verification', 'user_id' => $adminId], $regularAdmin);
check($before === $pdo->query("SELECT verification_token FROM users WHERE id={$adminId}")->fetchColumn(), 'regular admin cannot resend for super-admin');
check(!str_contains(action(AdminController::class . ':users', [], $regularAdmin)['body'], 'value="resend_verification"'), 'restricted target button hidden');
$pdo->exec("UPDATE users SET email_verified=1 WHERE id={$adminId}");
action(AdminController::class . ':handleActions', ['action' => 'create_group', 'group_name' => str_repeat('é', 256)], $admin);
check((int) $pdo->query('SELECT COUNT(*) FROM user_groups')->fetchColumn() === 0, 'oversized group rejected before insert');
$taskMethod = new ReflectionMethod(TaskController::class, 'validateTaskInput');
$taskUser = ['id' => $id, 'timezone' => 'America/Chicago'];
$base = ['taskName' => 'Task', 'dueDate' => '2027-01-01', 'dueTime' => '12:00'];
foreach ([['taskName', 500], ['taskDetails', 65535]] as [$field, $limit]) {
    $_POST = [$field => str_repeat('x', $limit)] + $base;
    check(is_array($taskMethod->invoke(new TaskController(), $taskUser, $pdo)), "{$field} exact length limit");
    $_POST[$field] .= 'x';
    check(is_string($taskMethod->invoke(new TaskController(), $taskUser, $pdo)), "{$field} oversized validation");
}
$_POST = $base + ['checklist_new' => [str_repeat('é', 256)]];
check(is_string($taskMethod->invoke(new TaskController(), $taskUser, $pdo)), 'checklist character bound');
$_POST = $base + ['checklist_new' => [str_repeat('é', 255)]];
check(is_array($taskMethod->invoke(new TaskController(), $taskUser, $pdo)), 'checklist exact character limit');
$_POST = $base + ['taskDetails' => str_repeat('&', 14000)];
check(is_string($taskMethod->invoke(new TaskController(), $taskUser, $pdo)), 'details checked after sanitizer expansion');
foreach (['name' => 255, 'username' => 190, 'email' => 190] as $field => $limit) {
    $post = [$field => str_repeat('x', $limit + 1)] + ['name' => 'Name', 'username' => 'new-user', 'email' => 'new@example.test', 'timezone' => 'America/Chicago'];
    check(str_contains(action(AuthController::class . ':register', $post)['body'], 'at most'), "registration {$field} bound");
}
$oversizedEmail = action(SettingsController::class . ':save', ['email' => str_repeat('x', 191), 'urgency_green' => '1440', 'urgency_critical' => '240'], $regularAdmin);
check(str_contains($oversizedEmail['body'], 'Email must be at most'), 'settings email bound');
check(action(SettingsController::class . ':form', [], ['user_id' => $id])['body'] === '', 'legacy fingerprint-free session refused');
$pdo->exec('DELETE FROM auth_attempts');
$pdo->prepare('UPDATE users SET email_verified=0,verification_token=?,verification_token_expiry=DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id=?')->execute([hash('sha256', $raw), $id]);
check(str_contains(action(AuthController::class . ':verifyEmailForm', [], [], ['get' => ['token' => $raw]])['body'], 'expired'), 'expired verification offers recovery');
clearstatcache();
$oldMailSize = filesize($runtime . '/mail.log');
action(AuthController::class . ':resendVerification', [], [], ['get' => ['token' => $raw]]);
clearstatcache();
check(filesize($runtime . '/mail.log') === $oldMailSize, 'GET resend does not send email');
check($pdo->query("SELECT verification_token FROM users WHERE id={$id}")->fetchColumn() === hash('sha256', $raw), 'GET resend leaves token unchanged');
action(AuthController::class . ':requestVerification', ['identifier' => 'user']);
$log = file_get_contents($runtime . '/mail.log');
preg_match_all('~/verify\?token=([a-f0-9]{64})~', $log, $links);
$freshToken = end($links[1]);
check($pdo->query("SELECT verification_token FROM users WHERE id={$id}")->fetchColumn() === hash('sha256', $freshToken), 'fresh verification digest matches outgoing link');
check(str_contains(action(AuthController::class . ':verifyEmail', ['token' => $freshToken])['body'], 'successfully verified'), 'fresh verification link works');
foreach (['2026-02-31', '0500-01-01'] as $date) {
    $_POST = ['dueDate' => $date] + $base;
    check(is_string($taskMethod->invoke(new TaskController(), $taskUser, $pdo)), "reject invalid date {$date}");
}
$pdo->exec("INSERT INTO user_groups (name) VALUES ('Shared'), ('Other')");
$groups = $pdo->query('SELECT id FROM user_groups ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
foreach ($groups as $group) {
    $pdo->prepare('INSERT INTO group_memberships (user_id, group_id) VALUES (?, ?)')->execute([$id, $group]);
}
$pdo->prepare("INSERT INTO tasks (user_id, group_id, summary, due_date, receive_completion_email) VALUES (?, ?, 'Shared fixture', '2027-01-01 12:00:00', 1)")->execute([$adminId, $groups[0]]);
$taskId = (int) $pdo->lastInsertId();
foreach ([(string) $groups[1], ''] as $groupInput) {
    action(TaskController::class . ':update', ['id' => $taskId, 'group_id' => $groupInput] + $base, $regularAdmin);
    $saved = $pdo->query("SELECT group_id, receive_completion_email, summary FROM tasks WHERE id={$taskId}")->fetch();
    check((int) $saved['group_id'] === (int) $groups[0] && (int) $saved['receive_completion_email'] === 1 && $saved['summary'] === 'Task', 'group editor cannot change owner-only settings');
}
$completion = TaskController::class . ':complete';
foreach ([1, 0] as $expected) {
    $result = action($completion, ['task_id' => $taskId], $regularAdmin);
    check($result['status'] === 200 && json_decode($result['body'], true) === ['success' => true, 'newState' => $expected]
        && (int) $pdo->query("SELECT completed FROM tasks WHERE id={$taskId}")->fetchColumn() === $expected,
        "cached completion request toggles to {$expected}");
}
action($completion, ['task_id' => $taskId, 'completed' => '1'], $regularAdmin);
$pdo->exec("UPDATE tasks SET completion_email_sent = 1 WHERE id={$taskId}");
$repeat = action($completion, ['task_id' => $taskId, 'completed' => '1'], $regularAdmin);
check($repeat['status'] === 200 && (int) $pdo->query("SELECT completion_email_sent FROM tasks WHERE id={$taskId}")->fetchColumn() === 1,
    'repeating explicit completion does not rearm notification');
check(action($completion, ['task_id' => $taskId, 'completed' => ''], $regularAdmin)['status'] === 422,
    'explicit invalid completion state does not toggle');
foreach (['delete_user', 'demote_user'] as $operation) {
    action(AdminController::class . ':handleActions', ['action' => $operation, 'user_id' => $id], $regularAdmin);
    check($pdo->query("SELECT role FROM users WHERE id={$id}")->fetchColumn() === 'admin', "admin cannot {$operation} on self");
}
try {
    $pdo->exec("INSERT INTO settings (name, value) VALUES ('user_registration', '0')");
    check(false, 'duplicate setting accepted');
} catch (PDOException $error) {
    check($error->getCode() === '23000', 'settings unique constraint');
}
$pdo->exec('DELETE FROM auth_attempts');
for ($i = 1; $i <= 16; ++$i) {
    $_SERVER['REMOTE_ADDR'] = "192.0.2.{$i}";
    check(\App\RateLimiter::record('login', 'account') === ($i < 16), "distributed login attempt {$i}");
}
check((int) $pdo->query('SELECT COUNT(*) FROM auth_attempts')->fetchColumn() === 15, 'blocked attempt does not extend rate limit');
for ($i = 1; $i <= 6; ++$i) {
    $settingsAttempt = action(SettingsController::class . ':save', ['email' => 'pending@example.test', 'currentPassword' => 'wrong', 'urgency_green' => '1440', 'urgency_critical' => '240'], $regularAdmin);
    check($settingsAttempt['status'] === ($i < 6 ? 200 : 429), "settings quota attempt {$i}");
}
$registration = action(AuthController::class . ':register', ['name' => ['bad'], 'username' => ['bad'], 'email' => ['bad'], 'password' => ['bad']]);
check(str_contains($registration['body'], 'All fields are required'), 'malformed registration arrays render safely');
for ($i = 2; $i <= 6; ++$i) {
    check(action(AuthController::class . ':register')['status'] === ($i < 6 ? 200 : 429), "registration quota attempt {$i}");
}
echo "Database regression checks completed.\n";
