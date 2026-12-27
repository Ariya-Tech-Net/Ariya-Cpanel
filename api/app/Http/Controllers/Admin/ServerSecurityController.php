<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Activity;
use App\Services\HelperException;
use App\Services\ServerHelper;
use App\Services\Settings;
use App\Services\SshKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServerSecurityController extends Controller
{
    public function __construct(private readonly ServerHelper $helper)
    {
    }

    private function fail(\Throwable $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage()], 422);
    }

    private function ok(string $message, string $to): JsonResponse
    {
        return response()->json(['message' => $message, 'redirect_to' => $to]);
    }

    public function ban(Request $request): JsonResponse
    {
        $data = $request->validate(['ip' => 'required|string|max:64', 'jail' => ['required', 'regex:/^[A-Za-z0-9_.-]{1,64}$/']]);
        if (in_array(trim($data['ip']), [$request->ip(), '127.0.0.1', '::1'], true)) {
            return response()->json(['message' => 'That is your own address — banning it would lock you out.'], 422);
        }
        try {
            $r = $this->helper->call('f2b', ['ban', $data['jail'], trim($data['ip'])]);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('firewall.ban', $r['ip'], true, $data['jail']);

        return $this->ok("{$r['ip']} is banned in {$data['jail']}.", '/firewall');
    }

    public function unban(Request $request): JsonResponse
    {
        try {
            $r = $this->helper->call('f2b', ['unban', (string) $request->query('jail'), (string) $request->query('ip')]);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('firewall.unban', $r['ip'], true, (string) $request->query('jail'));

        return $this->ok("{$r['ip']} is no longer banned.", '/firewall');
    }

    public function harden(Request $request): JsonResponse
    {
        try {
            $r = $this->helper->call('f2b', $request->boolean('off') ? ['harden', 'off'] : ['harden'], null, 90);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('firewall.harden', 'sshd', true, $r['hardened'] ? 'on' : 'off');

        return $this->ok($r['hardened'] ? 'SSH jail hardened: 5 failures in 10 minutes → banned for a day, longer for repeat offenders.' : 'Back to fail2ban\'s default SSH rule.', '/firewall');
    }

    public function keyStore(Request $request, SshKeys $keys): JsonResponse
    {
        $request->validate(['key' => 'required|string|max:20000']);
        if (str_contains((string) $request->input('key'), 'PRIVATE KEY')) {
            return response()->json(['message' => 'That is a PRIVATE key — never paste it anywhere. Paste the .pub file instead, and consider that private key leaked.'], 422);
        }
        try {
            $k = $keys->add((string) $request->input('key'));
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok('Key ' . ($k['comment'] ?: $k['fingerprint']) . ' may now sign in as ' . $keys->user() . '.', '/ssh');
    }

    public function keyDestroy(Request $request, SshKeys $keys): JsonResponse
    {
        try {
            $k = $keys->remove((string) $request->query('fingerprint'));
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok('Key ' . ($k['comment'] ?: $k['fingerprint']) . ' removed. Open SSH sessions stay connected until they log out.', '/ssh');
    }

    public function alerts(Request $request, Settings $settings): JsonResponse
    {
        $mode = in_array($request->query('mode'), ['new', 'all', 'off'], true) ? $request->query('mode') : 'new';
        $settings->set('ssh_alert', $mode);

        return $this->ok(['new' => 'Telegram tells you about SSH sign-ins from a new IP.', 'all' => 'Telegram tells you about every SSH sign-in.', 'off' => 'No SSH sign-in alerts.'][$mode], '/ssh');
    }

    public function databaseStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'database' => ['required', 'regex:/^[A-Za-z0-9_]{1,64}$/'], 'user' => ['required', 'regex:/^[A-Za-z0-9_]{1,32}$/'],
            'password' => ['required', 'string', 'min:12', 'max:128', 'not_regex:/[\'\\\\]/'],
        ]);
        try {
            $this->helper->call('db-create', [], $data);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('database.create', $data['database'], true, "user {$data['user']}");

        return $this->ok("Database {$data['database']} and user {$data['user']} created. Put DB_DATABASE={$data['database']}, DB_USERNAME={$data['user']} and the password in the project's .env.", '/databases');
    }

    /** How long a Download link on the Databases page works after the page was loaded. */
    public const DOWNLOAD_MINUTES = 30;

    /** The signed link a Databases row's Download button opens (in a new tab, so no bearer token). */
    public static function downloadUrl(string $database): string
    {
        return \Illuminate\Support\Facades\URL::temporarySignedRoute('admin.databases.download',
            now()->addMinutes(self::DOWNLOAD_MINUTES), ['name' => $database, 'admin' => auth('sanctum')->id()]);
    }

    /**
     * A gzip'd SQL dump of one database. Reached through a signed, expiring link made for
     * the signed-in admin (see downloadUrl); the dump is made by the root helper, sent,
     * then deleted.
     */
    public function databaseDownload(Request $request, string $name)
    {
        $admin = \App\Models\Admin::query()->find((int) $request->query('admin'));
        if (! $request->hasValidSignature() || ! $admin) {
            return response('This download link has expired. Reload the Databases page and press Download again.', 403)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }
        Activity::as($admin->id);
        @set_time_limit(0);
        try {
            $r = $this->helper->call('db-dump', [$name], null, 3600);
        } catch (HelperException $e) {
            Activity::log('database.download', $name, false, $e->getMessage());

            return response('The dump failed: ' . $e->getMessage(), 422)->header('Content-Type', 'text/plain; charset=utf-8');
        }
        Activity::log('database.download', $name, true, \Illuminate\Support\Number::fileSize($r['bytes'], 1));

        return response()->download($r['file'], $name . '-' . now()->format('Y-m-d_Hi') . '.sql.gz', [
            'Content-Type' => 'application/gzip',
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend();
    }
}
