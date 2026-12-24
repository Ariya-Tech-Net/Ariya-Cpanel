<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * The panel user's ~/.ssh/authorized_keys (the user PHP-FPM runs as, who deploys the
 * projects). No root involved. The last key can't be removed, so nobody is locked out.
 */
class SshKeys
{
    private const TYPES = 'ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521|sk-ssh-ed25519@openssh.com|sk-ecdsa-sha2-nistp256@openssh.com';

    public function user(): string
    {
        return $this->fake() ? 'deploy' : (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data');
    }

    public function path(): string
    {
        return ($this->fake() ? '/home/deploy' : (posix_getpwuid(posix_geteuid())['dir'] ?? '/var/www')) . '/.ssh/authorized_keys';
    }

    /** @return array<int, array{n: int, type: string, comment: string, fingerprint: string, options: string, key: string}> */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->lines() as $n => $line) {
            if ($k = self::parse($line)) {
                $keys[] = ['n' => $n] + $k;
            }
        }

        return $keys;
    }

    public static function parse(string $line): ?array
    {
        if (! preg_match('/^(?:(.*?)\s+)?(' . self::TYPES . ')\s+([A-Za-z0-9+\/]+={0,3})(?:\s+(.*))?$/', trim($line), $m) || str_starts_with(trim($line), '#')) {
            return null;
        }
        $blob = base64_decode($m[3], true);
        if ($blob === false || strlen($blob) < 20) {
            return null;
        }

        return ['options' => $m[1] ?? '', 'type' => $m[2], 'key' => $m[3], 'comment' => trim($m[4] ?? ''),
            'fingerprint' => 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=')];
    }

    public function add(string $line): array
    {
        $k = self::parse(preg_replace('/\s+/', ' ', trim($line))) ?? throw new HelperException('That is not an SSH public key. Paste one line from a .pub file (ssh-ed25519 AAAA… name).');
        if (collect($this->keys())->contains('fingerprint', $k['fingerprint'])) {
            throw new HelperException('That key is already allowed.');
        }
        $lines = $this->lines();
        $lines[] = trim(($k['options'] ? $k['options'] . ' ' : '') . "{$k['type']} {$k['key']} {$k['comment']}");
        $this->save($lines);
        Activity::log('ssh.key-add', $k['comment'] ?: $k['fingerprint'], true, $k['fingerprint']);

        return $k;
    }

    public function remove(string $fingerprint): array
    {
        $keys = $this->keys();
        $k = collect($keys)->firstWhere('fingerprint', $fingerprint) ?? throw new HelperException('That key is not in the file any more.');
        if (count($keys) <= 1) {
            throw new HelperException('This is the only key: removing it could lock everyone out of SSH. Add another key first.');
        }
        $lines = $this->lines();
        unset($lines[$k['n']]);
        $this->save(array_values($lines));
        Activity::log('ssh.key-remove', $k['comment'] ?: $k['fingerprint'], true, $k['fingerprint']);

        return $k;
    }

    private function lines(): array
    {
        if ($this->fake()) {
            return Cache::get('fake.ssh.keys', [
                'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDemoKeyForTheGuideOnlyAAAAAAAAAAAAAAAAAAAA deploy@laptop',
                'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGitHubActionsDemoKeyAAAAAAAAAAAAAAAAAAAAAA github-actions',
                'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQDemoRsaKeyForTheGuideOnlyAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA office-pc',
            ]);
        }
        $path = $this->path();

        return is_file($path) ? preg_split('/\r?\n/', rtrim((string) file_get_contents($path), "\n")) : [];
    }

    private function save(array $lines): void
    {
        if ($this->fake()) {
            Cache::forever('fake.ssh.keys', $lines);

            return;
        }
        $path = $this->path();
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        if (is_file($path)) {
            copy($path, $path . '.panel-backup');
            chmod($path . '.panel-backup', 0600);
        }
        $tmp = $path . '.tmp' . getmypid();
        file_put_contents($tmp, implode("\n", $lines) . "\n");
        chmod($tmp, 0600);
        rename($tmp, $path);
    }

    private function fake(): bool
    {
        return config('panel.helper.mode') === 'fake';
    }
}
