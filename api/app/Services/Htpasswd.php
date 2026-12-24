<?php

namespace App\Services;

/**
 * nginx password files (/etc/nginx/.htpasswd-<name>) and their users. Passwords are
 * hashed here (SHA-512 crypt at the default 5000 rounds: nginx re-checks it on every request), so the
 * root helper only ever sees the hash.
 */
class Htpasswd
{
    public function __construct(private readonly ServerHelper $helper)
    {
    }

    /** @return list<array{name: string, path: string, users: list<string>, used_by: list<string>}> */
    public function files(): array
    {
        return $this->helper->call('htpasswd', ['list'])['files'] ?? [];
    }

    public function find(string $name): ?array
    {
        return collect($this->files())->firstWhere('name', $name);
    }

    public static function path(string $name): string
    {
        return '/etc/nginx/.htpasswd-' . $name;
    }

    public static function nameOf(?string $path): ?string
    {
        return $path && preg_match('#^/etc/nginx/\.htpasswd-([a-z0-9][a-z0-9_-]{0,47})$#', $path, $m) ? $m[1] : null;
    }

    public function create(string $name): void
    {
        $this->helper->call('htpasswd', ['create'], ['name' => $name]);
    }

    public function delete(string $name): void
    {
        $this->helper->call('htpasswd', ['delete'], ['name' => $name]);
    }

    public function setUser(string $name, string $user, string $password): void
    {
        $this->helper->call('htpasswd', ['set'], ['name' => $name, 'user' => $user, 'hash' => self::hash($password)]);
    }

    public function removeUser(string $name, string $user): void
    {
        $this->helper->call('htpasswd', ['unset'], ['name' => $name, 'user' => $user]);
    }

    public static function hash(string $password): string
    {
        $salt = substr(strtr(base64_encode(random_bytes(12)), '+', '.'), 0, 16);

        return crypt($password, '$6$' . $salt . '$');
    }
}
