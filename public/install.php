<?php
declare(strict_types=1);
/* Installer: creates MySQL schema, first admin (your chosen password), a
   starter workspace, sample plans (labelled sample pricing) and config.php
   in the project root (outside public/). Locked once config.php exists —
   DELETE this file after installation. Never wipes existing data: schema
   uses CREATE TABLE IF NOT EXISTS and refuses if users already exist. */
require dirname(__DIR__) . '/app/lib.php';
$configPath = app_root() . '/config.php';
$msg = ''; $err = '';
$checks = [
    'PHP >= 8.3' => version_compare(PHP_VERSION, '8.3', '>='),
    'pdo_mysql' => extension_loaded('pdo_mysql'),
    'mbstring' => extension_loaded('mbstring'),
    'openssl' => extension_loaded('openssl'),
    'json' => extension_loaded('json'),
];
if (is_file($configPath)) {
    $msg = 'Already installed (config.php exists). Delete public/install.php now.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $host = trim($_POST['host'] ?? 'localhost'); $port = (int)($_POST['port'] ?? 3306);
    $dbname = trim($_POST['database'] ?? ''); $dbuser = trim($_POST['username'] ?? '');
    $dbpass = $_POST['db_password'] ?? '';
    $adminName = trim($_POST['admin_name'] ?? ''); $adminEmail = strtolower(trim($_POST['admin_email'] ?? ''));
    $adminPass = $_POST['admin_password'] ?? '';
    $appName = trim($_POST['app_name'] ?? 'PostPilot Studio');
    $tz = $_POST['timezone'] ?? 'Asia/Kolkata';
    if ($dbname === '' || $dbuser === '' || $adminName === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)
        || strlen($adminPass) < 10 || !valid_tz($tz)) {
        $err = 'Fill all fields; admin password must be 10+ characters; timezone must be valid.';
    } else {
        try {
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $dbuser, $dbpass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
            $schema = (string)file_get_contents(app_root() . '/database/schema.sql');
            foreach (array_filter(array_map('trim', explode(";\n", $schema))) as $stmt) {
                if (str_starts_with($stmt, '--')) {
                    $lines = array_filter(explode("\n", $stmt), fn($l) => !str_starts_with(trim($l), '--'));
                    $stmt = trim(implode("\n", $lines));
                    if ($stmt === '') continue;
                }
                $pdo->exec($stmt);
            }
            $existing = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            if ($existing > 0) throw new RuntimeException('Users already exist — refusing to overwrite. Log in instead.');
            $now = fmt_utc(now_utc());
            foreach (['app_name'=>$appName,'timezone'=>$tz,'currency'=>'INR','contact_email'=>$adminEmail] as $k=>$v)
                set_setting($pdo, $k, $v);
            seed_plans($pdo); // sample pricing, labelled — replace before selling
            $pdo->prepare('INSERT INTO users (name,email,password_hash,role,timezone,created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$adminName, $adminEmail, password_hash($adminPass, PASSWORD_DEFAULT), 'admin', $tz, $now]);
            $uid = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO workspaces (owner_id,name,timezone,created_at) VALUES (?,?,?,?)')
                ->execute([$uid, $adminName . "'s Workspace", $tz, $now]);
            $wsId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO workspace_members (workspace_id,user_id,role,created_at) VALUES (?,?,?,?)')
                ->execute([$wsId, $uid, 'owner', $now]);
            $cfg = "<?php\nreturn " . var_export(['driver'=>'mysql','host'=>$host,'port'=>$port,
                'database'=>$dbname,'username'=>$dbuser,'password'=>$dbpass], true) . ";\n";
            if (file_put_contents($configPath, $cfg) === false)
                throw new RuntimeException('Could not write config.php — make the project root writable once, then re-run.');
            @chmod($configPath, 0600);
            $msg = 'Installed. Log in as ' . $adminEmail . ', then DELETE public/install.php. '
                 . 'Social OAuth, payments and email are not connected — see README.';
        } catch (Throwable $ex) { $err = 'Install failed: ' . $ex->getMessage(); }
    }
}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Install · Social Media Scheduling Platform</title>
<link rel="stylesheet" href="assets/style.css"></head><body>
<main class="wrap"><h1>Install — Social Media Scheduling Platform</h1>
<?php if ($msg): ?><div class="alert a-ok"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert a-err"><?= e($err) ?></div><?php endif; ?>
<div class="card"><h3>Environment checks</h3><ul>
<?php foreach ($checks as $name => $ok): ?>
<li><?= e($name) ?>: <strong><?= $ok ? 'OK' : 'MISSING' ?></strong></li>
<?php endforeach; ?>
<li>PHP version: <?= e(PHP_VERSION) ?></li></ul></div>
<?php if (!is_file($configPath)): ?>
<form method="post" class="form">
<label>App name <input name="app_name" value="PostPilot Studio" required></label>
<label>MySQL host <input name="host" value="localhost" required></label>
<label>MySQL port <input name="port" type="number" value="3306" required></label>
<label>Database name <input name="database" required></label>
<label>Database user <input name="username" required></label>
<label>Database password <input name="db_password" type="password"></label>
<label>Admin name <input name="admin_name" required></label>
<label>Admin email <input name="admin_email" type="email" required></label>
<label>Admin password (10+ characters, your choice) <input name="admin_password" type="password" required minlength="10"></label>
<label>Timezone <select name="timezone">
<option>Asia/Kolkata</option><option>UTC</option><option>Europe/London</option>
<option>America/New_York</option><option>Australia/Sydney</option></select></label>
<button class="btn" type="submit">Install</button>
<p class="muted">Creates the schema (never wipes data), your admin account and config.php. Delete this installer afterwards.</p>
</form>
<?php endif; ?>
</main></body></html>
