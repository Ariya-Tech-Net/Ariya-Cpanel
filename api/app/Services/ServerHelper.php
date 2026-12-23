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
    public function call(string $command, array $args = [], ?array $input = null, int $timeout = 120): array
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

        if (! ($result['ok'] ?? false)) {
            throw new HelperException((string) ($result['error'] ?? 'The server refused the request.'));
        }

        return $result;
    }
}
