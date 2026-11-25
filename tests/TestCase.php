<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Page tests assert on what the server sends, not on built assets, so they must pass without a front-end build.
        $this->withoutVite();
        // Nor on server-side rendering, which would call the Vite dev server whenever it happens to be running.
        config(['inertia.ssr.enabled' => false]);

        // No test may reach LM Studio, Ollama or a hosted provider: a call nobody faked fails the test instead.
        Http::preventStrayRequests();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
