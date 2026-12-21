<?php

namespace App\Console\Commands;

use App\Models\MeetingTranscript;
use Illuminate\Console\Command;

class RegisterMeetingTranscriptAudioMediaCommand extends Command
{
    protected $signature = 'meetings:register-audio-media
                            {--team= : Limit to one team id}
                            {--dry-run : Preview without writing}';

    protected $description = 'Register stored meeting transcription audio in team storage billing';

    public function handle(): int
    {
        $teamId = is_numeric($this->option('team')) ? (int) $this->option('team') : null;
        $dryRun = (bool) $this->option('dry-run');
        $registered = 0;

        MeetingTranscript::withoutGlobalScope('team')
            ->when($teamId, fn ($query) => $query->where('team_id', $teamId))
            ->where('audio_path', '!=', '')
            ->orderBy('id')
            ->each(function (MeetingTranscript $meeting) use ($dryRun, &$registered): void
            {
                if ($meeting->getFirstMedia('audio'))
                {
                    return;
                }

                if ($dryRun)
                {
                    $registered++;

                    return;
                }

                $meeting->registerAudioMedia();
                $meeting->unsetRelation('media');
                if ($meeting->getFirstMedia('audio'))
                {
                    $registered++;
                }
            });

        $this->info('Audio files registered: '.$registered.($dryRun ? ' | dry-run' : ''));

        return self::SUCCESS;
    }
}
