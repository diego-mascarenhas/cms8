<?php

namespace App\Traits;

use App\Enums\MeetingTranscriptStatus;
use App\Models\MeetingTranscript;
use App\Models\VoiceRecognitionUsageLog;
use App\Services\Billing\AiWallet;

trait SettlesAiUsage
{
    /** Commit the billable source and its credit adjustment together. */
    public function save(array $options = []): bool
    {
        $correction = $this->exists && match (true)
        {
            $this instanceof MeetingTranscript => $this->isDirty(['turns', 'status']),
            $this instanceof VoiceRecognitionUsageLog => $this->isDirty(['seconds', 'recognized_at']),
            default => false,
        };
        if (($this->exists && ! $correction) || ($this instanceof MeetingTranscript && $this->status !== MeetingTranscriptStatus::Ready))
        {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options, $correction): bool
        {
            if (! parent::save($options))
            {
                return false;
            }
            app(AiWallet::class)->record($this, $correction);

            return true;
        });
    }
}
