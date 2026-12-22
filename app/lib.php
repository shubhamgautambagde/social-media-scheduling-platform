<?php
declare(strict_types=1);
/* 026 Social Media Scheduling Platform — core library.
   Core PHP 8.3+, no framework/Composer. Production: MySQL 8 via config.php.
   Without config.php: bannered SQLite DEMO with fictional sample data.
   All scheduled times stored in UTC ('Y-m-d H:i:s'); users pick a timezone
   and wall-clock time, converted server-side (DST-aware via DateTimeZone).
   HONESTY RULE: no social platform is connected without real OAuth tokens.
   Accounts default to connection_status='not_connected' and the publisher
   marks due jobs 'blocked_not_connected' — it NEVER fakes 'published'. */

function app_root(): string { return dirname(__DIR__); }
function e($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function now_utc(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('UTC')); }
function fmt_utc(DateTimeImmutable $d): string { return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
function parse_utc(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }
function valid_tz(string $tz): bool { return in_array($tz, timezone_identifiers_list(), true); }
function display_time(?string $utc, string $tz): string {
    if (!$utc) return '—';
    try { $z = new DateTimeZone($tz); } catch (Throwable) { $z = new DateTimeZone('UTC'); }
    return parse_utc($utc)->setTimezone($z)->format('D, d M Y h:i A') . ' (' . $z->getName() . ')';
}
/* Convert a local wall-clock datetime string in $tz to UTC string. DST gaps
   (spring-forward) are shifted forward by PHP; ambiguous fall-back times
   resolve to the first occurrence. Returns null on invalid input. */
function local_to_utc(string $local, string $tz): ?string {
    if (!valid_tz($tz)) return null;
    try {
        $d = new DateTimeImmutable(str_replace('T', ' ', trim($local)), new DateTimeZone($tz));
    } catch (Throwable) { return null; }
    return fmt_utc($d);
}
function utc_to_local_input(?string $utc, string $tz): string {
    if (!$utc) return '';
    try { $z = new DateTimeZone($tz); } catch (Throwable) { $z = new DateTimeZone('UTC'); }
    return parse_utc($utc)->setTimezone($z)->format('Y-m-d\TH:i');
}

/* ---------------- Platform catalogue & validation rules ---------------- */
function platforms(): array {
    // char_limit / hashtag_limit / media_limit are conservative published
    // platform limits used for composer validation; verify against current
    // official docs before connecting real OAuth apps.
    return [
        'instagram' => ['label'=>'Instagram', 'char_limit'=>2200,  'hashtag_limit'=>30, 'media_limit'=>10, 'media_required'=>true],
        'facebook'  => ['label'=>'Facebook',  'char_limit'=>63206, 'hashtag_limit'=>30, 'media_limit'=>10, 'media_required'=>false],
        'x'         => ['label'=>'X (Twitter)','char_limit'=>280,  'hashtag_limit'=>10, 'media_limit'=>4,  'media_required'=>false],
        'linkedin'  => ['label'=>'LinkedIn',  'char_limit'=>3000,  'hashtag_limit'=>30, 'media_limit'=>9,  'media_required'=>false],
        'youtube'   => ['label'=>'YouTube',   'char_limit'=>5000,  'hashtag_limit'=>15, 'media_limit'=>1,  'media_required'=>true],
        'tiktok'    => ['label'=>'TikTok',    'char_limit'=>2200,  'hashtag_limit'=>30, 'media_limit'=>1,  'media_required'=>true],
        'threads'   => ['label'=>'Threads',   'char_limit'=>500,   'hashtag_limit'=>10, 'media_limit'=>10, 'media_required'=>false],
        'pinterest' => ['label'=>'Pinterest', 'char_limit'=>500,   'hashtag_limit'=>20, 'media_limit'=>1,  'media_required'=>true],
    ];
}
function platform_label(string $p): string { return platforms()[$p]['label'] ?? ucfirst($p); }
function extract_hashtags(string $text): array {
    preg_match_all('/#([\p{L}\p{N}_]+)/u', $text, $m);
    return array_values(array_unique(array_map(fn($h) => mb_strtolower($h), $m[1] ?? [])));
}
function extract_urls(string $text): array {
    preg_match_all('#https?://[^\s<>"\']+#i', $text, $m);
    return $m[0] ?? [];
}
/* X counts every URL as 23 characters regardless of real length. */
function weighted_length(string $text, string $platform): int {
    if ($platform === 'x') {
        $text = preg_replace('#https?://[^\s<>"\']+#i', str_repeat('x', 23), $text) ?? $text;
    }
    return mb_strlen($text);
}
/* Validate one post against one platform. Returns list of error strings. */
function validate_for_platform(string $caption, string $platform, int $mediaCount, string $linkUrl = ''): array {
    $rules = platforms()[$platform] ?? null;
    if (!$rules) return ["Unknown platform: $platform"];
    $errors = [];
    $len = weighted_length($caption, $platform);
    if (trim($caption) === '') $errors[] = $rules['label'] . ': caption is empty.';
    if ($len > $rules['char_limit'])
        $errors[] = sprintf('%s: caption is %d characters, limit is %d (over by %d).',
            $rules['label'], $len, $rules['char_limit'], $len - $rules['char_limit']);
    $tags = extract_hashtags($caption);
    if (count($tags) > $rules['hashtag_limit'])
        $errors[] = sprintf('%s: %d hashtags, limit is %d.', $rules['label'], count($tags), $rules['hashtag_limit']);
    if ($rules['media_required'] && $mediaCount < 1)
        $errors[] = $rules['label'] . ': at least one media item is required.';
    if ($mediaCount > $rules['media_limit'])
        $errors[] = sprintf('%s: %d media items, limit is %d.', $rules['label'], $mediaCount, $rules['media_limit']);
    if ($linkUrl !== '' && !valid_public_url($linkUrl))
        $errors[] = $rules['label'] . ': link URL must be a valid http(s) URL.';
    return $errors;
}
function valid_public_url(string $url): bool {
    if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true);
}
/* Media records: URL-based attachments (no binary upload in this MVP).
   Accept image/video by extension or explicit type; reject script types. */
function media_type_for_url(string $url): ?string {
    if (!valid_public_url($url)) return null;
    $path = strtolower((string)parse_url($url, PHP_URL_PATH));
    foreach (['jpg','jpeg','png','gif','webp'] as $x) if (str_ends_with($path, '.' . $x)) return 'image';
    foreach (['mp4','mov','webm'] as $x) if (str_ends_with($path, '.' . $x)) return 'video';
    return 'link'; // unknown extension: stored as link record, flagged in UI
}
/* Best-time suggestions: HEURISTIC ONLY (generic industry folklore), not
   derived from the user's analytics. Always labelled as such in the UI. */
function best_time_suggestions(string $platform): array {
    $map = [
        'instagram' => [['Tue','11:00'],['Wed','11:00'],['Fri','10:00']],
        'facebook'  => [['Tue','09:00'],['Wed','09:00'],['Thu','10:00']],
        'x'         => [['Mon','09:00'],['Tue','10:00'],['Wed','09:00']],
        'linkedin'  => [['Tue','08:00'],['Wed','09:00'],['Thu','08:00']],
        'youtube'   => [['Thu','15:00'],['Fri','15:00'],['Sat','11:00']],
        'tiktok'    => [['Tue','19:00'],['Thu','19:00'],['Fri','17:00']],
        'threads'   => [['Mon','10:00'],['Wed','12:00'],['Fri','10:00']],
        'pinterest' => [['Sat','20:00'],['Sun','20:00'],['Fri','15:00']],
    ];
    return $map[$platform] ?? [['Tue','10:00'],['Thu','10:00']];
}

/* ---------------- Post state machine ---------------- */
function post_statuses(): array {
    return ['draft','pending','approved','scheduled','blocked_not_connected','published','cancelled','rejected'];
}
/* Allowed transitions. 'published' is reachable ONLY from the publisher when
   an account is genuinely connected (OAuth token present) — no UI sets it. */
function allowed_transition(string $from, string $to): bool {
    $map = [
        'draft'     => ['pending','cancelled'],
        'pending'   => ['approved','rejected','draft','cancelled'],
        'rejected'  => ['draft','pending','cancelled'],
        'approved'  => ['scheduled','draft','cancelled'],
        'scheduled' => ['approved','blocked_not_connected','published','cancelled'],
        'blocked_not_connected' => ['scheduled','draft','cancelled'],
        'published' => [],
        'cancelled' => ['draft'],
    ];
    return in_array($to, $map[$from] ?? [], true);
}
function recurrence_options(): array { return ['none','daily','weekly','monthly']; }
/* Expand recurrence into UTC occurrence strings, capped for safety. */
function expand_recurrence(string $firstUtc, string $rule, int $count): array {
    $count = max(1, min($count, 52));
    if (!in_array($rule, recurrence_options(), true) || $rule === 'none') return [$firstUtc];
    $out = []; $d = parse_utc($firstUtc);
    $step = ['daily'=>'+1 day','weekly'=>'+1 week','monthly'=>'+1 month'][$rule];
    for ($i = 0; $i < $count; $i++) { $out[] = fmt_utc($d); $d = $d->modify($step); }
    return $out;
}

/* ---------------- Config / DB ---------------- */
function load_config(): ?array {
    $f = app_root() . '/config.php';
    if (is_file($f)) { $c = require $f; if (is_array($c)) return $c; }
    return null;
}
function is_demo(): bool { return load_config() === null; }
function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $cfg = load_config();
    if ($cfg && ($cfg['driver'] ?? '') === 'mysql') {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'], (int)($cfg['port'] ?? 3306), $cfg['database']);
        $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
    $path = getenv('APP_DB_PATH') ?: (app_root() . '/storage/demo.sqlite');
    $fresh = !is_file($path);
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    if ($fresh) { create_schema_sqlite($pdo); seed_demo($pdo); }
    return $pdo;
}
function create_schema_sqlite(PDO $pdo): void {
    $sql = [
    "CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'user', timezone TEXT NOT NULL DEFAULT 'Asia/Kolkata', is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS password_reset_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, token_hash TEXT NOT NULL, expires_at TEXT NOT NULL, used_at TEXT, created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS workspaces (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER NOT NULL, name TEXT NOT NULL, brand_color TEXT NOT NULL DEFAULT '#6c3df4', timezone TEXT NOT NULL DEFAULT 'Asia/Kolkata', plan TEXT NOT NULL DEFAULT 'starter', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS workspace_members (workspace_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'editor', created_at TEXT NOT NULL, PRIMARY KEY(workspace_id,user_id))",
    "CREATE TABLE IF NOT EXISTS social_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER NOT NULL, platform TEXT NOT NULL, handle TEXT NOT NULL, display_name TEXT DEFAULT '', connection_status TEXT NOT NULL DEFAULT 'not_connected', token_encrypted TEXT, token_expires_at TEXT, notes TEXT DEFAULT '', created_at TEXT NOT NULL, UNIQUE(workspace_id,platform,handle))",
    "CREATE TABLE IF NOT EXISTS hashtag_sets (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER NOT NULL, name TEXT NOT NULL, tags TEXT NOT NULL, created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS posts (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER NOT NULL, author_id INTEGER NOT NULL, campaign TEXT DEFAULT '', caption TEXT NOT NULL, link_url TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'draft', scheduled_at_utc TEXT, schedule_tz TEXT NOT NULL DEFAULT 'Asia/Kolkata', recurrence TEXT NOT NULL DEFAULT 'none', recurrence_count INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_posts_ws_status ON posts(workspace_id,status,scheduled_at_utc)",
    "CREATE TABLE IF NOT EXISTS post_targets (post_id INTEGER NOT NULL, social_account_id INTEGER NOT NULL, PRIMARY KEY(post_id,social_account_id))",
    "CREATE TABLE IF NOT EXISTS post_media (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, media_type TEXT NOT NULL DEFAULT 'image', url TEXT NOT NULL, alt_text TEXT DEFAULT '', sort_order INTEGER NOT NULL DEFAULT 0)",
    "CREATE TABLE IF NOT EXISTS approvals (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, actor_id INTEGER NOT NULL, action TEXT NOT NULL, note TEXT DEFAULT '', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS publication_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, social_account_id INTEGER NOT NULL, scheduled_at_utc TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT DEFAULT '', idempotency_key TEXT NOT NULL UNIQUE, processed_at TEXT, created_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_jobs_due ON publication_jobs(status,scheduled_at_utc)",
    "CREATE TABLE IF NOT EXISTS platform_events (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER, social_account_id INTEGER, post_id INTEGER, event TEXT NOT NULL, detail TEXT DEFAULT '', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS metrics (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER NOT NULL, social_account_id INTEGER, platform TEXT NOT NULL, metric_date TEXT NOT NULL, impressions INTEGER NOT NULL DEFAULT 0, likes INTEGER NOT NULL DEFAULT 0, comments INTEGER NOT NULL DEFAULT 0, shares INTEGER NOT NULL DEFAULT 0, clicks INTEGER NOT NULL DEFAULT 0, followers INTEGER NOT NULL DEFAULT 0, source TEXT NOT NULL DEFAULT 'manual', created_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_metrics_ws_date ON metrics(workspace_id,metric_date)",
    "CREATE TABLE IF NOT EXISTS notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, message TEXT NOT NULL, is_read INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS plans (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, price_monthly REAL NOT NULL DEFAULT 0, currency TEXT NOT NULL DEFAULT 'INR', max_accounts INTEGER NOT NULL DEFAULT 3, max_seats INTEGER NOT NULL DEFAULT 2, max_scheduled INTEGER NOT NULL DEFAULT 50, is_sample INTEGER NOT NULL DEFAULT 1)",
    "CREATE TABLE IF NOT EXISTS audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, actor TEXT DEFAULT '', action TEXT NOT NULL, detail TEXT DEFAULT '', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, ip_hash TEXT NOT NULL, created_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_rate ON rate_limits(bucket,ip_hash,created_at)",
    ];
    foreach ($sql as $s) $pdo->exec($s);
}
function setting(PDO $pdo, string $k, string $default = ''): string {
    $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?'); $st->execute([$k]);
    $v = $st->fetchColumn(); return $v === false ? $default : (string)$v;
}
function set_setting(PDO $pdo, string $k, string $v): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql')
        $pdo->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([$k,$v]);
    else
        $pdo->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k,$v]);
}
function audit(PDO $pdo, string $actor, string $action, string $detail = ''): void {
    $pdo->prepare('INSERT INTO audit_logs (actor,action,detail,created_at) VALUES (?,?,?,?)')
        ->execute([$actor, $action, substr($detail, 0, 500), fmt_utc(now_utc())]);
}
function notify(PDO $pdo, int $userId, string $message): void {
    $pdo->prepare('INSERT INTO notifications (user_id,message,created_at) VALUES (?,?,?)')
        ->execute([$userId, substr($message, 0, 500), fmt_utc(now_utc())]);
}
function platform_event(PDO $pdo, ?int $ws, ?int $acc, ?int $post, string $event, string $detail = ''): void {
    $pdo->prepare('INSERT INTO platform_events (workspace_id,social_account_id,post_id,event,detail,created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$ws, $acc, $post, $event, substr($detail, 0, 500), fmt_utc(now_utc())]);
}
/* Rate limit: max $max hits per bucket+IP per $windowMin minutes. */
function rate_limited(PDO $pdo, string $bucket, int $max = 10, int $windowMin = 15): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    $hash = hash('sha256', $ip);
    $since = fmt_utc(now_utc()->modify("-{$windowMin} minutes"));
    $st = $pdo->prepare('SELECT COUNT(*) FROM rate_limits WHERE bucket=? AND ip_hash=? AND created_at>=?');
    $st->execute([$bucket, $hash, $since]);
    if ((int)$st->fetchColumn() >= $max) return true;
    $pdo->prepare('INSERT INTO rate_limits (bucket,ip_hash,created_at) VALUES (?,?,?)')
        ->execute([$bucket, $hash, fmt_utc(now_utc())]);
    return false;
}

/* ---------------- Workspace access (tenant isolation) ---------------- */
function workspace_role(PDO $pdo, int $wsId, int $userId): ?string {
    $st = $pdo->prepare('SELECT role FROM workspace_members WHERE workspace_id=? AND user_id=?');
    $st->execute([$wsId, $userId]);
    $r = $st->fetchColumn();
    return $r === false ? null : (string)$r;
}
function can_edit(?string $role): bool { return in_array($role, ['owner','editor'], true); }
function can_approve(?string $role): bool { return in_array($role, ['owner','approver'], true); }
function user_workspaces(PDO $pdo, int $userId): array {
    $st = $pdo->prepare('SELECT w.*, m.role AS my_role FROM workspaces w
        JOIN workspace_members m ON m.workspace_id=w.id WHERE m.user_id=? ORDER BY w.name');
    $st->execute([$userId]);
    return $st->fetchAll();
}
function get_post(PDO $pdo, int $postId, int $userId): ?array {
    $st = $pdo->prepare('SELECT p.* FROM posts p JOIN workspace_members m
        ON m.workspace_id=p.workspace_id AND m.user_id=? WHERE p.id=?');
    $st->execute([$userId, $postId]);
    $row = $st->fetch();
    return $row ?: null;
}
function post_targets(PDO $pdo, int $postId): array {
    $st = $pdo->prepare('SELECT a.* FROM post_targets t JOIN social_accounts a
        ON a.id=t.social_account_id WHERE t.post_id=? ORDER BY a.platform,a.handle');
    $st->execute([$postId]);
    return $st->fetchAll();
}
function post_media(PDO $pdo, int $postId): array {
    $st = $pdo->prepare('SELECT * FROM post_media WHERE post_id=? ORDER BY sort_order,id');
    $st->execute([$postId]);
    return $st->fetchAll();
}
/* Validate a post against all its target accounts. Empty array = valid. */
function validate_post(PDO $pdo, array $post): array {
    $targets = post_targets($pdo, (int)$post['id']);
    if (!$targets) return ['Select at least one social account target.'];
    $media = count(post_media($pdo, (int)$post['id']));
    $errors = [];
    foreach ($targets as $t)
        $errors = array_merge($errors, validate_for_platform(
            $post['caption'], $t['platform'], $media, $post['link_url'] ?? ''));
    return $errors;
}
/* Create queued publication jobs for an approved+scheduled post.
   Idempotent via UNIQUE idempotency_key (post+account+occurrence). */
function enqueue_jobs(PDO $pdo, array $post): int {
    if (empty($post['scheduled_at_utc'])) return 0;
    $occurrences = expand_recurrence($post['scheduled_at_utc'],
        $post['recurrence'] ?? 'none', (int)($post['recurrence_count'] ?? 1));
    $created = 0; $now = fmt_utc(now_utc());
    $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    foreach (post_targets($pdo, (int)$post['id']) as $t) {
        foreach ($occurrences as $when) {
            $key = hash('sha256', $post['id'] . '|' . $t['id'] . '|' . $when);
            $st = $pdo->prepare("$ignore INTO publication_jobs
                (post_id,social_account_id,scheduled_at_utc,status,idempotency_key,created_at)
                VALUES (?,?,?,'queued',?,?)");
            $st->execute([$post['id'], $t['id'], $when, $key, $now]);
            $created += $st->rowCount();
        }
    }
    return $created;
}
/* Publisher (cron). Due queued jobs: publish ONLY if the account is really
   connected (status connected + encrypted token present + not expired) AND
   a platform API integration exists. This build ships NO OAuth/API
   integration, so every due job honestly becomes blocked_not_connected.
   Returns counts. Never marks anything 'published' falsely. */
function run_publisher(PDO $pdo, ?string $nowUtc = null, int $limit = 200): array {
    $nowUtc = $nowUtc ?? fmt_utc(now_utc());
    $st = $pdo->prepare("SELECT j.*, a.platform, a.handle, a.connection_status,
            a.token_encrypted, a.token_expires_at, p.workspace_id, p.status AS post_status
        FROM publication_jobs j
        JOIN social_accounts a ON a.id=j.social_account_id
        JOIN posts p ON p.id=j.post_id
        WHERE j.status='queued' AND j.scheduled_at_utc<=? ORDER BY j.scheduled_at_utc LIMIT ?");
    $st->bindValue(1, $nowUtc);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    $counts = ['processed'=>0,'blocked_not_connected'=>0,'published'=>0,'skipped'=>0];
    foreach ($st->fetchAll() as $job) {
        if ($job['post_status'] === 'cancelled') {
            $pdo->prepare("UPDATE publication_jobs SET status='cancelled',processed_at=? WHERE id=? AND status='queued'")
                ->execute([$nowUtc, $job['id']]);
            $counts['skipped']++; continue;
        }
        $connected = $job['connection_status'] === 'connected'
            && !empty($job['token_encrypted'])
            && (empty($job['token_expires_at']) || $job['token_expires_at'] > $nowUtc);
        // No platform publishing API is integrated in this build, so even a
        // hypothetically connected account cannot be published to yet.
        $apiIntegrated = false;
        if ($connected && $apiIntegrated) {
            // Future: call official platform API here, store remote post id,
            // only then mark published. Intentionally unreachable today.
            $counts['published']++;
        } else {
            $reason = $connected
                ? 'Platform publishing API not integrated in this build.'
                : 'Account @' . $job['handle'] . ' (' . platform_label($job['platform'])
                  . ') is not connected via OAuth — connect it before publishing.';
            $upd = $pdo->prepare("UPDATE publication_jobs SET status='blocked_not_connected',
                attempts=attempts+1, last_error=?, processed_at=? WHERE id=? AND status='queued'");
            $upd->execute([$reason, $nowUtc, $job['id']]);
            if ($upd->rowCount() === 1) {
                $counts['blocked_not_connected']++;
                platform_event($pdo, (int)$job['workspace_id'], (int)$job['social_account_id'],
                    (int)$job['post_id'], 'blocked_not_connected', $reason);
            }
        }
        $counts['processed']++;
        // Reflect on the post when no queued jobs remain for it.
        $q = $pdo->prepare("SELECT COUNT(*) FROM publication_jobs WHERE post_id=? AND status='queued'");
        $q->execute([$job['post_id']]);
        if ((int)$q->fetchColumn() === 0) {
            $b = $pdo->prepare("SELECT COUNT(*) FROM publication_jobs WHERE post_id=? AND status='blocked_not_connected'");
            $b->execute([$job['post_id']]);
            if ((int)$b->fetchColumn() > 0)
                $pdo->prepare("UPDATE posts SET status='blocked_not_connected',updated_at=?
                    WHERE id=? AND status='scheduled'")->execute([$nowUtc, $job['post_id']]);
        }
    }
    return $counts;
}
/* Engagement rate helper for analytics (percent, 2dp). */
function engagement_rate(int $likes, int $comments, int $shares, int $impressions): float {
    if ($impressions <= 0) return 0.0;
    return round(($likes + $comments + $shares) / $impressions * 100, 2);
}
/* Parse bulk-import CSV text into rows + errors. Pure function (testable).
   Header: caption,handle,platform,scheduled_local,timezone,link_url,media_url,hashtags */
function parse_post_csv(string $csv): array {
    $rows = []; $errors = [];
    $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
    if (!$lines || trim($lines[0]) === '') return [[], ['CSV is empty.']];
    $header = array_map(fn($h) => strtolower(trim($h)), str_getcsv(array_shift($lines)));
    if (!in_array('caption', $header, true)) return [[], ['CSV header must include a "caption" column.']];
    foreach ($lines as $i => $line) {
        if (trim($line) === '') continue;
        $vals = str_getcsv($line);
        $row = [];
        foreach ($header as $idx => $col) $row[$col] = trim($vals[$idx] ?? '');
        if (($row['caption'] ?? '') === '') { $errors[] = 'Row ' . ($i + 2) . ': caption is empty — skipped.'; continue; }
        if (!empty($row['hashtags'])) {
            $tags = preg_split('/[\s,]+/', $row['hashtags']) ?: [];
            foreach ($tags as $t) {
                $t = ltrim(trim($t), '#');
                if ($t !== '' && !str_contains(mb_strtolower($row['caption']), '#' . mb_strtolower($t)))
                    $row['caption'] .= ' #' . $t;
            }
        }
        $rows[] = $row;
    }
    return [$rows, $errors];
}
function parse_metrics_csv(string $csv): array {
    $rows = []; $errors = [];
    $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
    if (!$lines || trim($lines[0]) === '') return [[], ['CSV is empty.']];
    $header = array_map(fn($h) => strtolower(trim($h)), str_getcsv(array_shift($lines)));
    foreach (['date','platform'] as $req)
        if (!in_array($req, $header, true)) return [[], ["Metrics CSV header must include \"$req\"."]];
    foreach ($lines as $i => $line) {
        if (trim($line) === '') continue;
        $vals = str_getcsv($line); $row = [];
        foreach ($header as $idx => $col) $row[$col] = trim($vals[$idx] ?? '');
        if (!isset(platforms()[strtolower($row['platform'] ?? '')])) {
            $errors[] = 'Row ' . ($i + 2) . ': unknown platform "' . ($row['platform'] ?? '') . '" — skipped.'; continue;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $row['date'] ?? '')) {
            $errors[] = 'Row ' . ($i + 2) . ': date must be YYYY-MM-DD — skipped.'; continue;
        }
        $row['platform'] = strtolower($row['platform']);
        foreach (['impressions','likes','comments','shares','clicks','followers'] as $n)
            $row[$n] = max(0, (int)preg_replace('/[^0-9-]/', '', $row[$n] ?? '0'));
        $rows[] = $row;
    }
    return [$rows, $errors];
}

/* ---------------- Demo seed (fictional sample data, labelled) ---------------- */
function seed_plans(PDO $pdo): void {
    // SAMPLE pricing only — owner must set real prices before selling.
    $plans = [
        ['free','Free (Sample)',0,'INR',3,2,50],
        ['starter','Starter (Sample)',999,'INR',10,5,300],
        ['business','Business (Sample)',2499,'INR',30,15,1500],
    ];
    $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    foreach ($plans as $p)
        $pdo->prepare("$ignore INTO plans (code,name,price_monthly,currency,max_accounts,max_seats,max_scheduled,is_sample)
            VALUES (?,?,?,?,?,?,?,1)")->execute($p);
}
function seed_demo(PDO $pdo): void {
    $now = fmt_utc(now_utc());
    foreach (['app_name'=>'PostPilot Studio (Sample)','timezone'=>'Asia/Kolkata','currency'=>'INR',
              'contact_email'=>'','sample_data'=>'1'] as $k=>$v) set_setting($pdo, $k, $v);
    seed_plans($pdo);
    $ins = function (string $sql, array $p) use ($pdo) {
        $pdo->prepare($sql)->execute($p); return (int)$pdo->lastInsertId();
    };
    // Demo logins (sample only, shown on the login page in demo mode).
    $owner = $ins('INSERT INTO users (name,email,password_hash,role,timezone,created_at) VALUES (?,?,?,?,?,?)',
        ['Demo Owner','owner@demo.example',password_hash('demo-owner-123', PASSWORD_DEFAULT),'admin','Asia/Kolkata',$now]);
    $editor = $ins('INSERT INTO users (name,email,password_hash,role,timezone,created_at) VALUES (?,?,?,?,?,?)',
        ['Demo Editor','editor@demo.example',password_hash('demo-editor-123', PASSWORD_DEFAULT),'user','Asia/Kolkata',$now]);
    $approver = $ins('INSERT INTO users (name,email,password_hash,role,timezone,created_at) VALUES (?,?,?,?,?,?)',
        ['Demo Approver','approver@demo.example',password_hash('demo-approver-123', PASSWORD_DEFAULT),'user','Asia/Kolkata',$now]);
    $ws = $ins('INSERT INTO workspaces (owner_id,name,brand_color,timezone,plan,created_at) VALUES (?,?,?,?,?,?)',
        [$owner,'Sample Brand Co. (Sample)','#6c3df4','Asia/Kolkata','growth',$now]);
    foreach ([[$owner,'owner'],[$editor,'editor'],[$approver,'approver']] as [$u,$r])
        $pdo->prepare('INSERT INTO workspace_members (workspace_id,user_id,role,created_at) VALUES (?,?,?,?)')
            ->execute([$ws,$u,$r,$now]);
    // Social account RECORDS only — honestly not connected (no OAuth).
    $ig = $ins('INSERT INTO social_accounts (workspace_id,platform,handle,display_name,connection_status,notes,created_at) VALUES (?,?,?,?,?,?,?)',
        [$ws,'instagram','samplebrand.co','Sample Brand (Sample)','not_connected','Sample record — connect via official OAuth before publishing.',$now]);
    $x = $ins('INSERT INTO social_accounts (workspace_id,platform,handle,display_name,connection_status,notes,created_at) VALUES (?,?,?,?,?,?,?)',
        [$ws,'x','samplebrand','Sample Brand (Sample)','not_connected','Sample record — not connected.',$now]);
    $li = $ins('INSERT INTO social_accounts (workspace_id,platform,handle,display_name,connection_status,notes,created_at) VALUES (?,?,?,?,?,?,?)',
        [$ws,'linkedin','sample-brand-co','Sample Brand Co. (Sample)','not_connected','Sample record — not connected.',$now]);
    $ins('INSERT INTO hashtag_sets (workspace_id,name,tags,created_at) VALUES (?,?,?,?)',
        [$ws,'Launch set (Sample)','#launch #smallbusiness #india',$now]);
    $ins('INSERT INTO hashtag_sets (workspace_id,name,tags,created_at) VALUES (?,?,?,?)',
        [$ws,'Tips set (Sample)','#tips #marketing #growth',$now]);
    // Sample posts in several states. Scheduled times relative to now (UTC).
    $mk = function (string $caption, string $status, ?string $schedUtc, array $targets, string $campaign, array $media = []) use ($ins, $pdo, $ws, $editor, $now) {
        $pid = $ins('INSERT INTO posts (workspace_id,author_id,campaign,caption,status,scheduled_at_utc,schedule_tz,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,?,?)', [$ws,$editor,$campaign,$caption,$status,$schedUtc,'Asia/Kolkata',$now,$now]);
        foreach ($targets as $t)
            $pdo->prepare('INSERT INTO post_targets (post_id,social_account_id) VALUES (?,?)')->execute([$pid,$t]);
        foreach ($media as $i => $url)
            $pdo->prepare('INSERT INTO post_media (post_id,media_type,url,alt_text,sort_order) VALUES (?,?,?,?,?)')
                ->execute([$pid, media_type_for_url($url) ?? 'link', $url, 'Sample media', $i]);
        return $pid;
    };
    $mk('Draft idea: behind-the-scenes of our studio (Sample) #tips', 'draft', null, [$ig], 'Evergreen (Sample)',
        ['https://example.com/sample/studio.jpg']);
    $p2 = $mk('New collection drops Friday! (Sample) #launch #smallbusiness', 'pending',
        fmt_utc(now_utc()->modify('+2 days')), [$ig,$x], 'Launch (Sample)',
        ['https://example.com/sample/launch.jpg']);
    $pdo->prepare('INSERT INTO approvals (post_id,actor_id,action,note,created_at) VALUES (?,?,?,?,?)')
        ->execute([$p2,$editor,'submitted','Please review (Sample)',$now]);
    $p3 = $mk('Approved & scheduled sample post — publishing will block until accounts are connected. #launch',
        'scheduled', fmt_utc(now_utc()->modify('+1 day')), [$ig,$li], 'Launch (Sample)',
        ['https://example.com/sample/approved.jpg']);
    $pdo->prepare('INSERT INTO approvals (post_id,actor_id,action,note,created_at) VALUES (?,?,?,?,?)')
        ->execute([$p3,$approver,'approved','Looks good (Sample)',$now]);
    enqueue_jobs($pdo, ['id'=>$p3,'scheduled_at_utc'=>fmt_utc(now_utc()->modify('+1 day')),
        'recurrence'=>'none','recurrence_count'=>1]);
    // Sample analytics (fictional, labelled) — last 7 days, 2 platforms.
    for ($d = 6; $d >= 0; $d--) {
        $date = now_utc()->modify("-{$d} days")->format('Y-m-d');
        $base = 800 + (6 - $d) * 120;
        $pdo->prepare('INSERT INTO metrics (workspace_id,social_account_id,platform,metric_date,impressions,likes,comments,shares,clicks,followers,source,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$ws,$ig,'instagram',$date,$base,(int)($base*0.08),(int)($base*0.012),(int)($base*0.02),(int)($base*0.03),5200+(6-$d)*15,'sample',$now]);
        $pdo->prepare('INSERT INTO metrics (workspace_id,social_account_id,platform,metric_date,impressions,likes,comments,shares,clicks,followers,source,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$ws,$x,'x',$date,(int)($base*0.6),(int)($base*0.04),(int)($base*0.008),(int)($base*0.015),(int)($base*0.02),3100+(6-$d)*8,'sample',$now]);
    }
    audit($pdo, 'system', 'demo_seeded', 'Fictional sample data seeded (demo mode).');
}
