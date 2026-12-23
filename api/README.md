# Ariya cPanel — API

Laravel 11 API for the panel. See the [main README](../README.md) for what it does
and how to install it.

Local development without a server (simulated root helper, SQLite):

```bash
cp .env.example .env            # then set DB_CONNECTION=sqlite, PANEL_HELPER_MODE=fake, MAIL_DB_DRIVER=sqlite
composer install
php artisan key:generate
php artisan migrate --seed
php artisan panel:dev-mail-db   # demo Postfix/Dovecot tables in database/mail.sqlite
php artisan serve
```
