<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\JdeCreditMemo;
use App\Models\Order\Order;
use App\Models\Store\Store;
use App\Models\Store\StoreChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class JdeService
{
    /**
     * Cek apakah order memenuhi syarat untuk dikirim ke JDE.
     * Syarat baru: Order sudah bayar (lunas) atau status proses sudah dimulai,
     * tidak memerlukan nomor resi terlebih dahulu (flow dimajukan).
     */
    public function isOrderEligible(Order $order): bool
    {
        // 1. Jika sudah sukses dikirim, jangan kirim ulang
        if ((int) $order->jde_push_status === Order::JDE_STATUS_SUCCESS) {
            return false;
        }

        // 2. Jangan kirim jika draft, dibatalkan, atau diretur
        if (in_array((int) $order->status, [Order::STATUS_DRAFT, Order::STATUS_CANCELLED, Order::STATUS_RETURNED], true)) {
            return false;
        }

        // 3. Status harus sudah bayar atau sudah dimulai (Confirmed / Processing / Shipped / Delivered)
        if (!$order->isPaidOrStarted()) {
            return false;
        }

        // 4. Order harus memiliki item produk
        if ($order->relationLoaded('items')) {
            if ($order->items->isEmpty()) {
                return false;
            }
        } elseif (!$order->items()->exists()) {
            return false;
        }

        return true;
    }

    /**
     * Susun data payload dan pastikan Business Unit & Address Number terisi.
     */
    public function buildPayload(Order $order): array
    {
        $order->loadMissing(['items.variant', 'items.product', 'customer', 'store', 'storeChannel']);

        $businessUnit = null;
        $addressNumber = null;

        // 1. Dari kolom tabel orders jika ada
        if (!empty($order->business_unit)) {
            $businessUnit = trim((string) $order->business_unit);
        }
        if (!empty($order->address_number)) {
            $addressNumber = (int) $order->address_number;
        }

        // 2. Dari meta order jika belum ada
        if (!$businessUnit && !empty($order->meta['business_unit'])) {
            $businessUnit = trim((string) $order->meta['business_unit']);
        }
        if (!$addressNumber && !empty($order->meta['address_number'])) {
            $addressNumber = (int) $order->meta['address_number'];
        }

        // 3. Dari relasi StoreChannel
        $channel = $order->storeChannel;
        if (!$channel && !empty($order->store_channel_id)) {
            $channel = StoreChannel::with('store.group')->find($order->store_channel_id);
        }
        if (!$channel && !empty($order->meta['store_channel_id'])) {
            $channel = StoreChannel::with('store.group')->find($order->meta['store_channel_id']);
        }

        if ($channel) {
            $rawCode = trim((string) $channel->code);
            $cleanCode = preg_replace('/-[A-Za-z0-9]+$/', '', $rawCode);
            $businessUnit = $businessUnit ?: (
                !empty($channel->store?->header_business_unit)
                    ? trim((string) $channel->store->header_business_unit)
                    : ($cleanCode ?: ($channel->store?->code ?? $channel->store?->group?->code))
            );

            if (!$addressNumber && !empty($channel->address_number)) {
                $addressNumber = (int) $channel->address_number;
            }
            if (!$addressNumber && !empty($channel->store?->address_number)) {
                $addressNumber = (int) $channel->store->address_number;
            }
        }

        // 4. Dari relasi Store (atau fallback Store berdasarkan store_id / address_number / code / konfigurasi BP)
        $store = $order->store ?? $channel?->store;
        if (!$store && !empty($order->store_id)) {
            $store = Store::with('group')->find($order->store_id);
        }
        if (!$store && !empty($order->meta['store_id'])) {
            $store = Store::with('group')->find($order->meta['store_id']);
        }
        if (!$store) {
            $lookupAn8 = $addressNumber ?: (int) config('services.jde.address_number', env('JDE_ADDRESS_NUMBER', 0));
            $store = Store::with('group')
                ->where('deleted', false)
                ->where('status', true)
                ->when($lookupAn8 > 0, fn($q) => $q->where('address_number', $lookupAn8))
                ->orderByRaw('CASE WHEN item_business_unit IS NOT NULL OR header_business_unit IS NOT NULL THEN 0 ELSE 1 END')
                ->first();
        }
        if (!$store) {
            $store = Store::with('group')
                ->where('deleted', false)
                ->where('status', true)
                ->where(function ($q) {
                    $q->whereNotNull('item_business_unit')
                      ->orWhereNotNull('header_business_unit');
                })
                ->first();
        }

        if ($store) {
            $storeHeaderBu = !empty($store->header_business_unit) ? trim((string) $store->header_business_unit) : null;
            if ($storeHeaderBu) {
                $businessUnit = $storeHeaderBu;
            } else {
                $businessUnit = $businessUnit ?: ($store->code ?? $store->group?->code);
            }
            if (!$addressNumber && !empty($store->address_number)) {
                $addressNumber = (int) $store->address_number;
            }
        }

        // 5. Default fallback murni dari environment (.env)
        $businessUnit = (string) ($businessUnit ?: config('services.jde.business_unit', env('JDE_BUSINESS_UNIT', '')));
        $addressNumber = (int) ($addressNumber ?: config('services.jde.address_number', env('JDE_ADDRESS_NUMBER', 0)));

        // Persist ke order jika ada perubahan
        if ($order->business_unit !== $businessUnit || (int) $order->address_number !== $addressNumber) {
            $order->business_unit = $businessUnit;
            $order->address_number = $addressNumber;
            if ($channel && !$order->store_channel_id) {
                $order->store_channel_id = $channel->id;
            }
            if ($store && !$order->store_id) {
                $order->store_id = $store->id;
            }
            $order->saveQuietly();
        }

        $cleanOrderNumber = ltrim((string) $order->order_number, '#');
        $prefix = (string) config('services.jde.keterangan_prefix', env('JDE_KETERANGAN_PREFIX', ''));
        if (!empty(trim($prefix))) {
            if (str_ends_with($prefix, '-') || str_ends_with($prefix, '_')) {
                $keterangan = $prefix . $cleanOrderNumber;
            } else {
                $keterangan = rtrim($prefix) . ' ' . $cleanOrderNumber;
            }
        } else {
            $keterangan = $cleanOrderNumber;
        }

        $orderLines = [];
        foreach ($order->items as $item) {
            $secondItemNumber = method_exists($item, 'getJdeItemNumber') ? $item->getJdeItemNumber() : ($item->sku ?? '');
            $secondItemNumber = trim((string) $secondItemNumber);

            // Validasi: seluruh item wajib memiliki SKU JDE valid agar tidak masuk sebagian
            if (empty($secondItemNumber)) {
                throw new \InvalidArgumentException("JDE_VALIDATION_ERROR: Empty SKU for item '{$item->name}' (Order #{$order->order_number})");
            }
            
            // Harga satuan setelah diskon (Net Price after discount)
            $unitPriceAfterDisc = method_exists($item, 'getPriceAfterDiscount')
                ? $item->getPriceAfterDiscount()
                : (float) ($item->total && $item->quantity ? ($item->total / max(1, $item->quantity)) : ($item->unit_price ?? 0));

            // JDE membutuhkan harga TANPA PAJAK (DPP / Exclude PPN) SEBELUM VOUCHER untuk Faktur RX
            // Parameter $excludeVoucher = true memastikan tidak ada double-potongan saat JDE menerbitkan Credit Memo RM untuk voucher
            $ppnRate = (float) ($item->ppn_rate ?? ($order->ppn_rate ?? config('services.tax.ppn_rate', 11.0)));
            $hargaTanpaPajak = method_exists($item, 'getPriceWithoutTax')
                ? $item->getPriceWithoutTax($ppnRate, true)
                : round($unitPriceAfterDisc / (1 + ($ppnRate / 100)), 2);

            $harga = ($hargaTanpaPajak == (int) $hargaTanpaPajak) ? (int) $hargaTanpaPajak : round($hargaTanpaPajak, 2);

            $itemBusinessUnit = $this->resolveItemBusinessUnit($item, $order, $store, $secondItemNumber, $businessUnit);

            $orderLines[] = [
                '2nd_item_number' => (string) $secondItemNumber,
                'qty' => (int) $item->quantity,
                'harga' => $harga,
                'business_unit' => $itemBusinessUnit,
            ];
        }

        // Rincian Voucher Promo untuk pembentukan Credit Memo RM di JDE
        $voucherNominal = (float) ($order->product_voucher_discount ?? ($order->voucher_nominal ?? 0));
        $ppnRateOrder = (float) ($order->ppn_rate ?? config('services.tax.ppn_rate', 11.0));
        $voucherDpp = 0.0;
        $voucherPpn = 0.0;
        if ($voucherNominal > 0) {
            $voucherDpp = round($voucherNominal / (1 + ($ppnRateOrder / 100)), 2);
            $voucherPpn = round($voucherNominal - $voucherDpp, 2);
        }
        $voucherCode = $order->voucher?->code ?? ($order->meta['voucher_code'] ?? null);

        $username = config('services.jde.username', env('JDE_USERNAME', 'UDO'));
        $password = config('services.jde.password', env('JDE_PASSWORD', 'udoroyal'));
        $environment = config('services.jde.environment', env('JDE_ENVIRONMENT', 'JPY920'));
        $role = config('services.jde.role', env('JDE_ROLE', '*ALL'));

        $storeItemBu = ($store && !empty($store->item_business_unit))
            ? trim((string) $store->item_business_unit)
            : $businessUnit;

        return [
            'username' => (string) $username,
            'password' => (string) $password,
            'environment' => (string) $environment,
            'role' => (string) $role,
            'business_unit' => $businessUnit,
            'item_business_unit' => $storeItemBu,
            'address_number' => $addressNumber,
            'keterangan' => $keterangan,
            'voucher_nominal' => $voucherNominal,
            'voucher_dpp' => $voucherDpp,
            'voucher_ppn' => $voucherPpn,
            'voucher_code' => $voucherCode,
            'orderLines' => $orderLines,
        ];
    }

    /**
     * Resolve Business Unit (Branch/Plant) untuk level Item/Detail secara dinamis dari Store:
     * 1. Meta pada OrderItem (`business_unit` / `branch_plant`)
     * 2. Kolom `item_business_unit` pada Master Store (`store.store`)
     * 3. StoreProduct berdasarkan store_id & SKU
     * 4. TemporaryJdeBranch berdasarkan short_item_no (jika tersedia)
     * 5. Fallback ke Business Unit Header
     */
    protected function resolveItemBusinessUnit($item, Order $order, ?Store $store, string $secondItemNumber, string $headerBusinessUnit): string
    {
        if (!empty($item->meta['business_unit'])) {
            return trim((string) $item->meta['business_unit']);
        }
        if (!empty($item->meta['branch_plant'])) {
            return trim((string) $item->meta['branch_plant']);
        }

        if ($store && !empty($store->item_business_unit)) {
            return trim((string) $store->item_business_unit);
        }

        $storeId = $order->store_id ?: $store?->id;
        if (!empty($storeId) && !empty($secondItemNumber)) {
            $storeProductBu = \App\Models\Product\StoreProduct::query()
                ->where('store_id', $storeId)
                ->where('sku', $secondItemNumber)
                ->whereNotNull('business_unit')
                ->where('business_unit', '!=', '')
                ->value('business_unit');

            if (!empty($storeProductBu)) {
                return trim((string) $storeProductBu);
            }
        }

        $shortItemNo = $item->variant?->short_item_no ?? ($item->product?->short_item_no ?? null);
        if (!empty($shortItemNo)) {
            $branchBu = \App\Models\Temporary\TemporaryJdeBranch::query()
                ->where('short_item_no', (int) $shortItemNo)
                ->whereNotNull('business_unit')
                ->where('business_unit', '!=', '')
                ->value('business_unit');

            if (!empty($branchBu)) {
                return trim((string) $branchBu);
            }
        }

        return $headerBusinessUnit;
    }

    /**
     * Eksekusi pengiriman data order ke JDE Orchestrator.
     * Mengembalikan array hasil pengiriman dengan status success/failure.
     */
    public function pushOrder(Order $order, string $actor = 'queue_worker'): array
    {
        $order->refresh();

        // 1. Guard idempotency: jangan kirim ulang jika sudah sukses
        if ((int) $order->jde_push_status === Order::JDE_STATUS_SUCCESS) {
            return [
                'success' => true,
                'already_sent' => true,
                'message' => 'Pesanan #' . $order->order_number . ' sudah berhasil di-push ke JDE sebelumnya' . (!empty($order->jde_so_number) ? " (SO: {$order->jde_so_number})." : '.'),
                'jde_push_status' => (int) $order->jde_push_status,
            ];
        }

        // Jika SO sudah sempat terbentuk di JDE tetapi step lanjutan gagal, jangan kirim ulang agar tidak double SO,
        // namun tetap kembalikan success=false agar status di list & popup konsisten.
        if ((int) $order->jde_push_status === Order::JDE_STATUS_FAILED && !empty($order->jde_so_number)) {
            return [
                'success' => false,
                'already_sent' => true,
                'message' => "SO #{$order->jde_so_number} sudah terbentuk di JDE, namun step lanjutan sempat gagal. Cek di JDE lalu gunakan tombol 'Sesuaikan' jika sudah sesuai agar tidak terjadi double SO.",
                'jde_push_status' => (int) $order->jde_push_status,
            ];
        }

        if (!empty($order->jde_so_number)) {
            return [
                'success' => true,
                'already_sent' => true,
                'message' => "Pesanan #{$order->order_number} sudah memiliki nomor SO JDE ({$order->jde_so_number}).",
                'jde_push_status' => (int) $order->jde_push_status,
            ];
        }

        // 2. Atomic DB claim: hanya 1 proses (worker/cron/webhook/manual) yang boleh memproses order ini
        $claimed = Order::query()
            ->where('id', $order->id)
            ->whereNotIn('jde_push_status', [Order::JDE_STATUS_PROCESSING, Order::JDE_STATUS_SUCCESS])
            ->where(function ($q) {
                $q->whereNull('jde_so_number')->orWhere('jde_so_number', '');
            })
            ->update(['jde_push_status' => Order::JDE_STATUS_PROCESSING]);

        if ($claimed === 0) {
            $order->refresh();
            $this->logJde('info', 'Push Order Skipped (Concurrent / Already Claimed)', [
                'order_number' => $order->order_number,
                'order_id' => $order->id,
                'actor' => $actor,
                'jde_push_status' => (int) $order->jde_push_status,
                'jde_so_number' => $order->jde_so_number,
            ]);

            return [
                'success' => (int) $order->jde_push_status === Order::JDE_STATUS_SUCCESS,
                'already_sent' => true,
                'message' => 'Pesanan #' . $order->order_number . ' sedang diproses atau sudah dikirim ke JDE.',
                'jde_push_status' => (int) $order->jde_push_status,
            ];
        }

        $order->jde_push_status = Order::JDE_STATUS_PROCESSING;

        $meta = $order->meta ?? [];
        $retryCount = (int) ($meta['jde_push_retry_count'] ?? 0);

        try {
            $payload = $this->buildPayload($order);
        } catch (\Throwable $e) {
            $order->jde_push_status = Order::JDE_STATUS_FAILED;
            $meta['jde_push_error'] = $e->getMessage();
            $meta['jde_push_failed_at'] = now()->toDateTimeString();
            $order->meta = $meta;
            $order->saveQuietly();

            $this->logJde('warning', 'Push Order Validation Aborted', [
                'order_number' => $order->order_number,
                'order_id' => $order->id,
                'reason' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
                'jde_push_status' => Order::JDE_STATUS_FAILED,
                'jde_push_status_label' => $order->jdePushStatusLabel(),
            ];
        }

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_SLASHES);

        // Masking password untuk logging & meta
        $logPayload = $payload;
        if (!empty($logPayload['password'])) {
            $logPayload['password'] = '********';
        }

        $host = config('services.jde.host', env('JDE_HOST'));
        $endpoint = config('services.jde.endpoint');
        if (empty($endpoint) && !empty($host)) {
            $endpoint = rtrim($host, '/') . '/' . ltrim(config('services.jde.endpoint_push_order', '/jderest/v3/orchestrator/ORCH_POS_INSERT_V1'), '/');
        }

        $timeout = (int) config('services.jde.timeout', 30);

        if (empty($endpoint)) {
            $order->jde_push_status = Order::JDE_STATUS_FAILED;
            $meta['jde_push_error'] = 'JDE_HOST not configured in environment';
            $meta['jde_push_failed_at'] = now()->toDateTimeString();
            $order->meta = $meta;
            $order->saveQuietly();

            $this->logJde('warning', 'Push Order Aborted', [
                'order_number' => $order->order_number,
                'order_id' => $order->id,
                'reason' => 'JDE_HOST not configured in .env',
            ]);

            return [
                'success' => false,
                'message' => 'Konfigurasi JDE_HOST belum diset pada environment (.env).',
                'jde_push_status' => Order::JDE_STATUS_FAILED,
            ];
        }

        $this->logJde('info', 'Push Order Initiated', [
            'order_number' => $order->order_number,
            'order_id' => $order->id,
            'actor' => $actor,
            'retry_count' => $retryCount,
            'endpoint' => $endpoint,
            'payload' => $logPayload,
        ]);

        try {
            // Cek jika mode mock aktif (berguna untuk testing local tanpa VPN/JDE fisik)
            if (config('services.jde.mock', false)) {
                $isOk = true;
                $responseData = [
                    'mock' => true,
                    'status' => 'SUCCESS',
                    'message' => 'Mock JDE Orchestrator Success',
                    'order_number' => $order->order_number,
                ];
            } else {
                $httpClient = Http::withoutVerifying()
                    ->timeout($timeout)
                    ->withHeaders([
                        'Accept' => '*/*',
                        'Content-Type' => 'application/json',
                        'User-Agent' => 'PostmanRuntime/7.39.0',
                        'Cache-Control' => 'no-cache',
                    ]);

                $response = $httpClient->withBody($jsonPayload, 'application/json')->post($endpoint);
                $responseData = $response->json();
                $isOk = $response->successful();

                $partialError = null;
                if ($isOk && is_array($responseData)) {
                    $topJdeStatus = strtoupper((string) ($responseData['jde__status'] ?? $responseData['status'] ?? ''));
                    if (
                        (isset($responseData['hasErrors']) && $responseData['hasErrors'] === true)
                        || in_array($topJdeStatus, ['ERROR', 'FAILED'], true)
                        || !empty($responseData['exception'])
                    ) {
                        $isOk = false;
                        $partialError = !empty($responseData['jde__simpleMessage'])
                            ? (string) $responseData['jde__simpleMessage']
                            : null;
                    }

                    // Validasi: seluruh step / item wajib sukses dan affectedRows > 0 agar tidak masuk sebagian
                    if ($isOk) {
                        foreach ($responseData as $stepKey => $stepVal) {
                            if (is_array($stepVal)) {
                                $stepStatus = strtoupper((string) ($stepVal['status'] ?? $stepVal['jde__status'] ?? ''));
                                if (str_starts_with($stepStatus, 'FAILED') || str_starts_with($stepStatus, 'SKIPPED') || $stepStatus === 'ERROR') {
                                    $isOk = false;
                                    $partialError = "JDE_CONNECTOR_ERROR [{$stepKey}]: " . ($stepVal['status'] ?? $stepVal['jde__status']);
                                    break;
                                }
                                if (isset($stepVal['affectedRows']) && (int) $stepVal['affectedRows'] === 0) {
                                    $isOk = false;
                                    $partialError = "JDE_PARTIAL_ERROR [{$stepKey}]: Item record not found in F4211 (affectedRows: 0)";
                                    break;
                                }
                            }
                        }
                    }
                }
            }

            $meta['jde_push_payload'] = $logPayload;
            $meta['jde_push_response'] = $responseData ?? ($response->body() ?? null);
            $meta['jde_pushed_at'] = now()->toDateTimeString();
            $meta['jde_pushed_by'] = $actor;
            $meta['jde_last_attempt_at'] = now()->toDateTimeString();

            // Simpan nomor SO jika F4201_DOCO sudah terbentuk, bahkan jika step lanjutan gagal (mencegah double SO saat retry)
            if (empty($order->jde_so_number) && is_array($responseData)) {
                $soDocNumber = $this->extractSoNumberFromResponse($responseData);
                if ($soDocNumber) {
                    $order->jde_so_number = $soDocNumber;
                }
            }

            if ($isOk) {
                $order->jde_push_status = Order::JDE_STATUS_SUCCESS;
                $order->jde_push_date = now()->format('Y-m-d');
                unset($meta['jde_push_error']);

                $this->logJde('info', 'Push Order Success', [
                    'order_number' => $order->order_number,
                    'order_id' => $order->id,
                    'actor' => $actor,
                    'response' => $responseData ?? ($response->body() ?? null),
                ]);

                $order->meta = $meta;
                $order->save();

                return [
                    'success' => true,
                    'message' => 'Pesanan #' . $order->order_number . ' berhasil di-push ke JDE.',
                    'jde_push_status' => Order::JDE_STATUS_SUCCESS,
                    'jde_push_status_label' => $order->jdePushStatusLabel(),
                    'jde_push_date' => $order->jde_push_date?->format('d M Y') ?? now()->format('d M Y'),
                    'response' => $responseData,
                ];
            }

            $cleanErrorMessage = $partialError ?? $this->extractErrorMessage(
                $responseData,
                isset($response) ? $response->body() : null,
                isset($response) ? $response->status() : 500
            );

            // JDE mengembalikan error status / payload hasErrors
            $order->jde_push_status = Order::JDE_STATUS_FAILED;
            $meta['jde_push_error'] = $cleanErrorMessage;
            $meta['jde_push_failed_at'] = now()->toDateTimeString();
            $meta['jde_push_retry_count'] = $retryCount + 1;

            $this->logJde('warning', 'Push Order Error Response', [
                'order_number' => $order->order_number,
                'order_id' => $order->id,
                'status_code' => isset($response) ? $response->status() : 500,
                'error' => $cleanErrorMessage,
                'raw_response' => $responseData ?? ($response->body() ?? null),
                'payload' => $logPayload,
            ]);

            $order->meta = $meta;
            $order->save();

            return [
                'success' => false,
                'message' => 'Gagal Push ke JDE: ' . $cleanErrorMessage,
                'error' => $cleanErrorMessage,
                'jde_push_status' => Order::JDE_STATUS_FAILED,
                'jde_push_status_label' => $order->jdePushStatusLabel(),
                'response' => $responseData,
            ];

        } catch (\Throwable $e) {
            $meta['jde_push_payload'] = $logPayload;
            $meta['jde_push_error'] = $e->getMessage();
            $meta['jde_push_failed_at'] = now()->toDateTimeString();
            $meta['jde_push_retry_count'] = $retryCount + 1;
            $meta['jde_last_attempt_at'] = now()->toDateTimeString();

            $order->jde_push_status = Order::JDE_STATUS_FAILED;
            $order->meta = $meta;
            $order->save();

            $this->logJde('error', 'Push Order Exception', [
                'order_number' => $order->order_number,
                'order_id' => $order->id,
                'exception' => $e->getMessage(),
                'payload' => $logPayload,
            ]);

            return [
                'success' => false,
                'message' => 'Gagal menghubungi service JDE: ' . $e->getMessage(),
                'jde_push_status' => Order::JDE_STATUS_FAILED,
                'jde_push_status_label' => $order->jdePushStatusLabel(),
            ];
        }
    }

    /**
     * Helper untuk mencatat log JDE harian dalam format banner terstruktur dan rapi.
     */
    public function logJde(string $level, string $action, array $data = []): void
    {
        $timestamp = now()->toDateTimeString();
        $divider = str_repeat('=', 80);
        $subDivider = str_repeat('-', 80);

        $banner = "\n{$divider}\n";
        $banner .= "  JDE INTEGRATION EVENT: [" . strtoupper($action) . "]\n";
        $banner .= "  Timestamp: {$timestamp}\n";
        $banner .= "{$subDivider}\n";

        foreach ($data as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $formattedValue = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $banner .= sprintf("  %-16s:\n%s\n", ucfirst($key), $formattedValue);
            } else {
                $banner .= sprintf("  %-16s: %s\n", ucfirst((string) $key), (string) $value);
            }
        }

        $banner .= "{$divider}\n";

        try {
            Log::channel('jde')->$level($banner);
        } catch (\Throwable $e) {
            Log::$level($banner);
        }
    }

    /**
     * Ekstrak pesan error JDE yang ramah bagi pengguna (bukan raw json/stacktrace).
     */
    public function extractErrorMessage($responseData, ?string $rawBody = null, int $statusCode = 500): string
    {
        if (is_string($responseData)) {
            $decoded = json_decode($responseData, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $responseData = $decoded;
            } else {
                $rawBody = $responseData;
            }
        }

        if (is_array($responseData)) {
            // 1. userDefinedErrorText
            if (!empty($responseData['userDefinedErrorText']) && is_string($responseData['userDefinedErrorText'])) {
                $clean = trim($responseData['userDefinedErrorText']);
                if ($clean !== '') {
                    return $this->cleanTechnicalTrace($clean);
                }
            }

            // 2. Cek message object
            if (!empty($responseData['message'])) {
                if (is_string($responseData['message'])) {
                    $clean = trim($responseData['message']);
                    if ($clean !== '') {
                        return $this->cleanTechnicalTrace($clean);
                    }
                } elseif (is_array($responseData['message'])) {
                    foreach ($responseData['message'] as $val) {
                        if (is_array($val)) {
                            if (!empty($val['Message']) && is_string($val['Message'])) {
                                return $this->cleanTechnicalTrace($val['Message']);
                            }
                            if (!empty($val['message']) && is_string($val['message'])) {
                                return $this->cleanTechnicalTrace($val['message']);
                            }
                        } elseif (is_string($val)) {
                            return $this->cleanTechnicalTrace($val);
                        }
                    }
                }
            }

            // 3. jde__simpleMessage
            if (!empty($responseData['jde__simpleMessage']) && is_string($responseData['jde__simpleMessage'])) {
                return $this->cleanTechnicalTrace($responseData['jde__simpleMessage']);
            }

            // 4. errors array (AIS / Orchestrator standard)
            if (!empty($responseData['errors']) && is_array($responseData['errors'])) {
                $firstErr = reset($responseData['errors']);
                if (is_array($firstErr)) {
                    $msg = $firstErr['MOBILE_ERROR'] ?? $firstErr['error'] ?? $firstErr['message'] ?? '';
                    if ($msg) {
                        return $this->cleanTechnicalTrace($msg);
                    }
                } elseif (is_string($firstErr)) {
                    return $this->cleanTechnicalTrace($firstErr);
                }
            }

            // 5. sysErrors array
            if (!empty($responseData['sysErrors']) && is_array($responseData['sysErrors'])) {
                $firstErr = reset($responseData['sysErrors']);
                if (is_array($firstErr)) {
                    $msg = $firstErr['DESC'] ?? $firstErr['TITLE'] ?? '';
                    if ($msg) {
                        return $this->cleanTechnicalTrace($msg);
                    }
                }
            }
        }

        if (!empty($rawBody)) {
            $rawClean = strip_tags($rawBody);
            if (strlen($rawClean) > 300) {
                $rawClean = substr($rawClean, 0, 300) . '...';
            }
            return trim($rawClean);
        }

        return 'Gagal memproses request pada server JDE (HTTP status ' . $statusCode . ').';
    }

    /**
     * Bersihkan stack trace Java/Ruby dan format string teknis agar ramah dibaca pengguna.
     */
    public function cleanTechnicalTrace(string $msg): string
    {
        $msg = trim($msg);

        // Contoh: org.jruby.embed.InvokeFailedException: (RuntimeError) Kode barang tidak ditemukan di Master Data JDE.: at RUBY.main(<script>:4)
        if (preg_match('/\(RuntimeError\)\s*(.*?)(?::\s*at RUBY|$)/s', $msg, $matches)) {
            $msg = $matches[1];
        } elseif (preg_match('/failed:\s*(.*?)(?::\s*at RUBY|$)/s', $msg, $matches)) {
            $msg = $matches[1];
        }

        // Hapus prefix exception class seperti "java.lang.Exception: " atau "InvokeFailedException: "
        $msg = preg_replace('/^[a-zA-Z0-9_\.]+(?:Exception|Error):\s*/i', '', $msg);

        // Hapus suffix stack trace ": at RUBY.main..." atau ": at com.oracle..."
        $msg = preg_replace('/:\s*at\s+[a-zA-Z0-9_\.\(<>\/:\s]+$/i', '', $msg);

        return trim($msg);
    }

    /**
     * Ambil nomor Sales Order (ZO) dari response ORCH_POS_INSERT_V1 (ServiceRequest2 F4201).
     */
    public function extractSoNumberFromResponse($responseData): ?string
    {
        if (!is_array($responseData)) {
            return null;
        }

        $rowset = $responseData['ServiceRequest2']['fs_DATABROWSE_F4201']['data']['gridData']['rowset'] ?? [];
        if (is_array($rowset) && !empty($rowset[0]['F4201_DOCO'])) {
            return (string) $rowset[0]['F4201_DOCO'];
        }

        return null;
    }

    /**
     * Ekstrak nomor RX / RM secara aman dari root response maupun nested ConnectorRequest / ServiceRequest.
     * Hanya menerima nilai numerik positif dan mengabaikan metadata kolom grid ("columns").
     */
    protected function extractRmFieldFromResponse($responseData, array $keys): ?string
    {
        if (!is_array($responseData)) {
            return null;
        }

        foreach ($keys as $key) {
            if (isset($responseData[$key])) {
                $candidate = trim((string) $responseData[$key]);
                if ($candidate !== '' && is_numeric($candidate) && (int) $candidate > 0) {
                    return $candidate;
                }
            }
        }

        foreach ($responseData as $k => $val) {
            if ($k === 'columns') {
                continue;
            }
            if (is_array($val)) {
                $found = $this->extractRmFieldFromResponse($val, $keys);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Susun payload untuk Push Invoice RX & Credit Memo RM ke JDE (Format RM IMG.xlsx).
     */
    public function buildRmPayload(Order $order): array
    {
        $order->loadMissing(['items.variant', 'items.product', 'customer', 'store', 'storeChannel', 'voucher']);

        $soNumber = $order->jde_so_number ?: $this->extractSoNumberFromResponse($order->meta['jde_push_response'] ?? null);
        if (!empty($soNumber) && empty($order->jde_so_number)) {
            $order->jde_so_number = $soNumber;
            $order->saveQuietly();
        }

        $firstItem = $order->items->first();
        $remarkSku = $firstItem
            ? (method_exists($firstItem, 'getJdeItemNumber') ? (string) $firstItem->getJdeItemNumber() : (string) ($firstItem->sku ?? ''))
            : '';

        $voucherNominal = (float) ($order->product_voucher_discount ?? ($order->voucher_nominal ?? 0));
        $ppnRateOrder = (float) ($order->ppn_rate ?? config('services.tax.ppn_rate', 11.0));
        $voucherDpp = 0.0;
        $voucherPpn = 0.0;
        if ($voucherNominal > 0) {
            $voucherDpp = round($voucherNominal / (1 + ($ppnRateOrder / 100)), 2);
            $voucherPpn = round($voucherNominal - $voucherDpp, 2);
        }

        $invoiceDate = now()->format('Y-m-d');
        $dueDate = now()->addMonths(2)->format('Y-m-d');

        $businessUnit = (string) ($order->business_unit ?: config('services.jde.business_unit', ''));
        $customerNumber = (string) ($order->address_number ?: ($order->customer?->address_number ?: config('services.jde.address_number', '')));

        return [
            'username' => (string) config('services.jde.username', env('JDE_USERNAME', 'UDO')),
            'password' => (string) config('services.jde.password', env('JDE_PASSWORD', 'udoroyal')),
            'environment' => (string) config('services.jde.environment', env('JDE_ENVIRONMENT', 'JPY920')),
            'role' => (string) config('services.jde.role', env('JDE_ROLE', '*ALL')),
            'doc_type' => 'RM',
            'doc_company' => (string) config('services.jde.doc_company', '11000'),
            'business_unit' => $businessUnit,
            'customer_number' => $customerNumber,
            'parent_number' => $customerNumber,
            'payor_number' => $customerNumber,
            'invoice_date' => $invoiceDate,
            'due_date' => $dueDate,
            'gl_date' => $invoiceDate,
            'discount_due_date' => $invoiceDate,
            'remark_sku' => trim($remarkSku),
            'gross_amount' => $voucherNominal > 0 ? -abs((int) round($voucherNominal)) : 0,
            'open_amount' => $voucherNominal > 0 ? -abs((int) round($voucherNominal)) : 0,
            'taxable_amount' => $voucherDpp > 0 ? -abs((int) round($voucherDpp)) : 0,
            'tax_amount' => $voucherPpn > 0 ? -abs((int) round($voucherPpn)) : 0,
            'currency' => 'IDR',
            'reference' => 'VOUCHER IMG',
            'channel_code' => (string) config('services.jde.channel_code', '13'),
            'channel_desc' => (string) config('services.jde.channel_desc', 'ONLINE'),
            'so_doc_number' => (string) ($soNumber ?? ''),
            'so_doc_type' => 'ZO',
            'shipment_number' => (string) ($order->jde_invoice_number ?? ''),
            'order_number_img' => ltrim((string) $order->order_number, '#'),
            'voucher_code' => $order->voucher?->code ?? ($order->meta['voucher_code'] ?? ''),
            'has_voucher' => $voucherNominal > 0,
            'only_if_no_invoice' => empty($order->jde_invoice_number),
            'require_rx_before_rm' => true,
        ];
    }

    /**
     * Eksekusi Push Invoice RX & Credit Memo RM ke JDE Orchestrator.
     * Guard: memastikan pengecekan hanya memproses data yang belum memiliki Invoice RX / RM di JDE.
     */
    public function pushRm(Order $order, string $actor = 'manual_action'): array
    {
        $order->refresh();

        // 1. Guard: Order wajib sudah sukses Push JDE awal (memiliki SO ZO)
        if ((int) $order->jde_push_status !== Order::JDE_STATUS_SUCCESS) {
            return [
                'success' => false,
                'message' => 'Pesanan #' . $order->order_number . ' belum berhasil di-push ke JDE (SO ZO belum terbentuk). Silakan Push JDE terlebih dahulu.',
            ];
        }

        // 2. Guard idempotency: jika Push RM sudah sukses atau Invoice RX & RM sudah terisi, jangan kirim ulang
        $voucherNominal = (float) ($order->product_voucher_discount ?? ($order->voucher_nominal ?? 0));
        if ((int) $order->jde_rm_status === JdeCreditMemo::STATUS_SUCCESS || (!empty($order->jde_invoice_number) && ($voucherNominal <= 0 || !empty($order->jde_rm_number)))) {
            return [
                'success' => true,
                'already_sent' => true,
                'message' => 'Push RM JDE sudah tercatat berhasil untuk pesanan #' . $order->order_number . (!empty($order->jde_invoice_number) ? ' (RX: ' . $order->jde_invoice_number . ')' : '') . (!empty($order->jde_rm_number) ? ' (RM: ' . $order->jde_rm_number . ')' : '') . '.',
                'jde_invoice_number' => $order->jde_invoice_number,
                'jde_rm_number' => $order->jde_rm_number,
                'jde_rm_status' => (int) $order->jde_rm_status,
            ];
        }

        // 3. Atomic DB claim: hanya 1 proses yang boleh memproses Push RM order ini
        $claimed = Order::query()
            ->where('id', $order->id)
            ->where('jde_push_status', Order::JDE_STATUS_SUCCESS)
            ->whereNotIn('jde_rm_status', [JdeCreditMemo::STATUS_PROCESSING, JdeCreditMemo::STATUS_SUCCESS])
            ->update(['jde_rm_status' => JdeCreditMemo::STATUS_PROCESSING]);

        if ($claimed === 0) {
            $order->refresh();
            return [
                'success' => (int) $order->jde_rm_status === JdeCreditMemo::STATUS_SUCCESS,
                'already_sent' => true,
                'message' => 'Push RM JDE untuk #' . $order->order_number . ' sedang diproses atau sudah selesai.',
                'jde_invoice_number' => $order->jde_invoice_number,
                'jde_rm_number' => $order->jde_rm_number,
                'jde_rm_status' => (int) $order->jde_rm_status,
            ];
        }

        $payload = $this->buildRmPayload($order);
        if (empty($payload['so_doc_number'])) {
            Order::where('id', $order->id)->update(['jde_rm_status' => JdeCreditMemo::STATUS_FAILED]);
            return [
                'success' => false,
                'message' => 'Nomor Sales Order JDE (ZO) tidak ditemukan pada pesanan #' . $order->order_number . '. Pastikan Push JDE awal mengembalikan F4201_DOCO.',
            ];
        }

        $order->jde_rm_status = JdeCreditMemo::STATUS_PROCESSING;

        $logPayload = $payload;
        if (!empty($logPayload['password'])) {
            $logPayload['password'] = '********';
        }

        $host = config('services.jde.host', env('JDE_HOST'));
        $endpoint = !empty($host)
            ? rtrim($host, '/') . '/' . ltrim((string) config('services.jde.endpoint_push_rm', '/jderest/v3/orchestrator/ORCH_POS_PUSH_RM_V1'), '/')
            : null;
        $timeout = (int) config('services.jde.timeout', 120);

        if (empty($endpoint) && !config('services.jde.mock', false)) {
            $order->jde_rm_status = JdeCreditMemo::STATUS_FAILED;
            $order->saveQuietly();
            return [
                'success' => false,
                'message' => 'Konfigurasi JDE_HOST belum diset pada environment (.env).',
            ];
        }

        $this->logJde('info', 'Push RM/RX Initiated', [
            'order_number' => $order->order_number,
            'order_id' => $order->id,
            'actor' => $actor,
            'endpoint' => $endpoint,
            'payload' => $logPayload,
        ]);

        try {
            $isOk = false;
            $responseData = null;

            if (config('services.jde.mock', false)) {
                if (empty($order->jde_invoice_number)) {
                    $errMsg = "Belum ada Surat Jalan (SJ) / PPB / Invoice (RX) di JDE untuk SO #{$payload['so_doc_number']}. RM tidak dapat dibuat sebelum SJ & PPB terbit.";
                    $order->jde_rm_status = JdeCreditMemo::STATUS_FAILED;
                    $meta = $order->meta ?? [];
                    $meta['jde_rm_error'] = $errMsg;
                    $order->meta = $meta;
                    $order->save();

                    return [
                        'success' => false,
                        'message' => 'Gagal Push RM JDE: ' . $errMsg,
                        'error' => $errMsg,
                    ];
                }

                $isOk = true;
                $mockSeed = substr(preg_replace('/\D/', '', (string) $payload['so_doc_number']) ?: date('His'), -6);
                $responseData = [
                    'mock' => true,
                    'jde__status' => 'SUCCESS',
                    'rx_doc_number' => $order->jde_invoice_number,
                    'rm_doc_number' => $voucherNominal > 0 ? ('264' . str_pad($mockSeed, 5, '0', STR_PAD_LEFT)) : null,
                ];
            } else {
                $response = Http::withoutVerifying()
                    ->timeout($timeout)
                    ->withHeaders([
                        'Accept' => '*/*',
                        'Content-Type' => 'application/json',
                        'Cache-Control' => 'no-cache',
                    ])
                    ->withBody(json_encode($payload, JSON_UNESCAPED_SLASHES), 'application/json')
                    ->post($endpoint);

                $responseData = $response->json();
                $isOk = $response->successful();
                if ($isOk && is_array($responseData)) {
                    $topRmStatus = strtoupper((string) ($responseData['jde__status'] ?? $responseData['status'] ?? ''));
                    if (
                        !empty($responseData['hasErrors'])
                        || in_array($topRmStatus, ['ERROR', 'FAILED'], true)
                        || !empty($responseData['exception'])
                    ) {
                        $isOk = false;
                    }
                }
            }

            if ($isOk) {
                $rxNumber = $this->extractRmFieldFromResponse($responseData, ['rx_doc_number', 'existing_rx_doc', 'shipment_number', 'no_rx', 'F03B11_DOC'])
                    ?: (string) ($order->jde_invoice_number ?? '');
                $rmNumber = $this->extractRmFieldFromResponse($responseData, ['rm_doc_number', 'credit_memo_doc', 'document_number', 'no_rm'])
                    ?: (string) ($order->jde_rm_number ?? '');

                if (empty($rxNumber)) {
                    $errMsg = "Invoice (RX) / Shipment Number belum terbentuk di JDE untuk SO #{$payload['so_doc_number']}. Pastikan proses SJ & PPB sudah selesai sebelum membuat RM.";
                    $order->jde_rm_status = JdeCreditMemo::STATUS_FAILED;
                    $meta = $order->meta ?? [];
                    $meta['jde_rm_error'] = $errMsg;
                    $order->meta = $meta;
                    $order->save();

                    return [
                        'success' => false,
                        'message' => 'Gagal Push RM JDE: ' . $errMsg,
                        'error' => $errMsg,
                    ];
                }

                DB::transaction(function () use ($order, $payload, $logPayload, $responseData, $rxNumber, $rmNumber, $voucherNominal) {
                    $order->jde_invoice_number = $rxNumber ?: $order->jde_invoice_number;
                    $order->jde_rm_number = $rmNumber ?: $order->jde_rm_number;
                    $order->jde_rm_status = JdeCreditMemo::STATUS_SUCCESS;
                    $order->jde_rm_pushed_at = now();
                    $meta = $order->meta ?? [];
                    $meta['jde_rm_response'] = $responseData;
                    unset($meta['jde_rm_error']);
                    $order->meta = $meta;
                    $order->save();

                    JdeCreditMemo::updateOrCreate(
                        ['order_id' => $order->id],
                        [
                            'order_number' => $payload['order_number_img'],
                            'voucher_id' => $order->voucher_id,
                            'voucher_code' => $payload['voucher_code'] ?: null,
                            'doc_type' => 'RM',
                            'doc_company' => $payload['doc_company'],
                            'business_unit' => $payload['business_unit'],
                            'customer_number' => $payload['customer_number'],
                            'jde_so_number' => $payload['so_doc_number'],
                            'jde_invoice_number' => $rxNumber ?: null,
                            'jde_rm_number' => $rmNumber ?: null,
                            'remark_sku' => $payload['remark_sku'] ?: null,
                            'gross_amount' => abs($voucherNominal),
                            'taxable_amount' => abs((float) $payload['taxable_amount']),
                            'tax_amount' => abs((float) $payload['tax_amount']),
                            'reference' => $payload['reference'],
                            'channel_code' => $payload['channel_code'],
                            'channel_desc' => $payload['channel_desc'],
                            'invoice_date' => $payload['invoice_date'],
                            'due_date' => $payload['due_date'],
                            'status' => JdeCreditMemo::STATUS_SUCCESS,
                            'error_message' => null,
                            'pushed_at' => now(),
                            'meta' => [
                                'request' => $logPayload,
                                'response' => $responseData,
                            ],
                        ]
                    );
                });

                $this->logJde('info', 'Push RM/RX Success', [
                    'order_number' => $order->order_number,
                    'jde_so_number' => $payload['so_doc_number'],
                    'jde_invoice_number' => $rxNumber,
                    'jde_rm_number' => $rmNumber,
                ]);

                return [
                    'success' => true,
                    'message' => 'Push RM JDE berhasil untuk #' . $order->order_number . ($rxNumber ? " (RX: {$rxNumber}" . ($rmNumber ? ", RM: {$rmNumber})" : ')') : '.'),
                    'jde_invoice_number' => $rxNumber,
                    'jde_rm_number' => $rmNumber,
                    'jde_rm_status' => JdeCreditMemo::STATUS_SUCCESS,
                ];
            }

            $errMsg = $this->extractErrorMessage($responseData, isset($response) ? $response->body() : null, isset($response) ? $response->status() : 500);
            $this->recordRmFailure($order, $errMsg);

            return [
                'success' => false,
                'message' => 'Gagal Push RM JDE: ' . $errMsg,
                'error' => $errMsg,
            ];
        } catch (\Throwable $e) {
            $this->recordRmFailure($order, $e->getMessage());

            $this->logJde('error', 'Push RM/RX Exception', [
                'order_number' => $order->order_number,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Koneksi JDE bermasalah saat Push RM: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ];
        }
    }

    protected function recordRmFailure(Order $order, string $errMsg): void
    {
        $order->jde_rm_status = JdeCreditMemo::STATUS_FAILED;
        $meta = $order->meta ?? [];
        $meta['jde_rm_error'] = $errMsg;
        $meta['jde_rm_retry_count'] = (int) ($meta['jde_rm_retry_count'] ?? 0) + 1;
        $meta['jde_rm_last_attempt_at'] = now()->toDateTimeString();
        $order->meta = $meta;
        $order->save();
    }
}
