<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * The bridge to server/cpanel-helper — the only code path that changes nginx,
 * certificates, DKIM keys or services. Everything goes through {@see call()}, so
 * there is one place that decides how root is reached and one place that logs it.
 *
 * Locally (PANEL_HELPER_MODE=fake) the answers come from {@see FakeHelper}, so the
 * whole panel can be clicked through without a server.
 */
class ServerHelper
{
    /** The first helper version that can update itself (helper-update). */
    public const SELF_UPDATE_SINCE = 20;

    public function __construct(private readonly FakeHelper $fake)
    {
    }

    /**
     * @param  array<int, string>  $args
     * @param  array<string, mixed>|null  $input  sent as JSON on stdin
     * @return array<string, mixed>
     *
     * @throws HelperException
     */
    /** Read-only commands: not worth a line in an action's log. */
    private const QUIET = ['status', 'cert-list', 'site-log', 'site-disk', 'mail-usage', 'mail-queue', 'dkim-show', 'proc-top', 'proc-show', 'proc-usage'];

    public function call(string $command, array $args = [], ?array $input = null, int $timeout = 120): array
    {
        $started = hrtime(true);
        try {
            $result = $this->dispatch($command, $args, $input, $timeout);
        } catch (HelperException $e) {
            $this->trace($command, $args, false, $e->getMessage(), $started);
            throw $e;
        }
        $this->trace($command, $args, (bool) ($result['ok'] ?? false),
            ($result['ok'] ?? false) ? $this->describe($result) : (string) ($result['error'] ?? 'refused'), $started);

        if (! ($result['ok'] ?? false)) {
            if (($result['error'] ?? '') === 'unknown command') {
                throw new HelperException(self::outdated($command));
            }
            throw new HelperException((string) ($result['error'] ?? 'The server refused the request.'));
        }

        return $result;
    }

    /** The installed root helper is older than this code (setup-root.sh not re-run after an update). */
    public static function outdated(?string $command = null): string
    {
        return 'The root helper on this server is out of date' . ($command ? " (it does not know \"{$command}\")" : '')
            . '. Update it on the server: sudo bash ' . dirname(base_path()) . '/server/setup-root.sh — or run bash '
            . dirname(base_path()) . '/server/update.sh --no-pull, which does it for you.';
    }

    private function trace(string $command, array $args, bool $ok, string $output, int $started): void
    {
        if (! in_array($command, self::QUIET, true)) {
            Activity::trace(trim('cpanel-helper ' . $command . ' ' . implode(' ', $args)), $ok, $output,
                (int) ((hrtime(true) - $started) / 1e6));
        }
    }

    /** A helper answer as log text: its "output" field verbatim, the rest as JSON. */
    private function describe(array $result): string
    {
        $text = (string) ($result['output'] ?? '');
        unset($result['ok'], $result['output'], $result['config']);
        if (isset($result['nginx_test'])) {
            $text = trim($result['nginx_test'] . "\n" . $text);
            unset($result['nginx_test']);
        }
        $rest = $result ? json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';

        return trim($text . ($text !== '' && $rest !== '' ? "\n" : '') . $rest);
    }

    /** @return array<string, mixed> */
    private function dispatch(string $command, array $args, ?array $input, int $timeout): array
    {
        if (config('panel.helper.mode') === 'fake') {
            $result = $this->fake->handle($command, $args, $input);
        } else {
            $process = new Process(['sudo', '-n', config('panel.helper.path'), $command, ...$args]);
            $process->setTimeout($timeout + 15);
            if ($input !== null) {
                $process->setInput(json_encode($input));
            }
            $process->run();

            $result = json_decode(trim($process->getOutput()), true);

            if (! is_array($result)) {
                Log::error('cpanel-helper returned no JSON', [
                    'command' => $command,
                    'exit' => $process->getExitCode(),
                    'stderr' => mb_substr($process->getErrorOutput(), 0, 2000),
                ]);

                $stderr = trim($process->getErrorOutput());
                throw new HelperException(str_contains($stderr, 'password is required')
                    ? 'The panel is not allowed to run the server helper yet (sudoers entry missing). Run server/setup-root.sh on the server.'
                    : 'The server helper did not answer: ' . mb_substr($stderr ?: 'no output', 0, 500));
            }
        }

        return $result;
    }
}
