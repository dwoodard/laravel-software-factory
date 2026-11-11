<?php

use App\Models\User;

test('admin panel resources load for an factory admin', function (string $path) {
    $admin = User::factory()->create(['email' => 'admin@admin.com']);

    $this->actingAs($admin)->get("/admin/{$path}")->assertOk();
})->with(['projects', 'factory-instances', 'agents', 'work-items', 'workflow-runs', 'step-runs', 'approval-requests', 'tool-definitions']);

test('admin panel is closed to other users', function () {
    $this->actingAs(User::factory()->create())->get('/admin/projects')->assertForbidden();
});
