<?php

namespace App\Operations;

use App\Models\Agent;
use App\Models\User;

/** Who is doing something. People and agents call the same operations. Agents need approval for consequential ones. */
final readonly class Actor
{
    private function __construct(public string $kind, public ?User $user = null, public ?Agent $agent = null) {}

    public static function human(User $user): self
    {
        return new self('human', $user);
    }

    public static function agent(Agent $agent): self
    {
        return new self('agent', agent: $agent);
    }

    public static function system(): self
    {
        return new self('system');
    }

    public function isAgent(): bool
    {
        return $this->kind === 'agent';
    }

    public function isHuman(): bool
    {
        return $this->kind === 'human';
    }

    /** The name recorded on content this actor writes. */
    public function name(): string
    {
        return $this->kind === 'agent' ? (string) $this->agent?->name : ($this->kind === 'human' ? (string) $this->user?->name : 'system');
    }

    public function label(): string
    {
        return match ($this->kind) {
            'human' => (string) $this->user?->name,
            'agent' => 'agent:'.$this->agent?->name,
            default => 'system',
        };
    }
}
