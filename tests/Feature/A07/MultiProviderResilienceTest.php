<?php

declare(strict_types=1);

namespace Tests\Feature\A07;

use App\Domain\Ai\AiMessage;
use App\Services\Ai\AiModelHealth;
use App\Services\Ai\AiProviderResolver;
use App\Services\Ai\ModelCandidate;
use App\Services\Ai\ModelCatalog;
use App\Services\Ai\ModelPool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MultiProviderResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.enabled' => true,
            'ai.primary' => ['base_url' => null, 'api_key' => null, 'model' => null],
            'ai.fallback' => ['base_url' => null, 'api_key' => null, 'model' => null],
            'ai.pool' => [],
            'ai.extra_models' => [],
            'ai.providers' => [],
            'ai.openrouter.dynamic_pool' => false,
            'ai.openrouter.include_free_router' => false,
            'ai.routing.prefer_training_for_public' => false,
        ]);
    }

    /**
     * @param  list<string>  $models
     * @return array<string, mixed>
     */
    private function provider(string $base, string $key, array $models, int $priority, string $policy = 'standard'): array
    {
        return [
            'base_url' => $base,
            'api_key' => $key,
            'models' => $models,
            'priority' => $priority,
            'capabilities' => ['chat', 'tools'],
            'data_policy' => $policy,
            'enabled' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $content): array
    {
        return ['id' => 'r', 'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]]];
    }

    public function test_a_healthy_model_aged_past_success_ttl_is_not_marked_degraded_or_demoted_behind_low_priority_models(): void
    {
        $this->travelTo(Carbon::parse('2026-11-26 10:00:00', 'UTC'));

        config([
            'ai.health.success_ttl_seconds' => 900,
            'ai.providers' => [
                'groq' => $this->provider('https://groq.test/v1', 'k1', ['gpt-oss-120b'], 2),
                'openrouter' => $this->provider('https://or.test/v1', 'k2', ['tiny-fallback'], 202),
            ],
        ]);

        $health = app(AiModelHealth::class);
        $resolver = app(AiProviderResolver::class);

        $groq = collect(app(ModelPool::class)->all())->firstWhere('model', 'gpt-oss-120b');
        $this->assertInstanceOf(ModelCandidate::class, $groq);

        // Succeeded cleanly with 0 failures.
        $health->recordSuccess($groq, 900);

        // 20 minutes pass without traffic (past 900s success_ttl_seconds).
        $this->travel(20)->minutes();

        $snapshot = collect($resolver->snapshot());
        $groqRow = $snapshot->firstWhere('model', 'gpt-oss-120b');

        $this->assertNotNull($groqRow);
        $this->assertSame('unchecked', $groqRow['state'], 'A healthy idle model with 0 fails must not be labelled degraded.');
        $this->assertSame('gpt-oss-120b', $snapshot->first()['model'], 'Priority 2 healthy idle model must stay ahead of untried priority 202 model.');
    }

    public function test_failover_interleaves_independent_providers_before_retrying_sibling_models(): void
    {
        config([
            'ai.max_attempts' => 4,
            'ai.providers' => [
                'openrouter' => $this->provider('https://or.test/v1', 'k-or', ['or-m1', 'or-m2', 'or-m3', 'or-m4'], 5),
                'groq' => $this->provider('https://groq.test/v1', 'k-groq', ['groq-m1'], 10),
            ],
        ]);

        Http::fake([
            'https://or.test/v1/chat/completions' => Http::response(['error' => ['message' => 'upstream overloaded']], 503),
            'https://groq.test/v1/chat/completions' => Http::response($this->text('Groq rescued the turn.')),
        ]);

        $response = app(AiProviderResolver::class)->complete(
            [AiMessage::user('Hola')],
            [],
            null,
            'chat',
            null,
            false,
        );

        $this->assertSame('groq-m1', $response->model);

        $orCalls = Http::recorded()->filter(static fn (array $p): bool => $p[0]->url() === 'https://or.test/v1/chat/completions');
        $groqCalls = Http::recorded()->filter(static fn (array $p): bool => $p[0]->url() === 'https://groq.test/v1/chat/completions');

        $this->assertCount(1, $orCalls, 'After one OpenRouter failure, failover must jump to an independent provider instead of burning sibling attempts.');
        $this->assertCount(1, $groqCalls);
    }

    public function test_groq_model_scoped_429_does_not_disable_sibling_model_while_cloudflare_429_is_account_wide(): void
    {
        config([
            'ai.providers' => [
                'groq' => $this->provider('https://api.groq.com/openai/v1', 'k-groq', ['openai/gpt-oss-120b', 'openai/gpt-oss-20b'], 1),
            ],
        ]);

        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'Rate limit reached for model `openai/gpt-oss-120b` on tokens per minute (TPM).']], 429, ['retry-after' => '15'])
                ->push($this->text('Sibling model answered cleanly.')),
        ]);

        $response = app(AiProviderResolver::class)->complete(
            [AiMessage::user('Hola')],
            [],
            null,
            'chat',
            null,
            true,
        );

        $this->assertSame('openai/gpt-oss-20b', $response->model);
        Http::assertSentCount(2);

        // Cloudflare Workers AI shares a daily neuron pool -> account-wide.
        config([
            'ai.providers' => [
                'cloudflare' => $this->provider('https://api.cloudflare.com/client/v4/accounts/acc/ai/v1', 'k-cf', ['cf-a', 'cf-b'], 1),
                'gemini' => $this->provider('https://generativelanguage.googleapis.com/v1beta/openai', 'k-gem', ['gemini-m1'], 2, 'standard'),
            ],
        ]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/acc/ai/v1/chat/completions' => Http::response(
                ['success' => false, 'errors' => [['message' => 'Rate limit exceeded']]],
                429,
                ['retry-after' => '60'],
            ),
            'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions' => Http::response($this->text('Gemini answered.')),
        ]);

        $cfResp = app(AiProviderResolver::class)->complete(
            [AiMessage::user('Hola')],
            [],
            null,
            'chat',
            null,
            true,
        );

        $this->assertSame('gemini-m1', $cfResp->model);
        $cfCalls = Http::recorded()->filter(static fn (array $p): bool => str_contains($p[0]->url(), 'api.cloudflare.com'));
        $this->assertCount(1, $cfCalls, 'Cloudflare 429 must skip sibling models on the same account.');
    }

    public function test_proactive_near_rate_limit_headers_on_200_yield_next_turn_to_healthy_peer(): void
    {
        config([
            'ai.providers' => [
                'groq' => $this->provider('https://groq.test/v1', 'k1', ['groq-m1'], 1),
                'gemini' => $this->provider('https://gemini.test/v1', 'k2', ['gemini-m1'], 2),
            ],
        ]);

        Http::fake([
            'https://groq.test/v1/chat/completions' => Http::response(
                $this->text('First answer from Groq.'),
                200,
                [
                    'x-ratelimit-limit-requests' => '30',
                    'x-ratelimit-remaining-requests' => '1',
                    'x-ratelimit-reset-requests' => '45s',
                ],
            ),
            'https://gemini.test/v1/chat/completions' => Http::response($this->text('Second answer from Gemini.')),
        ]);

        $resolver = app(AiProviderResolver::class);

        $first = $resolver->complete([AiMessage::user('Turno 1')], [], null, 'chat', null, true);
        $this->assertSame('groq-m1', $first->model);

        $second = $resolver->complete([AiMessage::user('Turno 2')], [], null, 'chat', null, true);
        $this->assertSame('gemini-m1', $second->model, 'Near-limit model must yield proactively to a healthy independent peer before hitting 429.');
    }

    public function test_public_turns_prefer_training_providers_when_conservation_routing_is_enabled(): void
    {
        config([
            'ai.routing.prefer_training_for_public' => true,
            'ai.privacy.allow_training_providers' => false,
            'ai.providers' => [
                'groq' => $this->provider('https://groq.test/v1', 'k1', ['groq-standard'], 1, 'standard'),
                'gemini' => $this->provider('https://gemini.test/v1', 'k2', ['gemini-training'], 5, 'training'),
            ],
        ]);

        Http::fake([
            'https://groq.test/v1/chat/completions' => Http::response($this->text('Standard response')),
            'https://gemini.test/v1/chat/completions' => Http::response($this->text('Training response')),
        ]);

        $resolver = app(AiProviderResolver::class);

        // Public turn -> uses training provider to conserve standard quota.
        $public = $resolver->complete([AiMessage::user('Explica qué es una EPS.')], [], null, 'general', null, false);
        $this->assertSame('gemini-training', $public->model);

        // Private turn -> strictly uses standard provider (training excluded).
        $private = $resolver->complete([AiMessage::user('Consulta de cartera.')], [], null, 'data', null, true);
        $this->assertSame('groq-standard', $private->model);
    }

    public function test_dynamic_catalog_excludes_ultra_small_models_from_tool_pool(): void
    {
        Cache::put('ai.catalog.openrouter', [
            'fetched_at' => now()->timestamp,
            'models' => [
                'liquid/lfm-3-1.7b:free' => ['free' => true, 'tools' => true, 'context' => 32768],
                'vendor/tiny-2b-instruct:free' => ['free' => true, 'tools' => true, 'context' => 32768],
                'nvidia/nemotron-3.5-lightning:free' => ['free' => true, 'tools' => true, 'context' => 131072],
                'google/gemma-4-31b-it:free' => ['free' => true, 'tools' => true, 'context' => 131072],
            ],
        ], 3600);

        $freeToolModels = app(ModelCatalog::class)->freeToolCapable();

        $this->assertNotContains('liquid/lfm-3-1.7b:free', $freeToolModels);
        $this->assertNotContains('vendor/tiny-2b-instruct:free', $freeToolModels);
        $this->assertContains('nvidia/nemotron-3.5-lightning:free', $freeToolModels);
        $this->assertContains('google/gemma-4-31b-it:free', $freeToolModels);
    }

    public function test_additional_free_providers_default_to_training_and_stay_inactive_without_keys(): void
    {
        $defaults = require config_path('ai.php');

        // Credit-card-gated or retired providers must not be advertised.
        $this->assertArrayNotHasKey('cerebras', $defaults['providers']);
        $this->assertArrayNotHasKey('sambanova', $defaults['providers']);
        $this->assertArrayNotHasKey('mistral', $defaults['providers']);
        $this->assertArrayNotHasKey('github_models', $defaults['providers']);

        foreach (['cohere'] as $name) {
            $cfg = config("ai.providers.{$name}");
            $provider = $defaults['providers'][$name] ?? null;

            $this->assertIsArray($provider, "Provider {$name} must be declared in config/ai.php");
            $this->assertSame('training', $provider['data_policy'], "Provider {$name} must default fail-closed to training.");
            $this->assertNull($cfg);
        }
    }

    public function test_http_402_payment_required_quarantines_endpoint_and_fails_over_to_free_peer(): void
    {
        config([
            'ai.providers' => [
                'paid_wall' => $this->provider('https://paidwall.test/v1', 'k-paid', ['m1', 'm2'], 1),
                'cohere' => $this->provider('https://api.cohere.ai/compatibility/v1', 'k-cohere', ['command-a-03-2025'], 2),
            ],
        ]);

        Http::fake([
            'https://paidwall.test/v1/chat/completions' => Http::response(
                ['error' => ['message' => 'A payment method is required.']],
                402,
            ),
            'https://api.cohere.ai/compatibility/v1/chat/completions' => Http::response($this->text('Cohere answered for free.')),
        ]);

        $response = app(AiProviderResolver::class)->complete(
            [AiMessage::user('Hola')],
            [],
            null,
            'chat',
            null,
            true,
        );

        $this->assertSame('command-a-03-2025', $response->model);
        $paidCalls = Http::recorded()->filter(static fn (array $p): bool => str_contains($p[0]->url(), 'paidwall.test'));
        $this->assertCount(1, $paidCalls, 'HTTP 402 must quarantine the endpoint after one refusal instead of probing sibling models.');
    }
}
