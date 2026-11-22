<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OLD_RULE = "- Anything that deletes, publishes or changes shared state needs a person's approval. Ask for it, then wait.";

    private const NEW_RULE = '- When you are asked to delete or change something, call the tool for it. If a person has to approve it, the tool says so: tell them and wait. Never say you are waiting for approval unless a tool told you that.';

    /**
     * What an agent looked at before it wrote a page: how many files it read, searches it ran and pages it opened in that
     * turn. null means a person wrote the page, or it was written before this was recorded.
     *
     * Agents keep the prompt they were made with, so the old rule about approvals, which made an agent wait for an approval
     * nobody was asked for, is replaced in the stored prompts too.
     */
    public function up(): void
    {
        Schema::table('factory_pages', function (Blueprint $table) {
            $table->json('evidence')->nullable()->after('html');
        });

        foreach (DB::table('factory_agents')->where('instructions', 'like', '%'.self::OLD_RULE.'%')->get(['id', 'instructions']) as $agent) {
            DB::table('factory_agents')->where('id', $agent->id)->update(['instructions' => str_replace(self::OLD_RULE, self::NEW_RULE, $agent->instructions)]);
        }
    }

    public function down(): void
    {
        Schema::table('factory_pages', function (Blueprint $table) {
            $table->dropColumn('evidence');
        });
    }
};
