<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Models\ToolDefinition;
use App\Services\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/** The four agent controls (context, model, tools, prompt) for a factory's agent. Owners only. */
class FactorySettingsController extends Controller
{
    public function agent(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $agent = $factory->agents()->orderBy('id')->first() ?? throw ValidationException::withMessages(['agent' => 'This factory has no agent.']);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:64'],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reasoning' => ['sometimes', 'nullable', 'in:low,medium,high'],
            'context' => ['sometimes', 'array'],
            'context.window' => ['sometimes', 'integer', 'min:1024', 'max:2000000'],
            'context.compact_at_pct' => ['sometimes', 'integer', 'min:10', 'max:95'],
            'context.force_at_pct' => ['sometimes', 'integer', 'min:20', 'max:99', 'gt:context.compact_at_pct'],
            'context.bar' => ['sometimes', 'in:inline,full,hidden'],
        ]);

        if (isset($data['context'])) {
            $data['context'] = (array) $data['context'] + (array) $agent->context;
        }

        $agent->update($data);
        Activity::record($factory, 'settings.updated', 'Agent settings changed: '.implode(', ', array_keys($data)), $request->user());

        return back();
    }

    public function tools(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $agent = $factory->agents()->orderBy('id')->first() ?? throw ValidationException::withMessages(['agent' => 'This factory has no agent.']);
        $data = $request->validate(['tools' => ['present', 'array'], 'tools.*.id' => ['required', 'integer', 'exists:lsf_tools,id'], 'tools.*.enabled' => ['sometimes', 'boolean']]);

        $sync = [];
        foreach ($data['tools'] as $tool) {
            $sync[$tool['id']] = ['enabled' => $tool['enabled'] ?? true];
        }
        $agent->tools()->sync($sync);
        Activity::record($factory, 'settings.updated', 'Agent tools changed', $request->user());

        return back();
    }

    /** Models the settings screen can offer. Ollama is asked live, hosted ones (names ending in -cloud or :cloud) are left out. */
    public function models(FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('view', $factory);
        $providers = [];

        foreach (array_keys(config('ai.providers')) as $name) {
            $driver = config("ai.providers.{$name}.driver");
            $configured = $driver === 'ollama' ? filled(config("ai.providers.{$name}.url")) : filled(config("ai.providers.{$name}.key"));
            $models = [];

            if ($driver === 'ollama' && $configured) {
                try {
                    $tags = Http::timeout(2)->get(rtrim(config("ai.providers.{$name}.url"), '/').'/api/tags')->json('models') ?? [];
                    $models = array_values(array_filter(array_column($tags, 'name'), fn ($m) => ! str_contains($m, 'cloud') && ! str_contains($m, 'embed')));
                } catch (\Throwable) {
                    $models = [];
                }
            }

            $providers[] = ['name' => $name, 'configured' => $configured, 'models' => $models];
        }

        return response()->json(['providers' => $providers]);
    }

    /** @return array<string, mixed> */
    public static function payload(FactoryInstance $factory): array
    {
        $agent = $factory->agents()->orderBy('id')->first();
        $enabled = $agent ? DB::table('lsf_agent_tool')->where('agent_id', $agent->id)->pluck('enabled', 'tool_id')->all() : [];

        return [
            'agent' => $agent ? [
                'name' => $agent->name, 'instructions' => $agent->instructions, 'provider' => $agent->provider, 'model' => $agent->model, 'reasoning' => $agent->reasoning,
                'defaults' => ['provider' => config('lsf.default_provider'), 'model' => config('lsf.default_model')],
                'context' => ($agent->context ?? []) + ['window' => config('lsf.default_context_window'), 'compact_at_pct' => 70, 'force_at_pct' => 90, 'bar' => 'inline'],
            ] : null,
            'tools' => ToolDefinition::query()->orderBy('name')->get()->map(fn ($t) => [
                'id' => $t->id, 'name' => $t->name, 'version' => $t->version, 'approved' => $t->approved,
                'description' => data_get($t->contract, 'description'), 'enabled' => (bool) ($enabled[$t->id] ?? false),
            ])->values(),
        ];
    }
}
