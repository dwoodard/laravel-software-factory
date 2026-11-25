<?php

namespace App\Console\Commands;

use App\Services\Doctor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:doctor')]
#[Description('Check that this machine can run the factory: services, scheduler, runtimes and prices')]
class FactoryDoctor extends Command
{
    public function handle(Doctor $doctor): int
    {
        $results = $doctor->run();
        $this->table(['Check', 'Status', 'Detail'], array_map(fn (array $r) => [$r['check'], $r['status'], $r['detail']], $results));

        $failed = array_filter($results, fn (array $r) => $r['status'] === 'fail');
        if ($failed !== []) {
            $this->error(count($failed).' check(s) failed.');

            return self::FAILURE;
        }

        $this->info('Everything the factory needs is up.');

        return self::SUCCESS;
    }
}
