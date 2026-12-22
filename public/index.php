<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/lib.php';

/* Session hardening */
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
session_start();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; style-src 'self' 'unsafe-inline'; script-src 'self'");

$pdo = db();
$page = $_GET['page'] ?? 'home';
$appName = setting($pdo, 'app_name', 'PostPilot Studio');
$demo = is_demo();

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function check_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419); exit('CSRF token mismatch. Go back and retry.');
    }
}
function flash(string $msg, string $type = 'ok'): void { $_SESSION['flash'][] = [$type, $msg]; }
function redirect(string $url): never { header('Location: ' . $url); exit; }
function me(PDO $pdo): ?array {
    if (empty($_SESSION['user_id'])) return null;
    $st = $pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1');
    $st->execute([(int)$_SESSION['user_id']]);
    return $st->fetch() ?: null;
}
$user = me($pdo);
function require_login(?array $user): array {
    if (!$user) redirect('?page=login');
    return $user;
}
/* Resolve current workspace: ?ws= wins if member, else session, else first. */
function current_ws(PDO $pdo, array $user): ?array {
    $list = user_workspaces($pdo, (int)$user['id']);
    if (!$list) return null;
    $want = (int)($_GET['ws'] ?? $_SESSION['ws'] ?? 0);
    foreach ($list as $w) if ((int)$w['id'] === $want) { $_SESSION['ws'] = $want; return $w; }
    $_SESSION['ws'] = (int)$list[0]['id'];
    return $list[0];
}
function tz_options(string $selected): string {
    $common = ['Asia/Kolkata','UTC','Asia/Dubai','Asia/Singapore','Europe/London','Europe/Berlin',
        'America/New_York','America/Chicago','America/Denver','America/Los_Angeles','Australia/Sydney'];
    $out = '';
    foreach ($common as $tz)
        $out .= '<option value="' . e($tz) . '"' . ($tz === $selected ? ' selected' : '') . '>' . e($tz) . '</option>';
    if (!in_array($selected, $common, true))
        $out .= '<option value="' . e($selected) . '" selected>' . e($selected) . '</option>';
    return $out;
}
function status_badge(string $s): string {
    $cls = ['draft'=>'muted','pending'=>'warn','approved'=>'info','scheduled'=>'info',
        'blocked_not_connected'=>'danger','published'=>'ok','cancelled'=>'muted','rejected'=>'danger',
        'queued'=>'info','not_connected'=>'danger','connected'=>'ok','revoked'=>'danger','expired'=>'warn'][$s] ?? 'muted';
    return '<span class="badge b-' . $cls . '">' . e(str_replace('_', ' ', $s)) . '</span>';
}
function layout(string $title, string $body): void {
    global $appName, $user, $demo, $pdo;
    $flashHtml = '';
    foreach ($_SESSION['flash'] ?? [] as [$t, $m])
        $flashHtml .= '<div class="alert a-' . e($t) . '">' . e($m) . '</div>';
    $_SESSION['flash'] = [];
    $unread = 0;
    if ($user) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');
        $st->execute([$user['id']]); $unread = (int)$st->fetchColumn();
    }
    $nav = $user
        ? '<a href="?page=dashboard">Dashboard</a><a href="?page=calendar">Calendar</a>'
          . '<a href="?page=posts">Posts</a><a href="?page=queue">Queue</a>'
          . '<a href="?page=accounts">Accounts</a><a href="?page=analytics">Analytics</a>'
          . '<a href="?page=workspaces">Workspaces</a>'
          . '<a href="?page=notifications">Alerts' . ($unread ? " ($unread)" : '') . '</a>'
          . '<a href="?page=integrations">Integrations</a><a href="?page=billing">Plans</a>'
          . ($user['role'] === 'admin' ? '<a href="?page=admin">Admin</a>' : '')
          . '<a href="?page=profile">' . e($user['name']) . '</a>'
          . '<form method="post" action="?action=logout" class="inline">' . csrf_field()
          . '<button class="linkbtn" type="submit">Log out</button></form>'
        : '<a href="?page=home">Home</a><a href="?page=pricing">Pricing</a><a href="?page=faq">FAQ</a>'
          . '<a href="?page=login">Log in</a><a class="btn btn-sm" href="?page=register">Start free</a>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' · ' . e($appName) . '</title>'
        . '<meta name="description" content="Plan, approve and schedule social media posts across platforms.">'
        . '<link rel="stylesheet" href="assets/style.css"></head><body>'
        . ($demo ? '<div class="demo-banner">DEMO MODE — SQLite with fictional sample data. '
            . 'No social account is connected; nothing will be published. '
            . 'Add config.php (MySQL) for production. See README.</div>' : '')
        . '<header class="topbar"><a class="brand" href="?page=' . ($user ? 'dashboard' : 'home') . '">'
        . e($appName) . '</a><nav>' . $nav . '</nav></header>'
        . '<main class="wrap">' . $flashHtml . $body . '</main>'
        . '<footer class="foot">' . e($appName)
        . ' · <a href="?page=privacy">Privacy</a> · <a href="?page=terms">Terms</a>'
        . ' · Platform publishing requires official OAuth connections (not connected in this build).</footer>'
        . '<script src="assets/app.js" defer></script></body></html>';
}

/* ================= POST actions ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_GET['action'] ?? '';
    $now = fmt_utc(now_utc());

    if ($action === 'register') {
        if (rate_limited($pdo, 'register', 10)) { flash('Too many attempts. Try again later.', 'err'); redirect('?page=register'); }
        $name = trim($_POST['name'] ?? ''); $email = strtolower(trim($_POST['email'] ?? ''));
        $pass = $_POST['password'] ?? ''; $tz = $_POST['timezone'] ?? 'Asia/Kolkata';
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 10 || !valid_tz($tz)) {
            flash('Enter name, valid email, a 10+ character password and timezone.', 'err'); redirect('?page=register');
        }
        $st = $pdo->prepare('SELECT id FROM users WHERE email=?'); $st->execute([$email]);
        if ($st->fetch()) { flash('That email is already registered. Log in instead.', 'err'); redirect('?page=login'); }
        $pdo->prepare('INSERT INTO users (name,email,password_hash,role,timezone,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), 'user', $tz, $now]);
        $uid = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO workspaces (owner_id,name,timezone,created_at) VALUES (?,?,?,?)')
            ->execute([$uid, $name . "'s Workspace", $tz, $now]);
        $wsId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO workspace_members (workspace_id,user_id,role,created_at) VALUES (?,?,?,?)')
            ->execute([$wsId, $uid, 'owner', $now]);
        session_regenerate_id(true);
        $_SESSION['user_id'] = $uid; $_SESSION['ws'] = $wsId;
        audit($pdo, $email, 'register', '');
        flash('Welcome! Your workspace is ready. Add social account records, then draft your first post.');
        redirect('?page=dashboard');
    }
    if ($action === 'login') {
        if (rate_limited($pdo, 'login', 15)) { flash('Too many login attempts. Wait 15 minutes.', 'err'); redirect('?page=login'); }
        $email = strtolower(trim($_POST['email'] ?? ''));
        $st = $pdo->prepare('SELECT * FROM users WHERE email=?'); $st->execute([$email]);
        $u = $st->fetch();
        if (!$u || !$u['is_active'] || !password_verify($_POST['password'] ?? '', $u['password_hash'])) {
            flash('Invalid email or password.', 'err'); redirect('?page=login');
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$u['id'];
        audit($pdo, $email, 'login', '');
        redirect('?page=dashboard');
    }
    if ($action === 'logout') {
        $_SESSION = []; session_destroy();
        redirect('?page=home');
    }
    if ($action === 'forgot') {
        if (rate_limited($pdo, 'forgot', 5)) { flash('Too many attempts.', 'err'); redirect('?page=forgot'); }
        $email = strtolower(trim($_POST['email'] ?? ''));
        $st = $pdo->prepare('SELECT id FROM users WHERE email=?'); $st->execute([$email]);
        $u = $st->fetch();
        if ($u) {
            $token = bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,expires_at,created_at) VALUES (?,?,?,?)')
                ->execute([$u['id'], hash('sha256', $token), fmt_utc(now_utc()->modify('+1 hour')), $now]);
            if ($demo) {
                // Email is not connected; in DEMO only, show the link so the flow is testable.
                flash('DEMO (email not connected): your reset link is ?page=reset&token=' . $token, 'warn');
            } else {
                // Production: email delivery is NOT connected in this build — see README.
                audit($pdo, $email, 'password_reset_requested_email_not_connected', '');
                flash('If that email exists, a reset link would be emailed — but email is not connected in this build. Contact the site owner.', 'warn');
            }
        } else {
            flash('If that email exists, reset instructions would be sent (email not connected in this build).', 'warn');
        }
        redirect('?page=forgot');
    }
    if ($action === 'reset') {
        $token = $_POST['token'] ?? ''; $pass = $_POST['password'] ?? '';
        if (strlen($pass) < 10) { flash('Password must be 10+ characters.', 'err'); redirect('?page=reset&token=' . urlencode($token)); }
        $st = $pdo->prepare('SELECT * FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at>?');
        $st->execute([hash('sha256', $token), $now]);
        $row = $st->fetch();
        if (!$row) { flash('Reset link is invalid or expired.', 'err'); redirect('?page=forgot'); }
        $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
            ->execute([password_hash($pass, PASSWORD_DEFAULT), $row['user_id']]);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at=? WHERE id=?')->execute([$now, $row['id']]);
        flash('Password updated. Log in with your new password.');
        redirect('?page=login');
    }

    /* Everything below needs login */
    $user = require_login($user);
    $ws = current_ws($pdo, $user);
    $myRole = $ws ? workspace_role($pdo, (int)$ws['id'], (int)$user['id']) : null;

    if ($action === 'profile_save') {
        $name = trim($_POST['name'] ?? ''); $tz = $_POST['timezone'] ?? 'UTC';
        if ($name === '' || !valid_tz($tz)) { flash('Name and valid timezone required.', 'err'); redirect('?page=profile'); }
        $pdo->prepare('UPDATE users SET name=?,timezone=? WHERE id=?')->execute([$name, $tz, $user['id']]);
        flash('Profile saved.'); redirect('?page=profile');
    }
    if ($action === 'password_change') {
        if (!password_verify($_POST['current'] ?? '', $user['password_hash'])
            || strlen($_POST['new'] ?? '') < 10) {
            flash('Current password wrong, or new password under 10 characters.', 'err'); redirect('?page=profile');
        }
        $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
            ->execute([password_hash($_POST['new'], PASSWORD_DEFAULT), $user['id']]);
        session_regenerate_id(true);
        flash('Password changed.'); redirect('?page=profile');
    }
    if ($action === 'workspace_create') {
        $name = trim($_POST['name'] ?? ''); $tz = $_POST['timezone'] ?? 'Asia/Kolkata';
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['brand_color'] ?? '') ? $_POST['brand_color'] : '#6c3df4';
        if ($name === '' || !valid_tz($tz)) { flash('Workspace name and timezone required.', 'err'); redirect('?page=workspaces'); }
        $pdo->prepare('INSERT INTO workspaces (owner_id,name,brand_color,timezone,created_at) VALUES (?,?,?,?,?)')
            ->execute([$user['id'], $name, $color, $tz, $now]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO workspace_members (workspace_id,user_id,role,created_at) VALUES (?,?,?,?)')
            ->execute([$id, $user['id'], 'owner', $now]);
        $_SESSION['ws'] = $id;
        flash('Workspace "' . $name . '" created.'); redirect('?page=workspaces&ws=' . $id);
    }
    if (!$ws) { flash('Create a workspace first.', 'err'); redirect('?page=workspaces'); }
    $wsId = (int)$ws['id'];

    if ($action === 'member_add') {
        if ($myRole !== 'owner') { flash('Only the workspace owner can add members.', 'err'); redirect('?page=workspaces'); }
        $email = strtolower(trim($_POST['email'] ?? ''));
        $role = in_array($_POST['role'] ?? '', ['editor','approver','viewer'], true) ? $_POST['role'] : 'editor';
        $st = $pdo->prepare('SELECT id FROM users WHERE email=?'); $st->execute([$email]);
        $member = $st->fetch();
        if (!$member) { flash('No registered user with that email. Ask them to register first (email invites are not connected).', 'err'); redirect('?page=workspaces'); }
        $ignore = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $pdo->prepare("$ignore INTO workspace_members (workspace_id,user_id,role,created_at) VALUES (?,?,?,?)")
            ->execute([$wsId, $member['id'], $role, $now]);
        notify($pdo, (int)$member['id'], 'You were added to workspace "' . $ws['name'] . '" as ' . $role . '.');
        flash('Member added as ' . $role . '.'); redirect('?page=workspaces');
    }
    if ($action === 'member_remove') {
        if ($myRole !== 'owner') { flash('Only the owner can remove members.', 'err'); redirect('?page=workspaces'); }
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$ws['owner_id']) { flash('The owner cannot be removed.', 'err'); redirect('?page=workspaces'); }
        $pdo->prepare('DELETE FROM workspace_members WHERE workspace_id=? AND user_id=?')->execute([$wsId, $uid]);
        flash('Member removed.'); redirect('?page=workspaces');
    }
    if ($action === 'account_create') {
        if (!can_edit($myRole)) { flash('You need editor or owner role to add accounts.', 'err'); redirect('?page=accounts'); }
        $platform = $_POST['platform'] ?? '';
        $handle = ltrim(trim($_POST['handle'] ?? ''), '@');
        if (!isset(platforms()[$platform]) || $handle === '' || !preg_match('/^[A-Za-z0-9._-]{1,100}$/', $handle)) {
            flash('Pick a platform and a valid handle (letters, numbers, dot, underscore, hyphen).', 'err'); redirect('?page=accounts');
        }
        try {
            $pdo->prepare('INSERT INTO social_accounts (workspace_id,platform,handle,display_name,connection_status,notes,created_at)
                VALUES (?,?,?,?,?,?,?)')
                ->execute([$wsId, $platform, $handle, trim($_POST['display_name'] ?? ''),
                    'not_connected', trim($_POST['notes'] ?? ''), $now]);
            platform_event($pdo, $wsId, (int)$pdo->lastInsertId(), null, 'account_record_created',
                platform_label($platform) . ' @' . $handle . ' (not connected — OAuth required)');
            flash('Account record saved. Status: NOT CONNECTED — official OAuth connection is required before anything can publish.', 'warn');
        } catch (Throwable) {
            flash('That platform + handle already exists in this workspace.', 'err');
        }
        redirect('?page=accounts');
    }
    if ($action === 'account_delete') {
        if ($myRole !== 'owner') { flash('Only the owner can delete account records.', 'err'); redirect('?page=accounts'); }
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM post_targets WHERE social_account_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM publication_jobs WHERE social_account_id=? AND status IN (\'queued\',\'blocked_not_connected\')')->execute([$id]);
        $pdo->prepare('DELETE FROM social_accounts WHERE id=? AND workspace_id=?')->execute([$id, $wsId]);
        flash('Account record deleted.'); redirect('?page=accounts');
    }
    if ($action === 'hashtag_create') {
        if (!can_edit($myRole)) { flash('Editor role required.', 'err'); redirect('?page=posts'); }
        $name = trim($_POST['name'] ?? ''); $tags = trim($_POST['tags'] ?? '');
        if ($name === '' || $tags === '') { flash('Name and tags required.', 'err'); redirect('?page=posts'); }
        $pdo->prepare('INSERT INTO hashtag_sets (workspace_id,name,tags,created_at) VALUES (?,?,?,?)')
            ->execute([$wsId, $name, $tags, $now]);
        flash('Hashtag set saved.'); redirect('?page=post_edit');
    }
    if ($action === 'hashtag_delete') {
        if (!can_edit($myRole)) { flash('Editor role required.', 'err'); redirect('?page=posts'); }
        $pdo->prepare('DELETE FROM hashtag_sets WHERE id=? AND workspace_id=?')
            ->execute([(int)($_POST['id'] ?? 0), $wsId]);
        flash('Hashtag set deleted.'); redirect('?page=posts');
    }

    if ($action === 'post_save') {
        if (!can_edit($myRole)) { flash('Editor or owner role required to compose posts.', 'err'); redirect('?page=posts'); }
        $postId = (int)($_POST['id'] ?? 0);
        $caption = trim($_POST['caption'] ?? '');
        $campaign = trim($_POST['campaign'] ?? '');
        $link = trim($_POST['link_url'] ?? '');
        $tz = valid_tz($_POST['schedule_tz'] ?? '') ? $_POST['schedule_tz'] : $ws['timezone'];
        $schedLocal = trim($_POST['scheduled_local'] ?? '');
        $schedUtc = $schedLocal !== '' ? local_to_utc($schedLocal, $tz) : null;
        if ($schedLocal !== '' && $schedUtc === null) { flash('Invalid schedule date/time or timezone.', 'err'); redirect('?page=post_edit' . ($postId ? '&id=' . $postId : '')); }
        $recurrence = in_array($_POST['recurrence'] ?? '', recurrence_options(), true) ? $_POST['recurrence'] : 'none';
        $recCount = max(1, min(52, (int)($_POST['recurrence_count'] ?? 1)));
        if ($recurrence === 'none') $recCount = 1;
        $targetIds = array_map('intval', $_POST['targets'] ?? []);
        $mediaUrls = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $_POST['media_urls'] ?? '') ?: [])));
        foreach ($mediaUrls as $mu) {
            if (!valid_public_url($mu)) { flash('Media URL is not a valid http(s) URL: ' . $mu, 'err'); redirect('?page=post_edit' . ($postId ? '&id=' . $postId : '')); }
        }
        if ($caption === '') { flash('Caption is required.', 'err'); redirect('?page=post_edit' . ($postId ? '&id=' . $postId : '')); }
        // Verify every target belongs to this workspace (IDOR guard).
        $validTargets = [];
        if ($targetIds) {
            $in = implode(',', array_fill(0, count($targetIds), '?'));
            $st = $pdo->prepare("SELECT id FROM social_accounts WHERE workspace_id=? AND id IN ($in)");
            $st->execute(array_merge([$wsId], $targetIds));
            $validTargets = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($postId) {
            $existing = get_post($pdo, $postId, (int)$user['id']);
            if (!$existing || (int)$existing['workspace_id'] !== $wsId) { flash('Post not found.', 'err'); redirect('?page=posts'); }
            if (in_array($existing['status'], ['scheduled','published'], true)) {
                flash('Scheduled/published posts cannot be edited. Unschedule first.', 'err');
                redirect('?page=post_view&id=' . $postId);
            }
            $pdo->prepare('UPDATE posts SET caption=?,campaign=?,link_url=?,scheduled_at_utc=?,schedule_tz=?,
                recurrence=?,recurrence_count=?,updated_at=? WHERE id=?')
                ->execute([$caption,$campaign,$link,$schedUtc,$tz,$recurrence,$recCount,$now,$postId]);
            $pdo->prepare('DELETE FROM post_targets WHERE post_id=?')->execute([$postId]);
            $pdo->prepare('DELETE FROM post_media WHERE post_id=?')->execute([$postId]);
        } else {
            $pdo->prepare('INSERT INTO posts (workspace_id,author_id,campaign,caption,link_url,status,
                scheduled_at_utc,schedule_tz,recurrence,recurrence_count,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$wsId,$user['id'],$campaign,$caption,$link,'draft',$schedUtc,$tz,$recurrence,$recCount,$now,$now]);
            $postId = (int)$pdo->lastInsertId();
        }
        foreach ($validTargets as $tid)
            $pdo->prepare('INSERT INTO post_targets (post_id,social_account_id) VALUES (?,?)')->execute([$postId,$tid]);
        foreach ($mediaUrls as $i => $mu)
            $pdo->prepare('INSERT INTO post_media (post_id,media_type,url,alt_text,sort_order) VALUES (?,?,?,?,?)')
                ->execute([$postId, media_type_for_url($mu) ?? 'link', $mu, trim($_POST['media_alt'] ?? ''), $i]);
        $post = get_post($pdo, $postId, (int)$user['id']);
        $errors = validate_post($pdo, $post);
        if ($errors) flash('Saved as draft, but platform validation failed: ' . implode(' ', $errors), 'warn');
        else flash('Post saved as draft and passes platform validation.');
        redirect('?page=post_view&id=' . $postId);
    }

    if ($action === 'post_transition') {
        $postId = (int)($_POST['id'] ?? 0);
        $to = $_POST['to'] ?? '';
        $note = trim($_POST['note'] ?? '');
        $post = get_post($pdo, $postId, (int)$user['id']);
        if (!$post) { flash('Post not found.', 'err'); redirect('?page=posts'); }
        $role = workspace_role($pdo, (int)$post['workspace_id'], (int)$user['id']);
        $from = $post['status'];
        $fail = function (string $m) use ($postId) { flash($m, 'err'); redirect('?page=post_view&id=' . $postId); };
        if (!allowed_transition($from, $to)) $fail("Cannot move a $from post to $to.");
        // Role gates per transition.
        if ($to === 'pending' && !can_edit($role)) $fail('Editor role required to submit for approval.');
        if (in_array($to, ['approved','rejected'], true) && !can_approve($role))
            $fail('Approver or owner role required. Editors cannot approve their own workflow step.');
        if (in_array($to, ['scheduled','cancelled','draft'], true) && !can_edit($role) && !can_approve($role))
            $fail('Your role cannot change this post.');
        if ($to === 'pending' || $to === 'approved' || $to === 'scheduled') {
            $errors = validate_post($pdo, $post);
            if ($errors) $fail('Platform validation failed: ' . implode(' ', $errors));
        }
        if ($to === 'scheduled') {
            if (empty($post['scheduled_at_utc'])) $fail('Set a schedule date/time in the composer first.');
            if ($post['scheduled_at_utc'] <= $now) $fail('Scheduled time must be in the future (stored UTC: ' . $post['scheduled_at_utc'] . ').');
        }
        $pdo->prepare('UPDATE posts SET status=?,updated_at=? WHERE id=?')->execute([$to,$now,$postId]);
        $verb = ['pending'=>'submitted','approved'=>'approved','rejected'=>'rejected',
            'scheduled'=>'scheduled','draft'=>'returned_to_draft','cancelled'=>'cancelled'][$to] ?? $to;
        $pdo->prepare('INSERT INTO approvals (post_id,actor_id,action,note,created_at) VALUES (?,?,?,?,?)')
            ->execute([$postId,$user['id'],$verb,$note,$now]);
        if ($to === 'scheduled') {
            // Clear stale blocked/queued jobs, then enqueue fresh (idempotent keys).
            $pdo->prepare("DELETE FROM publication_jobs WHERE post_id=? AND status IN ('queued','blocked_not_connected')")
                ->execute([$postId]);
            $n = enqueue_jobs($pdo, array_merge($post, ['status'=>'scheduled']));
            flash("Scheduled. $n publication job(s) queued in UTC. Note: accounts are not connected, so the publisher will mark due jobs blocked_not_connected — nothing fake-publishes.", 'warn');
        } elseif ($to === 'approved' && $from === 'scheduled') {
            $pdo->prepare("UPDATE publication_jobs SET status='cancelled' WHERE post_id=? AND status='queued'")->execute([$postId]);
            flash('Unscheduled — back to approved, queued jobs cancelled.');
        } elseif ($to === 'pending') {
            $st = $pdo->prepare("SELECT user_id FROM workspace_members WHERE workspace_id=? AND role IN ('owner','approver')");
            $st->execute([$post['workspace_id']]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid)
                if ((int)$uid !== (int)$user['id'])
                    notify($pdo, (int)$uid, 'Post #' . $postId . ' is pending approval in "' . $ws['name'] . '".');
            flash('Submitted for approval. Approvers have been notified in-app.');
        } else {
            flash('Post moved to ' . $to . '.');
        }
        audit($pdo, $user['email'], 'post_' . $verb, 'post #' . $postId);
        redirect('?page=post_view&id=' . $postId);
    }
    if ($action === 'post_delete') {
        $postId = (int)($_POST['id'] ?? 0);
        $post = get_post($pdo, $postId, (int)$user['id']);
        if (!$post || $myRole !== 'owner') { flash('Only the workspace owner can delete posts.', 'err'); redirect('?page=posts'); }
        foreach (['post_targets','post_media','approvals','publication_jobs'] as $t)
            $pdo->prepare("DELETE FROM $t WHERE post_id=?")->execute([$postId]);
        $pdo->prepare('DELETE FROM posts WHERE id=?')->execute([$postId]);
        flash('Post deleted.'); redirect('?page=posts');
    }
    if ($action === 'import_posts') {
        if (!can_edit($myRole)) { flash('Editor role required.', 'err'); redirect('?page=import'); }
        if (rate_limited($pdo, 'import', 20)) { flash('Import rate limit reached.', 'err'); redirect('?page=import'); }
        $csv = trim($_POST['csv_text'] ?? '');
        if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
            if ($_FILES['csv_file']['size'] > 512 * 1024) { flash('CSV file too large (max 512 KB).', 'err'); redirect('?page=import'); }
            $csv = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
        }
        [$rows, $errors] = parse_post_csv($csv);
        $created = 0;
        foreach ($rows as $i => $row) {
            // Resolve target account by platform+handle within this workspace.
            $target = null;
            if (!empty($row['handle'])) {
                $st = $pdo->prepare('SELECT * FROM social_accounts WHERE workspace_id=? AND handle=?'
                    . (!empty($row['platform']) ? ' AND platform=?' : ''));
                $params = [$wsId, ltrim($row['handle'], '@')];
                if (!empty($row['platform'])) $params[] = strtolower($row['platform']);
                $st->execute($params);
                $target = $st->fetch() ?: null;
                if (!$target) { $errors[] = 'Row ' . ($i + 2) . ': no account @' . $row['handle'] . ' in this workspace — skipped.'; continue; }
            }
            $tz = valid_tz($row['timezone'] ?? '') ? $row['timezone'] : $ws['timezone'];
            $schedUtc = !empty($row['scheduled_local']) ? local_to_utc($row['scheduled_local'], $tz) : null;
            if (!empty($row['scheduled_local']) && $schedUtc === null) {
                $errors[] = 'Row ' . ($i + 2) . ': invalid scheduled_local/timezone — skipped.'; continue;
            }
            $mediaCount = !empty($row['media_url']) ? 1 : 0;
            if ($target) {
                $verr = validate_for_platform($row['caption'], $target['platform'], $mediaCount, $row['link_url'] ?? '');
                if ($verr) { $errors[] = 'Row ' . ($i + 2) . ': ' . implode(' ', $verr) . ' — skipped.'; continue; }
            }
            // Imported posts always land as DRAFTS — approval is never bypassed.
            $pdo->prepare('INSERT INTO posts (workspace_id,author_id,campaign,caption,link_url,status,
                scheduled_at_utc,schedule_tz,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$wsId,$user['id'],$row['campaign'] ?? '',$row['caption'],$row['link_url'] ?? '',
                    'draft',$schedUtc,$tz,$now,$now]);
            $pid = (int)$pdo->lastInsertId();
            if ($target) $pdo->prepare('INSERT INTO post_targets (post_id,social_account_id) VALUES (?,?)')
                ->execute([$pid,$target['id']]);
            if ($mediaCount && valid_public_url($row['media_url']))
                $pdo->prepare('INSERT INTO post_media (post_id,media_type,url,sort_order) VALUES (?,?,?,0)')
                    ->execute([$pid, media_type_for_url($row['media_url']) ?? 'link', $row['media_url']]);
            $created++;
        }
        flash("CSV import: $created draft post(s) created (approval still required)."
            . ($errors ? ' Issues: ' . implode(' ', $errors) : ''), $errors ? 'warn' : 'ok');
        redirect('?page=posts');
    }
    if ($action === 'metrics_add' || $action === 'metrics_import') {
        if (!can_edit($myRole)) { flash('Editor role required.', 'err'); redirect('?page=analytics'); }
        if ($action === 'metrics_add') {
            $platform = $_POST['platform'] ?? '';
            $date = $_POST['metric_date'] ?? '';
            if (!isset(platforms()[$platform]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                flash('Pick a platform and a valid date.', 'err'); redirect('?page=analytics');
            }
            $num = fn($k) => max(0, (int)($_POST[$k] ?? 0));
            $pdo->prepare('INSERT INTO metrics (workspace_id,platform,metric_date,impressions,likes,comments,shares,clicks,followers,source,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$wsId,$platform,$date,$num('impressions'),$num('likes'),$num('comments'),
                    $num('shares'),$num('clicks'),$num('followers'),'manual',$now]);
            flash('Analytics record saved (manual entry).');
        } else {
            $csv = trim($_POST['csv_text'] ?? '');
            if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name']))
                $csv = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
            [$rows, $errors] = parse_metrics_csv($csv);
            foreach ($rows as $r)
                $pdo->prepare('INSERT INTO metrics (workspace_id,platform,metric_date,impressions,likes,comments,shares,clicks,followers,source,created_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$wsId,$r['platform'],$r['date'],$r['impressions'],$r['likes'],$r['comments'],
                        $r['shares'],$r['clicks'],$r['followers'],'csv_import',$now]);
            flash('Metrics CSV import: ' . count($rows) . ' record(s) added.'
                . ($errors ? ' Issues: ' . implode(' ', $errors) : ''), $errors ? 'warn' : 'ok');
        }
        redirect('?page=analytics');
    }
    if ($action === 'run_publisher') {
        if ($myRole !== 'owner' && $user['role'] !== 'admin') {
            flash('Only the workspace owner can run the publisher manually.', 'err'); redirect('?page=queue');
        }
        $counts = run_publisher($pdo);
        flash('Publisher run: ' . $counts['processed'] . ' due job(s) processed, '
            . $counts['blocked_not_connected'] . ' blocked (not connected), '
            . $counts['published'] . ' published. Nothing is fake-published.', 'warn');
        redirect('?page=queue');
    }
    if ($action === 'notifications_read') {
        $pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=?')->execute([$user['id']]);
        redirect('?page=notifications');
    }
    if ($action === 'admin_user_toggle') {
        if ($user['role'] !== 'admin') { flash('Admin only.', 'err'); redirect('?page=dashboard'); }
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$user['id']) { flash('You cannot deactivate yourself.', 'err'); redirect('?page=admin'); }
        $pdo->prepare('UPDATE users SET is_active = 1 - is_active WHERE id=?')->execute([$uid]);
        audit($pdo, $user['email'], 'admin_user_toggle', 'user #' . $uid);
        flash('User active status toggled.'); redirect('?page=admin');
    }
    if ($action === 'settings_save') {
        if ($user['role'] !== 'admin') { flash('Admin only.', 'err'); redirect('?page=dashboard'); }
        $name = trim($_POST['app_name'] ?? '');
        if ($name !== '') set_setting($pdo, 'app_name', $name);
        set_setting($pdo, 'contact_email', trim($_POST['contact_email'] ?? ''));
        flash('Settings saved.'); redirect('?page=admin');
    }
    flash('Unknown action.', 'err');
    redirect('?page=dashboard');
}

/* ================= GET pages ================= */
if ($page === 'home') {
    if ($user) redirect('?page=dashboard');
    $features = [
        ['Multi-brand workspaces','Separate brands, members and roles: owner, editor, approver, viewer.'],
        ['Composer with platform validation','Per-platform character, hashtag and media limits checked server-side before approval.'],
        ['Approval workflow','Draft → pending → approved → scheduled, with notes and an audit trail.'],
        ['Timezone-aware scheduling','Pick wall-clock time in any timezone; stored in UTC, DST-aware. Recurring posts supported.'],
        ['Calendar & queue','Month/week calendar and a publication queue from your real scheduled data.'],
        ['Analytics you control','Enter or CSV-import metrics and see charts — no invented numbers.'],
    ];
    $cards = '';
    foreach ($features as [$t,$d]) $cards .= '<div class="card"><h3>' . e($t) . '</h3><p>' . e($d) . '</p></div>';
    layout('Plan, approve and schedule social posts',
        '<section class="hero"><h1>Plan, approve and schedule social posts — without the chaos.</h1>'
        . '<p>Draft once, validate against every platform\'s limits, get approval, and queue it in the right timezone.</p>'
        . '<p><a class="btn" href="?page=register">Start free</a> <a class="btn btn-ghost" href="?page=pricing">See sample pricing</a></p>'
        . '<p class="muted">Honest note: publishing to Instagram/X/LinkedIn etc. requires official OAuth app approval. '
        . 'This build manages accounts, drafts, approvals and queues; unconnected accounts are clearly marked and never fake-published.</p></section>'
        . '<section class="grid">' . $cards . '</section>');
    exit;
}
if ($page === 'pricing') {
    $rows = '';
    foreach ($pdo->query('SELECT * FROM plans ORDER BY price_monthly')->fetchAll() as $p) {
        $rows .= '<div class="card"><h3>' . e($p['name']) . '</h3>'
            . '<p class="price">' . e($p['currency']) . ' ' . number_format((float)$p['price_monthly'], 0) . '<span>/month</span></p>'
            . '<ul><li>' . (int)$p['max_accounts'] . ' social accounts</li><li>' . (int)$p['max_seats']
            . ' team seats</li><li>' . (int)$p['max_scheduled'] . ' scheduled posts/month</li></ul>'
            . '<p class="muted">Sample pricing — payments are not connected in this build.</p></div>';
    }
    layout('Pricing', '<h1>Pricing <span class="badge b-warn">sample — payments not connected</span></h1>'
        . '<p class="muted">These are placeholder sample prices for the owner to replace. No checkout exists yet.</p>'
        . '<section class="grid">' . $rows . '</section>');
    exit;
}
if ($page === 'faq') {
    layout('FAQ', '<h1>FAQ</h1>'
        . '<h3>Can it publish to Instagram automatically?</h3><p>Only after the owner registers official platform apps and connects accounts via OAuth. Until then accounts show “not connected” and due posts are marked blocked — never fake-published. You can still plan, approve, schedule and post manually.</p>'
        . '<h3>How do timezones work?</h3><p>You pick a timezone and wall-clock time; we store UTC and convert back for display. DST transitions are handled by the timezone database.</p>'
        . '<h3>Can a team approve posts?</h3><p>Yes — editors draft and submit, approvers/owners approve or reject with notes.</p>'
        . '<h3>Bulk import?</h3><p>Yes, CSV import creates drafts (approval is never bypassed). Analytics can also be CSV-imported.</p>');
    exit;
}
if ($page === 'privacy' || $page === 'terms') {
    $which = $page === 'privacy' ? 'Privacy Policy' : 'Terms of Service';
    layout($which, '<h1>' . $which . '</h1><div class="alert a-warn">Placeholder — the site owner must '
        . 'replace this with reviewed legal text before launch.</div>'
        . '<p>This application stores account, workspace, post and analytics records you enter. '
        . 'Social platform tokens, when OAuth is connected in future, must be stored encrypted and never shared. '
        . 'Contact the site owner for data export or deletion requests.</p>');
    exit;
}
if ($page === 'login') {
    $demoBox = $demo ? '<div class="card"><h3>Demo logins (sample data)</h3><ul>'
        . '<li>Owner: <code>owner@demo.example</code> / <code>demo-owner-123</code></li>'
        . '<li>Editor: <code>editor@demo.example</code> / <code>demo-editor-123</code></li>'
        . '<li>Approver: <code>approver@demo.example</code> / <code>demo-approver-123</code></li></ul></div>' : '';
    layout('Log in', '<h1>Log in</h1><form method="post" action="?action=login" class="form">'
        . csrf_field()
        . '<label>Email <input type="email" name="email" required autocomplete="email"></label>'
        . '<label>Password <input type="password" name="password" required autocomplete="current-password"></label>'
        . '<button class="btn" type="submit">Log in</button>'
        . '<p><a href="?page=forgot">Forgot password?</a> · <a href="?page=register">Create account</a></p></form>' . $demoBox);
    exit;
}
if ($page === 'register') {
    layout('Create account', '<h1>Create account</h1><form method="post" action="?action=register" class="form">'
        . csrf_field()
        . '<label>Your name <input name="name" required autocomplete="name"></label>'
        . '<label>Email <input type="email" name="email" required autocomplete="email"></label>'
        . '<label>Password (10+ characters) <input type="password" name="password" required minlength="10" autocomplete="new-password"></label>'
        . '<label>Timezone <select name="timezone">' . tz_options('Asia/Kolkata') . '</select></label>'
        . '<button class="btn" type="submit">Create account & workspace</button></form>');
    exit;
}
if ($page === 'forgot') {
    layout('Forgot password', '<h1>Forgot password</h1>'
        . '<p class="muted">Email delivery is <strong>not connected</strong> in this build'
        . ($demo ? ' — in demo mode the reset link is shown on screen so you can test the flow.' : '. Contact the site owner.') . '</p>'
        . '<form method="post" action="?action=forgot" class="form">' . csrf_field()
        . '<label>Email <input type="email" name="email" required></label>'
        . '<button class="btn" type="submit">Request reset link</button></form>');
    exit;
}
if ($page === 'reset') {
    layout('Reset password', '<h1>Reset password</h1><form method="post" action="?action=reset" class="form">'
        . csrf_field() . '<input type="hidden" name="token" value="' . e($_GET['token'] ?? '') . '">'
        . '<label>New password (10+ characters) <input type="password" name="password" required minlength="10"></label>'
        . '<button class="btn" type="submit">Set new password</button></form>');
    exit;
}

/* ---- Authenticated pages ---- */
$user = require_login($user);
$ws = current_ws($pdo, $user);
$myRole = $ws ? workspace_role($pdo, (int)$ws['id'], (int)$user['id']) : null;
$wsSwitcher = '';
if ($ws) {
    $opts = '';
    foreach (user_workspaces($pdo, (int)$user['id']) as $w)
        $opts .= '<option value="' . (int)$w['id'] . '"' . ((int)$w['id'] === (int)$ws['id'] ? ' selected' : '')
            . '>' . e($w['name']) . ' (' . e($w['my_role']) . ')</option>';
    $wsSwitcher = '<form method="get" class="inline"><input type="hidden" name="page" value="' . e($page) . '">'
        . '<label class="muted">Workspace <select name="ws" onchange="this.form.submit()">' . $opts . '</select></label></form>';
}
function need_ws(?array $ws): void {
    if (!$ws) { layout('Workspaces', '<h1>No workspace yet</h1><p><a class="btn" href="?page=workspaces">Create your first workspace</a></p>'); exit; }
}

if ($page === 'dashboard') {
    need_ws($ws);
    $count = function (string $sql, array $p = []) use ($pdo) {
        $st = $pdo->prepare($sql); $st->execute($p); return (int)$st->fetchColumn();
    };
    $wid = (int)$ws['id'];
    $stats = [
        ['Social accounts', $count('SELECT COUNT(*) FROM social_accounts WHERE workspace_id=?', [$wid])],
        ['Connected accounts', $count("SELECT COUNT(*) FROM social_accounts WHERE workspace_id=? AND connection_status='connected'", [$wid])],
        ['Drafts', $count("SELECT COUNT(*) FROM posts WHERE workspace_id=? AND status='draft'", [$wid])],
        ['Pending approval', $count("SELECT COUNT(*) FROM posts WHERE workspace_id=? AND status='pending'", [$wid])],
        ['Scheduled posts', $count("SELECT COUNT(*) FROM posts WHERE workspace_id=? AND status='scheduled'", [$wid])],
        ['Queued jobs', $count("SELECT COUNT(*) FROM publication_jobs j JOIN posts p ON p.id=j.post_id WHERE p.workspace_id=? AND j.status='queued'", [$wid])],
        ['Blocked (not connected)', $count("SELECT COUNT(*) FROM publication_jobs j JOIN posts p ON p.id=j.post_id WHERE p.workspace_id=? AND j.status='blocked_not_connected'", [$wid])],
        ['Analytics records', $count('SELECT COUNT(*) FROM metrics WHERE workspace_id=?', [$wid])],
    ];
    $cards = '';
    foreach ($stats as [$t,$n]) $cards .= '<div class="card stat"><span>' . $n . '</span><p>' . e($t) . '</p></div>';
    $st = $pdo->prepare("SELECT p.*, u.name AS author FROM posts p JOIN users u ON u.id=p.author_id
        WHERE p.workspace_id=? AND p.status IN ('pending','scheduled') ORDER BY p.scheduled_at_utc IS NULL, p.scheduled_at_utc LIMIT 10");
    $st->execute([$wid]);
    $rows = '';
    foreach ($st->fetchAll() as $p)
        $rows .= '<tr><td><a href="?page=post_view&id=' . (int)$p['id'] . '">#' . (int)$p['id'] . '</a></td><td>'
            . e(mb_strimwidth($p['caption'], 0, 80, '…')) . '</td><td>' . status_badge($p['status']) . '</td><td>'
            . e(display_time($p['scheduled_at_utc'], $p['schedule_tz'])) . '</td><td>' . e($p['author']) . '</td></tr>';
    if ($rows === '') $rows = '<tr><td colspan="5" class="muted">Nothing pending or scheduled yet.</td></tr>';
    layout('Dashboard', '<h1>Dashboard</h1>' . $wsSwitcher
        . '<p><a class="btn" href="?page=post_edit">+ Compose post</a> <a class="btn btn-ghost" href="?page=import">CSV import</a> '
        . '<a class="btn btn-ghost" href="?page=calendar">Calendar</a></p>'
        . '<section class="grid">' . $cards . '</section>'
        . '<h2>Needs attention / upcoming</h2><div class="tablewrap"><table><tr><th>#</th><th>Caption</th><th>Status</th><th>Scheduled</th><th>Author</th></tr>'
        . $rows . '</table></div>'
        . '<div class="alert a-warn">Publishing status: no platform is connected in this build. '
        . 'Due jobs will be marked <strong>blocked_not_connected</strong>, never fake-published. See Integrations.</div>');
    exit;
}
if ($page === 'workspaces') {
    $list = user_workspaces($pdo, (int)$user['id']);
    $rows = '';
    foreach ($list as $w)
        $rows .= '<tr><td><span class="dot" style="background:' . e($w['brand_color']) . '"></span> ' . e($w['name'])
            . '</td><td>' . e($w['my_role']) . '</td><td>' . e($w['timezone']) . '</td><td>' . e($w['plan'])
            . '</td><td><a href="?page=dashboard&ws=' . (int)$w['id'] . '">Open</a></td></tr>';
    $membersHtml = '';
    if ($ws) {
        $st = $pdo->prepare('SELECT u.id,u.name,u.email,m.role FROM workspace_members m JOIN users u ON u.id=m.user_id
            WHERE m.workspace_id=? ORDER BY m.role,u.name');
        $st->execute([$ws['id']]);
        $mrows = '';
        foreach ($st->fetchAll() as $m) {
            $remove = ($myRole === 'owner' && (int)$m['id'] !== (int)$ws['owner_id'])
                ? '<form method="post" action="?action=member_remove" class="inline">' . csrf_field()
                  . '<input type="hidden" name="user_id" value="' . (int)$m['id'] . '">'
                  . '<button class="linkbtn danger" type="submit">Remove</button></form>' : '';
            $mrows .= '<tr><td>' . e($m['name']) . '</td><td>' . e($m['email']) . '</td><td>'
                . e($m['role']) . '</td><td>' . $remove . '</td></tr>';
        }
        $membersHtml = '<h2>Members of ' . e($ws['name']) . '</h2>' . $wsSwitcher
            . '<div class="tablewrap"><table><tr><th>Name</th><th>Email</th><th>Role</th><th></th></tr>' . $mrows . '</table></div>'
            . ($myRole === 'owner'
                ? '<h3>Add member (must already be registered)</h3><form method="post" action="?action=member_add" class="form inline-form">'
                  . csrf_field() . '<label>Email <input type="email" name="email" required></label>'
                  . '<label>Role <select name="role"><option>editor</option><option>approver</option><option>viewer</option></select></label>'
                  . '<button class="btn" type="submit">Add member</button></form>'
                  . '<p class="muted">Email invites are not connected — the person registers first, then you add them here.</p>' : '');
    }
    layout('Workspaces', '<h1>Workspaces / brands</h1>'
        . '<div class="tablewrap"><table><tr><th>Name</th><th>Your role</th><th>Timezone</th><th>Plan</th><th></th></tr>'
        . ($rows ?: '<tr><td colspan="5" class="muted">No workspaces yet.</td></tr>') . '</table></div>'
        . '<h2>Create workspace</h2><form method="post" action="?action=workspace_create" class="form">' . csrf_field()
        . '<label>Brand / workspace name <input name="name" required></label>'
        . '<label>Brand color <input type="color" name="brand_color" value="#6c3df4"></label>'
        . '<label>Timezone <select name="timezone">' . tz_options($user['timezone']) . '</select></label>'
        . '<button class="btn" type="submit">Create workspace</button></form>' . $membersHtml);
    exit;
}
if ($page === 'accounts') {
    need_ws($ws);
    $st = $pdo->prepare('SELECT * FROM social_accounts WHERE workspace_id=? ORDER BY platform,handle');
    $st->execute([$ws['id']]);
    $rows = '';
    foreach ($st->fetchAll() as $a) {
        $del = $myRole === 'owner'
            ? '<form method="post" action="?action=account_delete" class="inline" onsubmit="return confirm(\'Delete this account record?\')">'
              . csrf_field() . '<input type="hidden" name="id" value="' . (int)$a['id'] . '">'
              . '<button class="linkbtn danger" type="submit">Delete</button></form>' : '';
        $best = implode(', ', array_map(fn($b) => $b[0] . ' ' . $b[1], best_time_suggestions($a['platform'])));
        $rows .= '<tr><td>' . e(platform_label($a['platform'])) . '</td><td>@' . e($a['handle']) . '</td><td>'
            . e($a['display_name']) . '</td><td>' . status_badge($a['connection_status']) . '</td><td class="muted">'
            . e($best) . ' <span class="badge b-muted">heuristic</span></td><td>' . $del . '</td></tr>';
    }
    $platformOpts = '';
    foreach (platforms() as $code => $r)
        $platformOpts .= '<option value="' . e($code) . '">' . e($r['label']) . ' (limit ' . number_format($r['char_limit']) . ' chars)</option>';
    layout('Social accounts', '<h1>Social accounts</h1>' . $wsSwitcher
        . '<div class="alert a-warn"><strong>Not connected:</strong> these are account <em>records</em> for planning. '
        . 'Real connection needs official OAuth apps per platform (Meta/X/LinkedIn/…) which are not integrated in this build. '
        . 'Scheduled posts for unconnected accounts are marked blocked, never published.</div>'
        . '<div class="tablewrap"><table><tr><th>Platform</th><th>Handle</th><th>Display name</th><th>Connection</th><th>Best-time suggestion</th><th></th></tr>'
        . ($rows ?: '<tr><td colspan="6" class="muted">No account records yet.</td></tr>') . '</table></div>'
        . '<p class="muted">Best-time suggestions are a generic heuristic, not derived from your analytics.</p>'
        . (can_edit($myRole)
            ? '<h2>Add account record</h2><form method="post" action="?action=account_create" class="form">' . csrf_field()
              . '<label>Platform <select name="platform">' . $platformOpts . '</select></label>'
              . '<label>Handle (without @) <input name="handle" required pattern="[A-Za-z0-9._-]{1,100}"></label>'
              . '<label>Display name <input name="display_name"></label>'
              . '<label>Notes <input name="notes"></label>'
              . '<button class="btn" type="submit">Save account record</button></form>'
            : '<p class="muted">Your role cannot add accounts.</p>'));
    exit;
}
if ($page === 'posts') {
    need_ws($ws);
    $status = $_GET['status'] ?? '';
    $q = trim($_GET['q'] ?? '');
    $sql = 'SELECT p.*, u.name AS author FROM posts p JOIN users u ON u.id=p.author_id WHERE p.workspace_id=?';
    $params = [(int)$ws['id']];
    if (in_array($status, post_statuses(), true)) { $sql .= ' AND p.status=?'; $params[] = $status; }
    if ($q !== '') { $sql .= ' AND (p.caption LIKE ? OR p.campaign LIKE ?)'; $params[] = "%$q%"; $params[] = "%$q%"; }
    $sql .= ' ORDER BY p.updated_at DESC LIMIT 100';
    $st = $pdo->prepare($sql); $st->execute($params);
    $rows = '';
    foreach ($st->fetchAll() as $p) {
        $targets = implode(', ', array_map(fn($t) => platform_label($t['platform']) . ' @' . $t['handle'],
            post_targets($pdo, (int)$p['id'])));
        $rows .= '<tr><td><a href="?page=post_view&id=' . (int)$p['id'] . '">#' . (int)$p['id'] . '</a></td><td>'
            . e(mb_strimwidth($p['caption'], 0, 90, '…')) . '<br><span class="muted">' . e($targets ?: 'no targets')
            . ($p['campaign'] ? ' · ' . e($p['campaign']) : '') . '</span></td><td>' . status_badge($p['status'])
            . '</td><td>' . e(display_time($p['scheduled_at_utc'], $p['schedule_tz']))
            . ($p['recurrence'] !== 'none' ? '<br><span class="muted">repeats ' . e($p['recurrence']) . ' ×' . (int)$p['recurrence_count'] . '</span>' : '')
            . '</td><td>' . e($p['author']) . '</td></tr>';
    }
    $filterOpts = '<option value="">All statuses</option>';
    foreach (post_statuses() as $s)
        $filterOpts .= '<option value="' . e($s) . '"' . ($s === $status ? ' selected' : '') . '>' . e(str_replace('_',' ',$s)) . '</option>';
    $st = $pdo->prepare('SELECT * FROM hashtag_sets WHERE workspace_id=? ORDER BY name');
    $st->execute([$ws['id']]);
    $tagRows = '';
    foreach ($st->fetchAll() as $h)
        $tagRows .= '<tr><td>' . e($h['name']) . '</td><td>' . e($h['tags']) . '</td><td>'
            . (can_edit($myRole) ? '<form method="post" action="?action=hashtag_delete" class="inline">' . csrf_field()
                . '<input type="hidden" name="id" value="' . (int)$h['id'] . '"><button class="linkbtn danger" type="submit">Delete</button></form>' : '')
            . '</td></tr>';
    layout('Posts', '<h1>Posts</h1>' . $wsSwitcher
        . '<p><a class="btn" href="?page=post_edit">+ Compose post</a> <a class="btn btn-ghost" href="?page=import">CSV bulk import</a></p>'
        . '<form method="get" class="inline-form"><input type="hidden" name="page" value="posts">'
        . '<label>Status <select name="status">' . $filterOpts . '</select></label>'
        . '<label>Search <input name="q" value="' . e($q) . '"></label><button class="btn btn-ghost" type="submit">Filter</button></form>'
        . '<div class="tablewrap"><table><tr><th>#</th><th>Caption / targets</th><th>Status</th><th>Scheduled</th><th>Author</th></tr>'
        . ($rows ?: '<tr><td colspan="5" class="muted">No posts match.</td></tr>') . '</table></div>'
        . '<h2>Hashtag sets</h2><div class="tablewrap"><table><tr><th>Name</th><th>Tags</th><th></th></tr>'
        . ($tagRows ?: '<tr><td colspan="3" class="muted">No hashtag sets yet.</td></tr>') . '</table></div>'
        . (can_edit($myRole) ? '<form method="post" action="?action=hashtag_create" class="form inline-form">' . csrf_field()
            . '<label>Set name <input name="name" required></label><label>Tags <input name="tags" required placeholder="#launch #tips"></label>'
            . '<button class="btn" type="submit">Save hashtag set</button></form>' : ''));
    exit;
}
if ($page === 'post_edit') {
    need_ws($ws);
    if (!can_edit($myRole)) { layout('Composer', '<h1>Composer</h1><p class="muted">Editor or owner role required.</p>'); exit; }
    $postId = (int)($_GET['id'] ?? 0);
    $post = $postId ? get_post($pdo, $postId, (int)$user['id']) : null;
    if ($postId && !$post) { layout('Not found', '<h1>Post not found</h1>'); exit; }
    $selected = $post ? array_map(fn($t) => (int)$t['id'], post_targets($pdo, $postId)) : [];
    $mediaText = $post ? implode("\n", array_map(fn($m) => $m['url'], post_media($pdo, $postId))) : '';
    $st = $pdo->prepare('SELECT * FROM social_accounts WHERE workspace_id=? ORDER BY platform,handle');
    $st->execute([$ws['id']]);
    $checks = '';
    foreach ($st->fetchAll() as $a) {
        $limit = platforms()[$a['platform']]['char_limit'];
        $checks .= '<label class="check"><input type="checkbox" name="targets[]" value="' . (int)$a['id'] . '"'
            . ' data-platform="' . e($a['platform']) . '" data-limit="' . $limit . '"'
            . (in_array((int)$a['id'], $selected, true) ? ' checked' : '') . '> '
            . e(platform_label($a['platform'])) . ' @' . e($a['handle'])
            . ' <span class="muted">(' . number_format($limit) . ' chars)</span> ' . status_badge($a['connection_status']) . '</label>';
    }
    if ($checks === '') $checks = '<p class="muted">No account records yet — <a href="?page=accounts">add one first</a>.</p>';
    $st = $pdo->prepare('SELECT * FROM hashtag_sets WHERE workspace_id=? ORDER BY name');
    $st->execute([$ws['id']]);
    $tagBtns = '';
    foreach ($st->fetchAll() as $h)
        $tagBtns .= '<button type="button" class="btn btn-ghost btn-sm hashtag-apply" data-tags="' . e($h['tags']) . '">'
            . e($h['name']) . '</button> ';
    $tz = $post['schedule_tz'] ?? $ws['timezone'];
    $recOpts = '';
    foreach (recurrence_options() as $r)
        $recOpts .= '<option value="' . e($r) . '"' . (($post['recurrence'] ?? 'none') === $r ? ' selected' : '') . '>' . e($r) . '</option>';
    $limitsJson = e(json_encode(array_map(fn($r) => $r['char_limit'], platforms())));
    layout($post ? 'Edit post' : 'Compose post',
        '<h1>' . ($post ? 'Edit post #' . $postId : 'Compose post') . '</h1>' . $wsSwitcher
        . '<form method="post" action="?action=post_save" class="form" id="composer" data-limits="' . $limitsJson . '">'
        . csrf_field() . '<input type="hidden" name="id" value="' . $postId . '">'
        . '<label>Campaign (optional) <input name="campaign" value="' . e($post['campaign'] ?? '') . '"></label>'
        . '<label>Caption <textarea name="caption" id="caption" rows="6" required>' . e($post['caption'] ?? '') . '</textarea></label>'
        . '<div id="char-counters" class="muted" aria-live="polite"></div>'
        . ($tagBtns ? '<div>Apply hashtag set: ' . $tagBtns . '</div>' : '')
        . '<fieldset><legend>Target accounts</legend>' . $checks . '</fieldset>'
        . '<label>Link URL (optional) <input type="url" name="link_url" value="' . e($post['link_url'] ?? '') . '" placeholder="https://…"></label>'
        . '<label>Media URLs (one per line — image/video links; binary upload not in this build)'
        . '<textarea name="media_urls" rows="3" placeholder="https://example.com/photo.jpg">' . e($mediaText) . '</textarea></label>'
        . '<label>Media alt text <input name="media_alt"></label>'
        . '<label>Schedule date & time (wall-clock in chosen timezone)'
        . '<input type="datetime-local" name="scheduled_local" value="' . e(utc_to_local_input($post['scheduled_at_utc'] ?? null, $tz)) . '"></label>'
        . '<label>Timezone <select name="schedule_tz">' . tz_options($tz) . '</select></label>'
        . '<label>Recurrence <select name="recurrence">' . $recOpts . '</select></label>'
        . '<label>Occurrences (1–52, for recurring) <input type="number" name="recurrence_count" min="1" max="52" value="'
        . (int)($post['recurrence_count'] ?? 1) . '"></label>'
        . '<p class="muted">Saved as a draft. Then: submit for approval → approver approves → schedule. '
        . 'Times are stored in UTC. Best-time hints on the Accounts page are heuristic only.</p>'
        . '<button class="btn" type="submit">Save draft</button></form>');
    exit;
}
if ($page === 'post_view') {
    need_ws($ws);
    $postId = (int)($_GET['id'] ?? 0);
    $post = get_post($pdo, $postId, (int)$user['id']);
    if (!$post) { layout('Not found', '<h1>Post not found</h1><p class="muted">It may belong to another workspace.</p>'); exit; }
    $targets = post_targets($pdo, $postId);
    $targetHtml = '';
    foreach ($targets as $t)
        $targetHtml .= '<li>' . e(platform_label($t['platform'])) . ' @' . e($t['handle']) . ' ' . status_badge($t['connection_status']) . '</li>';
    $mediaHtml = '';
    foreach (post_media($pdo, $postId) as $m)
        $mediaHtml .= '<li>' . e($m['media_type']) . ': <a href="' . e($m['url']) . '" rel="noopener noreferrer" target="_blank">'
            . e($m['url']) . '</a>' . ($m['alt_text'] ? ' — ' . e($m['alt_text']) : '') . '</li>';
    $errors = validate_post($pdo, $post);
    $validHtml = $errors
        ? '<div class="alert a-err"><strong>Platform validation:</strong><ul><li>' . implode('</li><li>', array_map('e', $errors)) . '</li></ul></div>'
        : '<div class="alert a-ok">Passes platform validation for all targets.</div>';
    $st = $pdo->prepare('SELECT a.*, u.name FROM approvals a JOIN users u ON u.id=a.actor_id WHERE a.post_id=? ORDER BY a.id');
    $st->execute([$postId]);
    $history = '';
    foreach ($st->fetchAll() as $h)
        $history .= '<tr><td>' . e(display_time($h['created_at'], $user['timezone'])) . '</td><td>' . e($h['name'])
            . '</td><td>' . e(str_replace('_',' ',$h['action'])) . '</td><td>' . e($h['note']) . '</td></tr>';
    $st = $pdo->prepare('SELECT j.*, a.platform, a.handle FROM publication_jobs j JOIN social_accounts a
        ON a.id=j.social_account_id WHERE j.post_id=? ORDER BY j.scheduled_at_utc');
    $st->execute([$postId]);
    $jobs = '';
    foreach ($st->fetchAll() as $j)
        $jobs .= '<tr><td>' . e(platform_label($j['platform'])) . ' @' . e($j['handle']) . '</td><td>'
            . e(display_time($j['scheduled_at_utc'], $post['schedule_tz'])) . '</td><td>' . status_badge($j['status'])
            . '</td><td class="muted">' . e($j['last_error']) . '</td></tr>';
    // Transition buttons per state + role
    $buttons = '';
    $mkBtn = function (string $to, string $label, string $cls = 'btn') use ($postId) {
        return '<form method="post" action="?action=post_transition" class="inline">' . csrf_field()
            . '<input type="hidden" name="id" value="' . $postId . '"><input type="hidden" name="to" value="' . e($to) . '">'
            . '<input name="note" placeholder="Note (optional)" class="note-input">'
            . '<button class="' . $cls . '" type="submit">' . e($label) . '</button></form> ';
    };
    $s = $post['status'];
    if (in_array($s, ['draft','rejected'], true) && can_edit($myRole)) $buttons .= $mkBtn('pending', 'Submit for approval');
    if ($s === 'pending' && can_approve($myRole)) {
        $buttons .= $mkBtn('approved', 'Approve');
        $buttons .= $mkBtn('rejected', 'Reject', 'btn btn-ghost');
    }
    if ($s === 'pending' && !can_approve($myRole))
        $buttons .= '<p class="muted">Waiting for an approver/owner. Your role (' . e($myRole) . ') cannot approve.</p>';
    if ($s === 'approved' && can_edit($myRole)) $buttons .= $mkBtn('scheduled', 'Schedule (queue jobs)');
    if ($s === 'scheduled' && can_edit($myRole)) $buttons .= $mkBtn('approved', 'Unschedule', 'btn btn-ghost');
    if ($s === 'blocked_not_connected' && can_edit($myRole)) {
        $buttons .= $mkBtn('draft', 'Back to draft', 'btn btn-ghost');
        $buttons .= '<p class="muted">Blocked because target accounts are not connected via OAuth. '
            . 'Connect accounts (Integrations) in a future build, then re-approve and re-schedule. Manual posting is the fallback.</p>';
    }
    if (!in_array($s, ['published','cancelled'], true) && can_edit($myRole))
        $buttons .= $mkBtn('cancelled', 'Cancel post', 'btn btn-ghost');
    if ($s === 'cancelled' && can_edit($myRole)) $buttons .= $mkBtn('draft', 'Reopen as draft', 'btn btn-ghost');
    $editLink = can_edit($myRole) && !in_array($s, ['scheduled','published'], true)
        ? '<a class="btn btn-ghost" href="?page=post_edit&id=' . $postId . '">Edit</a> ' : '';
    $deleteBtn = $myRole === 'owner'
        ? '<form method="post" action="?action=post_delete" class="inline" onsubmit="return confirm(\'Delete this post permanently?\')">'
          . csrf_field() . '<input type="hidden" name="id" value="' . $postId . '">'
          . '<button class="btn btn-ghost danger" type="submit">Delete</button></form>' : '';
    layout('Post #' . $postId, '<h1>Post #' . $postId . ' ' . status_badge($s) . '</h1>' . $wsSwitcher
        . '<div class="card"><p>' . nl2br(e($post['caption'])) . '</p>'
        . ($post['link_url'] ? '<p>Link: <a href="' . e($post['link_url']) . '" rel="noopener noreferrer" target="_blank">' . e($post['link_url']) . '</a></p>' : '')
        . '<p class="muted">Campaign: ' . e($post['campaign'] ?: '—') . ' · Scheduled: '
        . e(display_time($post['scheduled_at_utc'], $post['schedule_tz']))
        . ($post['scheduled_at_utc'] ? ' · UTC: ' . e($post['scheduled_at_utc']) : '')
        . ' · Recurrence: ' . e($post['recurrence']) . ' ×' . (int)$post['recurrence_count'] . '</p></div>'
        . $validHtml
        . '<h2>Targets</h2><ul>' . ($targetHtml ?: '<li class="muted">None selected</li>') . '</ul>'
        . '<h2>Media</h2><ul>' . ($mediaHtml ?: '<li class="muted">No media records</li>') . '</ul>'
        . '<h2>Actions</h2><p>' . $editLink . $buttons . $deleteBtn . '</p>'
        . '<h2>Publication jobs</h2><div class="tablewrap"><table><tr><th>Account</th><th>When</th><th>Status</th><th>Detail</th></tr>'
        . ($jobs ?: '<tr><td colspan="4" class="muted">No jobs yet — schedule the approved post to queue jobs.</td></tr>') . '</table></div>'
        . '<h2>Approval history</h2><div class="tablewrap"><table><tr><th>When</th><th>Who</th><th>Action</th><th>Note</th></tr>'
        . ($history ?: '<tr><td colspan="4" class="muted">No history yet.</td></tr>') . '</table></div>');
    exit;
}
if ($page === 'calendar') {
    need_ws($ws);
    $view = ($_GET['view'] ?? 'month') === 'week' ? 'week' : 'month';
    $anchor = $_GET['date'] ?? now_utc()->setTimezone(new DateTimeZone($ws['timezone']))->format('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchor)) $anchor = date('Y-m-d');
    $tz = new DateTimeZone($ws['timezone']);
    $anchorDt = new DateTimeImmutable($anchor, $tz);
    if ($view === 'month') {
        $start = $anchorDt->modify('first day of this month');
        $gridStart = $start->modify('-' . ((int)$start->format('N') - 1) . ' days');
        $days = 42;
        $prev = $start->modify('-1 month')->format('Y-m-d');
        $next = $start->modify('+1 month')->format('Y-m-d');
        $title = $start->format('F Y');
    } else {
        $gridStart = $anchorDt->modify('-' . ((int)$anchorDt->format('N') - 1) . ' days');
        $days = 7;
        $prev = $gridStart->modify('-7 days')->format('Y-m-d');
        $next = $gridStart->modify('+7 days')->format('Y-m-d');
        $title = 'Week of ' . $gridStart->format('d M Y');
    }
    $gridEnd = $gridStart->modify('+' . $days . ' days');
    $st = $pdo->prepare("SELECT p.id,p.caption,p.status,p.scheduled_at_utc FROM posts p
        WHERE p.workspace_id=? AND p.scheduled_at_utc IS NOT NULL
        AND p.scheduled_at_utc>=? AND p.scheduled_at_utc<? AND p.status<>'cancelled'
        ORDER BY p.scheduled_at_utc");
    $st->execute([$ws['id'], fmt_utc($gridStart), fmt_utc($gridEnd)]);
    $byDay = [];
    foreach ($st->fetchAll() as $p) {
        $day = parse_utc($p['scheduled_at_utc'])->setTimezone($tz)->format('Y-m-d');
        $byDay[$day][] = $p;
    }
    $cells = '';
    for ($i = 0; $i < $days; $i++) {
        $d = $gridStart->modify("+$i days");
        $key = $d->format('Y-m-d');
        $items = '';
        foreach ($byDay[$key] ?? [] as $p) {
            $time = parse_utc($p['scheduled_at_utc'])->setTimezone($tz)->format('h:i A');
            $items .= '<a class="cal-item" href="?page=post_view&id=' . (int)$p['id'] . '">'
                . e($time) . ' ' . e(mb_strimwidth($p['caption'], 0, 40, '…'))
                . ' <span class="muted">(' . e(str_replace('_',' ',$p['status'])) . ')</span></a>';
        }
        $cells .= '<div class="cal-cell' . ($key === date('Y-m-d') ? ' today' : '') . '"><strong>'
            . $d->format('d M') . '</strong>' . $items . '</div>';
    }
    layout('Calendar', '<h1>Campaign calendar — ' . e($title) . '</h1>' . $wsSwitcher
        . '<p class="muted">Times shown in workspace timezone ' . e($ws['timezone']) . ' (stored UTC). '
        . 'From real scheduled post data.</p>'
        . '<p><a class="btn btn-ghost btn-sm" href="?page=calendar&view=' . $view . '&date=' . $prev . '">← Prev</a> '
        . '<a class="btn btn-ghost btn-sm" href="?page=calendar&view=month&date=' . e($anchor) . '">Month</a> '
        . '<a class="btn btn-ghost btn-sm" href="?page=calendar&view=week&date=' . e($anchor) . '">Week</a> '
        . '<a class="btn btn-ghost btn-sm" href="?page=calendar&view=' . $view . '&date=' . $next . '">Next →</a> '
        . '<a class="btn btn-sm" href="?page=post_edit">+ Compose</a></p>'
        . '<div class="cal-grid">' . $cells . '</div>');
    exit;
}
if ($page === 'queue') {
    need_ws($ws);
    $st = $pdo->prepare('SELECT j.*, a.platform, a.handle, a.connection_status, p.caption
        FROM publication_jobs j JOIN social_accounts a ON a.id=j.social_account_id
        JOIN posts p ON p.id=j.post_id WHERE p.workspace_id=?
        ORDER BY j.scheduled_at_utc DESC LIMIT 100');
    $st->execute([$ws['id']]);
    $rows = '';
    foreach ($st->fetchAll() as $j)
        $rows .= '<tr><td><a href="?page=post_view&id=' . (int)$j['post_id'] . '">#' . (int)$j['post_id'] . '</a> '
            . e(mb_strimwidth($j['caption'], 0, 50, '…')) . '</td><td>' . e(platform_label($j['platform']))
            . ' @' . e($j['handle']) . '</td><td>' . e(display_time($j['scheduled_at_utc'], $ws['timezone']))
            . '<br><span class="muted">UTC ' . e($j['scheduled_at_utc']) . '</span></td><td>' . status_badge($j['status'])
            . '</td><td class="muted">' . e($j['last_error']) . '</td></tr>';
    $runBtn = ($myRole === 'owner' || $user['role'] === 'admin')
        ? '<form method="post" action="?action=run_publisher">' . csrf_field()
          . '<button class="btn" type="submit">Run publisher now (due jobs)</button></form>'
          . '<p class="muted">In production, run <code>php scripts/cron.php</code> every minute via cron instead. '
          . 'Due jobs for unconnected accounts become blocked_not_connected.</p>' : '';
    layout('Queue', '<h1>Publication queue</h1>' . $wsSwitcher . $runBtn
        . '<div class="tablewrap"><table><tr><th>Post</th><th>Account</th><th>Scheduled</th><th>Status</th><th>Detail</th></tr>'
        . ($rows ?: '<tr><td colspan="5" class="muted">Queue is empty. Approve and schedule a post to queue jobs.</td></tr>')
        . '</table></div>');
    exit;
}
if ($page === 'import') {
    need_ws($ws);
    $sample = "caption,handle,platform,scheduled_local,timezone,link_url,media_url,hashtags\n"
        . "\"Sample launch post (Sample)\",samplebrand.co,instagram,2030-01-15 11:00,Asia/Kolkata,,https://example.com/sample/launch.jpg,#launch #tips\n";
    layout('CSV bulk import', '<h1>CSV bulk import of posts</h1>' . $wsSwitcher
        . '<p>Columns: <code>caption,handle,platform,scheduled_local,timezone,link_url,media_url,hashtags</code> '
        . '(only caption is required; handle must match an account record in this workspace). '
        . 'Imported posts land as <strong>drafts</strong> — approval is never bypassed. '
        . 'Rows failing platform validation are skipped and reported.</p>'
        . '<form method="post" action="?action=import_posts" enctype="multipart/form-data" class="form">' . csrf_field()
        . '<label>Upload CSV (max 512 KB) <input type="file" name="csv_file" accept=".csv,text/csv"></label>'
        . '<label>…or paste CSV <textarea name="csv_text" rows="8">' . e($sample) . '</textarea></label>'
        . '<button class="btn" type="submit">Import as drafts</button></form>');
    exit;
}
if ($page === 'analytics') {
    need_ws($ws);
    $st = $pdo->prepare('SELECT metric_date, SUM(impressions) imp, SUM(likes) likes, SUM(comments) comments,
        SUM(shares) shares, SUM(clicks) clicks FROM metrics WHERE workspace_id=?
        GROUP BY metric_date ORDER BY metric_date DESC LIMIT 30');
    $st->execute([$ws['id']]);
    $daily = array_reverse($st->fetchAll());
    $tot = ['imp'=>0,'likes'=>0,'comments'=>0,'shares'=>0,'clicks'=>0];
    foreach ($daily as $d) foreach ($tot as $k => $_) $tot[$k] += (int)$d[$k];
    // Inline SVG bar chart of impressions per day (real data only).
    $chart = '<p class="muted">No analytics records yet. Add one below or import a CSV — charts draw from your real records.</p>';
    if ($daily) {
        $max = max(1, max(array_map(fn($d) => (int)$d['imp'], $daily)));
        $bw = 28; $w = max(320, count($daily) * ($bw + 6) + 10); $h = 180;
        $bars = '';
        foreach ($daily as $i => $d) {
            $bh = (int)round((int)$d['imp'] / $max * ($h - 40));
            $x = 5 + $i * ($bw + 6); $y = $h - 25 - $bh;
            $bars .= '<rect x="' . $x . '" y="' . $y . '" width="' . $bw . '" height="' . $bh . '" rx="3" fill="#6c3df4">'
                . '<title>' . e($d['metric_date']) . ': ' . number_format((int)$d['imp']) . ' impressions</title></rect>'
                . '<text x="' . ($x + $bw / 2) . '" y="' . ($h - 8) . '" font-size="8" text-anchor="middle" fill="currentColor">'
                . e(substr($d['metric_date'], 5)) . '</text>';
        }
        $chart = '<div class="tablewrap"><svg width="' . $w . '" height="' . $h . '" role="img" '
            . 'aria-label="Bar chart of impressions per day">' . $bars . '</svg></div>'
            . '<p class="muted">Impressions per day (last ' . count($daily) . ' recorded days). '
            . ($demo ? 'Demo figures are fictional sample data.' : '') . '</p>';
    }
    $st = $pdo->prepare('SELECT platform, SUM(impressions) imp, SUM(likes) likes, SUM(comments) comments,
        SUM(shares) shares, SUM(clicks) clicks, MAX(followers) followers, COUNT(*) records
        FROM metrics WHERE workspace_id=? GROUP BY platform ORDER BY imp DESC');
    $st->execute([$ws['id']]);
    $rows = '';
    foreach ($st->fetchAll() as $r)
        $rows .= '<tr><td>' . e(platform_label($r['platform'])) . '</td><td>' . number_format((int)$r['imp'])
            . '</td><td>' . number_format((int)$r['likes']) . '</td><td>' . number_format((int)$r['comments'])
            . '</td><td>' . number_format((int)$r['shares']) . '</td><td>' . number_format((int)$r['clicks'])
            . '</td><td>' . number_format((int)$r['followers']) . '</td><td>'
            . engagement_rate((int)$r['likes'], (int)$r['comments'], (int)$r['shares'], (int)$r['imp']) . '%</td><td>'
            . (int)$r['records'] . '</td></tr>';
    $platformOpts = '';
    foreach (platforms() as $code => $r) $platformOpts .= '<option value="' . e($code) . '">' . e($r['label']) . '</option>';
    $num = fn($k, $label) => '<label>' . $label . ' <input type="number" name="' . $k . '" min="0" value="0"></label>';
    layout('Analytics', '<h1>Analytics</h1>' . $wsSwitcher
        . '<p class="muted">Records are entered manually or CSV-imported by you (platform analytics APIs are not connected). '
        . 'Totals below are computed from those records — nothing is invented.</p>'
        . '<section class="grid">'
        . '<div class="card stat"><span>' . number_format($tot['imp']) . '</span><p>Impressions</p></div>'
        . '<div class="card stat"><span>' . number_format($tot['likes']) . '</span><p>Likes</p></div>'
        . '<div class="card stat"><span>' . number_format($tot['comments']) . '</span><p>Comments</p></div>'
        . '<div class="card stat"><span>' . number_format($tot['shares']) . '</span><p>Shares</p></div>'
        . '<div class="card stat"><span>' . number_format($tot['clicks']) . '</span><p>Clicks</p></div>'
        . '<div class="card stat"><span>' . engagement_rate($tot['likes'],$tot['comments'],$tot['shares'],$tot['imp']) . '%</span><p>Engagement rate</p></div>'
        . '</section>' . $chart
        . '<h2>By platform</h2><div class="tablewrap"><table><tr><th>Platform</th><th>Impressions</th><th>Likes</th>'
        . '<th>Comments</th><th>Shares</th><th>Clicks</th><th>Followers (latest max)</th><th>Engagement</th><th>Records</th></tr>'
        . ($rows ?: '<tr><td colspan="9" class="muted">No records yet.</td></tr>') . '</table></div>'
        . (can_edit($myRole)
            ? '<h2>Add analytics record (manual)</h2><form method="post" action="?action=metrics_add" class="form inline-form">'
              . csrf_field() . '<label>Platform <select name="platform">' . $platformOpts . '</select></label>'
              . '<label>Date <input type="date" name="metric_date" required value="' . date('Y-m-d') . '"></label>'
              . $num('impressions','Impressions') . $num('likes','Likes') . $num('comments','Comments')
              . $num('shares','Shares') . $num('clicks','Clicks') . $num('followers','Followers')
              . '<button class="btn" type="submit">Save record</button></form>'
              . '<h2>Import analytics CSV</h2><p class="muted">Header: <code>date,platform,impressions,likes,comments,shares,clicks,followers</code></p>'
              . '<form method="post" action="?action=metrics_import" enctype="multipart/form-data" class="form">' . csrf_field()
              . '<label>Upload CSV <input type="file" name="csv_file" accept=".csv,text/csv"></label>'
              . '<label>…or paste CSV <textarea name="csv_text" rows="5" placeholder="date,platform,impressions,likes,comments,shares,clicks,followers"></textarea></label>'
              . '<button class="btn" type="submit">Import metrics</button></form>'
            : '<p class="muted">Your role is read-only for analytics.</p>'));
    exit;
}
if ($page === 'integrations') {
    $rows = '';
    foreach (platforms() as $code => $r)
        $rows .= '<tr><td>' . e($r['label']) . '</td><td>' . status_badge('not_connected') . '</td>'
            . '<td class="muted">Requires an approved official developer app + OAuth scopes for publishing. '
            . 'No credentials are configured in this build, so no connect button is offered (it would be fake).</td></tr>';
    layout('Integrations', '<h1>Integrations</h1>'
        . '<div class="alert a-warn">All external services are <strong>not connected</strong> in this build: '
        . 'social OAuth/publishing APIs, payments, and email. The app never simulates a successful publish, payment or email.</div>'
        . '<div class="tablewrap"><table><tr><th>Platform</th><th>Status</th><th>What connecting requires</th></tr>' . $rows . '</table></div>'
        . '<h2>Other services</h2><div class="tablewrap"><table><tr><th>Service</th><th>Status</th><th>Notes</th></tr>'
        . '<tr><td>Payments / checkout</td><td>' . status_badge('not_connected') . '</td><td class="muted">Sample pricing only; owner must add a payment gateway with verified webhooks.</td></tr>'
        . '<tr><td>Email (invites, resets)</td><td>' . status_badge('not_connected') . '</td><td class="muted">In-app notifications work; email delivery needs SMTP/provider setup.</td></tr>'
        . '<tr><td>Cron publisher</td><td><span class="badge b-info">manual / CLI</span></td><td class="muted">Run <code>php scripts/cron.php</code> every minute, or “Run publisher now” on the Queue page (owner).</td></tr>'
        . '</table></div>');
    exit;
}
if ($page === 'billing') {
    need_ws($ws);
    $rows = '';
    foreach ($pdo->query('SELECT * FROM plans ORDER BY price_monthly')->fetchAll() as $p)
        $rows .= '<div class="card"><h3>' . e($p['name']) . ($ws['plan'] === $p['code'] ? ' <span class="badge b-info">current workspace plan</span>' : '') . '</h3>'
            . '<p class="price">' . e($p['currency']) . ' ' . number_format((float)$p['price_monthly'], 0) . '<span>/month (sample)</span></p>'
            . '<ul><li>' . (int)$p['max_accounts'] . ' accounts</li><li>' . (int)$p['max_seats'] . ' seats</li>'
            . '<li>' . (int)$p['max_scheduled'] . ' scheduled/month</li></ul></div>';
    layout('Plans', '<h1>Plans & billing</h1>' . $wsSwitcher
        . '<div class="alert a-warn">Sample pricing — payments are <strong>not connected</strong>. '
        . 'No upgrade/checkout is offered because it would be fake. Plan limits are shown for planning; '
        . 'enforcement hooks belong with a real billing integration.</div>'
        . '<section class="grid">' . $rows . '</section>');
    exit;
}
if ($page === 'notifications') {
    $st = $pdo->prepare('SELECT * FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 50');
    $st->execute([$user['id']]);
    $rows = '';
    foreach ($st->fetchAll() as $n)
        $rows .= '<tr><td>' . e(display_time($n['created_at'], $user['timezone'])) . '</td><td>'
            . ($n['is_read'] ? '' : '<strong>') . e($n['message']) . ($n['is_read'] ? '' : '</strong>') . '</td></tr>';
    layout('Alerts', '<h1>Alerts</h1>'
        . '<form method="post" action="?action=notifications_read">' . csrf_field()
        . '<button class="btn btn-ghost btn-sm" type="submit">Mark all read</button></form>'
        . '<div class="tablewrap"><table><tr><th>When</th><th>Message</th></tr>'
        . ($rows ?: '<tr><td colspan="2" class="muted">No alerts yet.</td></tr>') . '</table></div>');
    exit;
}
if ($page === 'profile') {
    layout('Profile', '<h1>Profile & security</h1>'
        . '<p class="muted">' . e($user['email']) . ' · role: ' . e($user['role']) . '</p>'
        . '<form method="post" action="?action=profile_save" class="form">' . csrf_field()
        . '<label>Name <input name="name" value="' . e($user['name']) . '" required></label>'
        . '<label>Timezone <select name="timezone">' . tz_options($user['timezone']) . '</select></label>'
        . '<button class="btn" type="submit">Save profile</button></form>'
        . '<h2>Change password</h2><form method="post" action="?action=password_change" class="form">' . csrf_field()
        . '<label>Current password <input type="password" name="current" required></label>'
        . '<label>New password (10+ characters) <input type="password" name="new" required minlength="10"></label>'
        . '<button class="btn" type="submit">Change password</button></form>');
    exit;
}
if ($page === 'admin') {
    if ($user['role'] !== 'admin') { layout('Admin', '<h1>Admin</h1><p class="muted">Admin role required.</p>'); exit; }
    $users = '';
    foreach ($pdo->query('SELECT * FROM users ORDER BY id')->fetchAll() as $u)
        $users .= '<tr><td>' . (int)$u['id'] . '</td><td>' . e($u['name']) . '</td><td>' . e($u['email'])
            . '</td><td>' . e($u['role']) . '</td><td>' . ($u['is_active'] ? 'active' : 'disabled') . '</td><td>'
            . '<form method="post" action="?action=admin_user_toggle" class="inline">' . csrf_field()
            . '<input type="hidden" name="user_id" value="' . (int)$u['id'] . '">'
            . '<button class="linkbtn" type="submit">' . ($u['is_active'] ? 'Disable' : 'Enable') . '</button></form></td></tr>';
    $auditRows = '';
    foreach ($pdo->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 30')->fetchAll() as $a)
        $auditRows .= '<tr><td>' . e($a['created_at']) . ' UTC</td><td>' . e($a['actor']) . '</td><td>'
            . e($a['action']) . '</td><td class="muted">' . e($a['detail']) . '</td></tr>';
    $events = '';
    foreach ($pdo->query('SELECT * FROM platform_events ORDER BY id DESC LIMIT 30')->fetchAll() as $ev)
        $events .= '<tr><td>' . e($ev['created_at']) . ' UTC</td><td>' . e($ev['event']) . '</td><td class="muted">'
            . e($ev['detail']) . '</td></tr>';
    $counts = [];
    foreach (['users','workspaces','social_accounts','posts','publication_jobs','metrics'] as $t)
        $counts[] = $t . ': ' . (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    layout('Admin', '<h1>Admin</h1><p class="muted">' . e(implode(' · ', $counts)) . '</p>'
        . '<h2>Site settings</h2><form method="post" action="?action=settings_save" class="form">' . csrf_field()
        . '<label>App name <input name="app_name" value="' . e($appName) . '"></label>'
        . '<label>Contact email <input type="email" name="contact_email" value="' . e(setting($pdo,'contact_email')) . '"></label>'
        . '<button class="btn" type="submit">Save settings</button></form>'
        . '<h2>Users</h2><div class="tablewrap"><table><tr><th>#</th><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th></th></tr>'
        . $users . '</table></div>'
        . '<h2>Platform events</h2><div class="tablewrap"><table><tr><th>When</th><th>Event</th><th>Detail</th></tr>'
        . ($events ?: '<tr><td colspan="3" class="muted">None yet.</td></tr>') . '</table></div>'
        . '<h2>Audit log</h2><div class="tablewrap"><table><tr><th>When</th><th>Actor</th><th>Action</th><th>Detail</th></tr>'
        . ($auditRows ?: '<tr><td colspan="4" class="muted">None yet.</td></tr>') . '</table></div>');
    exit;
}
http_response_code(404);
layout('Not found', '<h1>404 — page not found</h1><p><a href="?page=dashboard">Go to dashboard</a></p>');
