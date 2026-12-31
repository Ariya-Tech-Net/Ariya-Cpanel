<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// Local development only: a SQLite copy of Postfix's mailserver schema, so the
// Email screens work without the server. Production uses the real MySQL tables.
Artisan::command('panel:dev-mail-db', function () {
    $path = database_path('mail.sqlite');
    @unlink($path);
    touch($path);
    $db = DB::connection('mail');
    $db->statement('CREATE TABLE virtual_domains (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50) NOT NULL)');
    $db->statement('CREATE TABLE virtual_users (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL REFERENCES virtual_domains(id) ON DELETE CASCADE, password VARCHAR(106) NOT NULL, email VARCHAR(100) NOT NULL UNIQUE)');
    $db->statement('CREATE TABLE virtual_aliases (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL REFERENCES virtual_domains(id) ON DELETE CASCADE, source VARCHAR(100) NOT NULL, destination VARCHAR(100) NOT NULL)');
    $db->table('virtual_domains')->insert([['name' => 'example.com'], ['name' => 'demo-shop.com']]);
    $db->table('virtual_users')->insert([
        ['domain_id' => 1, 'email' => 'info@example.com', 'password' => crypt('x', '$6$demo$')],
        ['domain_id' => 1, 'email' => 'sales@example.com', 'password' => crypt('x', '$6$demo$')],
    ]);
    $db->table('virtual_aliases')->insert([['domain_id' => 1, 'source' => 'hello@example.com', 'destination' => 'info@example.com']]);
    $this->info("Created {$path}");
})->purpose('Create a local SQLite copy of the mail schema (development only)');

// ---- Updates --------------------------------------------------------------------
// Hourly: is there a newer version on the git remote? (the banner reads this)
Artisan::command('panel:check-update', function (App\Services\Updater $updater) {
    $c = $updater->check(true);
    $this->info($c['error'] ?? ($c['available'] ? "Update available: {$c['version']} ({$c['behind']} commit(s))" : 'Up to date.'));
    try {
        if ($msg = $updater->syncHelper()) {
            $this->info($msg);
        }
    } catch (Throwable $e) {
        $this->warn('Root helper: ' . $e->getMessage());
    }
})->purpose('Check the git remote for a newer panel version, and bring the root helper in line');

// Runs server/update.sh --auto (git pull + deploy). Started detached by the Update
// button, or nightly with --auto when Updates → Automatic updates is on.
Artisan::command('panel:update {--by=} {--auto}', function (App\Services\Updater $updater, App\Services\Settings $settings) {
    if ($this->option('auto')) {
        if ($settings->get('auto_update', '1') !== '1') {
            return $this->info('Automatic updates are off.');
        }
        if (! $updater->check(true)['available']) {
            return $this->info('Up to date.');
        }
        if ($updater->state()['status'] === 'running') {
            return $this->info('An update is already running.');
        }
        $updater->writeState(['status' => 'running', 'started_at' => now()->toIso8601String(), 'from' => config('panel.version'), 'by' => null]);
        file_put_contents($updater->logFile(), '');
    }

    // Loaded now: composer replaces vendor/ while the update runs.
    class_exists(App\Models\ActivityLog::class);
    class_exists(App\Services\Activity::class);
    $by = $this->option('by') ? (int) $this->option('by') : null;
    $state = $updater->state();
    $state['pid'] = getmypid();
    $updater->writeState($state);

    $log = fopen($updater->logFile(), 'a');
    $started = hrtime(true);
    if ($updater->fake()) {
        // Local development: a believable run, nothing is touched.
        [$from, $to] = [config('panel.version'), $updater->demoNext()];
        foreach (["▶ Ariya cPanel {$from}", "  3 new commit(s):", "    f3e9a21 Sites: bulk SSL renew", "    8c41d07 Email: per-account quota",
            "    2b7e5f4 Faster DNS checks", "▶ Root helper is current.", "▶ Deploying…", "   INFO  Running migrations.", "api   200", "panel 200", "✔ Ariya cPanel {$to} (was {$from})"] as $line) {
            fwrite($log, $line . "\n");
            fflush($log);
            usleep(400_000);
        }
        fclose($log);
        $updater->writeState(['status' => 'succeeded', 'started_at' => $state['started_at'] ?? null, 'finished_at' => now()->toIso8601String(),
            'from' => $from, 'to' => $to, 'by' => $by]);
        App\Services\Activity::as($by);
        App\Services\Activity::trace('server/update.sh --auto', true, (string) file_get_contents($updater->logFile()), 4400);
        App\Services\Activity::log('panel.update', "{$from} → {$to}", true);

        return $this->info('Simulated update done.');
    }
    $process = new Symfony\Component\Process\Process(['bash', $updater->root() . '/server/update.sh', '--auto'], $updater->root(), $updater->env());
    $process->setTimeout(1800);
    $ok = false;
    try {
        $process->run(function ($type, $chunk) use ($log) {
            fwrite($log, $chunk);
            fflush($log);
        });
        $ok = $process->isSuccessful();
    } catch (Throwable $e) {
        fwrite($log, "\n✘ " . $e->getMessage() . "\n");
    }
    fclose($log);

    $to = trim((string) @file_get_contents($updater->root() . '/VERSION')) ?: '?';
    $from = $state['from'] ?? '?';
    $updater->writeState(['status' => $ok ? 'succeeded' : 'failed', 'started_at' => $state['started_at'] ?? null,
        'finished_at' => now()->toIso8601String(), 'from' => $from, 'to' => $to, 'by' => $by]);
    Illuminate\Support\Facades\Cache::forget('panel.update.check');

    $output = (string) @file_get_contents($updater->logFile());
    App\Services\Activity::as($by);
    App\Services\Activity::trace('server/update.sh --auto', $ok, mb_substr($output, -60000), (int) ((hrtime(true) - $started) / 1e6));
    App\Services\Activity::log($this->option('auto') ? 'panel.auto-update' : 'panel.update', "{$from} → {$to}", $ok);
    $this->info($ok ? "Updated to {$to}." : 'Update failed — see the log.');
    app(App\Services\Telegram\Telegram::class)->notifyAdmins($ok
        ? '✅ <b>Panel updated</b> ' . e($from) . ' → <b>' . e($to) . '</b>' . ($this->option('auto') ? ' (nightly auto-update)' : '') . '.'
        : '❌ <b>Panel update ' . e($from) . ' → ' . e($to) . ' failed.</b> The panel keeps running the old version; see Settings → Updates for the log.');
})->purpose('Update the panel (git pull + deploy)');

Artisan::command('panel:uptime {--demo : local development: fill 30 days of believable history}', function (App\Services\Uptime $uptime) {
    if ($this->option('demo')) {
        abort_unless(config('panel.helper.mode') === 'fake', 1, 'Only in local development.');
        foreach (App\Models\Site::all() as $site) {
            foreach (range(29, 0) as $ago) {
                $checks = 1440;
                $up = $checks - (crc32($site->domain . $ago) % 9 === 0 ? crc32($ago . $site->domain) % 40 : 0);
                Illuminate\Support\Facades\DB::table('uptime_days')->updateOrInsert(['site_id' => $site->id, 'day' => now()->subDays($ago)->toDateString()],
                    ['checks' => $checks, 'up' => $up, 'ms_total' => $up * (80 + crc32($site->domain) % 200)]);
            }
            foreach (range(1, 60) as $m) {
                Illuminate\Support\Facades\DB::table('uptime_checks')->insert(['site_id' => $site->id, 'ok' => true, 'status' => 200,
                    'ms' => 80 + crc32($site->domain . $m) % 200, 'checked_at' => now()->subMinutes($m)]);
            }
            $site->forceFill(['uptime_state' => 'up', 'uptime_since' => now()->subDays(6)->subHours(4), 'uptime_fails' => 0])->saveQuietly();
        }

        return $this->info('Demo uptime history written.');
    }
    foreach ($uptime->check() as $r) {
        $this->line(($r['ok'] ? '✔ ' : '✘ ') . $r['site'] . ' ' . ($r['status'] ?? '') . ' ' . ($r['ms'] ?? '') . ' ' . ($r['error'] ?? ''));
    }
})->purpose('Check every monitored site (uptime)');

Artisan::command('panel:backup {--trigger=manual} {--target=} {--restore=} {--admin=}', function (App\Services\Backups $backups) {
    $admin = $this->option('admin') ? (int) $this->option('admin') : null;
    if ($admin) {
        App\Services\Activity::as($admin);
    }
    $state = $backups->state();
    $backups->writeState(['running' => true, 'pid' => getmypid(), 'trigger' => $this->option('trigger'), 'target' => $this->option('target'),
        'restore' => $this->option('restore'), 'started_at' => now()->toIso8601String(), 'log' => $state['running'] ? $state['log'] : []]);
    try {
        if ($file = $this->option('restore')) {
            $backups->restore($file, $admin);
        } else {
            $backups->run($this->option('trigger'), $this->option('target') ?: null, $admin);
        }
    } finally {
        $state = $backups->state();
        $state['running'] = false;
        $state['finished_at'] = now()->toIso8601String();
        $backups->writeState($state);
    }
    $this->line(implode("\n", $backups->state()['log']));
})->purpose('Back up every project (or one, or restore an archive)');

Artisan::command('panel:pma {--domains=} {--by=}', function (App\Services\PhpMyAdmin $pma, App\Services\ServerHelper $helper) {
    if ($this->option('by')) {
        App\Services\Activity::as((int) $this->option('by'));
    }
    $state = $pma->state();
    $state = ['running' => true, 'pid' => getmypid(), 'lines' => []] + $state;
    $say = function (string $line) use (&$state, $pma) {
        $state['lines'][] = $line;
        $pma->writeState($state);
        $this->line($line);
    };
    $ok = true;
    try {
        if (! $pma->status(true)['installed']) {
            $say('Downloading phpMyAdmin (official release, SHA-256 checked)…');
            $r = $helper->call('pma', ['install'], null, 900);
            $pma->rememberPassword($r['password'] ?? null);
            App\Services\Activity::log('pma.install', 'phpMyAdmin ' . ($r['version'] ?? ''), true, $r['root'] ?? null);
            $say('✔ phpMyAdmin ' . ($r['version'] ?? '') . ' installed in ' . ($r['root'] ?? '?'));
            $pma->status(true);
        } elseif (! $pma->status()['gate']) {
            $pma->rememberPassword($helper->call('pma', ['gate'])['password'] ?? null);
        }
        foreach (array_filter(explode(',', (string) $this->option('domains'))) as $domain) {
            $say('▶ ' . App\Services\PhpMyAdmin::PREFIX . $domain . '…');
            $line = $pma->ensureSite($domain);
            $ok = $ok && str_contains($line, 'ready');
            $say((str_contains($line, 'ready') ? '✔ ' : '✘ ') . $line);
        }
    } catch (Throwable $e) {
        $ok = false;
        $say('✘ ' . $e->getMessage());
    }
    $state['running'] = false;
    $state['status'] = $ok ? 'succeeded' : 'failed';
    $pma->writeState($state);
    app(App\Services\Telegram\Telegram::class)->notifyAdmins(($ok ? '🗄 <b>phpMyAdmin</b> ready' : '⚠️ <b>phpMyAdmin</b> finished with problems') . "\n"
        . e(implode("\n", array_slice($state['lines'], -10))));
})->purpose('Install phpMyAdmin and add pma.<domain> sites');

Artisan::command('panel:telegram-watch', function (App\Services\Telegram\Alerts $alerts) {
    foreach ($alerts->run() as $line) {
        $this->line($line);
    }
})->purpose('Send Telegram alerts: expiring certificates, failed services and apps, full disk, updates');

Illuminate\Support\Facades\Schedule::command('panel:check-update')->hourlyAt(17)->withoutOverlapping();
// Nightly backups at the time set on the Backups page (read when the scheduler runs).
try {
    $backupAt = app(App\Services\Backups::class);
    Illuminate\Support\Facades\Schedule::command('panel:backup --trigger=nightly')->dailyAt($backupAt->time())
        ->when(fn () => $backupAt->enabled() && ! $backupAt->state()['running'])->runInBackground()->withoutOverlapping(720);
} catch (Throwable) {
    // not migrated yet
}
Illuminate\Support\Facades\Schedule::command('panel:uptime')->everyMinute()->withoutOverlapping(5);
Illuminate\Support\Facades\Schedule::command('panel:telegram-watch')->everyTenMinutes()->withoutOverlapping(15);
Illuminate\Support\Facades\Schedule::command('panel:update --auto')->dailyAt('04:23')->withoutOverlapping(120);

// ---- Deploy scripts (all.sh) ------------------------------------------------------
// Started detached by Run / Run all on the Deploy scripts screen; runs the queue one
// script at a time and records each result in the activity log.
Artisan::command('panel:run-scripts {--by=}', function (App\Services\DeployScripts $scripts) {
    $by = $this->option('by') ? (int) $this->option('by') : null;
    $state = $scripts->state();
    $state['pid'] = getmypid();
    $scripts->writeState($state);

    while ($id = array_shift($state['queue'])) {
        $script = $scripts->find($id);
        if (! $script) {
            $state['results'][$id] = ['status' => 'failed', 'message' => 'The script is gone.', 'finished_at' => now()->toIso8601String()];
            continue;
        }
        $state['current'] = $id;
        $state['results'][$id] = ['status' => 'running', 'started_at' => now()->toIso8601String()];
        $scripts->writeState($state);

        $r = $scripts->run($script);

        $state['results'][$id] = ['status' => $r['ok'] ? 'succeeded' : 'failed', 'started_at' => $state['results'][$id]['started_at'],
            'finished_at' => now()->toIso8601String(), 'ms' => $r['ms'], 'exit' => $r['code'], 'by' => $by];
        $state['current'] = null;
        $scripts->writeState($state);

        App\Services\Activity::as($by);
        App\Services\Activity::trace("cd {$script['dir']} && bash all.sh", $r['ok'], preg_replace('/^\$ [^\n]*\n/', '', $scripts->log($id, 60000)), $r['ms']);
        App\Services\Activity::log('script.run', $script['project'], $r['ok'], $r['ok'] ? null : "exit code {$r['code']}");
        $this->info(($r['ok'] ? '✔ ' : '✘ ') . $script['project']);
        $tail = implode("\n", array_slice(explode("\n", trim($scripts->log($id, 20000))), -8));
        $hook = App\Models\DeployHook::query()->where('script_id', $id)->first();
        $from = $hook && $hook->last_at && $hook->last_at->gt(now()->subHours(2)) && $hook->last_status === 'started' && $hook->last_event !== 'manual'
            ? "\n" . e(($hook->last_event === 'promote' ? '⬆️ ' : '📥 ') . ($hook->last_message ?? '')) . ($hook->last_commit ? ' <code>' . substr($hook->last_commit, 0, 8) . '</code>' : '') : '';
        app(App\Services\Telegram\Telegram::class)->notifyAdmins(($r['ok'] ? '✅' : '❌') . ' <b>' . e($script['project']) . '</b> '
            . ($r['ok'] ? 'deployed' : "deploy failed (exit {$r['code']})") . ' on <b>' . e(App\Services\DeployHooks::host()) . '</b> in ' . round($r['ms'] / 1000) . ' s'
            . $from . "\n<pre>" . e(mb_substr($tail, -1500)) . '</pre>');
    }
    $state['running'] = false;
    $scripts->writeState($state);
})->purpose('Run the queued deploy scripts (all.sh)');

Artisan::command('panel:webmail {--install} {--mail=} {--by=}', function () {
    // --mail=off: webmail sites off, mail services stopped, Roundcube removed (data kept).
    // --mail=on:  mail services started, then Roundcube back and its sites on.
    // Otherwise:  install Roundcube (--install), then a webmail site for every mail.<domain>.
    $webmail = app(\App\Services\Webmail::class);
    $helper = app(\App\Services\ServerHelper::class);
    \App\Services\Activity::as($this->option('by') ? (int) $this->option('by') : null);
    $mail = $this->option('mail');
    $state = ['running' => true, 'pid' => getmypid(), 'install' => (bool) $this->option('install'), 'mail' => $mail, 'lines' => [], 'started_at' => now()->toIso8601String()];
    $say = function (string $line) use (&$state, $webmail) {
        $state['lines'][] = $line;
        $webmail->writeState($state);
        $this->line($line);
    };
    $webmail->writeState($state);

    try {
        if ($mail === 'off') {
            $say('Turning the mail service off — mailboxes, accounts and databases are kept.');
            foreach ($webmail->toggleSites(false) as $line) {
                $say($line);
            }
            $r = $helper->call('mail-service', ['off'], null, 900);
            foreach ($r['steps'] ?? [] as $line) {
                $say($line);
            }
            \App\Services\Activity::log('mail.service', 'off', true, implode("\n", $state['lines']));
        } else {
            if ($mail === 'on') {
                $say('Turning the mail service on…');
                $r = $helper->call('mail-service', ['on'], null, 300);
                foreach ($r['steps'] ?? [] as $line) {
                    $say($line);
                }
            }
            if (($this->option('install') || $mail === 'on') && ! $webmail->status(true)['installed']) {
                $say('Installing Roundcube from the system packages (a few minutes)…');
                $r = $helper->call('webmail', ['install'], null, 1300);
                \App\Services\Activity::log('webmail.install', 'roundcube', true, 'Roundcube ' . ($r['version'] ?? '') . "\n" . ($r['output'] ?? ''));
                $say('✔ Roundcube ' . ($r['version'] ?? '') . ' installed.');
            }
            $webmail->status(true);
            foreach ($webmail->toggleSites(true) as $line) {
                $say($line);
            }
            foreach ($webmail->missing() as $domain) {
                $say($webmail->ensureSite($domain));
            }
            if ($mail === 'on') {
                \App\Services\Activity::log('mail.service', 'on', true, implode("\n", $state['lines']));
            }
        }
        $say('Done.');
        $state['status'] = 'succeeded';
    } catch (\Throwable $e) {
        \App\Services\Activity::log($mail ? 'mail.service' : 'webmail.install', $mail ?: 'roundcube', false, $e->getMessage());
        $say('✘ ' . mb_substr($e->getMessage(), 0, 1500));
        $state['status'] = 'failed';
    }
    $webmail->status(true);
    \Illuminate\Support\Facades\Cache::forget('panel.mail-service');
    $state['running'] = false;
    $state['finished_at'] = now()->toIso8601String();
    $webmail->writeState($state);
})->purpose('Webmail and the mail service: install Roundcube and add mail.<domain> sites, or turn mail on/off');

Artisan::command('panel:disk', function (App\Services\ServerHelper $helper) {
    try {
        $r = $helper->call('disk-usage', [], null, 1800);
        file_put_contents(storage_path('app/disk.json'), json_encode($r));
        $this->info('Measured ' . count($r['projects']) . ' projects.');
        $pct = $r['disk']['size'] ? $r['disk']['used'] / $r['disk']['size'] * 100 : 0;
        if ($pct >= 90 && ! cache('panel.disk.warned')) {
            cache()->put('panel.disk.warned', true, now()->addDay());
            app(App\Services\Telegram\Telegram::class)->notifyAdmins('⚠️ Disk ' . round($pct) . '% full on ' . parse_url((string) config('app.url'), PHP_URL_HOST) . ' — ' . Illuminate\Support\Number::fileSize($r['disk']['free'], 1) . ' free.');
        }
    } finally {
        cache()->forget('panel.disk.running');
    }
})->purpose('Measure disk usage per project (Tools → Disk usage)');

Schedule::command('panel:disk')->dailyAt('04:10')->withoutOverlapping()->runInBackground();

Artisan::command('panel:ssh-watch', function (App\Services\ServerHelper $helper, App\Services\Settings $settings) {
    $mode = $settings->get('ssh_alert', 'new');
    $since = (int) cache('panel.ssh.since', now()->subMinutes(5)->timestamp);
    $logins = $helper->call('ssh-logins', [(string) $since], null, 60)['logins'];
    $known = json_decode((string) $settings->get('ssh_known_ips', '[]'), true) ?: [];
    $first = $known === [];
    $last = $since;
    foreach ($logins as $l) {
        if ($l['at'] <= $since) {
            continue;
        }
        $last = max($last, $l['at']);
        $new = ! in_array($l['ip'], $known, true);
        if ($new) {
            $known[] = $l['ip'];
        }
        if ($mode === 'off' || ($mode === 'new' && (! $new || $first))) {
            continue;
        }
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        app(App\Services\Telegram\Telegram::class)->notifyAdmins(($new ? '🔑 <b>SSH sign-in from a new IP</b>' : '🔑 SSH sign-in')
            . "\n<b>" . e($l['user']) . '</b> from <code>' . e($l['ip']) . '</code> (' . ($l['method'] === 'publickey' ? 'key' : e($l['method'])) . ') on ' . e($host)
            . "\n" . Illuminate\Support\Carbon::createFromTimestamp($l['at'])->format('D j M H:i:s')
            . ($new ? "\n\nNot you? Remove unknown keys in Security → SSH access and change the passwords." : ''));
    }
    $settings->set('ssh_known_ips', json_encode(array_slice($known, -500)));
    cache()->forever('panel.ssh.since', $last);
})->purpose('Telegram alert on SSH sign-ins (Security → SSH access)');

Schedule::command('panel:ssh-watch')->everyMinute()->withoutOverlapping()->runInBackground();

Artisan::command('panel:deploy-hooks', function (App\Services\DeployHooks $hooks) {
    $n = $hooks->runPending();
    if ($n) {
        $this->info("Started {$n} waiting deploy(s).");
    }
})->purpose('Start pushes that arrived while another build ran');

Schedule::command('panel:deploy-hooks')->everyMinute()->withoutOverlapping()->runInBackground();

Artisan::command('panel:ftp {--by=}', function (App\Services\ServerHelper $helper) {
    // Install Pure-FTPd if missing (apt), then turn on the panel's PureDB accounts.
    App\Services\Activity::as($this->option('by') ? (int) $this->option('by') : null);
    try {
        $installed = $helper->call('ftp', ['status'])['installed'] ?? false;
        $r = $helper->call('ftp', [$installed ? 'setup' : 'install'], null, 1200);
        $ok = true;
        $note = 'fail2ban jail: ' . ($r['jail'] ?? '?');
    } catch (Throwable $e) {
        $ok = false;
        $note = $e->getMessage();
    } finally {
        cache()->forget('panel.ftp.installing');
    }
    App\Services\Activity::log('ftp.setup', 'Pure-FTPd', $ok, $note);
    $this->info(($ok ? '✔ ' : '✘ ') . $note);
    app(App\Services\Telegram\Telegram::class)->notifyAdmins(($ok ? '📂 <b>FTP accounts</b> are on' : '⚠️ <b>FTP setup</b> failed') . ' on <b>' . e(App\Services\DeployHooks::host()) . "</b>\n" . e(mb_substr($note, 0, 800)));
})->purpose('Install or turn on FTP accounts (Pure-FTPd, PureDB)');

Artisan::command('panel:php {--action=} {--php=} {--ext=} {--by=}', function (App\Services\ServerHelper $helper) {
    // install (or repair) a PHP version with Laravel's extensions, add one extension, or remove a version.
    App\Services\Activity::as($this->option('by') ? (int) $this->option('by') : null);
    $action = (string) $this->option('action');
    $v = (string) $this->option('php');
    $label = ['install' => "PHP {$v} install", 'ext' => 'PHP ' . $v . ' ' . $this->option('ext'), 'remove' => "PHP {$v} removal"][$action] ?? $action;
    try {
        $args = $action === 'ext' ? ['ext', $v, (string) $this->option('ext')] : [$action, $v];
        $r = $helper->call('php', $args, null, 1800);
        $ok = true;
        $note = match ($action) {
            'install' => 'Ready: ' . ($r['socket'] ?? '') . ($r['copied'] ? '; copied ' . implode(', ', $r['copied']) : '') . ($r['extras'] ? '; also ' . implode(', ', $r['extras']) : ''),
            'remove' => 'Removed ' . count($r['removed'] ?? []) . ' packages',
            default => 'Installed',
        };
    } catch (Throwable $e) {
        $ok = false;
        $note = $e->getMessage();
    } finally {
        cache()->forget('panel.php.job');
    }
    App\Services\Activity::log('php.' . $action, "PHP {$v}", $ok, $note);
    $this->info(($ok ? '✔ ' : '✘ ') . $note);
    app(App\Services\Telegram\Telegram::class)->notifyAdmins(($ok ? '🐘 <b>' . e($label) . '</b> done' : '⚠️ <b>' . e($label) . '</b> failed') . ' on <b>' . e(App\Services\DeployHooks::host()) . "</b>\n" . e(mb_substr($note, 0, 800)));
})->purpose('Install a PHP version or extension, or remove a version (apt, in the background)');

// ---- Server graphs, app errors, system updates, restore tests ----------------------
Artisan::command('panel:metrics', function (App\Services\Metrics $metrics) {
    $metrics->record();
})->purpose('Record CPU, memory, disk, load and traffic (one sample a minute, kept 8 days)');
Schedule::command('panel:metrics')->everyMinute()->withoutOverlapping(2)->runInBackground();

Artisan::command('panel:log-watch', function (App\Services\AppErrors $errors) {
    foreach ([...$errors->scan(), ...(now()->minute % 10 === 3 ? $errors->flush() : [])] as $line) {
        $this->line($line);
    }
})->purpose('Watch the hosted Laravel apps\' logs for errors and tell Telegram');
Schedule::command('panel:log-watch')->everyMinute()->withoutOverlapping(5)->runInBackground();

Artisan::command('panel:apt {--action=} {--by=}', function (App\Services\ServerHelper $helper) {
    App\Services\Activity::as($this->option('by') ? (int) $this->option('by') : null);
    $action = (string) $this->option('action');
    try {
        $r = $action === 'refresh' ? $helper->call('apt', ['refresh'], null, 1200) : $helper->call('apt', ['upgrade', $action], null, 3700);
        $ok = true;
        $note = $action === 'refresh'
            ? count(array_filter($r['packages'], fn ($p) => $p['security'])) . ' security and ' . count($r['packages']) . ' updates in all waiting'
            : count($r['upgraded']) . ' packages updated' . ($r['upgraded'] ? ': ' . implode(', ', array_slice($r['upgraded'], 0, 12)) . (count($r['upgraded']) > 12 ? '…' : '') : '')
                . ($r['reboot'] ? '. A restart is needed for the new kernel or libraries.' : '.');
    } catch (Throwable $e) {
        [$ok, $note] = [false, $e->getMessage()];
    } finally {
        cache()->forget('panel.apt.job');
    }
    App\Services\Activity::log('apt.' . $action, 'System updates', $ok, $note);
    $this->info(($ok ? '✔ ' : '✘ ') . $note);
    if ($action !== 'refresh' || ! $ok) {
        app(App\Services\Telegram\Telegram::class)->notifyAdmins(($ok ? '📦 <b>System updates</b> done' : '⚠️ <b>System updates</b> failed') . ' on <b>' . e(App\Services\DeployHooks::host()) . "</b>\n" . e(mb_substr($note, 0, 900)));
    }
})->purpose('Check for or install Ubuntu package updates (in the background)');

Artisan::command('panel:backup-verify {--file=} {--by=}', function (App\Services\ServerHelper $helper) {
    App\Services\Activity::as($this->option('by') ? (int) $this->option('by') : null);
    $results = cache('backup.verify', []);
    try {
        if ($file = (string) $this->option('file')) {
            $files = [$file];
        } else {
            // The newest archive of each kind, per project.
            $files = collect($helper->call('backup-list')['files'] ?? [])->pluck('file')
                ->groupBy(fn ($f) => preg_replace('#^[^/]+/#', '', $f))->map(fn ($g) => $g->sort()->last())->values()->all();
        }
        $lines = [];
        $failed = 0;
        foreach ($files as $f) {
            try {
                $r = $helper->call('backup-verify', [$f], null, 7200);
                $note = $r['kind'] === 'database' ? "loads: {$r['tables']} tables, " . number_format($r['rows']) . " rows ({$r['seconds']} s)" : "readable: {$r['files']} files ({$r['seconds']} s)";
                $results[$f] = ['ok' => true, 'note' => $note, 'at' => now()->toIso8601String()];
            } catch (Throwable $e) {
                $failed++;
                $note = $e->getMessage();
                $results[$f] = ['ok' => false, 'note' => mb_substr($note, 0, 500), 'at' => now()->toIso8601String()];
            }
            $lines[] = ($results[$f]['ok'] ? '✅ ' : '❌ ') . basename($f) . ' — ' . $results[$f]['note'];
            $this->line(end($lines));
        }
        $ok = $failed === 0;
    } catch (Throwable $e) {
        [$ok, $lines] = [false, [$e->getMessage()]];
    } finally {
        cache()->forget('panel.verify.job');
    }
    cache()->forever('backup.verify', array_slice($results, -300, null, true));
    App\Services\Activity::log('backup.verify', $this->option('file') ?: 'latest backups', $ok, implode("\n", $lines) ?: 'No backups to test');
    if ($lines) {
        app(App\Services\Telegram\Telegram::class)->notifyAdmins(($ok ? '🧪 <b>Restore test passed</b>' : '⚠️ <b>Restore test failed</b>') . ' on <b>' . e(App\Services\DeployHooks::host()) . "</b>\n" . e(mb_substr(implode("\n", $lines), 0, 3000)));
    }
})->purpose('Test backups: load each dump into a throwaway database, read each archive');
Schedule::command('panel:backup-verify')->weeklyOn(0, '05:40')->withoutOverlapping(240)->runInBackground();
