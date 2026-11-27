<?php

namespace App\FactoryJobs;

use App\Models\Agent;
use App\Models\FactoryChange;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\MetaFactory;

/**
 * For every factory on a blueprint: the changes it made to how its agents work (a prompt, a duty, tools) that its
 * blueprint does not have, each a candidate to backport. Changes a blueprint or an upgrade made are not counted.
 * Writes the Templates scan page.
 */
final class TemplatesScan extends AgentJob
{
    public static function key(): string
    {
        return 'templates-scan';
    }

    public function name(): string
    {
        return 'Templates scan';
    }

    public function description(): string
    {
        return "Scans every factory on a blueprint and lists the changes each made that its blueprint lacks (an agent's prompt, duty or tools), with the blueprint each would land in. Writes the Templates scan page. Owners backport the ones that proved themselves.";
    }

    public function free(): bool
    {
        return true;
    }

    public function suggests(): string
    {
        return '15 * * * *';
    }

    public function run(FactoryInstance $factory, Agent $agent, Actor $actor): array
    {
        $meta = MetaFactory::for($factory);
        $rows = [];
        foreach ($meta->factories()->where('status', '!=', 'archived')->orderBy('id')->get() as $f) {
            $from = $f->blueprint();
            if (! $from) {
                continue;
            }
            $changes = FactoryChange::query()->where('factory_id', $f->id)->whereIn('kind', ['prompt', 'duty', 'tools'])->orderBy('id')->get()
                ->reject(fn (FactoryChange $c) => preg_match('/\A(Started from|Upgraded from)/', (string) $c->reason) === 1);
            if ($changes->isEmpty()) {
                continue;
            }
            $rows[] = ['id' => $f->id, 'name' => $f->name, 'blueprint' => "{$from['key']} v{$from['version']}", 'changes' => array_values($changes->map(fn (FactoryChange $c) => [
                'id' => $c->id, 'kind' => $c->kind, 'subject' => str_starts_with($c->subject, 'agent:') ? (string) Agent::query()->whereKey((int) substr($c->subject, 6))->value('name') : $c->subject, 'reason' => $c->reason,
            ])->all())];
        }

        $count = array_sum(array_map(fn (array $r) => count($r['changes']), $rows));
        $html = '<h1>Templates scan</h1><p>'.e(now()->toDayDateTimeString()).'. Changes factories made that their blueprint does not have, each a candidate for its owner to backport.</p>'
            .($rows === [] ? '<p>No factory has changes its blueprint lacks.</p>' : implode('', array_map(fn (array $r) => '<h2>'.e($r['name']).' <small>('.e($r['blueprint']).')</small></h2><ul>'
                .implode('', array_map(fn (array $c) => '<li>Change '.$c['id'].': '.e($c['kind']).' of '.e($c['subject']).($c['reason'] ? ': '.e($c['reason']) : '').'</li>', $r['changes'])).'</ul>', $rows)));
        $page = $this->report($factory, $agent, $actor, 'Templates scan', $html);

        return ['summary' => "{$count} changes in ".count($rows).' factories that their blueprints lack', 'page_id' => $page->id, 'result' => ['factories' => $rows]];
    }
}
