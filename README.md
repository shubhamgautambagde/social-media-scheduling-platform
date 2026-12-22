<div align="center">

# 📅 Social Media Scheduling Platform

### Plan a week of posts in one sitting — for every platform.

Compose once, check each platform's limits, run approvals, schedule into a calendar and queue, and track analytics. Self-hosted, no framework, cPanel-friendly — and it will **never ask for your social media password**.

[![PHP](https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL](https://img.shields.io/badge/MySQL-8-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Live Demo](https://img.shields.io/badge/Live%20Demo-Try%20it-ec4899)](https://shubhamgautambagde.github.io/social-media-scheduling-platform/demo/)
[![No Composer](https://img.shields.io/badge/Dependencies-None-0d9488)](#-installation)

### 🚀 [Live Demo](https://shubhamgautambagde.github.io/social-media-scheduling-platform/demo/)

**Try the working browser demo:** compose per platform with live character counters, schedule into a simulated queue, use the calendar, view sample analytics and export CSV/JSON — no signup, no passwords.

</div>

---

## ✨ Features

- **Workspaces & roles** — each brand is a workspace with owner, editor, approver and viewer roles; every record is workspace-scoped (IDOR-safe).
- **Social account records** — platform + handle records with an honest `not_connected` status until official OAuth is integrated.
- **Per-platform composer** — character, hashtag and media limits validated per platform, including X counting every URL as 23 characters; live counters in the browser, re-validated on the server.
- **Approval workflow** — draft → pending → approved/rejected with notes and history; editors cannot approve their own posts.
- **Timezone-aware scheduling** — wall-clock time + timezone stored in UTC (DST-aware), recurring posts (daily/weekly/monthly, up to 52 occurrences), idempotent publication jobs.
- **Calendar & queue** — month/week calendar views and a job queue built from real scheduled data.
- **Hashtag sets** and **CSV bulk import** that creates drafts only — invalid rows are reported and skipped, approval is never bypassed.
- **Analytics records** — manual entry or CSV import of impressions, likes, comments, shares, clicks and followers, with totals, engagement rate and SVG charts computed from your data.
- **Honest publisher** — the cron publisher marks due jobs for unconnected accounts as `blocked_not_connected`. It **never fake-publishes**.
- **Official OAuth only** — real publishing is designed around each platform's official OAuth flow. There are no social-password fields anywhere, by design.

## 🛠 Tech Stack

| Layer | Technology |
|---|---|
| Backend | Core PHP 8.3 (no framework, no Composer) |
| Database | MySQL 8 in production (PDO prepared statements); labeled SQLite demo fallback |
| Frontend | Vanilla CSS + JavaScript |
| Scheduling | UTC storage, timezone conversion, CLI cron publisher |
| Hosting | Any PHP 8.3 + MySQL host, including cPanel shared hosting |

## 💰 Pricing (Sample)

> Sample pricing for demonstration only — **no payment gateway is connected**, so nothing can be purchased or charged in this build.

| Plan | Price | Highlights |
|---|---|---|
| Free | ₹0/month | 3 account records, 2 team seats, 50 scheduled posts/month |
| Starter | ₹999/month | 10 account records, 5 team seats, 300 scheduled posts/month |
| Business | ₹2,499/month | 30 account records, 15 team seats, 1,500 scheduled posts/month |

## 📦 Installation

### Quick demo (no MySQL needed)

```bash
git clone https://github.com/shubhamgautambagde/social-media-scheduling-platform.git
cd social-media-scheduling-platform
php -S localhost:8226 -t public
# open http://localhost:8226
```

Without `config.php` the app runs a clearly bannered **SQLite demo** with fictional sample data. Demo logins (sample data only): `owner@demo.example / demo-owner-123`, `editor@demo.example / demo-editor-123`, `approver@demo.example / demo-approver-123`. Delete `storage/demo.sqlite` to reset it.

### Production (cPanel / shared hosting)

1. Select PHP 8.3+ with `pdo_mysql`, `mbstring`, `openssl` and `json`. Create a MySQL 8 database and a least-privilege user.
2. Upload the project and point the domain document root at `public/` (on cPanel: Domains → Document Root). If you cannot, the root `.htaccess` routes into `public/` and blocks sensitive paths on Apache — the docroot approach is preferred.
3. Visit `/install.php`, enter the database details and your chosen admin password. It imports `database/schema.sql` (never wipes existing data; refuses if users exist), creates the admin, a starter workspace and sample plans, and writes `config.php` in the project root (outside `public/`, chmod 0600). **Delete `public/install.php` afterwards.**
4. Alternatively, copy `config.example.php` to `config.php`, fill it in, and import `database/schema.sql` manually.
5. Add the publisher cron, every minute: `* * * * * php /path/to/app/scripts/cron.php`
6. Serve over HTTPS (session cookies become `Secure` automatically).

## 🧪 Demo vs. Full App — Honest Limits

| Capability | Browser demo | Full app |
|---|---|---|
| Compose, character limits, drafts, edit/duplicate/delete | ✅ Working (localStorage) | ✅ Working (MySQL, workspaces/roles) |
| Scheduling, calendar, queue | ✅ Labeled **simulation** | ✅ Real scheduling data; publisher blocks unconnected jobs |
| Actual publishing to platforms | ❌ Never posts | ❌ **Not connected** — needs official OAuth apps + API integration per platform; post manually until then |
| Account connection | Explains official OAuth setup | Account records only (`not_connected`); no password login anywhere |
| Analytics | Labeled sample chart | Manual entry / CSV import; API sync not connected |
| Media | URL field | URL records (binary upload not in this build) |
| Payments / email | ❌ Sample pricing only | ❌ Not connected — add gateway + mail provider |

Best-time suggestions are a generic heuristic, labeled as such — not derived from your data. Sample/demo data is fictional and labeled "(Sample)" throughout. Privacy/Terms pages are placeholders for owner legal review.

## 📁 Project Structure

```
app/lib.php            Core: DB, platform rules, validation, state machine,
                       recurrence, publisher, CSV parsers, demo seed
public/index.php       Front controller: public site, auth, app, admin
public/install.php     MySQL installer (delete after use)
public/assets/         Vanilla CSS + JS (composer counters)
database/schema.sql    MySQL 8 schema (InnoDB, utf8mb4, UTC datetimes)
scripts/cron.php       Publisher cron (CLI only)
tests/run_tests.php    Test suite
config.example.php     Production config template (no secrets)
storage/               Demo SQLite lives here (web-denied)
demo/index.html        Standalone working browser demo (GitHub Pages)
```

## 🔐 Security

- **No social-media passwords, ever** — account connection is official OAuth only, so users approve access on the platform's own site and can revoke it anytime.
- `password_hash`/`password_verify` for app accounts, session regeneration on login/register/password change, HttpOnly + SameSite=Lax cookies (Secure on HTTPS).
- CSRF tokens on every POST, output escaping everywhere, PDO prepared statements, whitelisted status/role/platform values.
- Rate limits on login/register/forgot/import; password-reset tokens are hashed, single-use and expire in 1 hour.
- No secrets in this repo: `config.php`, `.env` and runtime data are covered by `.gitignore`; only `config.example.php` placeholders are committed. Demo logins are fictional and must be changed/removed in production.

## 🧪 Tests

```bash
php tests/run_tests.php
for f in $(find . -name '*.php'); do php -l "$f"; done
```

Coverage includes platform limits (including X URL weighting), hashtag/media rules, IST + DST conversions, the approval state machine, recurrence caps, CSV parsers, the role matrix, workspace isolation (IDOR), enqueue idempotency, and the publisher blocking unconnected jobs without ever fake-publishing.

## 🗺 Roadmap

1. **Official OAuth per platform** (Meta, X, LinkedIn first): encrypted token storage, scope review, connection test/revoke UI, then wire the publisher to each platform's publishing API and store remote post IDs before marking anything published.
2. Binary media upload with private storage, MIME/size validation and thumbnails.
3. Email provider for invites/resets; payment gateway with verified webhooks and plan-limit enforcement.
4. Analytics API sync to replace manual/CSV entry; best-time suggestions derived from real per-account data.
5. First-comment, thread/carousel builders, approval reminders and richer exports.

---

<div align="center">

Built by **Shubham Bagde**

[🚀 Live Demo](https://shubhamgautambagde.github.io/social-media-scheduling-platform/demo/) · [Report an issue](https://github.com/shubhamgautambagde/social-media-scheduling-platform/issues)

</div>
