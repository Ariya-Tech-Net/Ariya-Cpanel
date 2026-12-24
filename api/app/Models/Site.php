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
        'git_url', 'git_branch', 'git_commit', 'git_pulled_at', 'web_dir', 'monitor', 'auth_file', 'php_version',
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
        preg_match('/auth_basic_user_file\s+["\']?([^;"\'\s]+)/', $text, $auth);
        preg_match('#fastcgi_pass\s+unix:(?:/var)?/run/php/php(\d\.\d)-fpm\.sock#', $text, $php);

        return ['aliases' => $hosts, 'ssl' => isset($cert[1]), 'cert_name' => $cert[1] ?? null, 'auth_file' => $auth[1] ?? null, 'php_version' => $php[1] ?? null];
    }

    /** Does the site run PHP (a php site, or a custom config that passes to PHP-FPM)? */
    public function usesPhp(): bool
    {
        return $this->type === 'php' || ($this->isCustom() && preg_match('#fastcgi_pass\s+unix:[^;]*php[\d.]*-fpm\.sock#', preg_replace('/#.*$/m', '', (string) $this->nginx_config)));
    }

    /** A custom config with every PHP-FPM socket switched to $version's. */
    public static function withPhp(string $config, string $version): string
    {
        return preg_replace('#(fastcgi_pass\s+unix:)(?:/var)?/run/php/php[\d.]*-fpm\.sock#', '${1}/run/php/php' . $version . '-fpm.sock', $config);
    }

    /**
     * A custom config with its password protection swapped: every auth_basic (except "off")
     * and auth_basic_user_file line goes, then — when $file is given — both lines follow each
     * server_name, and ACME challenge locations get "auth_basic off" so certificates still renew.
     */
    public static function withAuth(string $config, ?string $file, string $realm = 'Restricted'): string
    {
        $config = preg_replace('/^[ \t]*auth_basic[ \t]+(?!off\s*;)[^;\n]*;[ \t]*\n/m', '', $config);
        $config = preg_replace('/^[ \t]*auth_basic_user_file[ \t]+[^;\n]+;[ \t]*\n/m', '', $config);
        if (! $file) {
            return $config;
        }
        $realm = str_replace(['"', '\\'], '', $realm);
        $config = preg_replace_callback('/^([ \t]*)server_name[ \t]+[^;]+;[ \t]*\n/m',
            fn ($m) => $m[0] . "{$m[1]}auth_basic \"{$realm}\";\n{$m[1]}auth_basic_user_file {$file};\n", $config);

        return preg_replace_callback('/^([ \t]*)(location[ \t]+[^{\n]*\.well-known\/acme-challenge[^{\n]*\{)([^}]*)\}/m',
            fn ($m) => preg_match('/auth_basic\s+off\s*;/', $m[3]) ? $m[0] : "{$m[1]}{$m[2]}\n{$m[1]}    auth_basic off;" . $m[3] . '}', $config);
    }

    /** The realm (prompt title) a custom config already uses, if any. */
    public static function authRealm(string $config): ?string
    {
        return preg_match('/^\s*auth_basic\s+"([^"]+)"\s*;/m', $config, $m) && strtolower($m[1]) !== 'off' ? $m[1] : null;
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
            'auth_file' => $this->isCustom() ? null : $this->auth_file,
            'php_version' => $this->isCustom() ? null : $this->php_version,
            ...($this->isCustom() ? ['config' => $this->nginx_config] : []),
        ];
    }
}
