<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $unassigned = DB::table('records as record')
                ->where('record.practice_type', 'official')
                ->whereNull('record.group_id');

            $lineupMatches = (clone $unassigned)
                ->join('lineups as lineup', 'lineup.date', '=', 'record.date')
                ->join('lineup_members as member', function ($join) {
                    $join->on('member.lineup_id', '=', 'lineup.id')
                        ->on('member.user_id', '=', 'record.user_id');
                })
                ->where('record.lineup_position', '>', 0)
                ->where('record.lineup_tate_size', '>', 0)
                ->whereColumn('member.created_at', '<=', 'record.created_at')
                ->select('record.id as record_id', 'lineup.group_id');

            $teamMatches = (clone $unassigned)
                ->join('match_team_members as member', function ($join) {
                    $join->on('member.official_record_id', '=', 'record.id')
                        ->on('member.user_id', '=', 'record.user_id')
                        ->on('member.date', '=', 'record.date');
                })
                ->join('match_teams as team', 'team.id', '=', 'member.match_team_id')
                ->where('team.record_scope', 'official')
                ->select('record.id as record_id', 'team.group_id');

            $confirmedGroups = DB::query()
                ->fromSub($lineupMatches->unionAll($teamMatches), 'evidence')
                ->select('record_id')
                ->selectRaw('MIN(group_id) as group_id')
                ->groupBy('record_id')
                ->havingRaw('COUNT(DISTINCT group_id) = 1');

            $records = DB::query()->fromSub($confirmedGroups, 'confirmed')
                ->join('records as record', 'record.id', '=', 'confirmed.record_id')
                ->join('groups', 'groups.id', '=', 'confirmed.group_id')
                ->whereExists(fn ($membership) => $membership->selectRaw('1')->from('group_user')
                    ->whereColumn('group_user.user_id', 'record.user_id')
                    ->whereColumn('group_user.group_id', 'confirmed.group_id')
                    ->whereColumn('group_user.deleted_at', '>=', 'record.created_at'))
                ->whereNotExists(fn ($existing) => $existing->selectRaw('1')->from('records as existing')
                    ->where('existing.practice_type', 'official')
                    ->whereColumn('existing.group_id', 'confirmed.group_id')
                    ->whereColumn('existing.user_id', 'record.user_id')
                    ->whereColumn('existing.date', 'record.date')
                    ->whereColumn('existing.official_sheet_no', 'record.official_sheet_no')
                    ->whereColumn('existing.tate_no', 'record.tate_no'))
                ->get(['record.id', 'record.user_id', 'record.date', 'record.official_sheet_no', 'record.tate_no', 'confirmed.group_id']);

            $uniqueRecords = $records
                ->groupBy(fn ($record) => implode('|', [
                    $record->group_id, $record->user_id, $record->date, $record->official_sheet_no, $record->tate_no,
                ]))
                ->filter(fn ($matches) => $matches->count() === 1)
                ->map(fn ($matches) => $matches->first());

            foreach ($uniqueRecords->groupBy('group_id') as $groupId => $groupRecords) {
                foreach ($groupRecords->pluck('id')->chunk(500) as $recordIds) {
                    DB::table('records')->whereIn('id', $recordIds)->whereNull('group_id')
                        ->update(['group_id' => $groupId]);
                }
            }
        });
    }

    public function down(): void
    {
        // Preserve recovered group ownership.
    }
};
