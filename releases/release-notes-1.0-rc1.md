The first PHP To-Do 1.0 release candidate. It adds no application security fixes or bug fixes beyond 0.99. The release archive now includes these notes.

## Security and bug fixes carried forward
- **Security:** 0.99 stores hashes for single-use account links and signs out other sessions when a password changes or is reset. 0.98 protects the installer with a setup key and adds persistent rate limits for sign-in and password-reset requests.
- **Bug fixes:** 0.99 rejects oversized form values before saving, accepts spaces and other non-alphanumeric password characters, and only offers legacy-file cleanup when upgrading from 0.96. 0.98 corrects the README’s Nginx FastCGI example.

See the [0.99](../CHANGELOG.md#099---2026-10-25) and [0.98](../CHANGELOG.md#098---2026-10-25) changelog entries for the full lists.

## Upgrading
- **From 0.99:** Back up your database and extract the release over your existing files, keeping `config.php`. There are no special steps: schema 4 is unchanged, no new configuration keys or runtime requirements are introduced, and existing sessions and account links are not invalidated by this update.
- **From 0.98 or earlier:** Follow the [README upgrade steps](../README.md#upgrading-from-a-previous-version) to apply schema 4 through the setup-key-protected installer. Everyone signs in again once. Existing verification, password-reset, and email-change links keep working until their normal expiry. If you are also migrating through schema 3, older remember-me tokens are invalidated.

## Requirements
- PHP **8.3+** (`pdo_mysql`, `mbstring`)
- MySQL **5.7+** or MariaDB **10.2+**
- Apache or Nginx

## Install
Download `php-todo-1.0-rc1.tar.gz`, extract it, and follow the [README installation steps](../README.md#installation). The archive includes the PHP dependencies; Composer is not required to install it.

See the [changelog](../CHANGELOG.md#10-rc1---2026-11-30) for release history.
