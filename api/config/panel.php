<?php

/*
| Ariya Panel — server-management settings.
|
| Values here are the DEFAULTS; anything an admin saves on the Settings screen
| (app/Services/Settings.php) wins over them at runtime, so a wrong IP or mail host
| can be fixed without a redeploy.
*/
return [
    // VERSION at the repository root (also what server/update.sh reports).
    'version' => trim((string) @file_get_contents(base_path('../VERSION'))) ?: 'dev',

    'helper' => [
        // sudo: run the root helper through `sudo -n` (the server).
        // fake: answer from app/Services/FakeHelper.php (local development, no root).
        'mode' => env('PANEL_HELPER_MODE', 'sudo'),
        'path' => env('PANEL_HELPER_PATH', '/usr/local/sbin/cpanel-helper'),
        // HELPER_VERSION in server/cpanel-helper that this code expects.
        'version' => 15,
    ],

    // Public IPv4 of this server: the A records the panel creates and the SPF ip4.
    'server_ip' => env('PANEL_SERVER_IP', ''),

    // The panel's own front end (links in Telegram messages).
    'ui_url' => rtrim(env('ADMIN_NUXT_APP', 'https://' . env('BASE_DOMAIN', 'localhost')), '/'),

    // false: a panel without email (no Email screens, no mail database, mail services hidden).
    'mail' => (bool) env('PANEL_MAIL', true),

    // The MX target every hosted mail domain points at.
    'mail_host' => env('PANEL_MAIL_HOST', ''),

    // Where each managed site lives: <sites_root>/<domain>/public_html
    'sites_root' => env('PANEL_SITES_ROOT', '/var/www/hosted'),

    // Read directly (no root needed) to list the vhosts the panel does not manage.
    'nginx_enabled' => env('PANEL_NGINX_ENABLED', '/etc/nginx/sites-enabled'),

    'certbot_email' => env('PANEL_CERTBOT_EMAIL', ''),

    'dmarc_policy' => env('PANEL_DMARC_POLICY', 'quarantine'),

    // The panel user's pm2 (Services → Node apps). deploy.sh fills these in.
    // Folders whose projects' all.sh deploy scripts the panel lists (comma-separated).
    // Empty: the folder the panel is installed in (e.g. /var/www/sites) and sites_root.
    // Branches a new push-to-deploy hook watches (comma-separated). Empty: the branch checked out.
    'deploy_branches' => env('PANEL_DEPLOY_BRANCHES', ''),

    'scripts' => [
        'roots' => array_filter(explode(',', (string) env('PANEL_SCRIPT_ROOTS', ''))),
    ],

    'pm2' => [
        'bin' => env('PANEL_PM2_BIN') ?: 'pm2',
        'home' => env('PANEL_PM2_HOME') ?: (getenv('HOME') ?: '/root') . '/.pm2',
        // The panel's own process: restart allowed, stop refused.
        'self' => env('PANEL_PM2_SELF') ?: 'AriyaCpanel:3120',
    ],

    // How long a Personal Access Token lives (minutes). The token sits in
    // localStorage while payload encryption is on, so it must expire.
    'token_ttl' => (int) env('PANEL_TOKEN_TTL', 60 * 24 * 7),
];
