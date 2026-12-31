<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Repositories\ProcessRepository;
use App\Services\Metrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProcessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['panel.helper.mode' => 'fake']);
        Cache::flush();
        $this->actingAs(Admin::query()->create(['name' => 'R', 'email' => 'r@example.com', 'password' => 'x']), 'sanctum');
    }

    /** The page as readable text (no \\u00b7 or \\/ escapes), with fluent see / dontSee checks. */
    private function page(string $path): object
    {
        [$pp, $qs] = array_pad(explode('?', $path, 2), 2, '');
        $json = $this->getJson('/api/admin/dynamic-page?path=' . urlencode($pp) . ($qs !== '' ? '&' . $qs : ''))->assertOk()->json();

        return $this->text($json);
    }

    private function text(array $json): object
    {
        $test = $this;

        return new class(json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $json, $test) {
            public function __construct(public string $text, public array $json, private TestCase $test)
            {
            }

            public function assertSee(string $needle): static
            {
                $this->test->assertStringContainsString($needle, $this->text);

                return $this;
            }

            public function assertDontSee(string $needle): static
            {
                $this->test->assertStringNotContainsString($needle, $this->text);

                return $this;
            }
        };
    }

    public function test_live_page(): void
    {
        $r = $this->page('/processes');
        $r->assertSee('Why is it busy?')->assertSee('PHP · demo-shop')->assertSee('Database (MariaDB)')
            ->assertSee('Busiest apps, last 24 hours')->assertSee('Core 8')->assertSee('signal/form');
        $this->assertSame(5, $this->findKey($r->json, 'refreshInterval'));
        $this->assertNull($this->findKey($this->page('/processes?live=0')->json, 'refreshInterval'));

        // Only one app's processes.
        $this->page('/processes?group=' . urlencode('service:mariadb'))->assertSee('Processes of Database (MariaDB) (1)')->assertDontSee('pool www');
        $this->page('/processes?hours=1')->assertSee('Busiest apps, last hour');
    }

    public function test_diagnose(): void
    {
        $repo = app(ProcessRepository::class);
        $top = app(\App\Services\FakeHelper::class)->handle('proc-top', ['400'], null);
        $kinds = array_column($repo->diagnose($top), 0);
        $this->assertContains('Busiest', $kinds); // demo-shop's PHP takes 17.5% of 8 cores

        $top['cpu']['steal'] = 32.0;
        $top['processes'][0]['time'] = 7200;
        $top['processes'][0]['cpu'] = 99.0;
        $found = $repo->diagnose($top);
        $this->assertSame('Host', $found[0][0]);
        $this->assertContains('Runaway', array_column($found, 0));

        $quiet = $top;
        $quiet['cpu'] = ['busy' => 3.0, 'user' => 2.0, 'system' => 1.0, 'iowait' => 0.0, 'steal' => 0.0, 'nice' => 0.0];
        $quiet['groups'] = [];
        $quiet['processes'] = [];
        $this->assertSame('OK', $repo->diagnose($quiet)[0][0]);
    }

    public function test_process_detail_and_trace(): void
    {
        $this->page('/processes/1840')->assertSee('mariadbd · PID 1840')->assertSee('Queries running now')
            ->assertSee("notes LIKE '%gift%'")->assertSee('Trace (5 s)')->assertSee('processes/queries/48211');
        $this->page('/processes/2311')->assertSee('PHP · demo-shop')->assertSee('storage/logs/laravel.log')->assertDontSee('Queries running now');
        $this->page('/processes/99999')->assertSee('This process has ended.');
        $this->page('/processes/1')->assertSee('Not stopped from the panel')->assertDontSee('Stop, kill or pause');

        $start = 3_000_000 + 2311;
        $this->page("/processes/2311/trace?start={$start}")->assertSee('Where the time went')->assertSee('waiting for network or input')
            ->assertSee('storage/framework/sessions');
        $this->page('/processes/2311/trace?start=1')->assertSee('has ended');
    }

    public function test_signal_nice_and_query(): void
    {
        $start = 3_000_000 + 2311;
        $this->text($this->getJson("/api/admin/processes/2311/{$start}/signal/form")->assertOk()->json())
            ->assertSee('Stop, kill or pause a process')->assertSee('php-fpm8.2 (PID 2311)')->assertSee('"KILL"');
        $this->postJson("/api/admin/processes/2311/{$start}/signal", ['signal' => 'NOPE'])->assertStatus(422);
        $this->postJson("/api/admin/processes/2311/1/signal", ['signal' => 'TERM'])->assertStatus(422)->assertSee('has ended');
        $this->postJson("/api/admin/processes/2311/{$start}/signal", ['signal' => 'TERM'])->assertOk()->assertSee('It has ended');
        $this->assertDatabaseHas('activity_logs', ['action' => 'process.term']);
        $this->page('/processes')->assertDontSee('"pid":2311');

        $this->postJson('/api/admin/processes/1/' . (3_000_000 + 1) . '/signal', ['signal' => 'KILL'])->assertStatus(422)->assertSee('not signalled');

        $this->postJson('/api/admin/processes/5120/' . (3_000_000 + 5120) . '/nice', ['nice' => 25])->assertStatus(422);
        $this->postJson('/api/admin/processes/5120/' . (3_000_000 + 5120) . '/nice', ['nice' => 19])->assertOk()->assertSee('priority 19');
        $this->page('/processes/5120')->assertSee('19 (lowered)');

        $this->deleteJson('/api/admin/processes/queries/48211')->assertOk()->assertSee('Query 48211 was stopped');
        $this->postJson('/api/admin/processes/strace')->assertOk()->assertSee('strace is installed');
    }

    public function test_history_from_samples(): void
    {
        $metrics = app(Metrics::class);
        $metrics->record();
        $metrics->record();
        $this->assertSame(2, DB::table('metrics')->count());
        $this->assertSame(6, DB::table('process_samples')->count());

        $history = app(ProcessRepository::class)->history(24);
        $this->assertSame(['php', 'demo-shop', 18.9], [$history[0]['kind'], $history[0]['name'], $history[0]['avg']]);
        $this->assertSame('demo-shop', $metrics->busiest(10)[0]['name']);
        $this->page('/processes')->assertSee('Busiest apps, last 24 hours')->assertSee('18.9');
    }

    private function findKey(mixed $data, string $key): mixed
    {
        if (is_array($data)) {
            if (array_key_exists($key, $data)) {
                return $data[$key];
            }
            foreach ($data as $v) {
                $found = $this->findKey($v, $key);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
