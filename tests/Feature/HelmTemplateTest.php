<?php

namespace Laravel\Sail\Tests\Feature;

use Illuminate\Support\Facades\File;
use Laravel\Sail\Tests\TestCase;
use Symfony\Component\Process\Process;

class HelmTemplateTest extends TestCase
{
    protected string $chartPath;
    protected string $tmpValuesDir;

    protected function setUp(): void
    {
        parent::setUp();

        $helmCheck = new Process(['helm', 'version', '--short']);
        $helmCheck->run();
        if (! $helmCheck->isSuccessful()) {
            $this->markTestSkipped('helm CLI not available on PATH; skipping helm template tests.');
        }

        $this->chartPath = realpath(__DIR__.'/../../stubs/helm');
        $this->tmpValuesDir = sys_get_temp_dir().'/sail-helm-test-'.uniqid();
        File::makeDirectory($this->tmpValuesDir.'/templates', 0755, true);
        File::copy($this->chartPath.'/Chart.stub', $this->tmpValuesDir.'/Chart.yaml');
        File::copy($this->chartPath.'/values.stub', $this->tmpValuesDir.'/values.yaml');
        foreach (File::files($this->chartPath.'/templates') as $tpl) {
            $dest = $this->tmpValuesDir.'/templates/'.preg_replace('/\.stub$/', '.yaml', $tpl->getFilename());
            File::copy($tpl->getPathname(), $dest);
        }
    }

    protected function tearDown(): void
    {
        if (File::exists($this->tmpValuesDir)) {
            File::deleteDirectory($this->tmpValuesDir);
        }
        parent::tearDown();
    }

    protected function renderChart(array $valuesOverrides = []): string
    {
        $valuesFile = $this->tmpValuesDir.'/overrides.yaml';
        // The baseline values below replace unfilled placeholder strings in values.stub
        // (e.g. `ghcr.io/<organization>/<package>`, `<host>`) so helm template renders
        // without errors. Individual tests may further override via $valuesOverrides.
        File::put($valuesFile, \Symfony\Component\Yaml\Yaml::dump(array_merge([
            'name' => 'testapp',
            'secret' => ['enabled' => false, 'path' => '/fake', 'store' => 'fake'],
            'web' => ['image' => ['repository' => 'ghcr.io/testorg/testapp-web']],
            'worker' => ['image' => ['repository' => 'ghcr.io/testorg/testapp-worker']],
            'ingress' => ['hosts' => [['host' => 'testapp.example.com', 'paths' => [['path' => '/', 'pathType' => 'ImplementationSpecific']]]]],
        ], $valuesOverrides), 10, 2));

        $cmd = ['helm', 'template', 'test-release', $this->tmpValuesDir, '-f', $valuesFile];
        $p = new Process($cmd);
        $p->run();

        if (! $p->isSuccessful()) {
            $this->fail("helm template failed:\n".$p->getErrorOutput());
        }

        return $p->getOutput();
    }

    public function test_termination_grace_defaults_are_omitted(): void
    {
        $this->assertTerminationGrace([], ['web' => null, 'worker' => null, 'scheduler' => null]);
    }

    public function test_worker_termination_grace_is_tier_scoped(): void
    {
        $this->assertTerminationGrace(
            ['worker' => ['terminationGracePeriodSeconds' => 360]],
            ['web' => null, 'worker' => 360, 'scheduler' => null]
        );
    }

    public function test_termination_grace_global_and_tier_precedence(): void
    {
        $this->assertTerminationGrace(
            ['global' => ['terminationGracePeriodSeconds' => 45]],
            ['web' => 45, 'worker' => 45, 'scheduler' => 45]
        );

        $this->assertTerminationGrace([
            'global' => ['terminationGracePeriodSeconds' => 45],
            'web' => ['terminationGracePeriodSeconds' => 12],
            'worker' => ['terminationGracePeriodSeconds' => 0],
            'scheduler' => ['terminationGracePeriodSeconds' => 60],
        ], ['web' => 12, 'worker' => 0, 'scheduler' => 60]);

        $this->assertTerminationGrace([
            'global' => ['terminationGracePeriodSeconds' => 0],
            'web' => ['terminationGracePeriodSeconds' => null],
            'worker' => ['terminationGracePeriodSeconds' => null],
            'scheduler' => ['terminationGracePeriodSeconds' => null],
        ], ['web' => 0, 'worker' => 0, 'scheduler' => 0]);

        $this->assertTerminationGrace([
            'global' => ['terminationGracePeriodSeconds' => null],
            'worker' => ['terminationGracePeriodSeconds' => null],
        ], ['web' => null, 'worker' => null, 'scheduler' => null]);
    }

    private function assertTerminationGrace(array $overrides, array $expected): void
    {
        $podSpecs = $this->extractPodSpecs($this->renderChart($overrides));

        foreach ($expected as $tier => $seconds) {
            $this->assertArrayHasKey($tier, $podSpecs);
            if ($seconds === null) {
                $this->assertArrayNotHasKey('terminationGracePeriodSeconds', $podSpecs[$tier], $tier);
            } else {
                $this->assertArrayHasKey('terminationGracePeriodSeconds', $podSpecs[$tier], $tier);
                $this->assertSame($seconds, $podSpecs[$tier]['terminationGracePeriodSeconds'], $tier);
            }
        }
    }

    private function extractPodSpecs(string $rendered): array
    {
        $podSpecs = [];
        foreach (preg_split('/^---\s*\n/m', $rendered) as $document) {
            if (! preg_match('/^kind: (Deployment|CronJob)$/m', $document, $kind)
                || ! preg_match('/^  name: testapp-(web|worker|scheduler)$/m', $document, $name)) {
                continue;
            }

            // Symfony YAML rejects the identical instance labels already emitted by sail.labels.
            $document = preg_replace('/^( +app\.kubernetes\.io\/instance: [^\r\n]+)\n(?:[ \t]*\n)*\1$/m', '$1', $document);
            $workload = \Symfony\Component\Yaml\Yaml::parse($document);
            $podSpecs[$name[1]] = $kind[1] === 'CronJob'
                ? $workload['spec']['jobTemplate']['spec']['template']['spec']
                : $workload['spec']['template']['spec'];
        }

        return $podSpecs;
    }

    public function test_worker_liveness_checks_local_master_without_bootstrapping_laravel(): void
    {
        $worker = $this->renderWorkerContainer();
        $this->assertSame(['php', 'artisan', 'horizon:status'], $worker['readinessProbe']['exec']['command']);
        $command = $worker['livenessProbe']['exec']['command'];
        $this->assertSame(['sh', '-c'], array_slice($command, 0, 2));
        $this->assertWorkerProbeStatus($command, null, false);
        $this->assertWorkerProbeStatus($command, 'horizon:work', false);
        $this->assertWorkerProbeStatus($command, 'horizon:status', false);
        $this->assertWorkerProbeStatus($command, 'queue:work', false);
        $this->assertWorkerProbeStatus($command, 'horizon', true);
        File::link(PHP_BINARY, $this->tmpValuesDir.'/php84');
        $this->assertWorkerProbeStatus($command, 'horizon', true, $this->tmpValuesDir.'/php84');
    }

    public function test_non_horizon_worker_liveness_checks_queue_worker(): void
    {
        $worker = $this->renderWorkerContainer(['worker' => ['horizon' => false]]);
        $command = $worker['livenessProbe']['exec']['command'];
        $this->assertSame(['sh', '-c'], array_slice($command, 0, 2));
        $this->assertWorkerProbeStatus($command, null, false);
        $this->assertWorkerProbeStatus($command, 'horizon', false);
        $this->assertWorkerProbeStatus($command, 'queue:work', true);
    }

    public function test_explicit_worker_liveness_commands_are_preserved(): void
    {
        foreach (['worker', 'global'] as $scope) {
            $worker = $this->renderWorkerContainer([
                $scope => ['probes' => ['livenessProbe' => ['exec' => ['command' => ['custom-health', '--local']]]]],
            ]);
            $this->assertSame(['custom-health', '--local'], $worker['livenessProbe']['exec']['command']);
        }
        foreach (['httpGet' => ['path' => '/health', 'port' => 80], 'tcpSocket' => ['port' => 9000]] as $handler => $config) {
            $worker = $this->renderWorkerContainer([
                'worker' => ['probes' => ['livenessProbe' => [$handler => $config]]],
            ]);
            $this->assertSame($config, $worker['livenessProbe'][$handler]);
            $this->assertArrayNotHasKey('exec', $worker['livenessProbe']);
        }
        foreach (['worker', 'global'] as $scope) {
            foreach (['enabled', 'localProcess'] as $flag) {
                $worker = $this->renderWorkerContainer([
                    $scope => ['probes' => ['livenessProbe' => [$flag => false]]],
                ]);
                $this->assertArrayNotHasKey('livenessProbe', $worker, $scope.'.'.$flag.' must disable liveness');
            }
        }
    }

    private function renderWorkerContainer(array $overrides = []): array
    {
        foreach (preg_split('/^---\s*\n/m', $this->renderChart($overrides)) as $document) {
            if (preg_match('/^  name: testapp-worker$/m', $document)
                && preg_match('/^      containers:\n(.*)$/ms', $document, $matches)) {
                // Parse the actual container YAML; chart metadata has a pre-existing
                // duplicate label key, unrelated to these probe contracts.
                return \Symfony\Component\Yaml\Yaml::parse("containers:\n".$matches[1])['containers'][0];
            }
        }
        $this->fail('Worker deployment container was not rendered.');
    }

    private function assertWorkerProbeStatus(array $command, ?string $artisanCommand, bool $healthy, ?string $php = null): void
    {
        $fixture = null;
        if ($artisanCommand !== null) {
            File::put($this->tmpValuesDir.'/artisan', '<?php fwrite(STDOUT, "ready"); while (true) { usleep(100000); }');
            $fixture = new Process([$php ?? PHP_BINARY, $this->tmpValuesDir.'/artisan', $artisanCommand]);
            $fixture->start();
            $fixture->waitUntil(fn ($type, $output) => str_contains($output, 'ready'));
        }
        try {
            $probe = new Process($command, $this->tmpValuesDir);
            $probe->run();
            $this->assertSame($healthy, $probe->isSuccessful(), 'Unexpected probe result with '.($artisanCommand ?? 'no worker').': '.$probe->getErrorOutput());
        } finally {
            $fixture?->stop();
        }
    }

    public function test_chart_renders_without_error(): void
    {
        $out = $this->renderChart();
        $this->assertStringContainsString('kind: Deployment', $out);
        $this->assertStringContainsString('name: testapp-web', $out);
    }

    public function test_defaults_secret_is_rendered(): void
    {
        $out = $this->renderChart();
        $this->assertMatchesRegularExpression(
            '/kind:\s*Secret\n[^-]+name:\s*testapp-defaults/',
            $out,
            'Expected a Secret named testapp-defaults to be rendered'
        );
    }

    public function test_log_channel_defaults_to_stderr(): void
    {
        $out = $this->renderChart();
        $this->assertMatchesRegularExpression(
            '/name:\s*testapp-defaults.*?LOG_CHANNEL:\s*"?stderr"?/s',
            $out
        );
    }

    public function test_log_channel_can_be_overridden(): void
    {
        $out = $this->renderChart(['app' => ['logChannel' => 'daily']]);
        $this->assertMatchesRegularExpression(
            '/name:\s*testapp-defaults.*?LOG_CHANNEL:\s*"?daily"?/s',
            $out
        );
    }

    public function test_defaults_secret_renders_when_app_values_is_null(): void
    {
        // Regression: `app: null` in consumer values would panic helm template
        // if the template didn't defend against a nil .Values.app map.
        $out = $this->renderChart(['app' => null]);
        $this->assertMatchesRegularExpression(
            '/name:\s*testapp-defaults.*?LOG_CHANNEL:\s*"?stderr"?/s',
            $out
        );
    }

    public function test_cache_session_absent_without_redis(): void
    {
        $out = $this->renderChart();
        $data = $this->extractSecretStringData($out, 'testapp-defaults');
        $this->assertArrayHasKey('LOG_CHANNEL', $data, 'testapp-defaults Secret not found or stringData not parsed');
        $this->assertArrayNotHasKey('CACHE_STORE', $data);
        $this->assertArrayNotHasKey('SESSION_DRIVER', $data);
    }

    public function test_cache_session_present_with_redis(): void
    {
        // `app: null` drops the values.stub app block so the template
        // fallbacks (database/database) are what gets asserted.
        $out = $this->renderChart(['redis' => ['secret' => 'my-redis'], 'app' => null]);
        $data = $this->extractSecretStringData($out, 'testapp-defaults');
        $this->assertArrayHasKey('CACHE_STORE', $data);
        $this->assertArrayHasKey('SESSION_DRIVER', $data);
        $this->assertSame('database', $data['CACHE_STORE']);
        $this->assertSame('database', $data['SESSION_DRIVER']);
    }

    public function test_cache_store_override(): void
    {
        // Consumers who relied on the pre-CACHE_STORE redis defaults can pin
        // the old behavior via app.cacheStore / app.sessionDriver in values.
        $out = $this->renderChart([
            'redis' => ['secret' => 'my-redis'],
            'app' => ['cacheStore' => 'redis', 'sessionDriver' => 'cookie'],
        ]);
        $data = $this->extractSecretStringData($out, 'testapp-defaults');
        $this->assertSame('redis', $data['CACHE_STORE']);
        $this->assertSame('cookie', $data['SESSION_DRIVER']);
    }

    public function test_envfrom_order_defaults_then_environment(): void
    {
        $out = $this->renderChart();

        // Three envFrom blocks must have this ordering: web Deployment, worker
        // Deployment, scheduler CronJob. A single-match assertion would miss a
        // regression in the scheduler stub.
        // The regex tolerates an optional "optional: true" line after
        // testapp-defaults (presync-migrate uses it because the Secret
        // may not exist during PreSync hooks on first deploy).
        $matches = preg_match_all(
            '/envFrom:\s*'
                .'\n\s*-\s*secretRef:\s*'
                .'\n\s*name:\s*testapp-defaults[^\n]*'
                .'(?:\n\s*optional:\s*true)?'
                .'\s*\n\s*-\s*secretRef:\s*'
                .'\n\s*name:\s*testapp-environment/',
            $out
        );

        $this->assertSame(
            4,
            $matches,
            'Expected envFrom order (defaults then environment) in all 4 rendered locations (web, worker, scheduler, presync-migrate)'
        );
    }

    public function test_sail_log_env_vars_defaults(): void
    {
        $out = $this->renderChart();

        // SAIL_LOG_* env vars now flow through the shared sail.laravelEnv helper
        // and appear on web, worker, AND scheduler — three pod tiers.
        $this->assertSame(3, preg_match_all('/name:\s*SAIL_LOG_MODE\s*\n\s*value:\s*"both"/', $out),
            'SAIL_LOG_MODE=both must appear in web, worker, and scheduler Deployments/CronJobs');
        $this->assertSame(3, preg_match_all('/name:\s*SAIL_LOG_MAX_ARCHIVES\s*\n\s*value:\s*"20"/', $out));
        $this->assertSame(3, preg_match_all('/name:\s*SAIL_LOG_ROTATE_SIZE\s*\n\s*value:\s*"10000000"/', $out));
    }

    public function test_sail_log_env_vars_override(): void
    {
        $out = $this->renderChart([
            'logging' => ['mode' => 'stdout', 'maxArchives' => 5, 'maxFileSize' => 20000000],
        ]);

        $this->assertSame(3, preg_match_all('/name:\s*SAIL_LOG_MODE\s*\n\s*value:\s*"stdout"/', $out));
        $this->assertSame(3, preg_match_all('/name:\s*SAIL_LOG_MAX_ARCHIVES\s*\n\s*value:\s*"5"/', $out));
        $this->assertSame(3, preg_match_all('/name:\s*SAIL_LOG_ROTATE_SIZE\s*\n\s*value:\s*"20000000"/', $out));
    }

    public function test_redis_queue_retry_after_default(): void
    {
        $out = $this->renderChart();

        // REDIS_QUEUE_RETRY_AFTER is emitted unconditionally by sail.laravelEnv
        // so consumer config/queue.php `(int) env('REDIS_QUEUE_RETRY_AFTER', 660)`
        // is wired on web, worker, and scheduler — three pod tiers.
        $this->assertSame(3, preg_match_all('/name:\s*REDIS_QUEUE_RETRY_AFTER\s*\n\s*value:\s*"660"/', $out),
            'REDIS_QUEUE_RETRY_AFTER=660 must appear on web, worker, and scheduler');
    }

    public function test_redis_queue_retry_after_override(): void
    {
        $out = $this->renderChart(['redis' => ['retryAfter' => 1200]]);

        $this->assertSame(3, preg_match_all('/name:\s*REDIS_QUEUE_RETRY_AFTER\s*\n\s*value:\s*"1200"/', $out));
    }

    public function test_redis_use_sentinel_defaults_false_when_secret_set(): void
    {
        $out = $this->renderChart(['redis' => ['secret' => 'test-redis-secret']]);

        // When redis.secret is configured the env block emits REDIS_USE_SENTINEL.
        // Default is false so existing apps don't auto-flip; the consumer opts in.
        $this->assertSame(3, preg_match_all('/name:\s*REDIS_USE_SENTINEL\s*\n\s*value:\s*"false"/', $out),
            'REDIS_USE_SENTINEL=false must appear on web, worker, and scheduler');
    }

    public function test_redis_use_sentinel_true_when_opted_in(): void
    {
        $out = $this->renderChart([
            'redis' => ['secret' => 'test-redis-secret', 'useSentinel' => true],
        ]);

        $this->assertSame(3, preg_match_all('/name:\s*REDIS_USE_SENTINEL\s*\n\s*value:\s*"true"/', $out),
            'REDIS_USE_SENTINEL=true must appear on web, worker, and scheduler when redis.useSentinel is true');
    }

    public function test_optional_redis_timeouts_render_on_all_tiers(): void
    {
        $this->assertLaravelEnv($this->renderChart(['redis' => [
            'secret' => 'test-redis-secret',
            'timeout' => 2.5,
            'readTimeout' => 2.5,
            'retryInterval' => 100,
        ]]), [
            'REDIS_TIMEOUT' => '2.5',
            'REDIS_READ_TIMEOUT' => '2.5',
            'REDIS_RETRY_INTERVAL' => '100',
        ]);
    }

    public function test_redis_timeout_zero_values_are_preserved(): void
    {
        foreach ([0, '0'] as $zero) {
            $this->assertLaravelEnv($this->renderChart(['redis' => [
                'secret' => 'test-redis-secret',
                'timeout' => $zero,
                'readTimeout' => $zero,
                'retryInterval' => $zero,
            ]]), [
                'REDIS_TIMEOUT' => '0',
                'REDIS_READ_TIMEOUT' => '0',
                'REDIS_RETRY_INTERVAL' => '0',
            ]);
        }

        $this->assertLaravelEnv($this->renderChart(['redis' => [
            'secret' => 'test-redis-secret',
            'timeout' => 0,
            'readTimeout' => null,
            'retryInterval' => null,
        ]]), [
            'REDIS_TIMEOUT' => '0',
            'REDIS_READ_TIMEOUT' => null,
            'REDIS_RETRY_INTERVAL' => null,
        ]);
    }

    public function test_unconfigured_redis_timeouts_are_omitted(): void
    {
        foreach ([
            ['secret' => 'test-redis-secret'],
            ['secret' => 'test-redis-secret', 'timeout' => null, 'readTimeout' => null, 'retryInterval' => null],
            ['secret' => '', 'timeout' => 2.5, 'readTimeout' => 2.5, 'retryInterval' => 100],
        ] as $redis) {
            $this->assertLaravelEnv($this->renderChart(['redis' => $redis]), [
                'REDIS_TIMEOUT' => null,
                'REDIS_READ_TIMEOUT' => null,
                'REDIS_RETRY_INTERVAL' => null,
            ]);
        }
    }

    public function test_headless_url_requires_enabled(): void
    {
        $enabled = $this->renderChart(['headless' => ['enabled' => true]]);
        $this->assertLaravelEnv($enabled, ['HEADLESS_URL' => 'http://testapp-headless:3000/content']);
        $this->assertDoesNotMatchRegularExpression('/^  name: testapp-headless$/m', $enabled);

        foreach ([[], ['headless' => ['enabled' => false]]] as $overrides) {
            $disabled = $this->renderChart($overrides);
            $this->assertLaravelEnv($disabled, ['HEADLESS_URL' => null]);
            $this->assertDoesNotMatchRegularExpression('/^  name: testapp-headless$/m', $disabled);
        }
    }

    public function test_headless_null_and_app_null_render_safely(): void
    {
        foreach ([['headless' => null], ['headless' => null, 'app' => null]] as $overrides) {
            $out = $this->renderChart($overrides);
            $this->assertLaravelEnv($out, ['HEADLESS_URL' => null]);
            $this->assertDoesNotMatchRegularExpression('/^  name: testapp-headless$/m', $out);
            $this->assertSame('stderr', $this->extractSecretStringData($out, 'testapp-defaults')['LOG_CHANNEL']);
        }
    }

    public function test_redis_acl_credentials_are_optional_secret_refs(): void
    {
        $references = [];
        foreach ([
            'REDIS_USERNAME' => 'username',
            'REDIS_SENTINEL_USERNAME' => 'sentinel_username',
            'REDIS_SENTINEL_PASSWORD' => 'sentinel_password',
        ] as $environmentName => $secretKey) {
            $references[$environmentName] = ['secretKeyRef' => [
                'name' => 'test-redis-secret',
                'key' => $secretKey,
                'optional' => true,
            ]];
        }

        $this->assertLaravelEnv($this->renderChart(['redis' => ['secret' => 'test-redis-secret']]), $references);
        $this->assertLaravelEnv($this->renderChart(), array_fill_keys(array_keys($references), null));
    }

    private function assertLaravelEnv(string $rendered, array $expected): void
    {
        $podSpecs = $this->extractPodSpecs($rendered);
        foreach (['web', 'worker', 'scheduler'] as $tier) {
            $this->assertArrayHasKey($tier, $podSpecs);
            $env = $podSpecs[$tier]['containers'][0]['env'];
            foreach ($expected as $name => $value) {
                $matches = array_values(array_filter($env, fn ($entry) => $entry['name'] === $name));
                $message = $tier.' '.$name;
                $this->assertCount($value === null ? 0 : 1, $matches, $message);
                if ($value !== null) {
                    $field = is_array($value) ? 'valueFrom' : 'value';
                    $this->assertSame($value, $matches[0][$field], $message);
                }
            }
        }
    }

    public function test_scheduler_now_has_db_and_redis_env_wired(): void
    {
        // Regression guard for the scheduler CronJob bug that caused WEBSITE-10/B/C/D:
        // before this refactor the scheduler only had envFrom (-defaults, -environment)
        // which left DB_HOST and REDIS_HOST unset → app fell back to 127.0.0.1 in prod.
        // The shared sail.laravelEnv helper now wires all three tiers.
        $out = $this->renderChart([
            'database' => ['secret' => 'test-db-secret'],
            'redis' => ['secret' => 'test-redis-secret'],
        ]);

        // REDIS_HOST appears on web + worker + scheduler (not presync-migrate, which
        // doesn't talk to redis). DB_HOST appears on those three plus presync-migrate.
        $this->assertSame(3, preg_match_all('/name:\s*REDIS_HOST/', $out));

        // Targeted regression guard: the scheduler CronJob's env block must include
        // DB_HOST and REDIS_HOST. Grab just the CronJob document and verify in isolation.
        $this->assertMatchesRegularExpression('/kind:\s*CronJob/', $out, 'CronJob is rendered');
        $cronjob = $this->extractDocument($out, 'CronJob');
        $this->assertStringContainsString('DB_HOST', $cronjob,
            'scheduler CronJob must wire DB_HOST — regression guard for WEBSITE-10');
        $this->assertStringContainsString('REDIS_HOST', $cronjob,
            'scheduler CronJob must wire REDIS_HOST — regression guard for WEBSITE-B/C/D');
    }

    public function test_default_resources_when_nothing_set(): void
    {
        $out = $this->renderChart(['resources' => null]);
        $this->assertMatchesRegularExpression(
            '/resources:\s*\n\s*requests:\s*\n\s*cpu:\s*100m\s*\n\s*memory:\s*256Mi/',
            $out
        );
    }

    public function test_top_level_resources_used_when_tier_unset(): void
    {
        $out = $this->renderChart([
            'resources' => [
                'requests' => ['cpu' => '250m', 'memory' => '512Mi'],
                'limits' => ['cpu' => '750m', 'memory' => '1Gi'],
            ],
        ]);

        // Top-level resources fallback should apply to BOTH web and worker deployments
        $this->assertSame(
            2,
            preg_match_all('/name:\s*testapp-(?:web|worker).*?resources:.*?cpu:\s*250m/s', $out),
            'Top-level resources fallback should be rendered in both web and worker Deployments'
        );
    }

    public function test_gotenberg_deployment_and_service_render_when_enabled(): void
    {
        // values.stub ships gotenberg.enabled: true, so the baseline render
        // already includes it; assert explicitly anyway for clarity.
        $out = $this->renderChart(['gotenberg' => ['enabled' => true]]);

        $this->assertMatchesRegularExpression(
            '/kind:\s*Deployment\n[^-]*?name:\s*testapp-gotenberg/s',
            $out,
            'Expected a Deployment named testapp-gotenberg'
        );
        $this->assertMatchesRegularExpression(
            '/kind:\s*Service\n[^-]*?name:\s*testapp-gotenberg/s',
            $out,
            'Expected a Service named testapp-gotenberg'
        );

        // Grab the gotenberg Deployment specifically. Matching on a bare substring
        // would wrongly hit the web Deployment, whose env block contains the string
        // "testapp-gotenberg" inside the GOTENBERG_URL value — so match the
        // metadata name on its own line instead.
        $gotenberg = '';
        foreach (preg_split("/^---\s*\n/m", $out) as $doc) {
            if (preg_match('/kind:\s*Deployment/', $doc) && preg_match('/^\s*name:\s*testapp-gotenberg\s*$/m', $doc)) {
                $gotenberg = $doc;
                break;
            }
        }
        $this->assertStringContainsString('image: gotenberg/gotenberg:8', $gotenberg);
        $this->assertStringContainsString('path: /health', $gotenberg);
        $this->assertStringContainsString('containerPort: 3000', $gotenberg);
    }

    public function test_gotenberg_omitted_when_disabled(): void
    {
        $out = $this->renderChart(['gotenberg' => ['enabled' => false]]);

        $this->assertStringNotContainsString('testapp-gotenberg', $out,
            'Gotenberg Deployment/Service must not render when gotenberg.enabled is false');
    }

    public function test_gotenberg_renders_when_values_is_null(): void
    {
        // Regression: `gotenberg: null` in consumer values would panic helm template
        // (nil pointer evaluating .Values.gotenberg.enabled) if the template didn't
        // bind `.Values.gotenberg | default dict` before dereferencing. Mirrors the
        // existing app:null guard. The chart must still render and simply omit gotenberg.
        $out = $this->renderChart(['gotenberg' => null]);

        $this->assertStringContainsString('kind: Deployment', $out, 'chart must still render with gotenberg: null');
        $this->assertStringNotContainsString('testapp-gotenberg', $out,
            'gotenberg must be omitted (not error) when its values block is null');
    }

    public function test_gotenberg_url_wired_into_all_laravel_pods(): void
    {
        $out = $this->renderChart(['gotenberg' => ['enabled' => true]]);

        // GOTENBERG_URL flows through the shared sail.laravelEnv helper, so it
        // appears on web, worker, and scheduler — the same three tiers as SAIL_LOG_*.
        $this->assertSame(
            3,
            preg_match_all('#name:\s*GOTENBERG_URL\s*\n\s*value:\s*"http://testapp-gotenberg:3000"#', $out),
            'GOTENBERG_URL=http://testapp-gotenberg:3000 must appear on web, worker, and scheduler'
        );
    }

    public function test_gotenberg_url_absent_when_disabled(): void
    {
        $out = $this->renderChart(['gotenberg' => ['enabled' => false]]);

        $this->assertSame(0, preg_match_all('/name:\s*GOTENBERG_URL/', $out),
            'GOTENBERG_URL must not be wired into any pod when gotenberg is disabled');
    }

    /**
     * Returns the YAML document with the matching `kind:` from a multi-doc helm
     * template render. Documents are separated by `^---`.
     */
    private function extractDocument(string $rendered, string $kind): string
    {
        foreach (preg_split("/^---\s*\n/m", $rendered) as $doc) {
            if (preg_match('/^kind:\s*'.preg_quote($kind, '/').'\b/m', $doc)) {
                return $doc;
            }
        }

        return '';
    }

    public function test_tier_resources_win_over_top_level(): void
    {
        $out = $this->renderChart([
            'resources' => [
                'requests' => ['cpu' => '250m', 'memory' => '512Mi'],
            ],
            'web' => [
                'resources' => [
                    'requests' => ['cpu' => '500m', 'memory' => '768Mi'],
                ],
            ],
        ]);

        // Web tier override wins
        $this->assertMatchesRegularExpression(
            '/name:\s*testapp-web.*?resources:\s*\n\s*requests:\s*\n\s*cpu:\s*500m/s',
            $out,
            'web.resources should override top-level'
        );

        // Worker tier (not overridden) keeps top-level fallback
        $this->assertMatchesRegularExpression(
            '/name:\s*testapp-worker.*?resources:.*?cpu:\s*250m/s',
            $out,
            'worker should still use top-level fallback when no worker.resources set'
        );
    }

    /**
     * Extract key-value pairs from the stringData block of a named Secret document
     * inside a multi-document rendered chart output.
     *
     * Uses regex rather than Symfony\Yaml::parse because sail.labels emits duplicate
     * app.kubernetes.io/instance keys (pre-existing _helpers.tpl bug) that the YAML
     * parser rejects with "Duplicate key detected".
     *
     * @return array<string, string>
     */
    protected function extractSecretStringData(string $yaml, string $name): array
    {
        $docs = preg_split('/^---$/m', $yaml);
        foreach ($docs as $doc) {
            if (! preg_match('/kind:\s*Secret\b/', $doc)) {
                continue;
            }
            if (! preg_match('/name:\s*'.preg_quote($name, '/').'(\s|$)/m', $doc)) {
                continue;
            }
            if (! preg_match('/^stringData:\s*\n((?:[ \t]+\S[^\n]*\n?)*)/m', $doc, $blockMatch)) {
                return [];
            }
            $result = [];
            preg_match_all('/^[ \t]+([\w_]+):\s*"?([^"\n]*)"?$/m', $blockMatch[1], $kvMatches, PREG_SET_ORDER);
            foreach ($kvMatches as $kv) {
                $result[trim($kv[1])] = trim($kv[2]);
            }
            return $result;
        }
        return [];
    }
}
