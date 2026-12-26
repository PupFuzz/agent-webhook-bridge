<?php

namespace Tests\Feature\Config;

use App\Bridge\Classifiers\EventDrivenClassifier;
use App\Bridge\Classifiers\InboxOnlyClassifier;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\ClassifierResolver;
use Tests\Fixtures\CtorRequiringClassifier;
use Tests\TestCase;

class ClassifierResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ClassifierResolver::flush();
    }

    protected function tearDown(): void
    {
        ClassifierResolver::flush();
        parent::tearDown();
    }

    /**
     * @param  array<mixed>  $classifier
     */
    private function config(array $classifier): AgentConfig
    {
        return AgentConfig::fromArray('a', [
            'identity' => ['self' => 'a'],
            'api' => ['kanban' => ['base_url' => 'https://k.example.com', 'token_path' => '/t']],
            'receiver' => ['base_url' => 'https://b.example.com/webhooks'],
            'subscriptions' => [],
            'classifier' => $classifier,
        ]);
    }

    public function test_resolves_default_inbox_only(): void
    {
        $classifier = ClassifierResolver::for($this->config([]));
        $this->assertInstanceOf(InboxOnlyClassifier::class, $classifier);
    }

    public function test_resolves_custom_class(): void
    {
        $classifier = ClassifierResolver::for($this->config(['class' => EventDrivenClassifier::class]));
        $this->assertInstanceOf(EventDrivenClassifier::class, $classifier);
    }

    public function test_unknown_class_throws(): void
    {
        $this->expectException(ConfigException::class);
        ClassifierResolver::for($this->config(['class' => 'App\\Nope\\DoesNotExist']));
    }

    public function test_non_classifier_class_throws(): void
    {
        $this->expectException(ConfigException::class);
        ClassifierResolver::for($this->config(['class' => \stdClass::class]));
    }

    public function test_instances_are_cached_per_class(): void
    {
        $a = ClassifierResolver::for($this->config([]));
        $b = ClassifierResolver::for($this->config([]));
        $this->assertSame($a, $b);
    }

    public function test_probe_passes_a_valid_classifier(): void
    {
        $this->assertNull(ClassifierResolver::probeLoadable(InboxOnlyClassifier::class));
    }

    public function test_probe_reports_a_missing_class(): void
    {
        $this->assertStringContainsString('not found', (string) ClassifierResolver::probeLoadable('App\\Nope\\DoesNotExist'));
    }

    public function test_probe_reports_a_non_classifier(): void
    {
        $this->assertStringContainsString('must implement', (string) ClassifierResolver::probeLoadable(\stdClass::class));
    }

    public function test_probe_reports_an_out_of_date_classify_signature(): void
    {
        // The headline #2053 case: a classifier on the pre-DL-025 positional
        // signature is an UNCATCHABLE E_COMPILE_ERROR on declaration. Reference
        // it ONLY by string so this (parent) process never autoloads it — the
        // probe loads it out-of-process and must map the child's compile-fatal
        // to the "out-of-date signature" reason.
        $reason = (string) ClassifierResolver::probeLoadable('Tests\\Fixtures\\StaleSignatureClassifier');

        $this->assertStringContainsString('out-of-date classify() signature', $reason);
    }

    public function test_for_wraps_a_constructor_requiring_classifier_in_a_config_exception(): void
    {
        // SF-1 (#2053): a constructor that needs args ArgumentCountErrors on
        // `new $class` — it must surface as a catchable ConfigException, not an
        // uncaught 500.
        $cfg = AgentConfig::fromArray('a', [
            'classifier' => ['class' => CtorRequiringClassifier::class],
            'subscriptions' => [],
        ]);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/not newable/');

        ClassifierResolver::for($cfg);
    }
}
