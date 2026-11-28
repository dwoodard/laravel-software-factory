<?php

use App\Models\Decision;
use App\Models\FactoryInstance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('purging a factory leaves no notifications or decisions behind', function () {
    $factory = FactoryInstance::factory()->create();
    $user = User::factory()->create();
    $now = now();

    DB::table('factory_notifications')->insert(['user_id' => $user->id, 'factory_id' => $factory->id, 'kind' => 'k', 'line' => 'l', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('factory_decisions')->insert(['factory_id' => $factory->id, 'question' => 'q?', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);

    $other = FactoryInstance::factory()->create();
    DB::table('factory_notifications')->insert(['user_id' => $user->id, 'factory_id' => $other->id, 'kind' => 'k', 'line' => 'l', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('factory_decisions')->insert(['factory_id' => $other->id, 'question' => 'q?', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);

    $factory->purge();

    expect(DB::table('factory_notifications')->where('factory_id', $factory->id)->count())->toBe(0)
        ->and(Decision::query()->where('factory_id', $factory->id)->count())->toBe(0)
        ->and(DB::table('factory_notifications')->where('factory_id', $other->id)->count())->toBe(1)
        ->and(Decision::query()->where('factory_id', $other->id)->count())->toBe(1);
});

test('every table that has a factory_id column is named in purge', function () {
    // Seeding a row in every table is not practical (each has its own required columns), so this reads the code of
    // purge() alone, without comment lines, and looks for each table name there.
    $method = new ReflectionMethod(FactoryInstance::class, 'purge');
    $lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
    $source = implode('', array_filter($lines, fn (string $line) => ! preg_match('~^\s*(//|\*|/\*)~', $line)));

    $missing = collect(Schema::getTableListing())
        ->map(fn (string $table) => preg_replace('/^.*\./', '', $table))
        ->filter(fn (string $table) => Schema::hasColumn($table, 'factory_id') && ! str_contains($source, "'{$table}'"))
        ->values()->all();

    expect($missing)->toBe([]);
});
