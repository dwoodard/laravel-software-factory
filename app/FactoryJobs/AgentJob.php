<?php

namespace App\FactoryJobs;

use App\Contracts\FactoryJob;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Page;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;

/** What the jobs share: one that runs through a tool refuses Run now, and a report page is written or rewritten by title. */
abstract class AgentJob implements FactoryJob
{
    public function suggests(): ?string
    {
        return null;
    }

    public function tool(): ?string
    {
        return null;
    }

    public function run(FactoryInstance $factory, Agent $agent, Actor $actor): array
    {
        throw new OperationException('invalid', "{$this->name()} runs through {$this->tool()}: ask {$agent->name} to run it.");
    }

    /** Write the job's report page in the agent's name, the same page each run, so the newest report is always there. */
    protected function report(FactoryInstance $factory, Agent $agent, Actor $actor, string $title, string $html): Page
    {
        $ops = FactoryOperations::for($factory);
        $page = $factory->pages()->where('kind', 'page')->where('title', $title)->first();

        $page = $page ? $ops->pageUpdate($actor, $page, ['html' => $html]) : $ops->pageCreate($actor, ['title' => $title, 'html' => $html]);
        $page->agent_id === null && $page->update(['agent_id' => $agent->id]);

        return $page;
    }
}
