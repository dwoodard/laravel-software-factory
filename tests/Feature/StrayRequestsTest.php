<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

test('a test cannot reach a model server it did not fake', function (string $url) {
    expect(fn () => Http::get($url))->toThrow(StrayRequestException::class);
})->with(['lm studio' => 'http://127.0.0.1:1234/v1/models', 'ollama' => 'http://127.0.0.1:11434/api/tags', 'hosted' => 'https://api.anthropic.com/v1/models']);
