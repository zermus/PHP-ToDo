# PHP To-Do Application

A self-hosted to-do list with groups, checklists, rich-text notes, a calendar
view, and email reminders. Version **1.0-rc1**.

📦 **[Download the latest release](https://github.com/zermus/PHP-ToDo/releases)** — grab the ready-to-install tarball from the Releases page.

The optional `var/cache/purifier` cache must be owned by the PHP worker and writable
only by that account (0700 directories). If it cannot be created or written,
sanitization still works with caching disabled. Never make it world-writable.

Existing verification, reset and email-change links keep working until their normal
expiry after the schema 4 upgrade. Everyone signs in again once. Passwords now
accept any non-alphanumeric symbol (including spaces), with a 72-byte maximum.

New installations start with registration disabled. Existing registration settings
are preserved. Unverified users can request a new link from the sign-in page;
administrators can resend to the stored account address from Manage Users.

## Requirements

- PHP **8.3 or higher** (with `pdo_mysql` and `mbstring` extensions)
- MySQL **5.7+** or MariaDB **10.2+** (required for the `utf8mb4` schema)
- A web server (Apache or Nginx)

Composer is **not** required to install a release — the `vendor/` directory
(PHPMailer, HTMLPurifier) ships inside the release tarball.

## Directory layout

The application code lives outside the public web root:

```
php-todo/
├── public/        <- web server document root (contains index.php, install.php, assets)
├── src/           <- application code
├── templates/     <- HTML templates
├── migrations/    <- database migrations
├── bin/           <- send_reminders.php (cron)
├── vendor/        <- bundled dependencies
├── config.php     <- your configuration (you create this; never overwritten)
└── config.sample.php
```

## Installation

1. **Download and extract** the release tarball from the
   [Releases page](https://github.com/zermus/PHP-ToDo/releases) into your
   installation directory.

2. **Create your config**: copy `config.sample.php` to `config.php` and fill in
   your database credentials, `base_url`, and mail settings. `config.php` is
   never touched by upgrades. Set `setup_key` to a long, locally generated random
   private secret **before opening `install.php`**; the installer refuses
   without it. Behind a reverse proxy, set `trusted_proxies` to its exact IP
   addresses; these proxies must overwrite forwarded headers, not relay client
   values.

3. **Point your web server at `public/`** (recommended), or deploy flat — see
   *Deployment modes* below.

4. **Run the installer**: browse to `.../install.php` (e.g.
   `https://yoursite.com/todo/install.php`). Enter the setup key, fill in the
   admin form, and confirm the key when submitting. Before key verification,
   the installer does not access the database.

5. **Post-install**:
   - Verify the admin email via the link that was sent.
   - Optionally delete `public/install.php` (it locks itself once installed).
   - Set up the reminder cron (see below).

## Deployment modes

**Recommended — document root at `public/`:** point your virtual host's
document root at the `public/` directory. Application code and `config.php`
then sit physically outside the web root. This works on Apache and Nginx.

Nginx example:

```nginx
server {
    root /var/www/php-todo/public;
    index index.php;
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ /\. { deny all; }
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_pass unix:/run/php-fpm/www.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```

**Flat deploy (Apache only):** if you extract the app directly into a web root
you don't control the document root of, the included root `.htaccess` transparently
rewrites requests into `public/` and denies access to `src/`, `templates/`,
`migrations/`, `vendor/`, `bin/`, and `config.php`. This requires Apache with
`mod_rewrite`. **Do not deploy flat on Nginx** — the `.htaccess` protections do
not apply there; use the `public/`-as-root layout instead. For flat Apache
installs, place `security.txt` and ACME challenge files in `.well-known/` at
the flat document root; they are served directly, not rewritten into `public/`.

Keep `var/` private and accessible to the web and cron processes. The test-only
log transport writes sensitive links to `var/mail.log` by default. Remove or
protect any legacy `mail.log`. Configure access logs to omit token query strings.
Email verification and address changes require confirmation after opening the link.

The audit update requires a schema 5 migration, including for installations
already on schema 4. Follow the installer steps under [Upgrading](#upgrading-from-a-previous-version).

## Reminder cron

Run the reminder/notification sender every minute:

```
* * * * * php /path/to/php-todo/bin/send_reminders.php
```

On Windows, use Task Scheduler to run `php C:\path\to\php-todo\bin\send_reminders.php`
at a 1-minute interval.

## Email

Set `mail.transport` in `config.php`:

- `mail` — PHP's built-in `mail()` (default; headers built correctly by PHPMailer).
- `smtp` — authenticated SMTP; fill in the `mail.smtp` block (host, port,
  username, password, encryption).
- `log` — write messages to `mail.log_path` instead of sending. Useful for
  local testing.

## Upgrading from a previous version

**From 0.99:** Back up your database and extract the new release over your
existing files, keeping `config.php`. There are no special steps: schema 4 and
runtime requirements are unchanged, there are no new configuration keys, and
users do not need to sign in again. See the
[1.0-rc1 release notes](releases/release-notes-1.0-rc1.md).

**From 0.98 or earlier:** Follow the steps below to upgrade to schema 4.

1. **Back up your database.**
2. Extract the new release **over** your existing files. `config.php` is
   preserved.
3. Before opening `install.php`, set `setup_key` in `config.php` to a long,
   locally generated random private secret; the installer refuses without it.
   Legacy loose-variable configs use `$setup_key`.
4. Behind a reverse proxy, set `trusted_proxies` to its exact IP addresses
   (or `$trusted_proxies` in a legacy config). Proxies must overwrite forwarded
   headers rather than relay client values.
5. Run `install.php`, enter the setup key, then click **Upgrade
   Database** to apply schema 5. This step is required for every schema 4
   installation, including the original 1.0-rc1 release. The installer detects the existing installation
   and shows an **Upgrade** button instead of the install form; it never exposes
   admin creation on an existing database. Migrations run in order and the schema
   version is recorded. Only schema-1 (0.96) upgrades offer optional, initially unchecked cleanup of leftover files from
   older (pre-0.97) flat deployments.
6. Everyone signs in again once when moving to schema 4. Existing verification,
   password-reset, and email-change links keep working until their normal expiry.
7. If upgrading from 0.97 or earlier, move inline JavaScript in custom templates
   into separate script files served by the app. The security headers added in
   0.98 block inline scripts. The schema 3 migration also invalidates older
   remember-me tokens. Cookies use app-specific names and the `base_url` path
   (falling back to `/`); unrelated `PHPSESSID` cookies are left untouched.

Only configured trusted proxies may supply forwarded HTTPS and client-IP
information; the right-most forwarded IP is used. Without a trusted proxy,
the direct connection determines HTTPS and the client IP.

## License

Released under the [MIT License](LICENSE).

- Official website: https://cgee.net/php-todo/
- Feedback: cgee [at] cgee [dot] net
