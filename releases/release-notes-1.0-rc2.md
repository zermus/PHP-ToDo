The second PHP To-Do 1.0 release candidate improves task editing, sharing, calendar views, reminders, and account settings. It also refreshes bundled dependencies and improves compatibility with cached browser assets and flat Apache installations.

## Upgrade

Back up the database and keep `config.php` when extracting the release over an existing installation. Use the setup-key-protected installer to upgrade to schema 5, including when upgrading from 0.99 or 1.0-rc1. See the [README upgrade steps](../README.md#upgrading-from-a-previous-version).

## Install

Download `php-todo-1.0-rc2.tar.gz`, extract it, and follow the [README installation steps](../README.md#installation). The archive includes PHP dependencies; Composer is not required on the server.

- PHP **8.3+** with `pdo_mysql` and `mbstring`
- MySQL **5.7+** or MariaDB **10.2+**
- Apache or Nginx
