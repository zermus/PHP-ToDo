# Changelog

## 1.0-rc2 - 2026-12-25

- Improve task editing, calendar views, reminder processing, and account settings.
- Update bundled dependencies and improve deployment compatibility.
- Upgrade existing databases to schema 5. See the [release notes](releases/release-notes-1.0-rc2.md).

## 1.0-rc1 - 2026-11-30

The first 1.0 release candidate introduces **no new application security fixes
or bug fixes compared with 0.99**. It includes the fixes listed under
[0.99](#099---2026-10-25) and [0.98](#098---2026-10-25).

### Packaging and upgrade
- The release tarball now includes the 1.0-rc1 release notes referenced by the README.
- Upgrading from 0.99 changes neither schema 4, configuration, nor runtime
  requirements. Existing sessions and account links remain valid.

## 0.99 - 2026-10-25

### Security
- Store hashes rather than raw tokens for email verification, password reset,
  and email changes. The schema 4 migration preserves unexpired links already sent.
- Bind sessions to the current password hash. Upgrading to schema 4 requires
  signing in once; changing or resetting a password signs out other sessions.
  Sign-in also updates outdated password hashes when needed.
- Disable public registration on fresh installs without changing existing settings.
- Use an application-private HTMLPurifier cache when writable; otherwise sanitize
  without caching. Update HTMLPurifier to 4.19.1 and PHPMailer to 7.1.1.

### Bug fixes
- Reject oversized account fields, group names, task summaries and details, and
  checklist items before saving. Ignore non-text form values when repopulating forms.
- Accept spaces and other non-alphanumeric password characters. Reject new
  passwords over 72 bytes rather than letting bcrypt truncate them.
- Offer optional removal of leftover flat-install files only when upgrading from
  0.96, with the checkbox off by default.

### Account recovery
- Let users request a fresh verification email from sign-in and let administrators
  resend it to the address on file. Resends share password-reset request limits.

## 0.98 - 2026-10-25

### Security
- Require the setup key before the installer connects to the database.
- Scope session and remember-me cookies to this installation. Trust forwarded
  client IP and HTTPS information only from explicitly configured proxies.
- Store sign-in and password-reset rate limits in the database (schema 3).
  Invalidate old remember-me tokens during the upgrade.
- Require the current password before requesting an email address change.
- Sanitize existing rich text before loading it into the editor, update DOMPurify,
  and add browser security headers. Move built-in inline scripts to separate
  files so they work under the new Content Security Policy.

### Bug fixes
- Correct the FastCGI script filename variable in the README's Nginx example.

### Requirements
- Require PHP 8.3 or later.

## 0.97

A major modernization overhaul. Requires PHP 8.1+ and MySQL 5.7+ / MariaDB 10.2+.

### Security
- Fixed SQL injection in the task editor (checklist queries built from an
  unsanitized `id`).
- Fixed stored XSS: rich-text task details are now sanitized server-side with
  HTMLPurifier on save **and** on output (curing any hostile content stored by
  0.96). Client-side DOMPurify is now UX only.
- CSRF tokens are now validated on the AJAX complete/uncomplete endpoints, which
  previously accepted unauthenticated cross-site POSTs.
- Session ID is regenerated on login (session-fixation defense); session cookies
  set `HttpOnly`, `SameSite=Lax`, and `Secure` (over HTTPS).
- "Remember me" tokens are now stored hashed with a selector/validator scheme,
  expire after 30 days, and rotate on each use (were plaintext and permanent).
- Email verification and email-change tokens now expire (24h), with a resend
  option for expired verification links.
- Database errors are logged, never echoed to the browser.
- The installer refuses to run once an admin exists (previously anyone could
  create a new super-admin against a live install).

### Installer & database
- The installer is now **upgrade-capable**: it detects an existing 0.96 database
  and runs ordered migrations, recording a schema version. Future updates are
  "extract over old files, hit install.php".
- Schema converted to `utf8mb4` (emoji and 4-byte characters now supported).
- `checklist_items` foreign key now uses `ON DELETE CASCADE` (deleting a task
  with checklist items no longer fails).
- Added a unique constraint on group memberships (deduplicated on upgrade).

### Functionality
- Editing a checklist no longer wipes the completion state of items you keep.
- Reminders redesigned: computed in UTC, sent to every group member (not just
  whoever triggered the run first), each formatted in the recipient's timezone.
- Email-change flow simplified to a single verification hop at the new address.

### Architecture & UI
- Restructured from flat procedural pages into a small front-controller app
  (`src/`, `templates/`, `public/`) with shared DB/auth/CSRF/mailer/view
  services — eliminating the copy-pasted boilerplate across every page.
- Replaced PHP's raw `mail()` calls with PHPMailer (SMTP or `mail()`), fixing
  `From:` header injection.
- Replaced the deprecated `FILTER_SANITIZE_STRING` (removed in PHP 8.1) with
  explicit validation — the app now runs on modern PHP.
- Single responsive stylesheet with CSS variables; same dark theme and urgency
  colors, now mobile-friendly. Quill and DOMPurify are vendored locally instead
  of loaded from CDNs (with consistent versions).
- Removed dead code (`send_task_completion_email.php`) and fixed the invalid
  `removeEventListener` / duplicate-script bugs on the task list.

## 0.96

Initial released version.
