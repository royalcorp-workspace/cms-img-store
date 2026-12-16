<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order\JdeCreditMemo;
use App\Models\Order\Order;
use App\Services\JdeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PushRmToJdeJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public string $orderId;

    public string $triggeredBy;

    public function __construct(string $orderId, string $triggeredBy = 'cron_scheduler')
    {
        $this->orderId = $orderId;
        $this->triggeredBy = $triggeredBy;
    }

    public function uniqueId(): string
    {
        return $this->orderId;
    }

    public function handle(JdeService $jdeService): void
    {
        $order = Order::find($this->orderId);

        if (!$order || $order->deleted) {
            Log::channel('jde')->warning("PushRmToJdeJob skipped: Order {$this->orderId} not found or deleted.");
            return;
        }

        if ((int) $order->jde_push_status !== Order::JDE_STATUS_SUCCESS) {
            Log::channel('jde')->info("PushRmToJdeJob skipped: Order {$order->order_number} SO not pushed yet.");
            return;
        }

        $voucherNominal = (float) ($order->product_voucher_discount ?? ($order->voucher_nominal ?? 0));
        $alreadyComplete = (int) $order->jde_rm_status === JdeCreditMemo::STATUS_SUCCESS
            || (!empty($order->jde_invoice_number) && ($voucherNominal <= 0 || !empty($order->jde_rm_number)));

        if ($alreadyComplete || (int) $order->jde_rm_status === JdeCreditMemo::STATUS_PROCESSING) {
            Log::channel('jde')->info("PushRmToJdeJob skipped: Order {$order->order_number} RM already processed/complete.");
            return;
        }

        $result = $jdeService->pushRm($order, "queue_worker ({$this->triggeredBy})");

        if (!$result['success']) {
            $errorMessage = $result['message'] ?? 'Unknown JDE RM push error';

            if ($this->job && method_exists($this->job, 'getConnectionName') && $this->job->getConnectionName() !== 'sync') {
                if ($this->attempts() < $this->tries) {
                    $delay = $this->backoff[$this->attempts() - 1] ?? 60;
                    $this->release($delay);
                    return;
                }
            }

            Log::channel('jde')->error("PushRmToJdeJob failed for Order {$order->order_number}: {$errorMessage}");
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::channel('jde')->error("PushRmToJdeJob FATAL FAILURE for Order {$this->orderId}: " . $exception->getMessage());
    }
}
