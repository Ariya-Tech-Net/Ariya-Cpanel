<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Site extends Model
{
    public const TYPES = ['static', 'php', 'proxy', 'custom'];

    /** What the "Add site" form offers. "custom" only comes from importing a server vhost. */
    public const CREATABLE_TYPES = ['static', 'php', 'proxy'];

    protected $fillable = [
        'project_id', 'domain', 'aliases', 'type', 'proxy_port', 'spa', 'ssl', 'cert_name',
        'force_https', 'max_body_mb', 'enabled', 'notes', 'last_error', 'nginx_config', 'imported_from',
        'git_url', 'git_branch', 'git_commit', 'git_pulled_at', 'web_dir', 'monitor',
    ];

    protected $hidden = ['git_url'];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'spa' => 'boolean',
            'ssl' => 'boolean',
            'force_https' => 'boolean',
            'enabled' => 'boolean',
            'proxy_port' => 'integer',
            'project_id' => 'integer',
            'max_body_mb' => 'integer',
            'git_url' => 'encrypted',
            'git_pulled_at' => 'datetime',
            'monitor' => 'boolean',
            'uptime_since' => 'datetime',
        ];
    }

    public function project(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** The domain plus its aliases — every name the vhost and certificate cover. */
    public function hostnames(): array
    {
        return array_values(array_unique([$this->domain, ...($this->aliases ?? [])]));
    }

    public function isCustom(): bool
    {
        return $this->type === 'custom';
    }

    /** What the site serves, in one line for tables. */
    public function target(): string
    {
        if ($this->isCustom()) {
            $text = preg_replace('/#.*$/m', '', (string) $this->nginx_config);
            if (preg_match('/proxy_pass\s+([^;]+);/', $text, $m)) {
                return 'proxy → ' . trim($m[1]);
            }

            return preg_match('/^\s*root\s+([^;]+);/m', $text, $m) ? trim($m[1]) : 'custom nginx config';
        }

        return $this->type === 'proxy' ? "127.0.0.1:{$this->proxy_port}" : $this->webRoot();
    }

    /**
     * Hostnames, certificate and HTTPS state read from a custom config, so the
     * tables stay right after the config is edited by hand.
     *
     * @return array{aliases: array<int, string>, ssl: bool, cert_name: ?string}
     */
    public static function parseConfig(string $config, string $domain): array
    {
        $text = preg_replace('/#.*$/m', '', $config);
        preg_match_all('/server_name\s+([^;]+);/', $text, $m);
        $hosts = collect($m[1] ?? [])->flatMap(fn ($n) => preg_split('/\s+/', strtolower(trim($n))))
            ->filter(fn ($h) => preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,63}$/', $h))->unique()
            ->reject(fn ($h) => $h === $domain)->values()->all();
        preg_match('/ssl_certificate\s+\/etc\/letsencrypt\/live\/([^\/\s]+)\//', $text, $cert);

        return ['aliases' => $hosts, 'ssl' => isset($cert[1]), 'cert_name' => $cert[1] ?? null];
    }

    public function documentRoot(): string
    {
        return rtrim(config('panel.sites_root'), '/') . '/' . $this->domain . '/public_html';
    }

    /** The folder nginx serves: public_html, or a folder inside it (public, dist…). */
    public function webRoot(): string
    {
        return $this->documentRoot() . ($this->web_dir ? '/' . $this->web_dir : '');
    }

    /** The repository URL with any password or token hidden. */
    public function gitUrlMasked(): ?string
    {
        return $this->git_url ? preg_replace('#(https?://)[^/@\s]+@#', '$1***@', $this->git_url) : null;
    }

    /** What the root helper's `site-apply` takes on stdin. */
    public function helperPayload(): array
    {
        return [
            'domain' => $this->domain,
            'aliases' => $this->aliases ?? [],
            'type' => $this->type,
            'proxy_port' => $this->proxy_port,
            'spa' => $this->spa,
            'ssl' => $this->ssl,
            'cert_name' => $this->cert_name ?: $this->domain,
            'force_https' => $this->force_https,
            'max_body_mb' => $this->max_body_mb,
            'enabled' => $this->enabled,
            'web_dir' => $this->web_dir,
            ...($this->isCustom() ? ['config' => $this->nginx_config] : []),
        ];
    }
}
