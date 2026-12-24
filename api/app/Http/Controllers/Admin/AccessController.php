<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Repositories\SiteRepository;
use App\Services\Activity;
use App\Services\Artisan;
use App\Services\HelperException;
use App\Services\Htpasswd;
use App\Services\ServerHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Password files (nginx basic auth), a site's protection, and FTP accounts. */
class AccessController extends Controller
{
    private const NAME = ['required', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{0,47}$/'];

    private const USER = ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._@-]{0,63}$/'];

    public function __construct(private readonly Htpasswd $htpasswd, private readonly ServerHelper $helper)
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

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => self::NAME, 'user' => self::USER, 'password' => 'required|string|min:8|max:128']);
        try {
            $this->htpasswd->create($data['name']);
            $this->htpasswd->setUser($data['name'], $data['user'], $data['password']);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('htpasswd.create', $data['name'], true, "with user {$data['user']}");

        return $this->ok("Password file {$data['name']} created. Now open a site → Password protection to use it.", "/passwords/{$data['name']}");
    }

    public function destroy(string $name): JsonResponse
    {
        try {
            $this->htpasswd->delete($name);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('htpasswd.delete', $name);

        return $this->ok("Password file {$name} deleted (a copy is kept in the panel's backup folder).", '/passwords');
    }

    public function userStore(Request $request, string $name): JsonResponse
    {
        $data = $request->validate(['user' => self::USER, 'password' => 'required|string|min:8|max:128']);
        try {
            $this->htpasswd->setUser($name, $data['user'], $data['password']);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('htpasswd.user', $name, true, $data['user']);

        return $this->ok("{$data['user']} can sign in with the new password (no reload needed).", "/passwords/{$name}");
    }

    public function userDestroy(Request $request, string $name): JsonResponse
    {
        $user = (string) $request->query('user');
        try {
            $this->htpasswd->removeUser($name, $user);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('htpasswd.user-remove', $name, true, $user);

        return $this->ok("{$user} removed from {$name}.", "/passwords/{$name}");
    }

    /** POST sets the site's password file (empty: none); DELETE takes it off. */
    public function site(Request $request, Site $site, SiteRepository $sites): JsonResponse
    {
        $name = $request->isMethod('delete') ? null : ($request->validate(['file' => ['nullable', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{0,47}$/']])['file'] ?? null);
        try {
            if ($name && ! $this->htpasswd->find($name)) {
                return response()->json(['message' => "There is no password file {$name}."], 422);
            }
            $sites->protect($site, $name ? Htpasswd::path($name) : null);
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok($name ? "{$site->domain} now asks for a login from {$name}." : "{$site->domain} is open again (no password).", $request->isMethod('delete') && $request->query('back') ? (string) $request->query('back') : "/sites/{$site->id}/show");
    }

    // ---- FTP ----

    public function ftpSetup(Request $request): JsonResponse
    {
        if (cache('panel.ftp.installing')) {
            return $this->ok('Already working on it — refresh in a minute.', '/ftp');
        }
        cache()->put('panel.ftp.installing', true, 1200);
        try {
            Artisan::queueLike('panel:ftp', array_filter(['--by' => $request->user()?->id]));
        } catch (\Throwable $e) {
            cache()->forget('panel.ftp.installing');

            return $this->fail($e);
        }

        return $this->ok('Setting up the FTP server. Refresh this page in a minute; Telegram tells you when it is done.', '/ftp');
    }

    private const FTP_USER = ['required', 'string', 'regex:/^[a-z][a-z0-9._-]{2,31}$/'];

    public function ftpStore(Request $request): JsonResponse
    {
        $data = $request->validate(['user' => self::FTP_USER, 'dir' => 'required|string|max:500', 'password' => 'required|string|min:10|max:128']);
        try {
            $r = $this->helper->call('ftp', ['add'], $data);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('ftp.add', $data['user'], true, $r['dir'] ?? $data['dir']);

        return $this->ok("FTP account {$data['user']} can sign in now, into " . ($r['dir'] ?? $data['dir']) . '.', '/ftp');
    }

    public function ftpUpdate(Request $request): JsonResponse
    {
        $data = $request->validate(['user' => self::FTP_USER, 'dir' => 'required|string|max:500', 'password' => 'nullable|string|min:10|max:128']);
        try {
            $current = collect($this->helper->call('ftp', ['status'])['users'] ?? [])->firstWhere('user', $data['user']);
            if (! $current) {
                return response()->json(['message' => "No FTP account {$data['user']}."], 422);
            }
            if (rtrim($data['dir'], '/') !== $current['dir']) {
                $this->helper->call('ftp', ['dir'], ['user' => $data['user'], 'dir' => $data['dir']]);
            }
            if (! empty($data['password'])) {
                $this->helper->call('ftp', ['passwd'], ['user' => $data['user'], 'password' => $data['password']]);
            }
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('ftp.update', $data['user'], true, $data['dir'] . (empty($data['password']) ? '' : ', new password'));

        return $this->ok("FTP account {$data['user']} saved.", '/ftp');
    }

    public function ftpDestroy(Request $request): JsonResponse
    {
        $user = (string) $request->query('user');
        try {
            $this->helper->call('ftp', ['remove'], ['user' => $user]);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('ftp.remove', $user);

        return $this->ok("FTP account {$user} deleted. Its files stay where they are.", '/ftp');
    }
}
