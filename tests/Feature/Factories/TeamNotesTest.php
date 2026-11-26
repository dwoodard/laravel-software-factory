<?php

use App\Support\MessagePresenter;
use Tests\TestCase;

uses(TestCase::class);

test('a team note drops the sender repeating its own name and turns the work line into a short record', function () {
    $note = (new ReflectionMethod(MessagePresenter::class, 'note'))->invoke(null, 'tester', 'lead',
        "Tester: the copy is verified.\n<work>Tool calls before this message, from the record: bash 1, read_file 2. It read no files or pages.</work>",
        ['tester' => 'Tester', 'lead' => 'Lead']);

    expect($note)->toBe(['from' => 'Tester', 'to' => 'Lead', 'text' => 'the copy is verified.', 'tools' => 'bash ×1, read_file ×2', 'read' => 'read no files', 'unchecked' => true]);

    $read = (new ReflectionMethod(MessagePresenter::class, 'note'))->invoke(null, 'Ada, a person', 'nobody by name', 'Ship it.', []);
    expect($read)->toMatchArray(['from' => 'Ada', 'to' => 'everyone', 'text' => 'Ship it.', 'unchecked' => false]);

    $files = (new ReflectionMethod(MessagePresenter::class, 'note'))->invoke(null, 'docs', 'lead', "Done.\n<work>Tool calls before this message, from the record: read_file 1. Files read: app/Greeter.php</work>", ['docs' => 'Docs', 'lead' => 'Lead']);
    expect($files)->toMatchArray(['tools' => 'read_file ×1', 'read' => 'read app/Greeter.php', 'unchecked' => false]);
});
