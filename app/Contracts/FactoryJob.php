<?php

namespace App\Contracts;

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Operations\Actor;

/**
 * A prebuilt workflow of code plus agents that belongs to an agent, listed in that agent's Jobs. A job that is code only
 * runs free, with Run now; a job with a step only an agent can do runs through the agent's tool for it and costs model use.
 */
interface FactoryJob
{
    /** Stable key, such as graduation-check. */
    public static function key(): string;

    public function name(): string;

    /** What it does, in a sentence or two a person reads before running it. */
    public function description(): string;

    /** True when every step is code, so a run costs nothing. */
    public function free(): bool;

    /** A cron expression the job suggests running on, or null. */
    public function suggests(): ?string;

    /** The tool an agent runs it with, when it takes inputs or a step that needs judgment; null when Run now runs it. */
    public function tool(): ?string;

    /**
     * Run it now, for a job with no tool. Returns a one-line summary and what it found.
     *
     * @return array{summary: string, page_id?: int, result?: array<string, mixed>}
     */
    public function run(FactoryInstance $factory, Agent $agent, Actor $actor): array;
}
