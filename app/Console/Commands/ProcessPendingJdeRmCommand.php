<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PushRmToJdeJob;
use App\Models\Order\JdeCreditMemo;
use App\Models\Order\Order;
use App\Services\JdeService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ProcessPendingJdeRmCommand extends Command
{
    protected $signature = 'jde:process-pending-rm
                            {--limit=50 : Batas maksimal order yang diproses per batch}
                            {--sync : Eksekusi langsung secara sinkron tanpa antrean queue}
                            {--force : Abaikan jeda interval retry antar percobaan}';

    protected $description = 'Pengecekan berkala order yang sudah memiliki SO JDE namun belum memiliki Invoice RX / Credit Memo RM untuk diproses melalui Queue Worker';

    public function handle(JdeService $jdeService): int
    {
        $limit = (int) $this->option('limit') ?: 50;
        $isSync = (bool) $this->option('sync');
        $isForce = (bool) $this->option('force');

        $this->info("Memulai pengecekan berkala order untuk Push RM JDE (Limit: {$limit}, Mode: " . ($isSync ? 'SYNC' : 'QUEUE') . ')...');

        $orders = Order::query()
            ->where('deleted', false)
            ->where('jde_push_status', Order::JDE_STATUS_SUCCESS)
            ->whereNotIn('jde_rm_status', [JdeCreditMemo::STATUS_PROCESSING, JdeCreditMemo::STATUS_SUCCESS])
            ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_RETURNED])
            ->where(function ($q) {
                $q->whereNull('jde_invoice_number')
                  ->orWhere('jde_invoice_number', '')
                  ->orWhere(function ($vq) {
                      $vq->where(function ($amtQ) {
                          $amtQ->where('voucher_nominal', '>', 0)
                               ->orWhereRaw("COALESCE(NULLIF(meta->>'product_voucher_discount', ''), '0')::numeric > 0");
                      })->where(function ($rmQ) {
                          $rmQ->whereNull('jde_rm_number')->orWhere('jde_rm_number', '');
                      });
                  });
            })
            ->where('created_at', '>=', now()->subDays(30))
            ->orderBy('created_at', 'asc')
            ->take($limit)
            ->get();

        if ($orders->isEmpty()) {
            $this->info('Tidak ada order yang menunggu proses Push RM JDE.');
            return self::SUCCESS;
        }

        $this->info("Ditemukan {$orders->count()} order kandidat untuk Push RM JDE.");

        $maxRetries = (int) config('services.jde.max_retries', 5);
        $retryDelayMinutes = (int) config('services.jde.retry_delay_minutes', 5);

        $dispatched = 0;
        $skipped = 0;
        $successCount = 0;
        $failCount = 0;

        foreach ($orders as $order) {
            $meta = is_array($order->meta) ? $order->meta : [];
            $retryCount = (int) ($meta['jde_rm_retry_count'] ?? 0);
            $lastAttempt = !empty($meta['jde_rm_last_attempt_at'])
                ? Carbon::parse($meta['jde_rm_last_attempt_at'])
                : null;

            if ((int) $order->jde_rm_status === JdeCreditMemo::STATUS_FAILED && !$isForce) {
                if ($retryCount >= $maxRetries) {
                    $this->line(" - Order #{$order->order_number}: Dilewati (batas {$retryCount}/{$maxRetries} percobaan RM).");
                    $skipped++;
                    continue;
                }

                if ($lastAttempt && $lastAttempt->diffInMinutes(now()) < $retryDelayMinutes) {
                    $remaining = (int) ceil(max(1, $retryDelayMinutes - $lastAttempt->diffInMinutes(now())));
                    $this->line(" - Order #{$order->order_number}: Menunggu jeda retry RM ({$remaining} menit).");
                    $skipped++;
                    continue;
                }
            }

            if ($isSync || config('queue.default') === 'sync') {
                $this->line(" - Order #{$order->order_number}: Memproses Push RM secara sinkron...");
                $res = $jdeService->pushRm($order, 'cron_scheduler_sync');
                if ($res['success']) {
                    $successCount++;
                    $this->info("   [SUCCESS] {$res['message']}");
                } else {
                    $failCount++;
                    $this->error("   [FAILED] {$res['message']}");
                }
            } else {
                PushRmToJdeJob::dispatch($order->id, 'cron_scheduler');
                $dispatched++;
                $this->line(" - Order #{$order->order_number}: Dimasukkan ke antrean PushRmToJdeJob.");
            }
        }

        if ($isSync || config('queue.default') === 'sync') {
            $this->info("Selesai proses sinkron RM: Sukses: {$successCount}, Gagal: {$failCount}, Dilewati: {$skipped}.");
        } else {
            $this->info("Selesai dispatch RM: {$dispatched} order dimasukkan ke antrean queue, {$skipped} dilewati.");
        }

        Log::channel('jde')->info('ProcessPendingJdeRmCommand executed', [
            'total_candidates' => $orders->count(),
            'dispatched' => $dispatched,
            'skipped' => $skipped,
            'sync_success' => $successCount,
            'sync_failed' => $failCount,
        ]);

        return self::SUCCESS;
    }
}
