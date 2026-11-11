<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkflowRunResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $run = $this->resource;

        return $run->toArray() + [
            'work_item_title' => $run->relationLoaded('workItem') ? $run->workItem->title : null,
            'agent_info' => $run->relationLoaded('agent') && $run->agent
                ? ['name' => $run->agent->name, 'runtime' => $run->agent->runtime, 'provider' => $run->agent->provider ?: config('factory.default_provider'), 'model' => $run->agent->model ?: config('factory.default_model')]
                : null,
        ];
    }
}
