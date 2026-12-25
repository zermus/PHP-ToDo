This is the second test release for PHP To-Do 1.0. It improves editing and sharing tasks, using the calendar, receiving reminders, and changing account settings. It also updates the bundled mail library and improves support for sites that serve the app directly from the main Apache web folder.

## Upgrade

Back up your database and keep `config.php` when you replace the old app files. Open `install.php`, enter your setup key, and choose **Upgrade Database**. This updates the database to schema 5 and is required even if you already use 0.99 or 1.0-rc1. See the [README upgrade steps](../README.md#upgrading-from-a-previous-version).

## Install

Download `php-todo-1.0-rc2.tar.gz`, extract it, and follow the [README installation steps](../README.md#installation). The archive includes PHP dependencies; Composer is not required on the server.

- PHP **8.3+** with `pdo_mysql` and `mbstring`
- MySQL **5.7+** or MariaDB **10.2+**
- Apache or Nginx
