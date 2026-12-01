These notes describe the original 1.0-rc1 release. If building from a checkout containing the unreleased audit fixes, follow the [schema 5 upgrade instructions](../README.md#upgrading-from-a-previous-version) instead.

The first PHP To-Do 1.0 release candidate. There are no application changes beyond the version update since 0.99.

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
