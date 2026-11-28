<?php

use App\Models\User;

it('retires the legacy user management endpoints and keeps the system user list available', function () {
    $admin = User::where('username', 'KANRI')->firstOrFail();
    $member = User::factory()->create();

    $this->actingAs($admin)->get('/users')->assertNotFound();
    $this->post("/users/{$member->id}/reset-password")->assertNotFound();
    $this->delete("/users/{$member->id}")->assertNotFound();
    $this->get(route('admin.system.users', ['search' => $member->username]))->assertOk()
        ->assertSeeText('KANRIユーザー管理')->assertSee($member->username);
});
