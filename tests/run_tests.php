<?php
declare(strict_types=1);
/* Unit + integration tests. Run: php tests/run_tests.php
   Uses a throwaway SQLite demo DB in /tmp (never touches production). */
$tmpDb = sys_get_temp_dir() . '/social_scheduler_test_' . getmypid() . '.sqlite';
@unlink($tmpDb);
putenv('APP_DB_PATH=' . $tmpDb);
require dirname(__DIR__) . '/app/lib.php';

$pass = 0; $fail = 0; $failures = [];
function check(string $name, bool $cond): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; $failures[] = $name; echo "FAIL  $name\n"; }
}
function eq(string $name, $got, $want): void {
    check($name . ' (got ' . var_export($got, true) . ')', $got === $want);
}

/* --- Platform validation --- */
eq('X caption at 280 chars passes', validate_for_platform(str_repeat('a', 280), 'x', 0), []);
check('X caption at 281 chars fails', validate_for_platform(str_repeat('a', 281), 'x', 0) !== []);
eq('X URL counts as 23 chars', weighted_length('see https://example.com/a/very/long/path/here ok', 'x'), 4 + 23 + 3);
check('Instagram requires media', validate_for_platform('hello', 'instagram', 0) !== []);
eq('Instagram with media passes', validate_for_platform('hello #launch', 'instagram', 1), []);
$manyTags = implode(' ', array_map(fn($i) => "#tag$i", range(1, 31)));
check('Instagram 31 hashtags fails', validate_for_platform($manyTags, 'instagram', 1) !== []);
check('Threads 501 chars fails', validate_for_platform(str_repeat('b', 501), 'threads', 0) !== []);
eq('LinkedIn 3000 chars passes', validate_for_platform(str_repeat('c', 3000), 'linkedin', 0), []);
check('Unknown platform fails', validate_for_platform('hi', 'myspace', 0) !== []);
check('Empty caption fails', validate_for_platform('  ', 'facebook', 0) !== []);
check('Invalid link URL fails', validate_for_platform('hi', 'facebook', 0, 'not-a-url') !== []);
check('X 5 media items fails (limit 4)', validate_for_platform('hi', 'x', 5) !== []);
eq('Hashtag extraction dedupes + lowercases', extract_hashtags('#Launch #launch #Tips'), ['launch', 'tips']);
eq('Media type image', media_type_for_url('https://example.com/a.JPG'), 'image');
eq('Media type video', media_type_for_url('https://example.com/a.mp4'), 'video');
eq('Media type unknown ext = link', media_type_for_url('https://example.com/page'), 'link');
eq('Media type invalid URL = null', media_type_for_url('javascript:alert(1)'), null);
check('Best-time heuristic returns suggestions', count(best_time_suggestions('instagram')) >= 2);

/* --- Timezone / DST --- */
eq('IST 11:00 = 05:30 UTC', local_to_utc('2030-01-15 11:00', 'Asia/Kolkata'), '2030-01-15 05:30:00');
eq('NY before DST 09:00 EDT = 13:00 UTC', local_to_utc('2026-10-30 09:00', 'America/New_York'), '2026-10-30 13:00:00');
eq('NY after DST 09:00 EST = 14:00 UTC', local_to_utc('2026-11-02 09:00', 'America/New_York'), '2026-11-02 14:00:00');
eq('NY spring-forward 03:30 EDT = 07:30 UTC', local_to_utc('2026-03-08 03:30', 'America/New_York'), '2026-03-08 07:30:00');
eq('Invalid timezone rejected', local_to_utc('2030-01-15 11:00', 'Mars/Olympus'), null);
eq('UTC round-trip to local input', utc_to_local_input('2030-01-15 05:30:00', 'Asia/Kolkata'), '2030-01-15T11:00');

/* --- State machine --- */
check('draft -> pending allowed', allowed_transition('draft', 'pending'));
check('draft -> scheduled NOT allowed (approval required)', !allowed_transition('draft', 'scheduled'));
check('draft -> approved NOT allowed', !allowed_transition('draft', 'approved'));
check('pending -> approved allowed', allowed_transition('pending', 'approved'));
check('pending -> rejected allowed', allowed_transition('pending', 'rejected'));
check('approved -> scheduled allowed', allowed_transition('approved', 'scheduled'));
check('scheduled -> blocked_not_connected allowed', allowed_transition('scheduled', 'blocked_not_connected'));
check('published is terminal', !allowed_transition('published', 'draft'));
check('blocked -> draft allowed (retry path)', allowed_transition('blocked_not_connected', 'draft'));

/* --- Recurrence --- */
eq('Weekly recurrence expands', expand_recurrence('2030-01-07 05:30:00', 'weekly', 3),
    ['2030-01-07 05:30:00', '2030-01-14 05:30:00', '2030-01-21 05:30:00']);
eq('Recurrence capped at 52', count(expand_recurrence('2030-01-07 05:30:00', 'daily', 500)), 52);
eq('No recurrence = single occurrence', expand_recurrence('2030-01-07 05:30:00', 'none', 10),
    ['2030-01-07 05:30:00']);

/* --- Analytics + CSV parsing --- */
eq('Engagement rate', engagement_rate(80, 10, 10, 1000), 10.0);
eq('Engagement rate zero impressions', engagement_rate(5, 5, 5, 0), 0.0);
[$rows, $errs] = parse_post_csv("caption,handle,hashtags\n\"Hello world\",samplebrand.co,#launch #tips\n,,\n");
eq('Post CSV parses 1 valid row', count($rows), 1);
check('Post CSV appends hashtags', str_contains($rows[0]['caption'], '#launch'));
check('Post CSV reports empty row', $errs !== []);
[, $errs2] = parse_post_csv("foo,bar\n1,2\n");
check('Post CSV without caption header rejected', $errs2 !== []);
[$mrows, $merrs] = parse_metrics_csv(
    "date,platform,impressions,likes\n2026-01-01,instagram,1000,80\n2026-01-02,myspace,10,1\nbad-date,x,10,1\n");
eq('Metrics CSV parses 1 valid row', count($mrows), 1);
eq('Metrics CSV reports 2 bad rows', count($merrs), 2);
eq('Metrics CSV numeric coercion', $mrows[0]['impressions'], 1000);

/* --- Roles --- */
check('editor can edit, cannot approve', can_edit('editor') && !can_approve('editor'));
check('approver can approve, cannot edit', can_approve('approver') && !can_edit('approver'));
check('owner can do both', can_edit('owner') && can_approve('owner'));
check('viewer can do neither', !can_edit('viewer') && !can_approve('viewer'));

/* --- DB integration (seeded demo) --- */
$pdo = db();
eq('Demo seeds 3 users', (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 3);
eq('All seeded accounts honestly not_connected',
    (int)$pdo->query("SELECT COUNT(*) FROM social_accounts WHERE connection_status<>'not_connected'")->fetchColumn(), 0);
check('Seeded scheduled post has queued jobs',
    (int)$pdo->query("SELECT COUNT(*) FROM publication_jobs WHERE status='queued'")->fetchColumn() >= 2);
check('Sample plans seeded and labelled sample',
    (int)$pdo->query('SELECT COUNT(*) FROM plans WHERE is_sample=1')->fetchColumn() === 3);
$ownerId = (int)$pdo->query("SELECT id FROM users WHERE email='owner@demo.example'")->fetchColumn();
$scheduled = $pdo->query("SELECT * FROM posts WHERE status='scheduled' LIMIT 1")->fetch();
check('Seeded scheduled post passes validation', validate_post($pdo, $scheduled) === []);

/* Workspace isolation: an outsider cannot fetch the post. */
$pdo->prepare('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)')
    ->execute(['Outsider','outsider@example.com',password_hash('outsider-pass-1', PASSWORD_DEFAULT),'user',fmt_utc(now_utc())]);
$outsiderId = (int)$pdo->lastInsertId();
eq('Outsider cannot read workspace post (IDOR guard)', get_post($pdo, (int)$scheduled['id'], $outsiderId), null);
check('Owner can read workspace post', get_post($pdo, (int)$scheduled['id'], $ownerId) !== null);

/* Enqueue idempotency: re-enqueue creates no duplicates. */
$before = (int)$pdo->query('SELECT COUNT(*) FROM publication_jobs')->fetchColumn();
$created = enqueue_jobs($pdo, $scheduled);
$after = (int)$pdo->query('SELECT COUNT(*) FROM publication_jobs')->fetchColumn();
eq('Re-enqueue creates 0 duplicate jobs', [$created, $after - $before], [0, 0]);

/* Publisher: due jobs block honestly, never publish; rerun is a no-op. */
$pdo->prepare("UPDATE publication_jobs SET scheduled_at_utc=? WHERE post_id=?")
    ->execute([fmt_utc(now_utc()->modify('-1 hour')), $scheduled['id']]);
$counts = run_publisher($pdo);
check('Publisher blocks due unconnected jobs', $counts['blocked_not_connected'] >= 2);
eq('Publisher never fake-publishes', $counts['published'], 0);
eq('Post marked blocked_not_connected',
    $pdo->query('SELECT status FROM posts WHERE id=' . (int)$scheduled['id'])->fetchColumn(),
    'blocked_not_connected');
$counts2 = run_publisher($pdo);
eq('Publisher rerun processes nothing twice', $counts2['processed'], 0);
check('Blocked jobs carry an explanatory error',
    str_contains((string)$pdo->query("SELECT last_error FROM publication_jobs WHERE status='blocked_not_connected' LIMIT 1")->fetchColumn(),
        'not connected'));

/* Over-limit post fails validate_post against X target. */
$wsId = (int)$pdo->query('SELECT id FROM workspaces LIMIT 1')->fetchColumn();
$xId = (int)$pdo->query("SELECT id FROM social_accounts WHERE platform='x' LIMIT 1")->fetchColumn();
$pdo->prepare('INSERT INTO posts (workspace_id,author_id,caption,status,created_at,updated_at) VALUES (?,?,?,?,?,?)')
    ->execute([$wsId, $ownerId, str_repeat('z', 400), 'draft', fmt_utc(now_utc()), fmt_utc(now_utc())]);
$longId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO post_targets (post_id,social_account_id) VALUES (?,?)')->execute([$longId, $xId]);
$longPost = get_post($pdo, $longId, $ownerId);
check('400-char post fails X validation', validate_post($pdo, $longPost) !== []);

/* Rate limiter trips. */
$limited = false;
for ($i = 0; $i < 8; $i++) if (rate_limited($pdo, 'test-bucket', 5)) $limited = true;
check('Rate limiter trips after max hits', $limited);

@unlink($tmpDb);
echo "\n$pass passed, $fail failed\n";
if ($failures) { echo "Failures: " . implode('; ', $failures) . "\n"; exit(1); }
exit(0);
