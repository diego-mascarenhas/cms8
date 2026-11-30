<?php

namespace App\Models;

use App\Enums\EmailFolder;
use App\Models\Scopes\HideFromActingTeamClients;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Email extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::addGlobalScope(new HideFromActingTeamClients);
    }

    protected $fillable = [
        'mailbox_id',
        'team_id',
        'message_id',
        'subject',
        'body_text',
        'body_html',
        'from_address',
        'to_address',
        'message_date',
        'seen',
        'flagged',
        'folder',
        'inbound_handled_at',
    ];

    protected $casts = [
        'message_date' => 'datetime',
        'seen' => 'boolean',
        'flagged' => 'boolean',
        'folder' => EmailFolder::class,
        'inbound_handled_at' => 'datetime',
    ];

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
