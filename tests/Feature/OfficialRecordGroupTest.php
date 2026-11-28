<?php

use App\Models\Group;
use App\Models\Lineup;
use App\Models\MatchTeam;
use App\Models\Record;
use App\Models\RegistrationLicenseCode;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

it('keeps scores in the original group record after the archer transfers', function () {
    $date = '2026-11-28';
    $this->travelTo(Carbon::parse("$date 12:00:00"));
    $hostA = User::factory()->create(['is_admin' => true]);
    $hostB = User::factory()->create(['is_admin' => true]);
    $groupA = Group::create([
        'name' => 'First group', 'host_user_id' => $hostA->id, 'invite_code' => 'ARC01', 'official_tates_per_page' => 1,
    ]);
    $groupB = Group::create([
        'name' => 'Second group', 'host_user_id' => $hostB->id, 'invite_code' => 'ARC02', 'official_tates_per_page' => 1,
    ]);
    $license = RegistrationLicenseCode::create([
        'code' => 'ARCHER-LICENSE', 'group_id' => $groupA->id, 'is_active' => true,
    ]);
    $member = User::factory()->create([
        'is_admin' => false, 'registration_license_code_id' => $license->id,
    ]);
    $groupA->users()->attach([$hostA->id, $member->id]);
    $groupB->users()->attach($hostB->id);

    $placeMember = function (Group $group) use ($member, $date): void {
        $lineup = Lineup::create(['group_id' => $group->id, 'date' => $date, 'tate_size' => 1]);
        $lineup->members()->create(['user_id' => $member->id, 'position' => 1]);
    };

    $placeMember($groupA);
    $this->actingAs($hostA)->get("/group/{$groupA->id}/records?date={$date}")->assertOk();
    $original = Record::officialForGroup($groupA->id)->sole();
    $shot = $original->shots()->firstOrFail();
    $shotMarker = 'data-id="' . $shot->id . '"';
    $this->postJson("/group/shot/{$shot->id}", ['result' => 'hit'])->assertOk();
    $this->get("/group/{$groupA->id}/records?date={$date}")->assertOk()->assertSee($shotMarker, false);

    $this->actingAs($member)->post("/groups/{$groupA->id}/leave")->assertRedirect('/groups');
    $this->post('/groups/join', ['invite_code' => $groupB->invite_code])->assertRedirect('/groups');
    $placeMember($groupB);

    $this->actingAs($hostA)->get("/group/{$groupA->id}/records?date={$date}")
        ->assertOk()->assertSee($shotMarker, false)
        ->assertSee('data-official-summary-hits="1"', false);
    $this->postJson("/group/shot/{$shot->id}", ['result' => 'hit'])->assertOk();
    $this->postJson("/group/{$groupA->id}/records/scoring-mode", [
        'date' => $date, 'sheet_no' => 1, 'scoring_mode' => 'numeric',
    ])->assertConflict();
    $this->get("/group/{$groupA->id}/lineup?date={$date}")
        ->assertOk()->assertDontSee($member->name);
    $this->get("/group/{$groupA->id}/history?view=monthly&month=2026-11")
        ->assertOk()->assertViewHas('monthlyRecords', fn ($rows) => $rows->isEmpty());
    $this->get("/group/{$groupA->id}/history?view=ranking&period=today&limit=all")
        ->assertOk()->assertViewHas('allRanking', fn ($rows) => $rows->isEmpty());

    $originalTeam = MatchTeam::create([
        'group_id' => $groupA->id, 'date' => $date, 'name' => 'Original team', 'division' => 'mixed', 'tate_size' => 1,
    ]);
    $this->get("/group/{$groupA->id}/records?date={$date}&match_team_id={$originalTeam->id}&match_tate_no=1&match_position=1")
        ->assertOk()->assertDontSee($member->name);

    $this->actingAs($hostB)->get("/group/{$groupB->id}/records?date={$date}")
        ->assertOk()->assertDontSee($shotMarker, false)
        ->assertSee('data-official-summary-hits="0"', false);
    $this->postJson("/group/shot/{$shot->id}", ['result' => 'miss'])->assertForbidden();
    $newRecord = Record::officialForGroup($groupB->id)->sole();
    expect($newRecord->tate_no)->toBe($original->tate_no)
        ->and($newRecord->shots()->whereNotNull('result')->count())->toBe(0);

    $team = MatchTeam::create([
        'group_id' => $groupB->id, 'date' => $date, 'name' => 'New team', 'division' => 'mixed', 'tate_size' => 1,
    ]);
    $this->postJson("/match-teams/{$team->id}/official-record", [
        'date' => $date, 'tate_no' => 1, 'position' => 1, 'record_id' => $original->id,
    ])->assertNotFound();

    $individualRecord = Record::create([
        'user_id' => $member->id, 'date' => $date, 'tate_no' => 1, 'practice_type' => 'official',
    ]);
    $individualRecord->shots()->create(['shot_no' => 1, 'result' => 'miss']);

    $this->get("/group/{$groupB->id}/history?view=monthly&month=2026-11")->assertOk()
        ->assertViewHas('monthlyRecords', fn ($rows) => $rows->sole()['official']['shots'] === 0);

    $officialStats = ['shots' => 2, 'hits' => 1, 'rate' => 50.0];
    $this->get("/dashboard?group_id={$groupB->id}&user_id={$member->id}&return_view=ranking&month=2026-11&type=official")
        ->assertOk()
        ->assertViewHas('todayOfficial', $officialStats)
        ->assertViewHas('monthOfficial', $officialStats)
        ->assertViewHas('yearOfficial', $officialStats)
        ->assertViewHas('calendar', fn ($calendar) => $calendar[$date]['official'] === $officialStats);

    $this->actingAs($member)->get('/dashboard?month=2026-11')->assertOk()
        ->assertViewHas('monthOfficial', fn ($stats) => $stats['hits'] === 1);
    $this->post("/groups/{$groupB->id}/leave")->assertRedirect('/groups');
    $this->post('/groups/join', ['invite_code' => $groupA->invite_code])->assertRedirect('/groups');
    $this->actingAs($hostA)->get("/group/{$groupA->id}/records?date={$date}")
        ->assertOk()->assertSee($shotMarker, false);
    expect($shot->fresh()->result)->toBe('hit')->and($original->fresh()->group_id)->toBe($groupA->id);
});

it('assigns legacy official records to the current active group without touching scores or existing group IDs', function () {
    $date = '2026-11-27';
    $host = User::factory()->create(['is_admin' => true]);
    $transferred = User::factory()->create(['is_admin' => false]);
    $unaffiliated = User::factory()->create();
    $ambiguous = User::factory()->create();
    $groupA = Group::create(['name' => 'Old group', 'host_user_id' => $host->id, 'invite_code' => 'OLD01']);
    $groupB = Group::create(['name' => 'New group', 'host_user_id' => $host->id, 'invite_code' => 'NEW01']);
    DB::table('group_user')->insert([
        ['group_id' => $groupA->id, 'user_id' => $transferred->id, 'deleted_at' => now()],
        ['group_id' => $groupB->id, 'user_id' => $transferred->id, 'deleted_at' => null],
        ['group_id' => $groupB->id, 'user_id' => $transferred->id, 'deleted_at' => null],
        ['group_id' => $groupA->id, 'user_id' => $ambiguous->id, 'deleted_at' => null],
        ['group_id' => $groupB->id, 'user_id' => $ambiguous->id, 'deleted_at' => null],
        ['group_id' => $groupB->id, 'user_id' => $host->id, 'deleted_at' => null],
    ]);
    $createRecord = fn (User $user, array $attributes = []) => Record::create($attributes + [
        'user_id' => $user->id, 'date' => $date, 'practice_type' => 'official', 'tate_no' => 1,
    ]);
    $legacy = $createRecord($transferred);
    $shot = $legacy->shots()->create(['shot_no' => 1, 'result' => 'hit']);
    $alreadyLinked = $createRecord($transferred, ['group_id' => $groupA->id, 'tate_no' => 2]);
    $selfPractice = $createRecord($transferred, ['practice_type' => 'self']);
    $individual = $createRecord($unaffiliated);
    $twoGroups = $createRecord($ambiguous);

    $migration = require database_path('migrations/2026_11_28_000002_backfill_official_record_groups.php');
    $migration->up();
    $migration->up();

    expect($legacy->fresh()->group_id)->toBe($groupB->id)
        ->and($alreadyLinked->fresh()->group_id)->toBe($groupA->id)
        ->and($selfPractice->fresh()->group_id)->toBeNull()
        ->and($individual->fresh()->group_id)->toBeNull()
        ->and($twoGroups->fresh()->group_id)->toBeNull()
        ->and($shot->fresh()->result)->toBe('hit');

    $this->actingAs($host)->get("/group/{$groupB->id}/records?date={$date}")->assertOk()
        ->assertSee('data-id="' . $shot->id . '"', false);
});

it('recovers the original group of a former member only for unambiguous legacy records', function () {
    $this->travelTo(Carbon::parse('2026-11-20 12:00:00'));
    $host = User::factory()->create(['is_admin' => true]);
    $member = User::factory()->create(['is_admin' => false]);
    $groupA = Group::create(['name' => 'Original group', 'host_user_id' => $host->id, 'invite_code' => 'A0010']);
    $groupB = Group::create(['name' => 'Other group', 'host_user_id' => $host->id, 'invite_code' => 'B0010']);
    DB::table('group_user')->insert([
        'group_id' => $groupA->id, 'user_id' => $member->id, 'deleted_at' => '2026-11-21 12:00:00',
    ]);
    $addLineup = function (Group $group, string $date) use ($member): void {
        $lineup = Lineup::create(['group_id' => $group->id, 'date' => $date, 'tate_size' => 1]);
        $lineup->members()->create(['user_id' => $member->id, 'position' => 1]);
    };
    $newRecord = fn (string $date, int $tate, array $attributes = []) => Record::create($attributes + [
        'user_id' => $member->id, 'date' => $date, 'practice_type' => 'official', 'tate_no' => $tate,
        'lineup_position' => 1, 'lineup_tate_size' => 1,
    ]);

    $lineupDate = '2026-11-20';
    $addLineup($groupA, $lineupDate);
    $legacy = $newRecord($lineupDate, 1);
    $shot = $legacy->shots()->create(['shot_no' => 1, 'result' => 'hit']);
    $personal = $newRecord($lineupDate, 2, ['lineup_position' => null, 'lineup_tate_size' => null]);
    $alreadyAssigned = $newRecord($lineupDate, 3, ['group_id' => $groupB->id]);
    $newRecord($lineupDate, 4, ['group_id' => $groupA->id]);
    $duplicate = $newRecord($lineupDate, 4);

    $ambiguousDate = '2026-11-19';
    $addLineup($groupA, $ambiguousDate);
    $addLineup($groupB, $ambiguousDate);
    $ambiguous = $newRecord($ambiguousDate, 1);

    $matchDate = '2026-11-18';
    $linked = $newRecord($matchDate, 1, ['lineup_position' => null, 'lineup_tate_size' => null]);
    $team = MatchTeam::create([
        'group_id' => $groupA->id, 'date' => $matchDate, 'name' => 'Original team',
        'division' => 'mixed', 'tate_size' => 1, 'record_scope' => 'official',
    ]);
    $team->members()->create([
        'user_id' => $member->id, 'date' => $matchDate, 'tate_no' => 1, 'position' => 1, 'official_record_id' => $linked->id,
    ]);

    $this->travelTo(Carbon::parse('2026-11-22 12:00:00'));
    $createdAfterLeaving = $newRecord($lineupDate, 5);

    $migration = require database_path('migrations/2026_11_28_000003_restore_former_member_official_record_groups.php');
    $migration->up();
    $migration->up();

    expect($legacy->fresh()->group_id)->toBe($groupA->id)
        ->and($linked->fresh()->group_id)->toBe($groupA->id)
        ->and($personal->fresh()->group_id)->toBeNull()
        ->and($ambiguous->fresh()->group_id)->toBeNull()
        ->and($duplicate->fresh()->group_id)->toBeNull()
        ->and($createdAfterLeaving->fresh()->group_id)->toBeNull()
        ->and($alreadyAssigned->fresh()->group_id)->toBe($groupB->id)
        ->and($shot->fresh()->result)->toBe('hit');
});
