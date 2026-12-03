<?php

namespace Laravel\Sail\Tests\Feature;

use Illuminate\Support\Facades\File;
use Laravel\Sail\Tests\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Regression tests for https://github.com/ReyemTech/sail/issues/20 —
 * sail:helm regeneration must never destroy a consumer-owned values.yaml:
 * committed values (global.tag) win, YAML comments survive (including the
 * `# x-release-please-version` marker), and opinionated stub defaults are
 * not injected into maps the consumer already owns.
 */
class HelmValuesMergeTest extends TestCase
{
    protected string $testBasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testBasePath = sys_get_temp_dir().'/sail-helm-values-test-'.uniqid();
        File::makeDirectory($this->testBasePath, 0755, true);
        $this->app->setBasePath($this->testBasePath);
        chdir($this->testBasePath);
    }

    protected function tearDown(): void
    {
        if (File::exists($this->testBasePath)) {
            File::deleteDirectory($this->testBasePath);
        }

        parent::tearDown();
    }

    protected function valuesPath(): string
    {
        return $this->testBasePath.'/helm/values.yaml';
    }

    /**
     * Write a consumer-owned Helm chart mirroring the issue #20 report:
     * a release-managed tag with the release-please marker comment, a
     * multi-line operational comment block, and customized ingress
     * annotations without the stub's certresolver default.
     */
    protected function writeConsumerChart(): void
    {
        File::makeDirectory($this->testBasePath.'/helm', 0755, true);

        File::put($this->testBasePath.'/helm/Chart.yaml', <<<'YAML'
apiVersion: v2
name: consumerapp
description: consumerapp Helm Chart
type: application
version: 2.35.1
appVersion: 2.35.1
YAML);

        File::put($this->valuesPath(), <<<'YAML'
# ------------------------------------------------------------------------------
# Consumer-managed Helm values. The tag below is bumped by release automation.
# ------------------------------------------------------------------------------
global:
  tag: 2.35.1 # x-release-please-version
  pullPolicy: IfNotPresent
  imagePullSecret: ghcr-auth
name: consumerapp
web:
  enabled: true
  replicaCount: 2
  image:
    repository: ghcr.io/consumer/consumerapp-web
worker:
  enabled: true
  horizon: true
  replicaCount: 1
  image:
    repository: ghcr.io/consumer/consumerapp-worker
secret:
  enabled: true
  path: secret/laravel/consumerapp
  store: vault-backend
logging:
  mode: both
resources:
  requests:
    cpu: 100m
    memory: 256Mi
  limits:
    cpu: "2"
    memory: 1Gi
ingress:
  enabled: true
  className: "traefik"
  annotations:
    "kubernetes.io/ingress.class": "traefik"
    "traefik.ingress.kubernetes.io/router.entrypoints": "websecure"
  hosts:
    - host: consumerapp.example.com
      paths:
        - path: /
          pathType: Prefix
  tls: []
# Snapshot verification is disabled until the backup job is fixed.
# Do not enable without checking OPS-1234 first.
verifySnapshots:
  enabled: false
YAML);
    }

    protected function regenerate(bool $noVersionUpdate = true): void
    {
        $this->artisan('sail:helm', $noVersionUpdate ? ['--no-version-update' => true] : [])
            ->assertExitCode(0);
    }

    public function test_no_version_update_preserves_committed_tag_and_marker(): void
    {
        $this->writeConsumerChart();
        $this->regenerate();

        $text = File::get($this->valuesPath());
        $values = Yaml::parse($text);

        $this->assertSame('2.35.1', (string) $values['global']['tag'], 'global.tag must not be reset to the local build version');
        $this->assertStringContainsString('tag: 2.35.1 # x-release-please-version', $text, 'the release-please marker comment must survive regeneration');
    }

    public function test_comments_survive_regeneration(): void
    {
        $this->writeConsumerChart();
        $this->regenerate();

        $text = File::get($this->valuesPath());

        $this->assertStringContainsString('# Consumer-managed Helm values. The tag below is bumped by release automation.', $text);
        $this->assertStringContainsString('# Snapshot verification is disabled until the backup job is fixed.', $text);
        $this->assertStringContainsString('# Do not enable without checking OPS-1234 first.', $text);
    }

    public function test_stub_defaults_are_not_injected_into_consumer_owned_annotations(): void
    {
        $this->writeConsumerChart();
        $this->regenerate();

        $text = File::get($this->valuesPath());
        $values = Yaml::parse($text);

        $this->assertStringNotContainsString('certresolver', $text, 'opinionated ingress annotation defaults must not be injected');
        $this->assertArrayNotHasKey('traefik.ingress.kubernetes.io/router.tls.certresolver', $values['ingress']['annotations']);
        $this->assertCount(2, $values['ingress']['annotations'], 'consumer-owned annotations map must be left untouched');
    }

    public function test_missing_stub_keys_are_added_without_touching_existing_values(): void
    {
        $this->writeConsumerChart();
        $this->regenerate();

        $values = Yaml::parse(File::get($this->valuesPath()));

        // Missing top-level block appended from the stub.
        $this->assertTrue($values['scheduler']['enabled'] ?? false, 'missing top-level stub keys must still be merged in');

        // Missing nested key inserted into an existing block.
        $this->assertArrayHasKey('maxArchives', $values['logging'], 'missing nested stub keys must be inserted into existing blocks');

        // Existing values in the same block win.
        $this->assertSame('both', $values['logging']['mode']);
        $this->assertSame(2, $values['web']['replicaCount']);
        $this->assertSame('2', (string) $values['resources']['limits']['cpu']);
    }

    public function test_missing_nested_key_added_when_parent_is_flow_style_map(): void
    {
        File::makeDirectory($this->testBasePath.'/helm', 0755, true);

        File::put($this->testBasePath.'/helm/Chart.yaml', <<<'YAML'
apiVersion: v2
name: consumerapp
description: consumerapp Helm Chart
type: application
version: 2.35.1
appVersion: 2.35.1
YAML);

        // The consumer wrote the (stub-owned) logging block using valid
        // flow-style YAML, supplying only `mode`. The stub also defines
        // `maxArchives`, which is missing and must be inserted — without the
        // fix, a flow-style parent caused the key to be silently dropped,
        // leaving the chart rendering with an undefined value.
        File::put($this->valuesPath(), <<<'YAML'
name: consumerapp
logging: { mode: both } # operator-managed
YAML);

        $this->regenerate();

        $text = File::get($this->valuesPath());
        $values = Yaml::parse($text);

        $this->assertIsArray($values, 'regenerated values.yaml must remain valid YAML');
        $this->assertSame('both', $values['logging']['mode'], 'the consumer value must win');
        $this->assertArrayHasKey('maxArchives', $values['logging'], 'missing stub keys under a flow-style parent must be inserted');
        $this->assertStringContainsString('# operator-managed', $text, 'the trailing comment on the parent line must survive expansion');
    }

    public function test_existing_values_win_over_local_config(): void
    {
        $this->writeConsumerChart();
        $this->regenerate();

        $values = Yaml::parse(File::get($this->valuesPath()));

        $this->assertSame('consumerapp', $values['name']);
        $this->assertSame('ghcr.io/consumer/consumerapp-web', $values['web']['image']['repository']);
        $this->assertSame('ghcr.io/consumer/consumerapp-worker', $values['worker']['image']['repository']);
        $this->assertSame('consumerapp.example.com', $values['ingress']['hosts'][0]['host']);
        $this->assertSame('secret/laravel/consumerapp', $values['secret']['path']);
    }

    public function test_regeneration_is_idempotent(): void
    {
        $this->writeConsumerChart();

        $this->regenerate();
        $firstPass = File::get($this->valuesPath());

        $this->regenerate();
        $secondPass = File::get($this->valuesPath());

        $this->assertSame($firstPass, $secondPass, 'a second regeneration must not modify values.yaml again');
    }

    public function test_version_update_rewrites_tag_but_keeps_marker_comment(): void
    {
        $this->writeConsumerChart();
        $this->regenerate(noVersionUpdate: false);

        $text = File::get($this->valuesPath());
        $values = Yaml::parse($text);

        $this->assertSame('1.0.0', (string) $values['global']['tag'], 'an explicit version update must set global.tag');
        $this->assertStringContainsString('tag: 1.0.0 # x-release-please-version', $text, 'the release-please marker comment must survive a tag update');
    }

    public function test_fresh_values_file_is_fully_generated(): void
    {
        $this->regenerate(noVersionUpdate: false);

        $this->assertFileExists($this->valuesPath());
        $values = Yaml::parse(File::get($this->valuesPath()));

        $this->assertSame('TestApp', $values['name']);
        $this->assertSame('1.0.0', (string) $values['global']['tag']);
        $this->assertSame('test.local', $values['ingress']['hosts'][0]['host']);
    }

    public function test_merged_file_remains_valid_yaml(): void
    {
        $this->writeConsumerChart();
        $this->regenerate();

        $values = Yaml::parse(File::get($this->valuesPath()));

        $this->assertIsArray($values);
        $this->assertSame('2.35.1', (string) $values['global']['tag']);
    }

    public function test_compatibility_values_survive_regeneration_and_render(): void
    {
        $this->writeCompatibilityChart();
        $this->regenerateTwiceAndAssertPreservation();

        $resources = $this->renderGeneratedChart();
        $this->assertRenderedSettings(
            $resources,
            ['web' => null, 'worker' => 360, 'scheduler' => null],
            ['REDIS_TIMEOUT' => '2.5', 'REDIS_READ_TIMEOUT' => '2.5', 'REDIS_RETRY_INTERVAL' => '100'],
            'http://consumerapp-headless:3000/content',
        );

        $this->assertArrayHasKey('consumerapp-headless', $resources['Service']);
        $this->assertArrayHasKey('consumerapp-headless', $resources['Deployment']);
        $service = $resources['Service']['consumerapp-headless'];
        $deployment = $resources['Deployment']['consumerapp-headless'];
        $this->assertSame(3000, $service['spec']['ports'][0]['port']);
        $this->assertSame(
            $deployment['spec']['template']['metadata']['labels'],
            $service['spec']['selector'],
        );
    }

    public function test_missing_compatibility_keys_are_added_without_enabling_features(): void
    {
        $this->writeConsumerChart();
        File::append($this->valuesPath(), "\nredis:\n  secret: test-redis-secret\n");
        $consumerValues = File::get($this->valuesPath());

        $this->regenerate();
        $firstPass = File::get($this->valuesPath());
        $this->regenerate();
        $this->assertSame($firstPass, File::get($this->valuesPath()));

        $values = Yaml::parse($firstPass);
        foreach (['global', 'web', 'worker', 'scheduler'] as $tier) {
            $this->assertArrayHasKey('terminationGracePeriodSeconds', $values[$tier]);
            $this->assertNull($values[$tier]['terminationGracePeriodSeconds']);
        }
        foreach (['timeout', 'readTimeout', 'retryInterval'] as $key) {
            $this->assertArrayHasKey($key, $values['redis']);
            $this->assertNull($values['redis'][$key]);
        }
        $this->assertFalse($values['headless']['enabled']);

        $grace = ['web' => null, 'worker' => null, 'scheduler' => null];
        $redis = ['REDIS_TIMEOUT' => null, 'REDIS_READ_TIMEOUT' => null, 'REDIS_RETRY_INTERVAL' => null];
        $this->assertRenderedSettings($this->renderGeneratedChart(), $grace, $redis, null);

        File::put($this->valuesPath(), $consumerValues."headless: null # consumer-owned\napp: null\n");
        $this->regenerate();
        $firstPass = File::get($this->valuesPath());
        $this->regenerate();
        $this->assertSame($firstPass, File::get($this->valuesPath()));
        $this->assertStringContainsString('headless: null # consumer-owned', $firstPass);
        $values = Yaml::parse($firstPass);
        $this->assertArrayHasKey('app', $values);
        $this->assertNull($values['app']);
        $this->assertRenderedSettings($this->renderGeneratedChart(), $grace, $redis, null);
    }

    public function test_production_compatibility_overrides_win_after_regeneration(): void
    {
        $this->writeCompatibilityChart();
        $this->regenerateTwiceAndAssertPreservation();

        $resources = $this->renderGeneratedChart(withProduction: true);
        $this->assertRenderedSettings(
            $resources,
            ['web' => 45, 'worker' => 0, 'scheduler' => 45],
            ['REDIS_TIMEOUT' => '0', 'REDIS_READ_TIMEOUT' => '0', 'REDIS_RETRY_INTERVAL' => '0'],
            null,
        );
        $this->assertArrayNotHasKey('consumerapp-headless', $resources['Service']);
        $this->assertArrayNotHasKey('consumerapp-headless', $resources['Deployment']);
    }

    private function writeCompatibilityChart(): void
    {
        $this->writeConsumerChart();
        $values = str_replace(
            "worker:\n  enabled: true",
            "worker:\n  enabled: true\n  terminationGracePeriodSeconds: 360 # allow queue jobs to drain",
            File::get($this->valuesPath()),
        );
        File::put($this->valuesPath(), $values."\n".<<<'YAML'
redis:
  secret: test-redis-secret
  timeout: 2.5 # connection timeout in seconds
  readTimeout: 2.5 # read timeout in seconds
  retryInterval: 100 # retry interval in milliseconds
headless:
  enabled: true # use the consumer-owned browser service
YAML);

        File::put($this->testBasePath.'/helm/values.production.yaml', <<<'YAML'
# Production overrides are owned by the consumer.
global:
  terminationGracePeriodSeconds: 45
worker:
  terminationGracePeriodSeconds: 0
redis:
  timeout: 0
  readTimeout: 0
  retryInterval: 0
headless:
  enabled: false
YAML);

        File::makeDirectory($this->testBasePath.'/helm/templates', 0755, true);
        File::put($this->testBasePath.'/helm/templates/headless.yaml', <<<'YAML'
{{- if .Values.headless.enabled }}
apiVersion: apps/v1
kind: Deployment
metadata:
  name: consumerapp-headless
spec:
  selector:
    matchLabels:
      app: consumerapp-headless
  template:
    metadata:
      labels:
        app: consumerapp-headless
    spec:
      containers:
        - name: headless
          image: example.invalid/consumer/headless:test
          ports:
            - containerPort: 3000
---
apiVersion: v1
kind: Service
metadata:
  name: consumerapp-headless
spec:
  selector:
    app: consumerapp-headless
  ports:
    - port: 3000
      targetPort: 3000
{{- end }}
YAML);
    }

    private function regenerateTwiceAndAssertPreservation(): void
    {
        $productionPath = $this->testBasePath.'/helm/values.production.yaml';
        $headlessPath = $this->testBasePath.'/helm/templates/headless.yaml';
        $production = File::get($productionPath);
        $headless = File::get($headlessPath);

        $this->regenerate();
        $firstPass = File::get($this->valuesPath());
        $this->assertSame($production, File::get($productionPath));
        $this->assertSame($headless, File::get($headlessPath));

        $this->regenerate();
        $this->assertSame($firstPass, File::get($this->valuesPath()));
        $this->assertSame($production, File::get($productionPath));
        $this->assertSame($headless, File::get($headlessPath));

        foreach ([
            'tag: 2.35.1 # x-release-please-version',
            'terminationGracePeriodSeconds: 360 # allow queue jobs to drain',
            'timeout: 2.5 # connection timeout in seconds',
            'readTimeout: 2.5 # read timeout in seconds',
            'retryInterval: 100 # retry interval in milliseconds',
            'enabled: true # use the consumer-owned browser service',
        ] as $annotatedValue) {
            $this->assertStringContainsString($annotatedValue, $firstPass);
        }
    }

    private function renderGeneratedChart(bool $withProduction = false): array
    {
        $helm = (new ExecutableFinder)->find('helm');
        if ($helm === null) {
            $this->markTestSkipped('helm CLI not available on PATH; skipping chart rendering.');
        }

        $chart = $this->testBasePath.'/helm';
        $command = [$helm, 'template', 'test-release', $chart, '-f', $this->valuesPath()];
        if ($withProduction) {
            array_push($command, '-f', $chart.'/values.production.yaml');
        }

        $process = new Process($command, $this->testBasePath);
        $process->mustRun();

        $resources = [];
        foreach (preg_split('/^---\s*\n/m', $process->getOutput()) as $document) {
            if (! preg_match('/^kind: (Deployment|CronJob|Service)$/m', $document)) {
                continue;
            }

            // The chart already emits identical instance labels that Symfony YAML rejects.
            $document = preg_replace('/^( +app\.kubernetes\.io\/instance: [^\r\n]+)\n(?:[ \t]*\n)*\1$/m', '$1', $document);
            $resource = Yaml::parse($document);
            $resources[$resource['kind']][$resource['metadata']['name']] = $resource;
        }

        return $resources;
    }

    private function assertRenderedSettings(array $resources, array $grace, array $redis, ?string $headlessUrl): void
    {
        $expectedEnv = $redis + ['HEADLESS_URL' => $headlessUrl];
        foreach ([
            'REDIS_USERNAME' => 'username',
            'REDIS_SENTINEL_USERNAME' => 'sentinel_username',
            'REDIS_SENTINEL_PASSWORD' => 'sentinel_password',
        ] as $name => $key) {
            $expectedEnv[$name] = ['secretKeyRef' => [
                'name' => 'test-redis-secret',
                'key' => $key,
                'optional' => true,
            ]];
        }

        foreach ($grace as $tier => $seconds) {
            $podSpec = $tier === 'scheduler'
                ? $resources['CronJob']['consumerapp-scheduler']['spec']['jobTemplate']['spec']['template']['spec']
                : $resources['Deployment']['consumerapp-'.$tier]['spec']['template']['spec'];

            if ($seconds === null) {
                $this->assertArrayNotHasKey('terminationGracePeriodSeconds', $podSpec, $tier);
            } else {
                $this->assertSame($seconds, $podSpec['terminationGracePeriodSeconds'], $tier);
            }

            $environment = $podSpec['containers'][0]['env'];
            foreach ($expectedEnv as $name => $value) {
                $matches = array_values(array_filter($environment, fn ($entry) => $entry['name'] === $name));
                $message = $tier.' '.$name;
                $this->assertCount($value === null ? 0 : 1, $matches, $message);
                if ($value !== null) {
                    $field = is_array($value) ? 'valueFrom' : 'value';
                    $this->assertSame($value, $matches[0][$field], $message);
                }
            }
        }
    }
}
