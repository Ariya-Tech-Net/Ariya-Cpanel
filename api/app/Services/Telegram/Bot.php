<?php

namespace App\Services\Telegram;

use App\Http\Controllers\Admin\ServerController;
use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\Site;
use App\Repositories\CertificateRepository;
use App\Repositories\ServerRepository;
use App\Repositories\SiteRepository;
use App\Services\Activity;
use App\Services\DeployScripts;
use App\Services\HelperException;
use App\Services\MailDns;
use App\Services\Pm2;
use App\Services\ServerHelper;
use App\Services\Settings;
use App\Services\Updater;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The panel's Telegram admin bot.
 *
 * Only private chats that an admin linked from the panel (Settings → Telegram bot)
 * are obeyed; every other chat is told how to link and nothing else. Reading is
 * instant; anything that changes the server (certificates, restarts, deploys,
 * updates) asks "Are you sure?" first, runs as that admin and lands in the
 * Activity log like a click in the panel.
 */
class Bot
{
    /** Cloudflare's proxy ranges: a name that resolves here is proxied, which is fine. */
    private const CLOUDFLARE = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15',
        '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22'];

    private const DOMAIN = '/^(?=.{1,253}$)(\*\.)?([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    private string|int $chat;

    private ?int $messageId = null;

    private ?Admin $admin = null;

    public function __construct(
        private readonly Telegram $tg,
        private readonly Settings $settings,
        private readonly CertificateRepository $certificates,
        private readonly ServerRepository $server,
        private readonly SiteRepository $sites,
        private readonly ServerHelper $helper,
        private readonly Pm2 $pm2,
        private readonly DeployScripts $scripts,
        private readonly Updater $updater,
    ) {
    }

    // ---- entry -------------------------------------------------------------------

    public function handle(array $update): void
    {
        @set_time_limit(600);
        if (isset($update['callback_query'])) {
            $q = $update['callback_query'];
            if (! isset($q['message']['chat']['id'])) {
                return;
            }
            $this->chat = $q['message']['chat']['id'];
            $this->messageId = $q['message']['message_id'] ?? null;
            $this->tg->answer($q['id']);
            if (! $this->authorize($q['message']['chat'])) {
                return;
            }
            $this->route((string) ($q['data'] ?? 'menu'), '');

            return;
        }

        $message = $update['message'] ?? null;
        if (! $message || ! isset($message['chat']['id'])) {
            return;
        }
        $this->chat = $message['chat']['id'];
        $text = trim((string) ($message['text'] ?? ''));

        if (($message['chat']['type'] ?? '') !== 'private') {
            $this->tg->send($this->chat, 'For safety this bot only works in a private chat with an admin.');

            return;
        }
        if (preg_match('/^\/start(?:@\w+)?\s+(\S+)/', $text, $m) && ! $this->linked()) {
            $this->link($m[1], $message['from'] ?? []);

            return;
        }
        if (! $this->authorize($message['chat'])) {
            return;
        }

        [$command, $args] = array_pad(preg_split('/\s+/', $text, 2), 2, '');
        $command = strtolower(preg_replace('/@\w+$/', '', ltrim($command, '/')));
        $this->route($command ?: 'menu', trim($args));
    }

    private function linked(): bool
    {
        return Admin::query()->where('telegram_chat_id', (string) $this->chat)->exists();
    }

    private function authorize(array $chat): bool
    {
        $this->admin = Admin::query()->where('telegram_chat_id', (string) $this->chat)->first();
        if (! $this->admin || ($chat['type'] ?? 'private') !== 'private') {
            $this->tg->send($this->chat, "🔐 <b>This chat is not linked to an admin of the panel.</b>\n\n"
                . 'Open the panel → <b>Settings → Telegram bot</b> and press <b>Link my Telegram</b>. '
                . 'The link it gives you connects this chat.' . "\n\nChat id: <code>" . Telegram::e((string) $this->chat) . '</code>');

            return false;
        }
        Activity::as($this->admin->id);

        return true;
    }

    private function link(string $code, array $from): void
    {
        $adminId = Cache::pull('tg.link.' . $code);
        $admin = $adminId ? Admin::query()->find($adminId) : null;
        if (! $admin) {
            $this->tg->send($this->chat, '⌛ That link is used or expired. Make a new one in the panel: Settings → Telegram bot → Link my Telegram.');

            return;
        }
        $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')) . (isset($from['username']) ? " (@{$from['username']})" : '');
        $admin->forceFill(['telegram_chat_id' => (string) $this->chat, 'telegram_name' => $name ?: null, 'telegram_linked_at' => now()])->save();
        Activity::as($admin->id);
        Activity::log('telegram.link', $admin->email, true, "chat {$this->chat} {$name}");
        $this->admin = $admin;
        $this->tg->send($this->chat, '✅ <b>Linked.</b> This chat now controls the panel as <b>' . Telegram::e($admin->name) . '</b>. '
            . "You'll also get alerts here: expiring certificates, failed services and apps, finished deploys and updates, sign-ins.");
        $this->menu();
    }

    // ---- routing ------------------------------------------------------------------

    private function route(string $command, string $args): void
    {
        [$name, $param] = array_pad(explode(':', $command, 2), 2, null);
        match ($name) {
            'start', 'menu', 'help' => $this->menu(),
            'status' => $this->status(),
            'sites' => $args !== '' ? $this->findSite($args) : $this->sitesList((int) $param),
            'site' => $param !== null ? $this->site((int) $param) : $this->findSite($args),
            'certs', 'certificates', 'ssl' => $this->certs(),
            'cert', 'issue' => $this->askIssue($args),
            'renew' => $this->askRenew($args),
            'dns' => $this->dns($args),
            'apps', 'pm2' => $this->apps(),
            'applog' => $this->appLog((int) $param),
            'services', 'svc' => $this->services(),
            'deploy' => $this->deployList(),
            'update', 'updates' => $this->updates(),
            'activity', 'log' => $this->activity(),
            'uptime' => $this->uptime(),
            'backups', 'backup' => $this->backupsList(),
            'purge' => $this->askPurge($args),
            'disk' => $this->disk(),
            'notify' => $this->toggleNotify(),
            'whoami' => $this->whoami(),
            'unlink' => $this->unlink(),
            '2fa' => $this->approveSignIn((string) $param),
            'a' => $this->confirm((string) $param),
            'y' => $this->run((string) $param),
            'n' => $this->reply('✖️ Cancelled.', [[$this->btn('⬅️ Menu', 'menu')]]),
            default => $this->reply("I don't know <code>/" . Telegram::e($name) . "</code>.\n\n" . $this->helpText(), $this->menuKeyboard()),
        };
    }

    private function menu(): void
    {
        $host = config('panel.helper.mode') === 'fake' ? 'demo-server' : (gethostname() ?: 'server');
        $this->reply('🛠 <b>Ariya Panel</b> · ' . Telegram::e($host) . ' · v' . Telegram::e(config('panel.version'))
            . "\nHi " . Telegram::e($this->admin?->name) . ", what do you need?\n\n" . $this->helpText(), $this->menuKeyboard());
    }

    private function helpText(): string
    {
        return "<b>Quick commands</b>\n"
            . "/cert <code>example.com www.example.com</code> — issue a certificate\n"
            . "/renew <code>example.com</code> — renew one\n"
            . "/site <code>example.com</code> — one site\n"
            . "/dns <code>example.com</code> — where a name points";
    }

    private function menuKeyboard(): array
    {
        return [
            [$this->btn('📊 Status', 'status'), $this->btn('🌐 Sites', 'sites:0')],
            [$this->btn('🔒 Certificates', 'certs'), $this->btn('🟢 Node apps', 'apps')],
            [$this->btn('⚙️ Services', 'services'), $this->btn('🚀 Deploy', 'deploy')],
            [$this->btn('📈 Uptime', 'uptime'), $this->btn('💾 Backups', 'backups')],
            [$this->btn('⬆️ Updates', 'update'), $this->btn('📜 Activity', 'activity')],
            [$this->btn(($this->admin?->telegram_notify ? '🔔 Alerts on' : '🔕 Alerts off'), 'notify'), ['text' => '🖥 Open panel', 'url' => $this->panelUrl()]],
        ];
    }

    // ---- read ---------------------------------------------------------------------

    private function status(): void
    {
        $this->tg->typing($this->chat);
        $live = $this->server->liveStatus();
        $status = $this->server->status(true);
        $gb = fn ($b) => number_format($b / 1024 ** 3, 1);
        $bar = function (?float $p) {
            $n = (int) round(($p ?? 0) / 10);

            return str_repeat('▰', $n) . str_repeat('▱', 10 - $n) . ' ' . ($p === null ? '—' : round($p) . '%') . ($p >= 90 ? ' ⚠️' : '');
        };
        $cpu = $live['cpu'] ?? [];
        $mem = $live['memory'] ?? [];
        $disk = $live['disk'] ?? [];

        $services = collect($status['services'] ?? [])->reject(fn ($s, $n) => ServerRepository::hiddenService($n))
            ->map(fn ($state, $n) => ($state === 'active' ? '🟢' : ($state === 'failed' ? '🔴' : '⚪')) . ' ' . $n)->implode('  ');
        try {
            $apps = collect($this->pm2->list());
            $appsLine = $apps->where('status', 'online')->count() . ' online'
                . (($down = $apps->where('status', '!=', 'online')->count()) ? " · 🔴 {$down} not running" : '');
        } catch (HelperException) {
            $appsLine = 'pm2 not reachable';
        }
        try {
            $certs = $this->certificates->all();
            $soon = collect($certs)->filter(fn ($c) => ($c['days_left'] ?? 99) <= 20)->count();
            $certLine = count($certs) . ($soon ? " · ⚠️ {$soon} expire within 20 days" : ' · all fine');
        } catch (HelperException) {
            $certLine = 'helper not reachable';
        }
        $update = $this->updater->check();

        $this->reply(implode("\n", array_filter([
            '📊 <b>' . Telegram::e(config('panel.helper.mode') === 'fake' ? 'demo-server' : gethostname()) . '</b> · ' . Telegram::e($this->settings->get('server_ip')),
            '⏱ up ' . $this->duration((int) ($live['uptime'] ?? 0)) . ' · ' . now()->format('H:i T'),
            '',
            '<b>CPU</b>   <code>' . $bar($cpu['percent'] ?? null) . '</code>' . (isset($cpu['load']) ? '  load ' . implode(' ', $cpu['load']) : ''),
            '<b>RAM</b>   <code>' . $bar($mem['percent'] ?? null) . '</code>  ' . (isset($mem['used']) ? $gb($mem['used']) . '/' . $gb($mem['total']) . ' GB' : ''),
            '<b>Disk</b>  <code>' . $bar($disk['percent'] ?? null) . '</code>  ' . (isset($disk['used']) ? $gb($disk['used']) . '/' . $gb($disk['total']) . ' GB' : ''),
            '',
            '⚙️ ' . ($services ?: Telegram::e($status['error'] ?? 'no services reported')),
            '🟢 Node apps: ' . $appsLine,
            '🔒 Certificates: ' . $certLine,
            '🌐 Sites: ' . Site::query()->count() . ' managed',
            '📦 Panel ' . Telegram::e(config('panel.version')) . ($update['available'] ? ' — <b>' . Telegram::e($update['version']) . ' available</b>' : ' — up to date'),
        ], fn ($l) => $l !== null)), [
            [$this->btn('🔁 Refresh', 'status'), $this->btn('🔒 Certificates', 'certs')],
            [$this->btn('🟢 Node apps', 'apps'), $this->btn('⬅️ Menu', 'menu')],
        ]);
    }

    private function sitesList(int $page): void
    {
        $per = 12;
        $total = Site::query()->count();
        $sites = Site::query()->orderBy('domain')->skip($page * $per)->take($per)->get();
        if (! $total) {
            $this->reply('No sites yet. Add one in the panel, or import the server\'s nginx sites there.', [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        $rows = $sites->map(fn (Site $s) => $this->btn((! $s->enabled ? '⏸ ' : ($s->ssl ? '🔒 ' : '⚪ ')) . $s->domain, 'site:' . $s->id))
            ->chunk(2)->map(fn ($c) => $c->values()->all())->values()->all();
        $nav = array_filter([
            $page > 0 ? $this->btn('◀️', 'sites:' . ($page - 1)) : null,
            ($page + 1) * $per < $total ? $this->btn('▶️', 'sites:' . ($page + 1)) : null,
        ]);
        $this->reply("🌐 <b>Sites</b> ({$total}) — page " . ($page + 1) . '/' . max(1, (int) ceil($total / $per))
            . "\n🔒 HTTPS  ⚪ no HTTPS  ⏸ disabled\nTap one for details, its certificate and its deploy script.",
            [...$rows, ...($nav ? [array_values($nav)] : []), [$this->btn('⬅️ Menu', 'menu')]]);
    }

    private function findSite(string $domain): void
    {
        $domain = strtolower(trim($domain));
        if ($domain === '') {
            $this->sitesList(0);

            return;
        }
        $site = Site::query()->where('domain', $domain)->first()
            ?? Site::query()->where('domain', 'like', '%' . str_replace(['%', '_'], '', $domain) . '%')->orderBy('domain')->first();
        $site ? $this->site($site->id) : $this->reply('No site matches <code>' . Telegram::e($domain) . '</code>.', [[$this->btn('🌐 Sites', 'sites:0')]]);
    }

    private function site(int $id): void
    {
        $site = Site::query()->with('project')->find($id);
        if (! $site) {
            $this->reply('That site is gone.', [[$this->btn('🌐 Sites', 'sites:0')]]);

            return;
        }
        $this->tg->typing($this->chat);
        $cert = $site->ssl ? $this->certificates->find($site->cert_name ?: $site->domain) : null;
        $target = match ($site->type) {
            'proxy' => 'proxy → 127.0.0.1:' . $site->proxy_port,
            'custom' => 'own nginx config',
            default => $site->type . ($site->spa ? ' (SPA)' : ''),
        };
        $script = $this->sites->deployScript($site);

        $lines = [
            '🌐 <b>' . Telegram::e($site->domain) . '</b>' . ($site->enabled ? '' : '  ⏸ disabled'),
            $site->aliases ? 'also: ' . Telegram::e(implode(', ', (array) $site->aliases)) : null,
            'Type: ' . Telegram::e($target),
            'HTTPS: ' . ($site->ssl
                ? ($cert ? $this->certBadge($cert['days_left'] ?? null) . ' ' . Telegram::e($cert['name']) . ', ' . ($cert['days_left'] ?? '?') . ' days left' : '🔒 on')
                : '⚪ not enabled'),
            $site->project ? '📁 Project: ' . Telegram::e($site->project->name) : null,
            $site->git_branch || $site->git_commit ? '🔀 Git: ' . Telegram::e(trim(($site->git_branch ?: '') . ' @ ' . substr((string) $site->git_commit, 0, 7), ' @')) : null,
            '🧭 DNS: ' . $this->pointsTo($site->domain),
            '📡 Live: ' . $this->probe(($site->ssl ? 'https://' : 'http://') . $site->domain),
            $site->monitor ? '📈 Uptime: ' . $this->uptimeLine($site) : null,
            $site->last_error ? '⚠️ ' . Telegram::e(mb_substr($site->last_error, 0, 300)) : null,
        ];

        $kb = [];
        if ($site->ssl && ! $site->isCustom()) {
            $kb[] = [$this->action('♻️ Renew certificate', 'renew', ['name' => $site->cert_name ?: $site->domain])];
        } else {
            $kb[] = [$this->action($site->isCustom() ? '🔒 Issue / expand certificate' : '🔒 Enable HTTPS', 'secure', ['site' => $site->id])];
        }
        if ($script) {
            $kb[] = [$this->action('🚀 Run ' . $script['project'] . '/all.sh', 'deploy', ['id' => $script['id']])];
        }
        $kb[] = [$this->btn('🔁 Refresh', 'site:' . $site->id), ['text' => '🌍 Open', 'url' => ($site->ssl ? 'https://' : 'http://') . $site->domain]];
        $kb[] = [['text' => '🛠 In the panel', 'url' => $this->panelUrl("/sites/{$site->id}/show")], $this->btn('⬅️ Sites', 'sites:0')];

        $this->reply(implode("\n", array_filter($lines)), $kb);
    }

    private function certs(): void
    {
        $this->tg->typing($this->chat);
        try {
            $certs = collect($this->certificates->all(true))->sortBy(fn ($c) => $c['days_left'] ?? 999)->values();
        } catch (HelperException $e) {
            $this->reply('⚠️ ' . Telegram::e($e->getMessage()), [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        $lines = $certs->map(fn ($c) => $this->certBadge($c['days_left'] ?? null) . ' <b>' . Telegram::e($c['name']) . '</b> — '
            . ($c['days_left'] ?? '?') . ' d' . (count($c['domains'] ?? []) > 1 ? ' · ' . count($c['domains']) . ' names' : ''))->take(40)->implode("\n");
        $kb = $certs->filter(fn ($c) => ($c['days_left'] ?? 99) <= 30)->take(6)
            ->map(fn ($c) => [$this->action('♻️ Renew ' . $c['name'], 'renew', ['name' => $c['name']])])->values()->all();
        $this->reply('🔒 <b>Certificates</b> (' . $certs->count() . ")\n🟢 over 30 days  🟡 30 or less  🔴 7 or less\n\n"
            . ($lines ?: 'None yet.') . "\n\nNew one: /cert <code>example.com www.example.com</code>",
            [...$kb, [$this->btn('🔁 Refresh', 'certs'), $this->btn('⬅️ Menu', 'menu')]]);
    }

    private function dns(string $args): void
    {
        $names = $this->domains($args);
        if (! $names) {
            $this->reply('Send it like: /dns <code>example.com</code>');

            return;
        }
        $this->reply('🧭 <b>DNS</b>' . "\n" . collect($names)->map(fn ($n) => '<code>' . Telegram::e($n) . '</code> → ' . $this->pointsTo($n))->implode("\n"),
            [[$this->btn('⬅️ Menu', 'menu')]]);
    }

    private function apps(): void
    {
        try {
            $apps = collect($this->pm2->list())->sortBy('name')->values();
        } catch (HelperException $e) {
            $this->reply('⚠️ ' . Telegram::e($e->getMessage()), [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        $lines = $apps->map(fn ($a) => ($a['status'] === 'online' ? '🟢' : ($a['status'] === 'errored' ? '🔴' : '⚪')) . ' <b>' . Telegram::e($a['name']) . '</b>'
            . ' · ' . round($a['memory'] / 1048576) . ' MB · ' . round($a['cpu']) . '%'
            . ($a['uptime_since'] ? ' · up ' . $this->duration(time() - $a['uptime_since']) : ' · ' . $a['status'])
            . ($a['restarts'] ? " · ↺{$a['restarts']}" : ''))->implode("\n");
        $kb = $apps->map(fn ($a) => [$this->action('🔁 ' . $a['name'], 'pm2', ['id' => $a['id'], 'do' => $a['status'] === 'online' ? 'restart' : 'start']),
            $this->btn('📜 Logs', 'applog:' . $a['id'])])->take(15)->values()->all();
        $this->reply("🟢 <b>Node apps</b> (pm2)\n\n" . ($lines ?: 'No pm2 apps.'), [...$kb, [$this->btn('🔁 Refresh', 'apps'), $this->btn('⬅️ Menu', 'menu')]]);
    }

    private function appLog(int $id): void
    {
        try {
            $app = $this->pm2->find($id);
            $logs = $app ? $this->pm2->logs($app, 30) : null;
        } catch (HelperException $e) {
            $app = null;
        }
        if (! $app) {
            $this->reply('That app is gone.', [[$this->btn('🟢 Node apps', 'apps')]]);

            return;
        }
        $tail = fn ($l) => Telegram::e(implode("\n", array_slice(array_map(fn ($x) => mb_substr($x, 0, 200), $l), -12)));
        $this->reply('📜 <b>' . Telegram::e($app['name']) . "</b>\n\n<b>errors</b>\n<pre>" . ($tail($logs['err']) ?: '—') . "</pre>\n<b>output</b>\n<pre>"
            . ($tail($logs['out']) ?: '—') . '</pre>', [[$this->btn('🔁 Refresh', 'applog:' . $id), $this->btn('⬅️ Node apps', 'apps')]]);
    }

    private function services(): void
    {
        $status = $this->server->status(true);
        $services = collect($status['services'] ?? [])->reject(fn ($s, $n) => ServerRepository::hiddenService($n));
        $lines = $services->map(fn ($state, $n) => ($state === 'active' ? '🟢' : ($state === 'failed' ? '🔴' : '⚪')) . ' <b>' . Telegram::e($n) . '</b> — '
            . Telegram::e(ServerRepository::SERVICE_LABELS[$n] ?? $n) . ($state !== 'active' ? ' (' . Telegram::e($state) . ')' : ''))->implode("\n");
        $kb = $services->keys()->filter(fn ($n) => isset(ServerController::ACTIONS[$n]))
            ->map(fn ($n) => $this->action('🔁 ' . ServerController::ACTIONS[$n] . ' ' . $n, 'service', ['name' => $n]))
            ->chunk(2)->map(fn ($c) => $c->values()->all())->values()->all();
        $this->reply("⚙️ <b>Services</b>\n\n" . ($lines ?: Telegram::e($status['error'] ?? 'No services reported.')),
            [...$kb, [$this->btn('🔁 Refresh', 'services'), $this->btn('⬅️ Menu', 'menu')]]);
    }

    private function deployList(): void
    {
        $state = $this->scripts->state();
        $list = collect($this->scripts->list());
        $last = fn ($s) => match ($state['results'][$s['id']]['status'] ?? null) {
            'succeeded' => '✅', 'failed' => '❌', 'running' => '⏳', 'queued' => '🕒', default => '▫️',
        };
        $lines = $list->map(fn ($s) => $last($s) . ' ' . Telegram::e($s['project']))->implode("\n");
        $kb = $list->take(20)->map(fn ($s) => $this->action('🚀 ' . $s['project'], 'deploy', ['id' => $s['id']]))
            ->chunk(2)->map(fn ($c) => $c->values()->all())->values()->all();
        $this->reply("🚀 <b>Deploy scripts</b> (all.sh)\n" . ($state['running'] ? "⏳ A run is in progress.\n" : '') . "\n" . ($lines ?: 'No all.sh scripts found.')
            . "\n\nTap one to run it. I'll message you when it finishes.", [...$kb, [$this->btn('🔁 Refresh', 'deploy'), $this->btn('⬅️ Menu', 'menu')]]);
    }

    private function updates(): void
    {
        $this->tg->typing($this->chat);
        $check = $this->updater->check(true);
        $state = $this->updater->state();
        if ($check['error']) {
            $this->reply('⚠️ ' . Telegram::e($check['error']), [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        if (($state['status'] ?? '') === 'running') {
            $this->reply('⏳ An update is running now. I\'ll message you when it finishes.', [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        if (! $check['available']) {
            $this->reply('✅ The panel is up to date (' . Telegram::e(config('panel.version')) . ').', [[$this->btn('🔁 Check again', 'update'), $this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        $changes = collect($check['changes'])->take(12)->map(fn ($c) => '• ' . Telegram::e($c['subject']))->implode("\n");
        $this->reply('⬆️ <b>Ariya cPanel ' . Telegram::e($check['version']) . '</b> is available — you have ' . Telegram::e(config('panel.version'))
            . " ({$check['behind']} changes)\n\n{$changes}" . ($check['helper_changed'] ? "\n\n⚠️ It changes the root helper: the update needs one sudo step on the server afterwards." : ''),
            [[$this->action('⬆️ Update now', 'update', [])], [$this->btn('⬅️ Menu', 'menu')]]);
    }

    private function backupsList(): void
    {
        $backups = app(\App\Services\Backups::class);
        $runs = $backups->history(8);
        $lines = $runs->map(fn ($r) => match ($r->status) { 'ok' => '✅', 'partial' => '⚠️', 'running' => '⏳', default => '❌' }
            . ' ' . \Illuminate\Support\Carbon::parse($r->started_at)->format('D j M H:i') . ' · ' . Telegram::e($r->trigger . ($r->target ? " {$r->target}" : ''))
            . ($r->trigger !== 'restore' ? ' · ' . \Illuminate\Support\Number::fileSize((int) $r->bytes, 1) : ''))->implode("\n");
        $state = $backups->state();
        $this->reply("💾 <b>Backups</b>\n" . ($backups->enabled() ? 'Every night at ' . $backups->time() : 'Nightly backup is <b>off</b>')
            . ' · kept ' . $backups->keepDays() . ' days' . ($backups->remote() ? ' · off-site ✔' : ' · <i>no off-site copy</i>')
            . ($state['running'] ? "\n⏳ A backup is running now." : '') . "\n\n" . ($lines ?: 'No backups yet.'),
            [...(! $state['running'] ? [[$this->action('💾 Back up everything now', 'backup', [])]] : []), [$this->btn('🔁 Refresh', 'backups'), $this->btn('⬅️ Menu', 'menu')]]);
    }

    private function uptimeLine(Site $site): string
    {
        $u = app(\App\Services\Uptime::class)->stats($site);
        if ($u['state'] === null) {
            return 'not checked yet';
        }

        return ($u['state'] === 'down' ? '🔴 down ' : '🟢 up ') . ($u['since'] ? 'for ' . $u['since']->diffForHumans(null, true) : '')
            . ($u['day_pct'] !== null ? " · {$u['day_pct']}% 24h" : '') . ($u['month_pct'] !== null ? " · {$u['month_pct']}% 30d" : '')
            . ($u['avg_ms'] ? " · {$u['avg_ms']} ms" : '');
    }

    private function uptime(): void
    {
        $uptime = app(\App\Services\Uptime::class);
        $sites = Site::query()->where('monitor', true)->where('enabled', true)->orderByRaw("case when uptime_state = 'down' then 0 else 1 end")->orderBy('domain')->get();
        $lines = $sites->take(40)->map(function (Site $s) use ($uptime) {
            $u = $uptime->stats($s);

            return ($u['state'] === 'down' ? '🔴' : ($u['state'] === 'up' ? '🟢' : '⚪')) . ' <b>' . Telegram::e($s->domain) . '</b>'
                . ($u['day_pct'] !== null ? " {$u['day_pct']}%" : '') . ($u['avg_ms'] ? " · {$u['avg_ms']} ms" : '')
                . ($u['state'] === 'down' && $u['since'] ? ' · down ' . $u['since']->diffForHumans(null, true) : '');
        })->implode("\n");
        $down = $sites->where('uptime_state', 'down')->count();
        $this->reply('📈 <b>Uptime</b> — last 24 hours, checked every minute' . "\n" . ($down ? "🔴 {$down} down\n" : "All up.\n") . "\n" . ($lines ?: 'No monitored sites.'),
            [[$this->btn('🔁 Refresh', 'uptime'), $this->btn('⬅️ Menu', 'menu')]]);
    }

    private function activity(): void
    {
        $lines = ActivityLog::query()->with('admin')->latest()->limit(12)->get()->map(fn ($l) => ($l->success ? '✅' : '❌') . ' <b>'
            . Telegram::e($l->action) . '</b> ' . Telegram::e(mb_substr((string) $l->subject, 0, 60)) . "\n     " . Telegram::e($l->admin?->name ?? 'system')
            . ' · ' . $l->created_at?->diffForHumans())->implode("\n");
        $this->reply("📜 <b>Recent activity</b>\n\n" . ($lines ?: 'Nothing yet.'), [[$this->btn('🔁 Refresh', 'activity'), $this->btn('⬅️ Menu', 'menu')]]);
    }

    private function toggleNotify(): void
    {
        $this->admin->forceFill(['telegram_notify' => ! $this->admin->telegram_notify])->save();
        $this->reply($this->admin->telegram_notify
            ? '🔔 <b>Alerts on.</b> I\'ll tell you about expiring certificates, failed services and apps, full disks, finished deploys and updates, and sign-ins.'
            : '🔕 <b>Alerts off.</b> I\'ll only answer when you ask.', $this->menuKeyboard());
    }

    private function whoami(): void
    {
        $this->reply('👤 <b>' . Telegram::e($this->admin->name) . '</b> · ' . Telegram::e($this->admin->email)
            . "\nLinked " . $this->admin->telegram_linked_at?->diffForHumans() . ' · alerts ' . ($this->admin->telegram_notify ? 'on' : 'off')
            . "\nChat id <code>" . Telegram::e((string) $this->chat) . '</code>', [[$this->btn('⬅️ Menu', 'menu')]]);
    }

    private function unlink(): void
    {
        Activity::log('telegram.unlink', $this->admin->email, true, 'from Telegram');
        $this->admin->forceFill(['telegram_chat_id' => null, 'telegram_name' => null, 'telegram_linked_at' => null])->save();
        $this->tg->send($this->chat, '👋 Unlinked. This chat can no longer control the panel. Link it again from Settings → Telegram bot.');
    }

    /** "Approve" / "Deny" on a sign-in request (two-factor by Telegram). */
    private function approveSignIn(string $param): void
    {
        [$answer, $token] = array_pad(explode(':', $param, 2), 2, '');
        $twoFactor = app(\App\Services\TwoFactor::class);
        $challenge = $twoFactor->get($token);
        if (! $challenge || $challenge['admin'] !== $this->admin->id || $challenge['status'] !== 'pending') {
            $this->reply('⌛ That sign-in request expired or was already answered.');

            return;
        }
        $challenge['status'] = $answer === 'y' ? 'approved' : 'denied';
        $twoFactor->put($token, $challenge);
        Activity::log($answer === 'y' ? 'auth.2fa-approved' : 'auth.2fa-denied', $this->admin->email, $answer === 'y', "sign-in from {$challenge['ip']} (Telegram)");
        $this->reply($answer === 'y'
            ? '✅ <b>Approved.</b> The sign-in from <code>' . Telegram::e($challenge['ip']) . '</code> goes through.'
            : '⛔ <b>Denied.</b> The sign-in from <code>' . Telegram::e($challenge['ip']) . '</code> was refused. If it was not you, change your password now.');
    }

    // ---- actions (always confirmed) -------------------------------------------------

    private function askIssue(string $args): void
    {
        $domains = $this->domains($args);
        if (! $domains) {
            $this->reply("Send the names like this:\n/cert <code>example.com www.example.com</code>\n\nThe first name is the certificate's name. "
                . 'If it is one of the panel\'s sites, HTTPS is switched on for it too.');

            return;
        }
        $site = Site::query()->where('domain', $domains[0])->first();
        $checks = collect($domains)->map(fn ($d) => '<code>' . Telegram::e($d) . '</code> → ' . $this->pointsTo($d))->implode("\n");
        $this->ask('🔒 <b>Issue a certificate?</b>' . "\n\n{$checks}\n\n" . ($site && ! $site->isCustom()
            ? 'It is the panel site <b>' . Telegram::e($site->domain) . '</b>: HTTPS will be switched on for it.'
            : 'Let\'s Encrypt checks each name over HTTP, so each must reach this server (directly or through Cloudflare).'),
            $site && count($domains) === 1 ? 'secure' : 'issue', $site && count($domains) === 1 ? ['site' => $site->id] : ['domains' => $domains]);
    }

    private function askPurge(string $args): void
    {
        $name = strtolower(trim($args));
        $cf = app(\App\Services\Cloudflare::class);
        if (! $cf->configured()) {
            $this->reply('Cloudflare is not connected — add an API token on the panel\'s Settings screen.', [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        if ($name === '') {
            $this->reply("Which site? Send <code>/purge example.com</code> to purge that hostname, or <code>/purge example.com all</code> for the whole zone.", [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        $all = str_ends_with($name, ' all');
        $host = trim(preg_replace('/\s+all$/', '', $name));
        $zone = $cf->zoneFor($host);
        if (! $zone) {
            $this->reply('<code>' . Telegram::e($host) . '</code> is not in a zone of the connected Cloudflare account.', [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        $this->ask($all ? '🧹 <b>Purge everything cached for ' . Telegram::e($zone['name']) . '?</b>' : '🧹 <b>Purge the Cloudflare cache of ' . Telegram::e($host) . '?</b>',
            'purge', ['zone' => $zone['id'], 'hosts' => $all ? null : [$host], 'label' => $all ? $zone['name'] . ' (everything)' : $host]);
    }

    private function disk(): void
    {
        $file = storage_path('app/disk.json');
        $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! $d) {
            $this->reply('💽 Not measured yet — it runs every night, or click "Measure now" in Tools → Disk usage.', [[$this->btn('⬅️ Menu', 'menu')]]);

            return;
        }
        $fmt = fn ($b) => \Illuminate\Support\Number::fileSize($b, 1);
        $pct = $d['disk']['size'] ? round($d['disk']['used'] / $d['disk']['size'] * 100) : 0;
        $lines = collect($d['projects'])->take(12)->map(fn ($p) => '• <b>' . Telegram::e($p['name']) . '</b> ' . $fmt($p['bytes']))->implode("\n");
        $other = collect($d['other'])->map(fn ($b, $k) => '• ' . Telegram::e($k) . ' ' . $fmt($b))->implode("\n");
        $this->reply("💽 <b>Disk</b> {$pct}% used · " . $fmt($d['disk']['free']) . ' free' . "\n<i>measured " . \Illuminate\Support\Carbon::createFromTimestamp($d['at'])->diffForHumans() . "</i>\n\n{$lines}\n\n{$other}",
            [[$this->btn('⬅️ Menu', 'menu')]]);
    }

    private function askRenew(string $args): void
    {
        $name = strtolower(trim($args));
        if ($name === '') {
            $this->certs();

            return;
        }
        if (! $this->certificates->find($name)) {
            $this->reply('No certificate is called <code>' . Telegram::e($name) . '</code>.', [[$this->btn('🔒 Certificates', 'certs')]]);

            return;
        }
        $this->ask('♻️ <b>Renew ' . Telegram::e($name) . '?</b>', 'renew', ['name' => $name]);
    }

    /** A button that asks before it acts. */
    private function action(string $label, string $action, array $args): array
    {
        $token = Str::random(12);
        Cache::put("tg.a.{$token}", ['chat' => (string) $this->chat, 'action' => $action, 'args' => $args, 'label' => $label], now()->addHour());

        return $this->btn($label, 'a:' . $token);
    }

    private function ask(string $question, string $action, array $args): void
    {
        $token = Str::random(12);
        Cache::put("tg.a.{$token}", ['chat' => (string) $this->chat, 'action' => $action, 'args' => $args, 'label' => strip_tags($question)], now()->addHour());
        $this->reply($question, [[$this->btn('✅ Yes, do it', 'y:' . $token), $this->btn('✖️ No', 'n')]]);
    }

    private function confirm(string $token): void
    {
        $a = Cache::get("tg.a.{$token}");
        if (! $a || $a['chat'] !== (string) $this->chat) {
            $this->reply('⌛ That button expired. Open the list again.', $this->menuKeyboard());

            return;
        }
        $this->reply('<b>' . Telegram::e($a['label']) . '</b> — are you sure?', [[$this->btn('✅ Yes, do it', 'y:' . $token), $this->btn('✖️ No', 'n')]]);
    }

    private function run(string $token): void
    {
        $a = Cache::pull("tg.a.{$token}");
        if (! $a || $a['chat'] !== (string) $this->chat) {
            $this->reply('⌛ That button expired or was already used.', $this->menuKeyboard());

            return;
        }
        $args = $a['args'];
        $back = [[$this->btn('⬅️ Menu', 'menu')]];
        try {
            switch ($a['action']) {
                case 'issue':
                    $this->reply('⏳ Asking Let\'s Encrypt for <b>' . Telegram::e(implode(', ', $args['domains'])) . '</b>… (up to a minute)');
                    $this->certificates->issue($args['domains'], $args['domains'][0]);
                    $this->reply('✅ Certificate <b>' . Telegram::e($args['domains'][0]) . '</b> issued for ' . Telegram::e(implode(', ', $args['domains'])) . '.',
                        [[$this->btn('🔒 Certificates', 'certs'), $this->btn('⬅️ Menu', 'menu')]]);
                    break;
                case 'secure':
                    $site = Site::query()->findOrFail($args['site']);
                    $this->reply('⏳ Issuing the certificate for <b>' . Telegram::e($site->domain) . '</b>… (up to a minute)');
                    $msg = $this->sites->secure($site);
                    $this->reply((str_contains($msg, 'not issued') ? '❌ ' : '✅ ') . Telegram::e($msg), [[$this->btn('🌐 ' . $site->domain, 'site:' . $site->id), $this->btn('⬅️ Menu', 'menu')]]);
                    break;
                case 'purge':
                    app(\App\Services\Cloudflare::class)->purge($args['zone'], $args['hosts']);
                    Activity::log('cloudflare.purge', $args['label'], true, 'from Telegram');
                    $this->reply('✅ Cloudflare cache purged: <b>' . Telegram::e($args['label']) . '</b>.', $back);
                    break;
                case 'renew':
                    $this->reply('⏳ Renewing <b>' . Telegram::e($args['name']) . '</b>…');
                    $msg = $this->certificates->renew($args['name'], (bool) ($args['force'] ?? false));
                    $kb = str_contains($msg, 'Not due') ? [[$this->action('⚡ Renew anyway', 'renew', ['name' => $args['name'], 'force' => true])], ...$back] : [[$this->btn('🔒 Certificates', 'certs'), $this->btn('⬅️ Menu', 'menu')]];
                    $this->reply('✅ ' . Telegram::e($args['name']) . ': ' . Telegram::e($msg), $kb);
                    break;
                case 'service':
                    $name = $args['name'];
                    abort_unless(isset(ServerController::ACTIONS[$name]) && ! ServerRepository::hiddenService($name), 404);
                    $this->reply('⏳ ' . ServerController::ACTIONS[$name] . ' ' . Telegram::e($name) . '…');
                    $r = $this->helper->call('service', [$name]);
                    Cache::forget('panel.status');
                    Activity::log('service.' . ServerController::ACTIONS[$name], $name, true, ($r['state'] ?? null) . ' (from Telegram)');
                    $this->reply('✅ ' . Telegram::e($name) . ' is <b>' . Telegram::e($r['state'] ?? '?') . '</b>.', [[$this->btn('⚙️ Services', 'services'), $this->btn('⬅️ Menu', 'menu')]]);
                    break;
                case 'pm2':
                    $app = $this->pm2->action((int) $args['id'], $args['do']);
                    Activity::log('pm2.' . $args['do'], $app['name'], true, 'from Telegram');
                    $this->reply('✅ ' . Telegram::e($args['do']) . ' <b>' . Telegram::e($app['name']) . '</b> done.', [[$this->btn('🟢 Node apps', 'apps'), $this->btn('📜 Logs', 'applog:' . $app['id'])]]);
                    break;
                case 'deploy':
                    $script = $this->scripts->find($args['id']) ?? throw new HelperException('That script is gone.');
                    $this->scripts->start([$script['id']], $this->admin->id);
                    $this->reply('🚀 <b>' . Telegram::e($script['project']) . '/all.sh</b> started. I\'ll message you when it finishes.', [[$this->btn('🚀 Deploy', 'deploy'), $this->btn('⬅️ Menu', 'menu')]]);
                    break;
                case 'backup':
                    app(\App\Services\Backups::class)->start('telegram', null, null, $this->admin->id);
                    $this->reply('💾 Backup started. I\'ll message you the result.', [[$this->btn('💾 Backups', 'backups'), $this->btn('⬅️ Menu', 'menu')]]);
                    break;
                case 'update':
                    $this->updater->start($this->admin->id);
                    $this->reply('⬆️ Updating the panel… I\'ll message you when it is done (a few minutes).', $back);
                    break;
                default:
                    $this->reply('Unknown action.', $back);
            }
        } catch (\Throwable $e) {
            $this->reply('❌ <b>Failed:</b> ' . Telegram::e(mb_substr($e->getMessage(), 0, 1500)), $back);
        }
    }

    // ---- helpers ------------------------------------------------------------------

    private function reply(string $html, ?array $keyboard = null): void
    {
        if ($this->messageId) {
            $this->tg->edit($this->chat, $this->messageId, $html, $keyboard);
        } else {
            $sent = $this->tg->send($this->chat, $html, $keyboard);
            // Later replies in this same exchange (e.g. "⏳ …" then "✅ …") update one message.
            $this->messageId = $sent['message_id'] ?? null;
        }
    }

    private function btn(string $text, string $data): array
    {
        return ['text' => mb_substr($text, 0, 60), 'callback_data' => $data];
    }

    /** @return array<int, string> */
    private function domains(string $args): array
    {
        return collect(preg_split('/[\s,]+/', strtolower($args)) ?: [])->map(fn ($d) => trim($d, " \t./"))
            ->map(fn ($d) => preg_replace('#^https?://#', '', $d))->filter(fn ($d) => $d && preg_match(self::DOMAIN, $d))
            ->unique()->values()->take(20)->all();
    }

    private function pointsTo(string $name): string
    {
        if (config('panel.helper.mode') === 'fake') {
            return '✅ this server (demo)';
        }
        $ips = array_column(MailDns::lookup($name, DNS_A), 'ip');
        if (! $ips) {
            return '⚠️ no A record';
        }
        $server = $this->settings->get('server_ip');
        if (in_array($server, $ips, true)) {
            return '✅ this server';
        }
        if (IpUtils::checkIp($ips[0], self::CLOUDFLARE)) {
            return '☁️ Cloudflare proxy';
        }

        return '⚠️ ' . Telegram::e(implode(', ', $ips)) . ' (not this server)';
    }

    private function probe(string $url): string
    {
        if (config('panel.helper.mode') === 'fake') {
            return '✅ HTTP 200 · 84 ms (demo)';
        }
        $t = hrtime(true);
        try {
            $r = Http::timeout(8)->withOptions(['allow_redirects' => false])->get($url);
            $ms = (int) ((hrtime(true) - $t) / 1e6);

            return ($r->status() < 400 ? '✅' : '⚠️') . " HTTP {$r->status()} · {$ms} ms";
        } catch (\Throwable $e) {
            return '❌ ' . Telegram::e(Str::limit($e->getMessage(), 120));
        }
    }

    private function certBadge(?int $days): string
    {
        return $days === null ? '⚪' : ($days <= 7 ? '🔴' : ($days <= 30 ? '🟡' : '🟢'));
    }

    private function duration(int $seconds): string
    {
        $d = intdiv($seconds, 86400);
        $h = intdiv($seconds % 86400, 3600);
        $m = intdiv($seconds % 3600, 60);

        return $d ? "{$d}d {$h}h" : ($h ? "{$h}h {$m}m" : "{$m}m");
    }

    private function panelUrl(string $path = '/'): string
    {
        return rtrim((string) config('panel.ui_url'), '/') . $path;
    }
}
