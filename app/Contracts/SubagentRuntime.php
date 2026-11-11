<?php

namespace App\Contracts;

use App\Models\SubagentRun;

/** A runtime that can execute one subagent run. Kept apart from AgentRuntime so runtimes without it are unaffected. */
interface SubagentRuntime
{
    /** Run the subagent's prompt with only the tools and limits of the run, and return the text answer. Throws when unavailable. */
    public function runSubagent(SubagentRun $run): string;
}
