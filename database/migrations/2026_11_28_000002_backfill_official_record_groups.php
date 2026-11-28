<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::table('group_user')
                ->join('groups', 'groups.id', '=', 'group_user.group_id')
                ->whereNull('group_user.deleted_at')
                ->select('group_user.user_id')
                ->selectRaw('MIN(group_user.group_id) as group_id')
                ->groupBy('group_user.user_id')
                ->havingRaw('COUNT(DISTINCT group_user.group_id) = 1')
                ->chunkById(500, function (Collection $memberships): void {
                    foreach ($memberships->groupBy('group_id') as $groupId => $members) {
                        DB::table('records')
                            ->whereIn('user_id', $members->pluck('user_id'))
                            ->where('practice_type', 'official')
                            ->whereNull('group_id')
                            ->update(['group_id' => $groupId]);
                    }
                }, 'group_user.user_id', 'user_id');
        });
    }

    public function down(): void
    {
        // The schema migration removes group_id when rolling back both migrations.
    }
};
