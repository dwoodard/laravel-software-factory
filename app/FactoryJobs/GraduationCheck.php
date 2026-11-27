<?php

namespace App\FactoryJobs;

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;

/**
 * For every empty factory the meta-factory reaches: is it ready to go live? It has an owner, a mission, the checks its
 * project runs, and a team that can run a coding pipeline. Writes the Graduation report page. Going live stays a person's
 * call: the report says which factories are ready.
 */
final class GraduationCheck extends AgentJob
{
    public static function key(): string
    {
        return 'graduation-check';
    }

    public function name(): string
    {
        return 'Graduation check';
    }

    public function description(): string
    {
        return 'Checks each empty factory against what going live needs (an owner, a mission, the project checks set, a team that can run a coding pipeline) and writes the Graduation report page. A person marks a ready factory live.';
    }

    public function free(): bool
    {
        return true;
    }

    public function suggests(): string
    {
        return '0 9 * * 1';
    }

    public function run(FactoryInstance $factory, Agent $agent, Actor $actor): array
    {
        $meta = MetaFactory::for($factory);
        $owners = $meta->owners();
        $rows = [];
        foreach ($meta->factories()->where('status', '!=', 'archived')->orderBy('id')->get()->filter(fn (FactoryInstance $f) => $f->stage() === 'empty') as $f) {
            $checks = FactoryOperations::for($f)->checks();
            $team = true;
            try {
                FactoryOperations::for($f)->pipelineTeam();
            } catch (OperationException) {
                $team = false;
            }
            $missing = array_keys(array_filter([
                'an owner' => ! isset($owners[$f->id]), 'a mission' => trim((string) $f->mission) === '',
                'a test check' => ! isset($checks['test']), 'a developer for the pipeline' => ! $team,
            ]));
            $rows[] = ['id' => $f->id, 'name' => $f->name, 'ready' => $missing === [], 'missing' => $missing];
        }

        $ready = array_values(array_filter($rows, fn (array $r) => $r['ready']));
        $html = '<h1>Graduation report</h1><p>'.e(now()->toDayDateTimeString()).'. Empty factories and what each still needs before a person marks it live.</p>'
            .($rows === [] ? '<p>No factory is empty.</p>' : '<ul>'.implode('', array_map(fn (array $r) => '<li><strong>'.e($r['name']).'</strong>: '
                .($r['ready'] ? 'ready to go live' : 'needs '.e(implode(', ', $r['missing']))).'</li>', $rows)).'</ul>');
        $page = $this->report($factory, $agent, $actor, 'Graduation report', $html);

        return ['summary' => count($rows).' empty, '.count($ready).' ready to go live', 'page_id' => $page->id, 'result' => ['factories' => $rows]];
    }
}
