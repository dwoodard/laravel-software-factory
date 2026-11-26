<?php

namespace App\Console\Commands;

use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Services\Doctor;
use App\Services\Notifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:trial-start {factory : The factory id or uuid} {--dry-run : Only report what is missing}')]
#[Description('Day 0 of the two-week trial: check the factory is ready, and add the nightly triage job and the Trial log page')]
class FactoryTrialStart extends Command
{
    public const TRIAGE_NAME = 'Nightly triage';

    public const TRIAGE_PROMPT = <<<'TXT'
Nightly triage. Find up to three small, useful pieces of work for this project and draft each as a work item with a spec, using create_work_item with goal, scope and criteria. They are drafts: the person approves, edits or dismisses them in the morning.

Commits of the last 24 hours:
{commits:24h}

Also read _notes/todo.md for open items. Prefer what those commits left unfinished or broke, then small open todo items. Skip anything that needs a migration on production data, authentication changes or new dependencies. Call list_work_items first and never draft something that is already a work item. When nothing is worth drafting, draft nothing and say so in one line.
TXT;

    public function handle(Doctor $doctor): int
    {
        $id = (string) $this->argument('factory');
        $factory = FactoryInstance::query()->where(ctype_digit($id) ? 'id' : 'uuid', $id)->first();
        if (! $factory) {
            $this->error('No such factory.');

            return self::FAILURE;
        }
        $ops = FactoryOperations::for($factory);

        // What day 0 needs, as the plan lists it (3.4).
        $problems = [];
        $failing = array_filter($doctor->run(), fn (array $r) => $r['status'] !== 'ok');
        foreach ($failing as $r) {
            $problems[] = "doctor: {$r['check']} is {$r['status']}: {$r['detail']}";
        }
        $missing = array_diff(['setup', 'test', 'test-filter'], array_keys($ops->checks()));
        $missing && $problems[] = 'checks missing: '.implode(', ', $missing).' (Settings, Commands)';
        try {
            $ops->pipelineTeam();
        } catch (OperationException $e) {
            $problems[] = 'team: '.$e->getMessage();
        }
        $owners = $factory->project->members()->wherePivot('role', 'owner')->get();
        $owners->contains(fn ($u) => Notifier::channel($u) !== null) || $problems[] = 'notifications: no owner has a channel set up (Profile, Notifications), so nothing reaches you off-screen';

        foreach ($problems as $p) {
            $this->warn($p);
        }
        if ($this->option('dry-run')) {
            $this->info($problems === [] ? 'Ready for day 0.' : count($problems).' thing(s) to look at before day 0.');

            return self::SUCCESS;
        }

        $actor = Actor::system();
        if (! $factory->cronJobs()->where('name', self::TRIAGE_NAME)->exists()) {
            $ops->cronCreate($actor, ['name' => self::TRIAGE_NAME, 'schedule' => '0 2 * * *', 'prompt' => self::TRIAGE_PROMPT]);
            $this->info('Added the nightly triage job (02:00 every day).');
        }
        if (! $factory->pages()->where('title', 'Trial log')->exists()) {
            $ops->pageCreate($actor, ['title' => 'Trial log', 'html' => '<p>One or two lines a day: what surprised you. The factory does not write this page.</p>']);
            $this->info('Added the Trial log page.');
        }
        $this->info('Day 0 is set. Report at any time with: php artisan factory:trial-report '.$factory->id.' --from='.now()->toDateString());

        return self::SUCCESS;
    }
}
