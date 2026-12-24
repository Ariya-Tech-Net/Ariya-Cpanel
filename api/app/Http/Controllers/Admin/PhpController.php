<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Repositories\PhpRepository;
use App\Repositories\SiteRepository;
use App\Services\Activity;
use App\Services\Artisan;
use App\Services\HelperException;
use App\Services\ServerHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Install PHP versions and extensions (in the background), the CLI default, a site's version. */
class PhpController extends Controller
{
    private const VERSION = '7\.4|8\.[0-5]';

    public function __construct(private readonly ServerHelper $helper)
    {
    }

    private function ok(string $message, string $to = '/php'): JsonResponse
    {
        return response()->json(['message' => $message, 'redirect_to' => $to]);
    }

    private function fail(\Throwable|string $e): JsonResponse
    {
        return response()->json(['message' => is_string($e) ? $e : $e->getMessage()], 422);
    }

    /** Start one background job; only one at a time (apt can't run twice). */
    private function queue(Request $request, string $label, array $options): JsonResponse
    {
        if ($job = cache('panel.php.job')) {
            return $this->fail("Wait for the job that is running: {$job}.");
        }
        cache()->put('panel.php.job', $label, 1800);
        try {
            Artisan::queueLike('panel:php', $options + array_filter(['--by' => $request->user()?->id]));
        } catch (\Throwable $e) {
            cache()->forget('panel.php.job');

            return $this->fail($e);
        }

        return $this->ok("{$label}. Refresh in a minute or two; Telegram tells you when it is done.");
    }

    public function installNew(Request $request): JsonResponse
    {
        $v = $request->validate(['version' => ['required', 'regex:/^(' . self::VERSION . ')$/']])['version'];

        return $this->queue($request, "Installing PHP {$v} with Laravel's extensions", ['--action' => 'install', '--php' => $v]);
    }

    /** Also re-runs the install on an existing version, which adds missing Laravel extensions. */
    public function install(Request $request, string $version): JsonResponse
    {
        return $this->queue($request, "Adding Laravel's extensions to PHP {$version}", ['--action' => 'install', '--php' => $version]);
    }

    public function extension(Request $request, string $version): JsonResponse
    {
        $ext = $request->validate(['extension' => ['required', 'regex:/^[a-z0-9_]{2,20}$/']])['extension'];

        return $this->queue($request, "Installing {$ext} for PHP {$version}", ['--action' => 'ext', '--php' => $version, '--ext' => $ext]);
    }

    public function remove(Request $request, string $version): JsonResponse
    {
        return $this->queue($request, "Removing PHP {$version}", ['--action' => 'remove', '--php' => $version]);
    }

    public function cli(string $version): JsonResponse
    {
        try {
            $this->helper->call('php', ['cli', $version]);
        } catch (HelperException $e) {
            return $this->fail($e);
        }
        Activity::log('php.cli', "PHP {$version}");

        return $this->ok("PHP {$version} is now the command-line default: artisan, composer, cron jobs and deploy scripts use it from now on. Restart queue workers to move them too.");
    }

    public function site(Request $request, Site $site, SiteRepository $sites, PhpRepository $php): JsonResponse
    {
        $v = $request->validate(['version' => ['nullable', 'regex:/^(' . self::VERSION . ')$/']])['version'] ?? null;
        if (! $site->usesPhp()) {
            return $this->fail("{$site->domain} doesn't run PHP.");
        }
        if ($site->isCustom() && ! $v) {
            return $this->fail('Choose a version: an imported config names its PHP version itself.');
        }
        try {
            if ($v && ! in_array($v, $php->serving(), true)) {
                return $this->fail("PHP {$v} isn't running on this server. Install it in Tools → PHP versions first.");
            }
            $sites->setPhp($site, $v);
        } catch (HelperException $e) {
            return $this->fail($e);
        }

        return $this->ok("{$site->domain} now runs on PHP " . ($v ?: 'the server default') . '.', "/sites/{$site->id}/show");
    }
}
