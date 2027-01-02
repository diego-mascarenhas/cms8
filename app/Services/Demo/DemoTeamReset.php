<?php

namespace App\Services\Demo;

use App\Models\Conversation;
use App\Models\Team;
use App\Models\User;
use App\Support\DemoTeam;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DemoTeamReset
{
    /**
     * Tables that belong to the team but must survive a content rebuild.
     *
     * @var list<string>
     */
    private const KEEP_TEAM_TABLES = [
        'module_team',
        'team_user',
        'team_settings',
        'teams',
    ];

    /**
     * Child tables without team_id, keyed by parent table.
     *
     * @var array<string, list<array{table: string, fk: string}>>
     */
    private const CHILD_TABLES = [
        'invoices' => [
            ['table' => 'invoice_items', 'fk' => 'invoice_id'],
        ],
        'tickets' => [
            ['table' => 'ticket_responses', 'fk' => 'ticket_id'],
            ['table' => 'ticket_ratings', 'fk' => 'ticket_id'],
        ],
        'products' => [
            ['table' => 'product_variants', 'fk' => 'product_id'],
            ['table' => 'product_options', 'fk' => 'product_id'],
        ],
        'product_options' => [
            ['table' => 'product_option_values', 'fk' => 'product_option_id'],
        ],
        'product_variants' => [
            ['table' => 'product_variant_option_values', 'fk' => 'product_variant_id'],
        ],
        'calendar_events' => [
            ['table' => 'calendar_event_contact', 'fk' => 'calendar_event_id'],
        ],
        'campaigns' => [
            ['table' => 'campaign_message', 'fk' => 'campaign_id'],
        ],
        'paid_ad_campaigns' => [
            ['table' => 'paid_ad_campaign_platforms', 'fk' => 'paid_ad_campaign_id'],
        ],
        'paid_ad_campaign_platforms' => [
            ['table' => 'paid_ad_metric_snapshots', 'fk' => 'paid_ad_campaign_platform_id'],
        ],
        'contacts' => [
            ['table' => 'contact_category', 'fk' => 'contact_id'],
            ['table' => 'list60', 'fk' => 'contact_id'],
            ['table' => 'contact_interactions', 'fk' => 'contact_id'],
            ['table' => 'contact_sentiment_histories', 'fk' => 'contact_id'],
            ['table' => 'contact_fare', 'fk' => 'contact_id'],
            ['table' => 'contact_absences', 'fk' => 'contact_id'],
            ['table' => 'contact_weekly_availability', 'fk' => 'contact_id'],
        ],
        'automations' => [
            ['table' => 'automation_steps', 'fk' => 'automation_id'],
            ['table' => 'automation_transitions', 'fk' => 'automation_id'],
            ['table' => 'automation_flow_sessions', 'fk' => 'automation_id'],
        ],
        'enterprises' => [
            ['table' => 'enterprise_billing_addresses', 'fk' => 'enterprise_id'],
        ],
        'tasks' => [
            ['table' => 'task_communications', 'fk' => 'task_id'],
        ],
        'mailboxes' => [
            ['table' => 'emails', 'fk' => 'mailbox_id'],
        ],
    ];

    public function wipe(Team $team): void
    {
        $teamId = (int) $team->id;
        $ownerId = (int) $team->user_id;
        $staffIds = $this->demoStaffUserIds($team);

        Schema::disableForeignKeyConstraints();

        try
        {
            $this->deleteChildRows($teamId);
            $this->deleteTeamScopedRows($teamId);
            $this->deleteDemoConversations();
            $this->detachDemoStaff($team, $ownerId, $staffIds);
            $this->deleteOrphanDemoUsers($staffIds, $ownerId);
        } finally
        {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function deleteChildRows(int $teamId): void
    {
        foreach (self::CHILD_TABLES as $parentTable => $children)
        {
            if (! Schema::hasTable($parentTable) || ! Schema::hasColumn($parentTable, 'team_id'))
            {
                continue;
            }

            $parentIds = DB::table($parentTable)->where('team_id', $teamId)->pluck('id');
            if ($parentIds->isEmpty())
            {
                continue;
            }

            foreach ($children as $child)
            {
                if (! Schema::hasTable($child['table']) || ! Schema::hasColumn($child['table'], $child['fk']))
                {
                    continue;
                }

                $grandChildren = self::CHILD_TABLES[$child['table']] ?? [];
                if ($grandChildren !== [] && Schema::hasColumn($child['table'], 'id'))
                {
                    $childIds = DB::table($child['table'])->whereIn($child['fk'], $parentIds)->pluck('id');
                    foreach ($grandChildren as $grandChild)
                    {
                        if ($childIds->isEmpty() || ! Schema::hasTable($grandChild['table']))
                        {
                            continue;
                        }

                        DB::table($grandChild['table'])->whereIn($grandChild['fk'], $childIds)->delete();
                    }
                }

                DB::table($child['table'])->whereIn($child['fk'], $parentIds)->delete();
            }
        }
    }

    private function deleteTeamScopedRows(int $teamId): void
    {
        foreach (Schema::getTables() as $table)
        {
            $name = $table['name'] ?? $table['tablename'] ?? null;
            if (! is_string($name) || in_array($name, self::KEEP_TEAM_TABLES, true))
            {
                continue;
            }

            if (! Schema::hasColumn($name, 'team_id'))
            {
                continue;
            }

            DB::table($name)->where('team_id', $teamId)->delete();
        }
    }

    private function deleteDemoConversations(): void
    {
        if (! Schema::hasTable('conversations'))
        {
            return;
        }

        Conversation::query()
            ->where(function ($query): void
            {
                $query->where('message_sid', 'like', 'SM_DEMO_%')
                    ->orWhere('message_sid', 'like', 'SM_LITORAL_%')
                    ->orWhere('from', '34999000999')
                    ->orWhere('to', '34999000999')
                    ->orWhere('from', '5493415550100')
                    ->orWhere('to', '5493415550100');
            })
            ->delete();
    }

    /**
     * @return list<int>
     */
    private function demoStaffUserIds(Team $team): array
    {
        $memberIds = $team->allUsers()
            ->filter(function (User $user) use ($team): bool
            {
                if ((int) $user->id === (int) $team->user_id)
                {
                    return true;
                }

                return ($user->membership->role ?? $user->pivot->role ?? null) !== 'guest';
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $leftoverIds = User::withoutGlobalScopes()
            ->withTrashed()
            ->where('email', 'like', '%@casalitoral.demo')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_unique([...$memberIds, ...$leftoverIds]));
    }

    /**
     * @param  list<int>  $staffIds
     */
    private function detachDemoStaff(Team $team, int $ownerId, array $staffIds): void
    {
        $keep = array_values(array_unique(array_filter([$ownerId])));
        $detach = array_values(array_diff($staffIds, $keep));

        if ($detach !== [])
        {
            $team->users()->detach($detach);
        }
    }

    /**
     * @param  list<int>  $staffIds
     */
    private function deleteOrphanDemoUsers(array $staffIds, int $ownerId): void
    {
        $protectedEmails = DemoTeam::ADMIN_EMAILS;

        User::withoutGlobalScopes()
            ->withTrashed()
            ->whereIn('id', $staffIds)
            ->where('id', '!=', $ownerId)
            ->whereNotIn('email', $protectedEmails)
            ->where(function ($query): void
            {
                $query->where('email', 'like', '%@casalitoral.demo')
                    ->orWhere('email', 'like', '%@growhit.net')
                    ->orWhere('email', 'like', '%@demo.com')
                    ->orWhere('email', 'like', '%@growhit.app')
                    ->orWhere('email', 'like', '%@growhit.test')
                    ->orWhere('email', 'like', '%@demo.growhit.app')
                    ->orWhere('email', 'like', '%@humano.app')
                    ->orWhere('email', 'like', '%@example.com');
            })
            ->whereDoesntHave('teams')
            ->whereDoesntHave('ownedTeams')
            ->forceDelete();
    }
}
