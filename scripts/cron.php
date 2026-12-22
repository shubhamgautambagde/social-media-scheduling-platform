<?php
declare(strict_types=1);
/* Publisher cron — run every minute in production:
     * * * * * php /path/to/app/scripts/cron.php
   Due queued jobs for accounts that are not genuinely connected via OAuth
   are marked blocked_not_connected. Nothing is ever fake-published.
   Safe to run repeatedly: job transitions are guarded + idempotency keys
   prevent duplicate jobs. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require dirname(__DIR__) . '/app/lib.php';
$pdo = db();
$counts = run_publisher($pdo);
echo '[' . fmt_utc(now_utc()) . ' UTC] publisher: processed=' . $counts['processed']
    . ' blocked_not_connected=' . $counts['blocked_not_connected']
    . ' published=' . $counts['published'] . ' skipped=' . $counts['skipped'] . PHP_EOL;
