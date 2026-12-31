# Ariya cPanel

**[العربية](README.md)** · **English** · **[فارسی](README.fa.md)** · **[Türkçe](README.tr.md)**

A cPanel-style control panel for one Linux server, free for non-commercial use. Manage websites, SSL certificates,
DNS and email from the browser, plus the server's services and pm2 Node apps.
It is built with **Laravel 11** (API) and **Nuxt 4** on Ariya Tech's **DynamicUI**, with
encrypted request and response payloads.

**Website:** https://c-panel.ariya-tech.net/

![Home screen](nuxt/public/guide/home.png)

## Features

- **Sites**: add a domain with aliases as static files, PHP (Laravel, WordPress…) or a
  reverse proxy to a local port. The same form can also create the Cloudflare A record,
  issue a Let's Encrypt certificate and enable email. Edit, disable, view recent nginx errors.
- **Import existing sites**: take the hand-written nginx files already on the server under
  the panel with one click per file, or *Import all*. Files are moved unchanged, checked
  with `nginx -t`, rolled back on failure, editable in the panel, and can be handed back at any time.
- **SSL certificates**: Let's Encrypt (issue, renew), Cloudflare origin certificates made through the API
  (wildcards allowed) or pasted in, and a page per certificate with its file paths, details and public PEM;
  switch a site to any certificate that covers it. A certificate still in use can't be deleted.
- **DNS**: Cloudflare zones and records (needs an API token with Zone Read + DNS Edit).
- **Email** on an existing Postfix/Dovecot virtual-mail database: domains (with a live
  MX/SPF/DKIM/DMARC check per row and a *Publish DNS* button when one is wrong), accounts,
  forwarders and catch-all, DKIM keys, the mail queue, and a *DNS records for email*
  table that checks MX, SPF, DKIM and DMARC live and publishes them to Cloudflare.
- **Services & pm2**: reload or restart nginx, PHP-FPM, MariaDB, Postfix, Dovecot and
  more. List the pm2 apps with port, status, uptime, CPU and memory; restart, start,
  stop, and read their logs.
- **Projects**: group a product's sites, e.g. pay4me with its api and nuxt sites, on one
  page with the project's deploy scripts. *Detect from server folders* makes one project
  per folder that has an all.sh and groups the sites in it.
- **Webmail**: *Install Roundcube* (system packages) and a webmail site on every
  `mail.<domain>` with that name's own certificate; each mail domain is served as
  `mail.<domain>` for IMAP/POP3/SMTP too.
- **Mail service switch** (Panel settings): off stops Postfix/Dovecot/OpenDKIM,
  removes Roundcube and disables the webmail sites; mail, accounts and databases
  are kept, and on restores everything.
- **Telegram bot**: status, sites, certificates (issue/renew), Node apps, services,
  deploys and updates from a chat, with confirmations and alerts (expiring certificates,
  failed services/apps, full disk, sign-ins). Settings → Telegram bot.
- **Two-factor sign-in** (Settings → Your security): authenticator-app codes (TOTP) with
  one-time recovery codes, and/or approving each sign-in with a Telegram button.
- **Uptime monitoring**: every site checked each minute; Telegram alerts on down/up with
  the HTTP code and response time; a 30-day uptime chart on each site page; `/uptime` in the bot.
- **Backups**: every night, a dump of each project's MySQL databases (found from its
  `.env` files) plus its `.env` files, uploads and `public_html`, kept N days in
  `/var/backups/ariya-panel` and copied to Cloudflare R2 / S3 / B2. One-click restore
  (with a safety copy first), a nightly Telegram report and `/backups` in the bot.
- **phpMyAdmin** (Domains → phpMyAdmin): install it once (official release, SHA-256
  checked, or reuse /var/www/phpmyadmin), then `pma.<domain>` for any domain the server
  serves, each with its own certificate and a password gate in front of the MySQL sign-in.
- **Tools**: a **cron** manager (plain-language schedules, pause/track jobs with their last
  exit code and output, one switch to stop cron mail); Laravel **queue workers** under pm2;
  a **.env editor** (secrets masked, a copy kept before every save, restore any of the last
  20); an nginx **log viewer** (search, 404/5xx filters, top 404s, errors and IPs); **disk
  usage** per project with a 90%-full Telegram alert; and **Cloudflare cache purge** per site,
  per zone or with `/purge` in the bot.
- **Server graphs and alerts**: CPU, memory, disk, load and traffic over 24 h / 7 days;
  Telegram warns past your limits.
- **Processes**: an htop-like live list grouped by app, plain-language "why is the CPU busy" findings,
  the busiest apps over 24 h / 7 days, and per process: threads, files, connections, running
  MariaDB queries, a 5-second strace, stop / kill / pause and priority.
- **App errors**: new errors from every Laravel app's log go to Telegram (grouped, never a flood).
- **System updates**: security and other Ubuntu updates, installed from the panel.
- **Restore tests**: backups are loaded into a throwaway database every week to prove they work.
- **PHP versions**: install 7.4–8.5 with Laravel's extensions (Ondřej Surý's packages); each
  site picks its version; set the command-line default.
- **Password protection**: password files (`/etc/nginx/.htpasswd-<name>`) with their users; pick one per site,
  or take it off again.
- **FTP accounts**: Pure-FTPd virtual users, each locked into one folder, FTPS, fail2ban.
- **Push to deploy**: a GitLab or GitHub webhook per project runs its `all.sh` on a push to
  one of its branches (e.g. `develop` on UAT, `main,master` on production) (queued while another build runs); **promotion** sends the same signed request
  to another panel, so UAT can deploy a project on production in one click.
- **Databases**: every MySQL database with size, tables, users and the project using it;
  create a database and its user, download one as a `.sql.gz` dump.
- **Security**: fail2ban jails and banned IPs (ban, unban, *Harden SSH jail*), the ports open
  to the internet, the panel user's SSH keys (add, remove; never the last one), the SSH
  sign-ins of the last 7 days, and a Telegram alert on sign-ins from a new IP.
- **Git sites**: clone a repository into a new site (private ones with an encrypted
  token), serve a folder inside it (public, dist), and *Pull latest* from the site page.
- **Deploy scripts**: every project's `all.sh` is listed with *Run* and *Run all*
  (one at a time, live log, activity log).
- **Action logs**: every change is in the activity log with who, when and from which IP,
  and a log page showing each server command it ran (nginx -t, systemctl, certbot, pm2,
  Cloudflare) with its exact output and timing.
- A live **server status** card (CPU, memory, disk, uptime), admin accounts, a dark mode,
  and a built-in **user guide** at `/guide`.

## How it works

```
browser ──► nginx ──► Nuxt (pm2, 127.0.0.1:3120)           https://BASE_DOMAIN
                 └──► Laravel API (PHP-FPM, panel user)     https://api.BASE_DOMAIN
                          │  sudo -n (one sudoers line)
                          ▼
                 /usr/local/sbin/cpanel-helper  (Python, root)
                 nginx · certbot · OpenDKIM · systemctl · postqueue
```

Laravel never runs as root. Every server change goes through one small root helper
(`server/cpanel-helper`) that validates every argument. It only writes nginx files it
owns (`sites-enabled/cpanel-*.conf`), refuses hostnames another file already serves, and
runs `nginx -t` before every reload, restoring the previous file if the test fails.
Imported configs are checked for directives that would let nginx (as root) write
outside `/var/log/nginx` or read keys outside `/etc/letsencrypt`, `/etc/ssl` and `/etc/nginx`.

**Know the trade-off:** any process running as the panel user may call the helper through
sudo. Run the panel under a user you trust with the server, as you would with cPanel.

## Requirements

- Ubuntu 22.04+ (or Debian) with **nginx**, **PHP 8.2-FPM** (pdo_mysql, mbstring, intl,
  sodium, openssl, curl), **MariaDB/MySQL**, **certbot** and **Python 3**
- **Node 20+**, **pnpm** and **pm2** for the panel user
- For email (optional — set `PANEL_MAIL=false` in `server/panel.env` for a panel
  without email): Postfix + Dovecot on the usual MySQL virtual-mail schema (`virtual_domains`,
  `virtual_users`, `virtual_aliases` in a `mailserver` database) and OpenDKIM
- DNS names `BASE_DOMAIN` and `api.BASE_DOMAIN` pointing at the server
- The **DynamicUI** packages ([PHP](https://github.com/Ariya-Tech-Net/DynamicUI-PHP),
  [Nuxt](https://github.com/Ariya-Tech-Net/DynamicUI-Nuxt)) are free under the same licence and
  are installed automatically; no account or token is needed.
## Install

```bash
# 1. Get the code (as the user that will run the panel — not root)
git clone https://github.com/Ariya-Tech-Net/Ariya-Cpanel.git /var/www/sites/cpanel
cd /var/www/sites/cpanel

# 2. Settings: domain, panel user, certbot email
cp server/panel.env.example server/panel.env
nano server/panel.env

# 3. Root part, once: database, root helper + sudoers line, panel certificate, nginx vhosts
sudo bash server/setup-root.sh

# 4. Build and start (run again to update)
bash server/deploy.sh
```

The first deploy creates the `.env` files, the payload-encryption keys and the first admin.
Its login is in `/var/www/sites/cpanel/.first-admin`. Then open `https://BASE_DOMAIN`:

1. **Panel settings**: check the server IP and mail host, and paste a Cloudflare token for DNS.
2. **All nginx sites → Import all** to take your existing sites under the panel.

## Update

**From the panel:** it checks GitHub hourly and shows a banner when a new version is
out; click **Update now** (or *Settings → Updates*). With *Automatic updates* on (the
default) new versions install every night at 04:23. This needs the panel folder to be a
`git clone` of this repository; `deploy.sh` adds the scheduler to the panel user's crontab.

**From a terminal**, as the panel user, in the panel folder:

```bash
bash server/update.sh            # git pull, the root helper updates itself, deploy
bash server/update.sh --no-pull  # the files were already replaced (rsync, tarball)
```

It refuses to pull over local changes, then migrates, rebuilds and reloads pm2. The version
is shown under *Server information*.

The root helper updates itself (since helper v20): when an update changes it, the installed
helper downloads the new one from this GitHub repository (the release tag, or `main`) and
installs it only if it is byte-for-byte the file in the checkout and not older. Root never
installs a file from the panel's own folder. The hourly update check repairs a helper that
fell behind. `sudo bash server/setup-root.sh` is needed again only when `setup-root.sh`
itself changes (the panel says so), or once to install helper v20 on an older server.

## Local development

No server needed: the root helper is simulated and SQLite is used.

```bash
cd api && cp .env.example .env
# set DB_CONNECTION=sqlite, PANEL_HELPER_MODE=fake, MAIL_DB_DRIVER=sqlite, APP_URL=http://127.0.0.1:8000
composer install && php artisan key:generate && php artisan migrate --seed && php artisan panel:dev-mail-db
php artisan serve

cd ../nuxt && cp .env.example .env
# set NUXT_PUBLIC_API_BASE / NUXT_PUBLIC_DYNAMIC_UI_API_BASE=http://127.0.0.1:8000
pnpm install && pnpm dev
```

## Layout

| Path | What |
|------|------|
| `api/` | Laravel API: controllers, DynamicUI page schemas, repositories |
| `nuxt/` | Nuxt front end: login, home, guide; every other screen is rendered from the API's DynamicUI schemas |
| `server/cpanel-helper` | the root helper (Python, no dependencies) |
| `server/setup-root.sh` | one-time root setup |
| `server/deploy.sh` | build, migrate and (re)start, as the panel user |
| `server/update.sh` | pull + root step when needed + deploy |
| `server/panel.env.example` | install settings |

## License

Free for **non-commercial use** under the [Ariya Tech Non-Commercial License](LICENSE).
You may use, study, change and share it for non-commercial purposes. Nobody may sell it, use it
commercially, or remove or change the Ariya Tech / Ariya cPanel name or logo without written
permission from Ariya Tech. For a commercial licence, contact [Ariya Tech](https://ariya-tech.net).

© 2026 Ariya Tech. The same licence covers the DynamicUI packages.
