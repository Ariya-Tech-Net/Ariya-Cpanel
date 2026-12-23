<?php

namespace App\Services;

/**
 * Reads the vhosts in sites-enabled that the panel does not manage (the existing
 * projects), so the panel can show everything nginx serves. Reading only: taking
 * a file over is the helper's `site-adopt` (the "Import" button).
 */
class NginxInventory
{
    /** The panel's own vhost file (written by setup-root.sh); never offered for import. */
    public const PANEL_OWN_FILES = ['ariya-panel.conf'];

    /** @return array<int, array<string, mixed>> */
    public function unmanaged(): array
    {
        if (config('panel.helper.mode') === 'fake') {
            // Local development: demo rows instead of the workstation's nginx.
            $imported = \App\Models\Site::query()->whereNotNull('imported_from')->pluck('imported_from')->all();

            return array_values(array_filter([
                ['id' => 'crm.demo-company.com', 'file' => 'crm.demo-company.com', 'hosts' => 'crm.demo-company.com, admin.crm.demo-company.com', 'target' => 'proxy → 127.0.0.1:3001', 'ssl' => true, 'certificate' => 'crm.demo-company.com', 'importable' => true],
                ['id' => 'api.demo-company.com', 'file' => 'api.demo-company.com', 'hosts' => 'api.demo-company.com', 'target' => '/var/www/sites/demo/api/public', 'ssl' => true, 'certificate' => 'demo-company.com', 'importable' => true],
                ['id' => 'default', 'file' => 'default', 'hosts' => '—', 'target' => '/var/www/html', 'ssl' => false, 'certificate' => '—', 'importable' => false],
            ], fn ($r) => ! in_array($r['file'], $imported, true)));
        }

        $dir = config('panel.nginx_enabled');
        $rows = [];

        foreach (glob(rtrim($dir, '/') . '/*') ?: [] as $file) {
            $name = basename($file);
            if (str_starts_with($name, 'cpanel-') || in_array($name, self::PANEL_OWN_FILES, true)) {
                continue;
            }
            $text = @file_get_contents($file);
            if ($text === false) {
                continue;
            }
            $text = preg_replace('/#.*$/m', '', $text);

            preg_match_all('/server_name\s+([^;]+);/', $text, $names);
            $tokens = collect($names[1] ?? [])->flatMap(fn ($n) => preg_split('/\s+/', trim($n)))->filter()->unique();
            $hosts = $tokens->reject(fn ($h) => $h === '_')->values()->all();
            // Mirrors importable() in server/cpanel-helper: plain site vhosts only.
            $importable = ! preg_match('/\bdefault_server\b/', $text)
                && $tokens->isNotEmpty()
                && $tokens->every(fn ($h) => preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,63}$/i', $h));

            preg_match('/proxy_pass\s+([^;]+);/', $text, $proxy);
            preg_match('/^\s*root\s+([^;]+);/m', $text, $root);
            preg_match('/ssl_certificate\s+\/etc\/letsencrypt\/live\/([^\/]+)\//', $text, $cert);

            $rows[] = [
                'id' => $name,
                'file' => $name,
                'hosts' => implode(', ', $hosts),
                'target' => isset($proxy[1]) ? 'proxy → ' . trim($proxy[1]) : (isset($root[1]) ? trim($root[1]) : '—'),
                'ssl' => str_contains($text, 'listen 443') || str_contains($text, 'ssl_certificate'),
                'certificate' => $cert[1] ?? '—',
                'importable' => $importable,
            ];
        }

        return $rows;
    }
}
