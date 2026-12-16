<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingVote extends Model
{
    /** @use HasFactory<\Database\Factories\MeetingVoteFactory> */
    use HasFactory;

    public const OPTIONS = ['yes' => 'A favor', 'no' => 'En contra', 'abstain' => 'Abstención'];

    protected $fillable = ['meeting_report_id', 'team_id', 'user_id', 'target', 'topic', 'point', 'vote'];

    public function meetingReport(): BelongsTo
    {
        return $this->belongsTo(MeetingReport::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
