<?php

namespace App\Services;

/** Reads and rewrites .env text, keeping comments and order; knows which keys are secrets. */
class DotEnv
{
    private const SECRET = '/(PASS|SECRET|KEY|TOKEN|SALT|PRIVATE|CREDENTIAL|DSN|AUTH|CERT|SIGNATURE)/i';

    /** @return array<int, array{type: string, key?: string, value?: string, text: string}> */
    public static function parse(string $content): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', rtrim($content, "\r\n")) as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=\s*(.*)$/', $line, $m)) {
                $out[] = ['type' => 'pair', 'key' => $m[1], 'value' => self::unquote($m[2]), 'text' => $line];
            } else {
                $out[] = ['type' => 'other', 'text' => $line];
            }
        }

        return $out;
    }

    public static function secret(string $key): bool
    {
        return (bool) preg_match(self::SECRET, $key) && ! preg_match('/(_ID|_REGION|_HOST|_PORT|_URL|_MAILER|_DRIVER|_CONNECTION|_USERNAME|_ENABLED)$/i', $key);
    }

    public static function mask(string $value): string
    {
        $len = mb_strlen($value);

        return $len === 0 ? '(empty)' : ($len <= 6 ? '••••••' : mb_substr($value, 0, 3) . '••••••' . mb_substr($value, -2));
    }

    /** @param array<string, ?string> $set new values (null = remove) */
    public static function build(array $lines, array $set): string
    {
        $done = [];
        $out = [];
        foreach ($lines as $l) {
            if ($l['type'] === 'pair' && array_key_exists($l['key'], $set)) {
                if (isset($done[$l['key']])) {
                    continue; // a duplicate line: the first one carries the value
                }
                $done[$l['key']] = true;
                if ($set[$l['key']] !== null) {
                    $out[] = $l['key'] . '=' . self::quote($set[$l['key']]);
                }
                continue;
            }
            $out[] = $l['text'];
        }
        foreach ($set as $key => $value) {
            if (! isset($done[$key]) && $value !== null) {
                $out[] = $key . '=' . self::quote($value);
            }
        }

        return implode("\n", $out) . "\n";
    }

    public static function quote(string $v): string
    {
        if (preg_match('/^[A-Za-z0-9_\-.:\/@+,=]*$/', $v)) {
            return $v;
        }

        return ! str_contains($v, "'") ? "'{$v}'" : '"' . addcslashes($v, "\"\\\$") . '"';
    }

    private static function unquote(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $raw, $m)) {
            return stripcslashes($m[1]);
        }
        if (preg_match("/^'([^']*)'/", $raw, $m)) {
            return $m[1];
        }

        return trim(preg_replace('/\s+#.*$/', '', $raw));
    }
}
