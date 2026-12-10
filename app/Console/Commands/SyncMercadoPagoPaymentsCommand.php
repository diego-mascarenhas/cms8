<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Services\Billing\MercadoPagoPaymentSyncUpserter;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SyncMercadoPagoPaymentsCommand extends Command
{
    protected $signature = 'mercadopago:sync-payments
                            {--team_id= : Sync only one team}
                            {--limit=100 : Maximum payments to upsert into payment_syncs per team}
                            {--recent-days=90 : When --from/--to are not set, only payments on or after this many days ago}
                            {--status= : Only sync this Mercado Pago status (approved skips rejected attempts)}
                            {--from= : Payment created from (Y-m-d)}
                            {--to= : Payment created to (Y-m-d)}
                            {--dry-run : Preview without writing}';

    protected $description = 'Sync Mercado Pago payments into payment_syncs. Each run continues through the date window so older payments are not skipped.';

    public function __construct(
        private readonly MercadoPagoPaymentSyncUpserter $upserter,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! Schema::hasTable('payment_syncs'))
        {
            $this->error('Table payment_syncs does not exist. Run migrations first.');

            return self::FAILURE;
        }

        $teamId = $this->option('team_id') !== null ? (int) $this->option('team_id') : null;
        $maxPerTeam = max(1, (int) $this->option('limit'));
        $recentDays = max(1, (int) $this->option('recent-days'));
        $dryRun = (bool) $this->option('dry-run');

        [$beginDate, $endDate] = $this->resolveDateRange(
            $this->option('from'),
            $this->option('to'),
            $recentDays,
        );

        $teams = Team::query()->with('settings');
        if ($teamId)
        {
            $teams->whereKey($teamId);
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Team> $teams */
        $teams = $teams->get();
        if ($teams->isEmpty())
        {
            $this->warn('No teams found for synchronization.');

            return self::SUCCESS;
        }

        $globalUpserted = 0;
        $globalSkipped = 0;
        $globalScanned = 0;

        foreach ($teams as $team)
        {
            $token = trim((string) $team->getSetting('mercadopago_access_token'));
            if ($token === '')
            {
                $this->line("Skipping team {$team->id} ({$team->name}): missing mercadopago_access_token in team settings.");

                continue;
            }

            $statusFilter = strtolower(trim((string) $this->option('status')));
            $cursorKey = $this->cursorKey((int) $team->id, $beginDate, $endDate, $statusFilter);
            $cursor = $dryRun ? 0 : max(0, (int) Cache::get($cursorKey, 0));
            $pageSize = min(50, $maxPerTeam);
            $upserted = 0;
            $skipped = 0;
            $scanned = 0;

            if ($cursor > 0)
            {
                $this->syncPages(
                    $team,
                    $token,
                    $beginDate,
                    $endDate,
                    $statusFilter,
                    0,
                    50,
                    50,
                    $dryRun,
                    $upserted,
                    $skipped,
                    $scanned,
                    $cursor,
                    false,
                );
            }

            $finishedWindow = $this->syncPages(
                $team,
                $token,
                $beginDate,
                $endDate,
                $statusFilter,
                $cursor,
                $pageSize,
                $maxPerTeam,
                $dryRun,
                $upserted,
                $skipped,
                $scanned,
                $cursor,
                true,
            );

            if (! $dryRun)
            {
                Cache::put($cursorKey, $finishedWindow ? 0 : $cursor, now()->addDays(7));
            }

            $globalUpserted += $upserted;
            $globalSkipped += $skipped;
            $globalScanned += $scanned;

            $this->info("Team {$team->id} ({$team->name}): payment_syncs upserted {$upserted}, skipped {$skipped}, scanned {$scanned}".($dryRun ? ' [dry-run]' : '').'.');
        }

        $this->line('');
        $this->info("Done. Teams: {$teams->count()} | payment_syncs upserts: {$globalUpserted} | skipped: {$globalSkipped} | scanned: {$globalScanned}".($dryRun ? ' | dry-run' : ''));
        $this->line('Run payment-syncs:import-mercadopago to create payments for the finance dashboard.');

        return self::SUCCESS;
    }

    /**
     * Walk Mercado Pago search pages. When $advanceCursor is true, $cursor moves
     * to the next unprocessed offset and the method returns true once the window is done.
     */
    private function syncPages(
        Team $team,
        string $token,
        string $beginDate,
        string $endDate,
        string $statusFilter,
        int $offset,
        int $pageSize,
        int $maxRows,
        bool $dryRun,
        int &$upserted,
        int &$skipped,
        int &$scanned,
        int &$cursor,
        bool $advanceCursor,
    ): bool {
        $processed = 0;

        while ($processed < $maxRows)
        {
            $page = $this->fetchPage($team, $token, $beginDate, $endDate, $statusFilter, $offset, $pageSize);
            if ($page === null)
            {
                return false;
            }

            $results = $page['results'];
            if ($results === [])
            {
                return true;
            }

            foreach ($results as $index => $row)
            {
                if ($processed >= $maxRows)
                {
                    if ($advanceCursor)
                    {
                        $cursor = $offset + $index;
                    }

                    return false;
                }

                $processed++;
                $this->upsertRow($team, $row, $dryRun, $upserted, $skipped, $scanned);
            }

            $offset += count($results);
            if ($advanceCursor)
            {
                $cursor = $offset;
            }

            $total = $page['total'];

            if ($offset >= $total || count($results) < $pageSize)
            {
                if ($advanceCursor)
                {
                    $cursor = 0;
                }

                return true;
            }
        }

        if ($advanceCursor)
        {
            $cursor = $offset;
        }

        return false;
    }

    /**
     * @return array{results: list<array<string, mixed>>, total: int}|null
     */
    private function fetchPage(
        Team $team,
        string $token,
        string $beginDate,
        string $endDate,
        string $statusFilter,
        int $offset,
        int $pageSize,
    ): ?array {
        $query = [
            'sort' => 'date_created',
            'criteria' => 'desc',
            'range' => 'date_created',
            'begin_date' => $beginDate,
            'end_date' => $endDate,
            'limit' => $pageSize,
            'offset' => $offset,
        ];

        if ($statusFilter !== '')
        {
            $query['status'] = $statusFilter;
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(30)
            ->get('https://api.mercadopago.com/v1/payments/search', $query);

        if (! $response->successful())
        {
            $this->error("Team {$team->id}: Mercado Pago API error HTTP {$response->status()} — {$response->body()}");

            return null;
        }

        $payload = $response->json();
        $results = is_array($payload) ? ($payload['results'] ?? []) : [];
        $results = is_array($results) ? array_values(array_filter($results, 'is_array')) : [];
        $paging = is_array($payload) ? ($payload['paging'] ?? []) : [];

        return [
            'results' => $results,
            'total' => (int) ($paging['total'] ?? count($results)),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertRow(
        Team $team,
        array $row,
        bool $dryRun,
        int &$upserted,
        int &$skipped,
        int &$scanned,
    ): void {
        $scanned++;
        $paymentId = trim((string) ($row['id'] ?? ''));
        if ($paymentId === '')
        {
            $skipped++;

            return;
        }

        if ($dryRun)
        {
            $status = (string) ($row['status'] ?? '');
            $this->line("[dry-run] team={$team->id} payment={$paymentId} status={$status}");
            $upserted++;

            return;
        }

        try
        {
            $sync = $this->upserter->upsertFromPayload((int) $team->id, $row);
        } catch (\Throwable $exception)
        {
            $skipped++;
            Log::warning('Mercado Pago payment sync failed', [
                'team_id' => $team->id,
                'payment_id' => $paymentId,
                'message' => $exception->getMessage(),
            ]);

            return;
        }

        if ($sync === null)
        {
            $skipped++;

            return;
        }

        $upserted++;
    }

    private function cursorKey(int $teamId, string $beginDate, string $endDate, string $statusFilter): string
    {
        return 'mercadopago.sync.offset.'.$teamId.'.'.md5($beginDate.'|'.$endDate.'|'.$statusFilter);
    }

    /**
     * Mercado Pago expects begin_date/end_date as NOW-XDAYS / NOW, or
     * absolute dates as yyyy-MM-dd'T'HH:mm:ss.SSSZ (not Carbon's default ISO8601).
     *
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(mixed $from, mixed $to, int $recentDays): array
    {
        $hasFrom = is_string($from) && trim($from) !== '';
        $hasTo = is_string($to) && trim($to) !== '';

        if (! $hasFrom && ! $hasTo)
        {
            return [
                'NOW-'.$recentDays.'DAYS',
                'NOW',
            ];
        }

        $end = now()->utc()->endOfDay();
        $begin = now()->utc()->subDays($recentDays)->startOfDay();

        if ($hasFrom)
        {
            try
            {
                $begin = Carbon::parse($from)->utc()->startOfDay();
            } catch (\Throwable)
            {
            }
        }

        if ($hasTo)
        {
            try
            {
                $end = Carbon::parse($to)->utc()->endOfDay();
            } catch (\Throwable)
            {
            }
        }

        return [
            $begin->format('Y-m-d\TH:i:s.000\Z'),
            $end->format('Y-m-d\TH:i:s.000\Z'),
        ];
    }
}
