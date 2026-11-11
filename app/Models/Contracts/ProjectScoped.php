<?php

namespace App\Models\Contracts;

use App\Models\Project;

/** A record that belongs to exactly one project, directly or through its parents. */
interface ProjectScoped
{
    public function owningProject(): Project;
}
