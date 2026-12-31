<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\CertificateController;
use App\Http\Controllers\Admin\DnsController;
use App\Http\Controllers\Admin\DynamicPageController;
use App\Http\Controllers\Admin\HomeController;
use App\Http\Controllers\Admin\MailController;
use App\Http\Controllers\Admin\ServerController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SiteController;
use Illuminate\Support\Facades\Route;

/*
| Everything the panel calls lives under /api/admin. Screens are described by
| GET /api/admin/dynamic-page (App\Pages\PanelPageResolver); the routes below are
| the rows, submits and actions those screens point at.
*/
// Telegram → the admin bot (checked by its secret header, not a login).
Route::post('telegram/webhook', \App\Http\Controllers\TelegramWebhookController::class)->middleware('throttle:240,1')->name('telegram.webhook');

// Push-to-deploy webhooks (GitHub, or another panel promoting): signed with the hook's secret.
Route::post('hooks/deploy/{uuid}', [\App\Http\Controllers\Admin\DeployHookController::class, 'receive'])->whereUuid('uuid')->middleware('throttle:30,1')->name('hooks.receive');

Route::prefix('admin')->name('admin.')->group(function () {
    // A database dump: opened in a new tab, so it carries a signed, expiring link instead of the bearer token.
    Route::get('databases/{name}/download', [\App\Http\Controllers\Admin\ServerSecurityController::class, 'databaseDownload'])
        ->where('name', '[A-Za-z0-9_-]{1,64}')->middleware('throttle:20,1')->name('databases.download');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('login');
    Route::post('login/two-factor', [AuthController::class, 'twoFactor'])->middleware('throttle:60,1')->name('login.two-factor');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('auth/check-login-status', [AuthController::class, 'session'])->name('session');
        Route::get('dynamic-page', DynamicPageController::class)->name('dynamic-page');
        Route::get('home', HomeController::class)->name('home');
        Route::get('server-status', [ServerController::class, 'status'])->name('server-status');
        Route::post('deploy-scripts/run-all', [\App\Http\Controllers\Admin\DeployScriptController::class, 'runAll'])->name('scripts.run-all');
        Route::post('deploy-scripts/{id}/run', [\App\Http\Controllers\Admin\DeployScriptController::class, 'run'])->where('id', '[a-f0-9]{12}')->name('scripts.run');
        Route::get('update', [\App\Http\Controllers\Admin\UpdateController::class, 'status'])->name('update.status');
        Route::post('update', [\App\Http\Controllers\Admin\UpdateController::class, 'start'])->name('update.start');
        Route::post('update/check', [\App\Http\Controllers\Admin\UpdateController::class, 'check'])->name('update.check');
        Route::post('update/auto', [\App\Http\Controllers\Admin\UpdateController::class, 'auto'])->name('update.auto');

        // Projects (groups of sites)
        Route::post('projects', [\App\Http\Controllers\Admin\ProjectController::class, 'store'])->name('projects.store');
        Route::post('projects/detect', [\App\Http\Controllers\Admin\ProjectController::class, 'detect'])->name('projects.detect');
        Route::put('projects/{project}', [\App\Http\Controllers\Admin\ProjectController::class, 'update'])->name('projects.update');
        Route::delete('projects/{project}', [\App\Http\Controllers\Admin\ProjectController::class, 'destroy'])->name('projects.destroy');
        Route::post('projects/{project}/deploy', [\App\Http\Controllers\Admin\ProjectController::class, 'deploy'])->name('projects.deploy');

        // Sites
        Route::get('sites', [SiteController::class, 'index'])->name('sites.index');
        Route::post('sites', [SiteController::class, 'store'])->name('sites.store');
        Route::put('sites/{site}', [SiteController::class, 'update'])->name('sites.update');
        Route::delete('sites/{site}', [SiteController::class, 'destroy'])->name('sites.destroy');
        Route::post('sites/{site}/ssl', [SiteController::class, 'ssl'])->name('sites.ssl');
        Route::post('sites/{site}/dns', [SiteController::class, 'dns'])->name('sites.dns');
        Route::post('sites/{site}/toggle', [SiteController::class, 'toggle'])->name('sites.toggle');
        Route::post('sites/{site}/git', [SiteController::class, 'git'])->name('sites.git');
        Route::get('server-sites', [ServerController::class, 'serverSites'])->name('server-sites.index');
        Route::post('server-sites/import-all', [ServerController::class, 'importAll'])->name('server-sites.import-all');
        Route::post('server-sites/{file}/import', [ServerController::class, 'import'])->where('file', '[A-Za-z0-9._\-]+')->name('server-sites.import');

        // Certificates (named by certbot's certificate name, which contains dots)
        Route::get('certificates', [CertificateController::class, 'index'])->name('certificates.index');
        Route::post('certificates', [CertificateController::class, 'store'])->name('certificates.store');
        Route::post('certificates/cloudflare', [CertificateController::class, 'cloudflare'])->name('certificates.cloudflare');
        Route::post('certificates/upload', [CertificateController::class, 'upload'])->name('certificates.upload');
        Route::post('certificates/{name}/use', [CertificateController::class, 'use'])->where('name', '[a-z0-9.\-]+')->name('certificates.use');
        Route::post('certificates/{name}/renew', [CertificateController::class, 'renew'])->where('name', '[a-z0-9.\-]+')->name('certificates.renew');
        Route::delete('certificates/{name}', [CertificateController::class, 'destroy'])->where('name', '[a-z0-9.\-]+')->name('certificates.destroy');

        // DNS (Cloudflare)
        Route::get('dns/zones', [DnsController::class, 'zones'])->name('dns.zones');
        Route::get('dns/zones/{zone}/records', [DnsController::class, 'records'])->name('dns.records');
        Route::post('dns/zones/{zone}/records', [DnsController::class, 'store'])->name('dns.records.store');
        Route::put('dns/zones/{zone}/records/{record}', [DnsController::class, 'update'])->name('dns.records.update');
        Route::delete('dns/zones/{zone}/records/{record}', [DnsController::class, 'destroy'])->name('dns.records.destroy');

        if (config('panel.mail')) {
            // Email
            Route::get('mail/domains', [MailController::class, 'domains'])->name('mail.domains.index');
            Route::post('mail/domains', [MailController::class, 'storeDomain'])->name('mail.domains.store');
            Route::post('mail/webmail', [MailController::class, 'webmail'])->name('mail.webmail');
            Route::post('mail/domains/refresh', [MailController::class, 'refresh'])->name('mail.domains.refresh');
            Route::delete('mail/domains/{domain}', [MailController::class, 'destroyDomain'])->name('mail.domains.destroy');
            Route::post('mail/domains/{domain}/dkim', [MailController::class, 'dkim'])->name('mail.domains.dkim');
            Route::post('mail/domains/{domain}/dns', [MailController::class, 'dns'])->name('mail.domains.dns');
            Route::post('mail/domains/{domain}/mail-host', [MailController::class, 'mailHost'])->name('mail.domains.mail-host');
            Route::get('mail/domains/{domain}/mailboxes/form', [MailController::class, 'mailboxForm'])->name('mail.domains.mailbox-form');
            Route::get('mail/domains/{domain}/forwarders/form', [MailController::class, 'forwarderForm'])->name('mail.domains.forwarder-form');
            Route::get('mail/mailboxes', [MailController::class, 'mailboxes'])->name('mail.mailboxes.index');
            Route::post('mail/mailboxes', [MailController::class, 'storeMailbox'])->name('mail.mailboxes.store');
            Route::put('mail/mailboxes/{mailbox}', [MailController::class, 'updateMailbox'])->name('mail.mailboxes.update');
            Route::delete('mail/mailboxes/{mailbox}', [MailController::class, 'destroyMailbox'])->name('mail.mailboxes.destroy');
            Route::get('mail/forwarders', [MailController::class, 'forwarders'])->name('mail.forwarders.index');
            Route::post('mail/forwarders', [MailController::class, 'storeForwarder'])->name('mail.forwarders.store');
            Route::put('mail/forwarders/{forwarder}', [MailController::class, 'updateForwarder'])->name('mail.forwarders.update');
            Route::delete('mail/forwarders/{forwarder}', [MailController::class, 'destroyForwarder'])->name('mail.forwarders.destroy');
            Route::post('mail/queue/flush', [ServerController::class, 'queueFlush'])->name('mail-queue.flush');
            Route::post('mail/queue/purge', [ServerController::class, 'queuePurge'])->name('mail-queue.purge');
            Route::delete('mail/queue/{id}', [ServerController::class, 'queueDelete'])->name('mail-queue.destroy');
        }

        // Server
        Route::post('services/{service}/restart', [ServerController::class, 'restart'])->name('services.restart');
        Route::post('pm2/{id}/{action}', [ServerController::class, 'pm2'])->whereNumber('id')->whereIn('action', \App\Services\Pm2::ACTIONS)->name('pm2.action');
        Route::get('activity', [ServerController::class, 'activity'])->name('activity.index');
        // Processes (htop-like): signal / priority forms open in a modal (…/form)
        Route::prefix('processes/{pid}/{start}')->whereNumber(['pid', 'start'])->group(function () {
            Route::get('signal/form', [\App\Http\Controllers\Admin\ProcessController::class, 'signalForm'])->name('processes.signal-form');
            Route::post('signal', [\App\Http\Controllers\Admin\ProcessController::class, 'signal'])->name('processes.signal');
            Route::get('nice/form', [\App\Http\Controllers\Admin\ProcessController::class, 'niceForm'])->name('processes.nice-form');
            Route::post('nice', [\App\Http\Controllers\Admin\ProcessController::class, 'nice'])->name('processes.nice');
        });
        Route::post('processes/strace', [\App\Http\Controllers\Admin\ProcessController::class, 'installStrace'])->name('processes.install-strace');
        Route::delete('processes/queries/{id}', [\App\Http\Controllers\Admin\ProcessController::class, 'killQuery'])->whereNumber('id')->name('processes.kill-query');
        Route::get('admins', [AdminController::class, 'index'])->name('admins.index');
        Route::post('admins', [AdminController::class, 'store'])->name('admins.store');
        Route::put('admins/{admin}', [AdminController::class, 'update'])->name('admins.update');
        Route::delete('admins/{admin}', [AdminController::class, 'destroy'])->name('admins.destroy');
        Route::put('settings', [SettingController::class, 'update'])->name('settings.update');
        Route::post('phpmyadmin/install', [\App\Http\Controllers\Admin\PhpMyAdminController::class, 'install'])->name('pma.install');
        Route::post('phpmyadmin/sites', [\App\Http\Controllers\Admin\PhpMyAdminController::class, 'sites'])->name('pma.sites');
        Route::post('phpmyadmin/gate', [\App\Http\Controllers\Admin\PhpMyAdminController::class, 'gate'])->name('pma.gate');
        Route::post('phpmyadmin/dismiss', [\App\Http\Controllers\Admin\PhpMyAdminController::class, 'dismiss'])->name('pma.dismiss');
        Route::post('deploy-hooks', [\App\Http\Controllers\Admin\DeployHookController::class, 'store'])->name('hooks.store');
        Route::put('deploy-hooks/{hook}', [\App\Http\Controllers\Admin\DeployHookController::class, 'update'])->name('hooks.update');
        Route::delete('deploy-hooks/{hook}', [\App\Http\Controllers\Admin\DeployHookController::class, 'destroy'])->name('hooks.destroy');
        Route::post('deploy-hooks/{hook}/secret', [\App\Http\Controllers\Admin\DeployHookController::class, 'secret'])->name('hooks.secret');
        Route::post('deploy-hooks/{hook}/run', [\App\Http\Controllers\Admin\DeployHookController::class, 'run'])->name('hooks.run');
        Route::post('deploy-hooks/{hook}/promote', [\App\Http\Controllers\Admin\DeployHookController::class, 'promote'])->name('hooks.promote');
        Route::post('firewall/ban', [\App\Http\Controllers\Admin\ServerSecurityController::class, 'ban'])->name('firewall.ban');
        Route::post('firewall/unban', [\App\Http\Controllers\Admin\ServerSecurityController::class, 'unban'])->name('firewall.unban');
        Route::post('firewall/harden', [\App\Http\Controllers\Admin\ServerSecurityController::class, 'harden'])->name('firewall.harden');
        Route::post('ssh/keys', [\App\Http\Controllers\Admin\ServerSecurityController::class, 'keyStore'])->name('ssh.store');
        Route::delete('ssh/keys', [\App\Http\Controllers\Admin\ServerSecurityController::class, 'keyDestroy'])->name('ssh.destroy');
        Route::post('ssh/alerts', [\App\Http\Controllers\Admin\ServerSecurityController::class, 'alerts'])->name('ssh.alerts');
        Route::post('databases', [\App\Http\Controllers\Admin\ServerSecurityController::class, 'databaseStore'])->name('databases.store');
        Route::post('cron', [\App\Http\Controllers\Admin\ToolsController::class, 'cronStore'])->name('cron.store');
        Route::post('cron/mail', [\App\Http\Controllers\Admin\ToolsController::class, 'cronMail'])->name('cron.mail');
        Route::post('cron/{key}/toggle', [\App\Http\Controllers\Admin\ToolsController::class, 'cronToggle'])->where('key', '[a-f0-9]{12}')->name('cron.toggle');
        Route::post('cron/{key}/track', [\App\Http\Controllers\Admin\ToolsController::class, 'cronTrack'])->where('key', '[a-f0-9]{12}')->name('cron.track');
        Route::delete('cron/{key}', [\App\Http\Controllers\Admin\ToolsController::class, 'cronDestroy'])->where('key', '[a-f0-9]{12}')->name('cron.destroy');
        Route::post('disk/refresh', [\App\Http\Controllers\Admin\ToolsController::class, 'diskRefresh'])->name('disk.refresh');
        Route::post('logs/search', [\App\Http\Controllers\Admin\ToolsController::class, 'logSearch'])->name('logs.search');
        Route::put('env', [\App\Http\Controllers\Admin\ToolsController::class, 'envUpdate'])->name('env.update');
        Route::post('env/restore', [\App\Http\Controllers\Admin\ToolsController::class, 'envRestore'])->name('env.restore');
        Route::post('queue-workers', [\App\Http\Controllers\Admin\ToolsController::class, 'workerStore'])->name('workers.store');
        Route::delete('queue-workers/{id}', [\App\Http\Controllers\Admin\ToolsController::class, 'workerDestroy'])->whereNumber('id')->name('workers.destroy');
        Route::post('passwords', [\App\Http\Controllers\Admin\AccessController::class, 'store'])->name('passwords.store');
        Route::delete('passwords/{name}', [\App\Http\Controllers\Admin\AccessController::class, 'destroy'])->where('name', '[a-z0-9][a-z0-9_-]{0,47}')->name('passwords.destroy');
        Route::post('passwords/{name}/users', [\App\Http\Controllers\Admin\AccessController::class, 'userStore'])->where('name', '[a-z0-9][a-z0-9_-]{0,47}')->name('passwords.users.store');
        Route::delete('passwords/{name}/users', [\App\Http\Controllers\Admin\AccessController::class, 'userDestroy'])->where('name', '[a-z0-9][a-z0-9_-]{0,47}')->name('passwords.users.destroy');
        Route::match(['post', 'delete'], 'sites/{site}/auth', [\App\Http\Controllers\Admin\AccessController::class, 'site'])->name('sites.auth');
        Route::put('metrics/alerts', [\App\Http\Controllers\Admin\HealthController::class, 'alerts'])->name('health.alerts');
        Route::post('app-errors/toggle', [\App\Http\Controllers\Admin\HealthController::class, 'errorsToggle'])->name('health.errors.toggle');
        Route::post('app-errors/mute', [\App\Http\Controllers\Admin\HealthController::class, 'errorsMute'])->name('health.errors.mute');
        Route::post('app-errors/clear', [\App\Http\Controllers\Admin\HealthController::class, 'errorsClear'])->name('health.errors.clear');
        Route::delete('app-errors/{id}', [\App\Http\Controllers\Admin\HealthController::class, 'errorsDestroy'])->whereNumber('id')->name('health.errors.destroy');
        Route::post('packages/{action}', [\App\Http\Controllers\Admin\HealthController::class, 'apt'])->whereIn('action', ['refresh', 'security', 'all'])->name('health.apt');
        Route::post('backups/verify', [\App\Http\Controllers\Admin\HealthController::class, 'verify'])->name('backups.verify');
        Route::post('php', [\App\Http\Controllers\Admin\PhpController::class, 'installNew'])->name('php.install.new');
        Route::post('php/{version}/install', [\App\Http\Controllers\Admin\PhpController::class, 'install'])->where('version', '7\.4|8\.[0-5]')->name('php.install');
        Route::post('php/{version}/extension', [\App\Http\Controllers\Admin\PhpController::class, 'extension'])->where('version', '7\.4|8\.[0-5]')->name('php.extension');
        Route::post('php/{version}/cli', [\App\Http\Controllers\Admin\PhpController::class, 'cli'])->where('version', '7\.4|8\.[0-5]')->name('php.cli');
        Route::delete('php/{version}', [\App\Http\Controllers\Admin\PhpController::class, 'remove'])->where('version', '7\.4|8\.[0-5]')->name('php.remove');
        Route::post('sites/{site}/php', [\App\Http\Controllers\Admin\PhpController::class, 'site'])->name('sites.php');
        Route::post('ftp/setup', [\App\Http\Controllers\Admin\AccessController::class, 'ftpSetup'])->name('ftp.setup');
        Route::post('ftp', [\App\Http\Controllers\Admin\AccessController::class, 'ftpStore'])->name('ftp.store');
        Route::put('ftp', [\App\Http\Controllers\Admin\AccessController::class, 'ftpUpdate'])->name('ftp.update');
        Route::delete('ftp', [\App\Http\Controllers\Admin\AccessController::class, 'ftpDestroy'])->name('ftp.destroy');
        Route::post('sites/{site}/purge', [\App\Http\Controllers\Admin\ToolsController::class, 'purgeSite'])->name('sites.purge');
        Route::post('dns/{zone}/purge', [\App\Http\Controllers\Admin\ToolsController::class, 'purgeZone'])->where('zone', '[a-f0-9]{32}')->name('dns.purge');
        Route::post('backups/run', [\App\Http\Controllers\Admin\BackupController::class, 'run'])->name('backups.run');
        Route::post('backups/restore', [\App\Http\Controllers\Admin\BackupController::class, 'restore'])->name('backups.restore');
        Route::put('backups/settings', [\App\Http\Controllers\Admin\BackupController::class, 'settings'])->name('backups.settings');
        Route::get('account/security', [\App\Http\Controllers\Admin\SecurityController::class, 'show'])->name('security.show');
        Route::post('account/security/totp', [\App\Http\Controllers\Admin\SecurityController::class, 'setup'])->name('security.setup');
        Route::post('account/security/totp/confirm', [\App\Http\Controllers\Admin\SecurityController::class, 'confirm'])->name('security.confirm');
        Route::post('account/security/recovery', [\App\Http\Controllers\Admin\SecurityController::class, 'recovery'])->name('security.recovery');
        Route::post('account/security/totp/disable', [\App\Http\Controllers\Admin\SecurityController::class, 'disable'])->name('security.disable');
        Route::put('account/security/telegram', [\App\Http\Controllers\Admin\SecurityController::class, 'telegram'])->name('security.telegram');
        Route::post('telegram/test', [\App\Http\Controllers\Admin\TelegramController::class, 'test'])->name('telegram.test');
        Route::post('telegram/reconnect', [\App\Http\Controllers\Admin\TelegramController::class, 'reconnect'])->name('telegram.reconnect');
        Route::post('telegram/alerts', [\App\Http\Controllers\Admin\TelegramController::class, 'alerts'])->name('telegram.alerts');
        Route::delete('telegram/admins/{admin}', [\App\Http\Controllers\Admin\TelegramController::class, 'unlink'])->name('telegram.unlink');
    });
});
