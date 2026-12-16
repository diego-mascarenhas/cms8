<?php

namespace Database\Seeders;

use App\Models\MeetingReport;
use App\Models\MeetingVote;
use Illuminate\Database\Seeder;

class MeetingVoteSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']))
        {
            return;
        }

        $report = MeetingReport::factory()->create(['title' => 'Votación de ejemplo', 'allow_votes' => true]);
        $journal = $report->journal;
        $journal['snapshots'][] = [
            'topic' => 'Presupuesto', 'summary' => 'Propuesta pendiente de aprobación.', 'final' => true, 'received' => 30,
            'items' => [['kind' => 'question', 'text' => 'Aprobar el presupuesto', 'at' => 1]],
        ];
        $report->update(['journal' => $journal]);
        MeetingVote::factory()->for($report)->create(['vote' => 'abstain']);
    }
}
