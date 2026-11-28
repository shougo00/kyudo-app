<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Record extends Model
{
    protected $fillable = [
        'user_id',
        'group_id',
        'date',
        'tate_no',
        'practice_type',
        'official_sheet_no',
        'match_team_id',
        'lineup_position',
        'lineup_tate_size',
    ];

    public function scopeOfficialForGroup(Builder $query, int $groupId): Builder
    {
        return $query->where('records.practice_type', 'official')->where('records.group_id', $groupId);
    }

    public function scopeForCurrentGroupMembers(Builder $query, int $groupId): Builder
    {
        return $query->whereExists(fn ($membership) => $membership->selectRaw('1')
            ->from('group_user')
            ->whereColumn('group_user.user_id', 'records.user_id')
            ->where('group_user.group_id', $groupId)
            ->whereNull('group_user.deleted_at'));
    }

    public function scopeWithOfficialFromGroup(Builder $query, int $groupId): Builder
    {
        return $query->where(fn (Builder $records) => $records
            ->where('practice_type', '<>', 'official')
            ->orWhere(fn (Builder $official) => $official->officialForGroup($groupId)));
    }

    public function scopeLinkedToMatchScope(Builder $query, int $groupId, string $recordScope): Builder
    {
        return $recordScope === 'self'
            ? $query->where('practice_type', 'self')
            : $query->officialForGroup($groupId)->forCurrentGroupMembers($groupId);
    }

    public function shots()
    {
        return $this->hasMany(Shot::class)->orderBy('shot_no');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
