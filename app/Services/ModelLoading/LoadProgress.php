<?php

namespace App\Services\ModelLoading;

/** How far a model load has got. The percent is null when the provider does not say. */
final readonly class LoadProgress
{
    public function __construct(public ?int $percent = null, public ?string $message = null) {}
}
