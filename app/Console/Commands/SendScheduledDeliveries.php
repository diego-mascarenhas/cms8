<?php

namespace App\Console\Commands;

use App\Models\MessageDelivery;
use App\Services\MessageDeliveryDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SendScheduledDeliveries extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'campaigns:send-scheduled';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send scheduled message deliveries that are due';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('📤 Checking for scheduled deliveries...');

        MessageDelivery::query()
            ->where('status_id', 1)
            ->whereNull('sent_at')
            ->whereDoesntHave('contact', function ($query): void
            {
                $query->withMailableEmail();
            })
            ->delete();

        // Get deliveries that are scheduled to be sent now or in the past
        $dueDeliveries = MessageDelivery::where('status_id', 1) // pending
            ->where('scheduled_for', '<=', now())
            ->whereNull('delivered_at') // not delivered yet
            ->whereHas('contact', function ($query): void
            {
                $query->withMailableEmail();
            })
            ->whereHas('message', function ($query): void
            {
                $query->where('status_id', 1);
            })
            ->with(['contact.country', 'message.team', 'team'])
            ->orderBy('scheduled_for', 'asc')
            ->limit(max(
                (int) config('services.email.processing.deliveries_per_send_run', 20),
                (int) config('services.email.processing.fast_deliveries_per_send_run', 1000),
            ))
            ->get();

        if ($dueDeliveries->isEmpty())
        {
            $this->info('📭 No deliveries due for sending.');
            $this->comment('Si esperabas envíos: status_id=1 (pendiente), scheduled_for ≤ ahora, mensaje activo; encola con este comando o `php artisan schedule:work` + `queue:work`.');

            return 0;
        }

        $this->info("📧 Found {$dueDeliveries->count()} deliveries due for sending");

        $successCount = 0;
        $errorCount = 0;
        $queuedByPace = [];
        $dispatcher = app(MessageDeliveryDispatcher::class);

        foreach ($dueDeliveries as $delivery)
        {
            $bucket = (string) ($delivery->team_id ?? '0');
            $limit = $delivery->team?->mailerDispatchBatch()
                ?? (int) config('services.email.processing.deliveries_per_send_run', 5);
            if (($queuedByPace[$bucket] ?? 0) >= $limit)
            {
                continue;
            }

            if ($delivery->message?->deferDeliveryOutsideSchedule($delivery))
            {
                continue;
            }

            if ($delivery->message?->deferDeliveryOutsideGap($delivery))
            {
                $this->comment("   ⏳ Delivery {$delivery->id} waits until {$delivery->scheduled_for}");

                continue;
            }

            try
            {
                $dispatcher->enqueue(delivery: $delivery, withEnqueueJitter: false);

                $this->info("   ✅ Queued delivery {$delivery->id} to {$delivery->contact->email}");
                $successCount++;
                $queuedByPace[$bucket] = ($queuedByPace[$bucket] ?? 0) + 1;
            } catch (\Exception $e)
            {
                $this->error("   ❌ Failed to queue delivery {$delivery->id}: {$e->getMessage()}");
                $errorCount++;

                Log::error('Failed to queue delivery', [
                    'delivery_id' => $delivery->id,
                    'contact_email' => $delivery->contact->email ?? 'unknown',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("🎉 Queued {$successCount} deliveries, {$errorCount} errors");

        Log::info('📊 SendScheduledDeliveries completed', [
            'deliveries_queued' => $successCount,
            'errors' => $errorCount,
        ]);

        return 0;
    }
}
