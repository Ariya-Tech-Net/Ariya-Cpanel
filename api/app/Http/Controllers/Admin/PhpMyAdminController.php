<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Activity;
use App\Services\HelperException;
use App\Services\PhpMyAdmin;
use App\Services\ServerHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PhpMyAdminController extends Controller
{
    public function __construct(private readonly PhpMyAdmin $pma)
    {
    }

    public function install(Request $request): JsonResponse
    {
        return $this->start([], $request, 'Installing phpMyAdmin in the background — refresh to follow it.');
    }

    public function sites(Request $request): JsonResponse
    {
        $rows = collect($this->pma->domains())->whereNull('state');
        $domains = $request->boolean('all') ? $rows->pluck('domain')->all() : $rows->where('domain', (string) $request->query('domain', $request->input('domain')))->pluck('domain')->all();
        if (! $domains) {
            return response()->json(['message' => 'Nothing to add: that domain already has pma.<domain>, or the panel does not serve it.'], 422);
        }

        return $this->start($domains, $request, 'Adding ' . implode(', ', array_map(fn ($d) => PhpMyAdmin::PREFIX . $d, $domains))
            . ' in the background (a certificate each, up to a minute per domain). Refresh to follow it.');
    }

    public function gate(ServerHelper $helper): JsonResponse
    {
        try {
            $r = $helper->call('pma', ['gate', 'reset']);
        } catch (HelperException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->pma->rememberPassword($r['password'] ?? null);
        Activity::log('pma.gate', 'pma', true, 'new gate password');

        return response()->json(['message' => 'New gate password made — it is shown on this page. The old one no longer works.', 'redirect_to' => '/phpmyadmin']);
    }

    public function dismiss(): JsonResponse
    {
        $this->pma->forgetPassword();

        return response()->json(['message' => 'The password is no longer shown.', 'redirect_to' => '/phpmyadmin']);
    }

    private function start(array $domains, Request $request, string $message): JsonResponse
    {
        try {
            $this->pma->start($domains, $request->user()?->id);
        } catch (HelperException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => $message, 'redirect_to' => '/phpmyadmin']);
    }
}
