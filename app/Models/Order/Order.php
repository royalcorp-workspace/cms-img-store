<?php

namespace App\Models\Order;

use App\Traits\HasSchemaTable;

use App\Models\Customer\Customer;
use App\Models\Order\OrderItem;
use App\Models\Payment;
use App\Models\Promo\Voucher;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasSchemaTable;

    use HasUuids;

    protected $table = 'orders';

    public const STATUS_DRAFT = 0;
    public const STATUS_PENDING_APPROVAL = 1;
    public const STATUS_CONFIRMED = 2;
    public const STATUS_PROCESSING = 3;
    public const STATUS_SHIPPED = 4;
    public const STATUS_DELIVERED = 5;
    public const STATUS_CANCELLED = 6;
    public const STATUS_RETURNED = 7;

    public const PAYMENT_UNPAID = 0;
    public const PAYMENT_PAID = 1;
    public const PAYMENT_FAILED = 2;
    public const PAYMENT_REFUNDED = 3;
    public const PAYMENT_PARTIAL = 4;

    public const JDE_STATUS_PENDING = 0;
    public const JDE_STATUS_PROCESSING = 1;
    public const JDE_STATUS_SUCCESS = 2;
    public const JDE_STATUS_FAILED = 3;

    protected $fillable = [
        'order_number',
        'order_date',
        'customer_id',
        'store_id',
        'store_channel_id',
        'business_unit',
        'address_number',
        'status',
        'jde_push_status',
        'jde_push_date',
        'jde_so_number',
        'jde_invoice_number',
        'jde_rm_number',
        'jde_rm_status',
        'jde_rm_pushed_at',
        'payment_method',
        'payment_status',
        'subtotal',
        'dpp_amount',
        'ppn_rate',
        'ppn_amount',
        'tax',
        'discount',
        'total',
        'notes',
        'meta',
        'creator',
        'editor',
        'deleted',
        'voucher_id',
        'voucher_nominal',
        'shipping_cost',
        'shipping_cost_subsidy',
        'shipping_addresses_id',
        'transaction_fee',
        'courier_id',
    ];

    protected $appends = ['status_badge_class', 'payment_status_badge_class', 'resi', 'courier_name', 'jde_push_status_badge_class', 'jde_push_status_label', 'payment_method_name', 'payment_method_code'];

    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'jde_push_date' => 'date:Y-m-d',
            'jde_push_status' => 'integer',
            'jde_rm_status' => 'integer',
            'jde_rm_pushed_at' => 'datetime',
            'address_number' => 'integer',
            'status' => 'integer',
            'payment_status' => 'integer',
            'subtotal' => 'decimal:2',
            'dpp_amount' => 'decimal:2',
            'ppn_rate' => 'decimal:2',
            'ppn_amount' => 'decimal:2',
            'tax' => 'decimal:2',
            'discount' => 'decimal:2',
            'total' => 'decimal:2',
            'transaction_fee' => 'decimal:2',
            'meta' => 'array',
            'deleted' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public static function generateOrderNumber($date = null): string
    {
        $dateObj = $date ? \Illuminate\Support\Carbon::parse($date) : now();
        $year2Digit = $dateObj->format('y');
        $prefix = 'IMG' . $year2Digit;

        if (\Illuminate\Support\Facades\DB::getDriverName() === 'pgsql') {
            $maxSeq = static::withoutGlobalScopes()
                ->where('order_number', 'like', $prefix . '%')
                ->selectRaw("COALESCE(MAX(CAST(SUBSTRING(order_number FROM '^' || ? || '([0-9]+)$') AS BIGINT)), 0) as max_seq", [$prefix])
                ->value('max_seq');
        } else {
            $lastOrder = static::withoutGlobalScopes()
                ->where('order_number', 'like', $prefix . '%')
                ->orderByRaw('LENGTH(order_number) DESC, order_number DESC')
                ->value('order_number');
            $maxSeq = 0;
            if ($lastOrder && preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', $lastOrder, $m)) {
                $maxSeq = (int) $m[1];
            }
        }

        $nextSeq = ((int) $maxSeq) + 1;
        $orderNumber = $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);

        while (static::withoutGlobalScopes()->where('order_number', $orderNumber)->exists()) {
            $nextSeq++;
            $orderNumber = $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
        }

        return $orderNumber;
    }

    protected static function boot(): void
    {
        parent::boot();

        static::addGlobalScope('active', function ($query) {
            $query->where('deleted', false);
        });

        static::creating(function ($model) {
            if (!$model->order_number) {
                $model->order_number = static::generateOrderNumber($model->order_date ?? now());
            }
            if ($model->status === null || $model->status === self::STATUS_DRAFT || $model->status === 0) {
                $model->status = self::STATUS_PENDING_APPROVAL;
            }
            if ($model->payment_status === null) {
                $model->payment_status = self::PAYMENT_UNPAID;
            }
            if (empty($model->order_date)) {
                $model->order_date = now()->format('Y-m-d');
            }
            if ($model->jde_push_status === null) {
                $model->jde_push_status = self::JDE_STATUS_PENDING;
            }
            $username = \App\Traits\HasAuditUser::resolveCurrentUsername();
            if (empty($model->creator)) {
                $model->creator = $username;
            }
            if (empty($model->editor)) {
                $model->editor = $username;
            }
            if (empty($model->created_at)) {
                $model->created_at = now();
            }
            if (empty($model->updated_at)) {
                $model->updated_at = now();
            }
        });

        static::created(function ($model) {
            try {
                $statusLabel = \App\Models\Reff::getShow('StatusOrder', $model->status, (string) $model->status);

                \App\Models\Order\OrderLog::create([
                    'order_id' => $model->id,
                    'action' => 'created',
                    'status_from' => null,
                    'status_to' => (string) $model->status,
                    'notes' => 'Pesanan baru dibuat dengan status ' . $statusLabel,
                    'creator' => $model->creator ?: \App\Traits\HasAuditUser::resolveCurrentUsername(),
                    'editor' => $model->editor ?: \App\Traits\HasAuditUser::resolveCurrentUsername(),
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed logging order creation: ' . $e->getMessage());
            }

            try {
                if ($model->isEligibleForJdePush()) {
                    \App\Jobs\PushOrderToJdeJob::dispatch($model->id, 'order_created_auto')->afterCommit();
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed dispatching JDE push job on created: ' . $e->getMessage());
            }
        });

        static::updating(function ($model) {
            $username = \App\Traits\HasAuditUser::resolveCurrentUsername();
            $model->editor = $username;
            $model->updated_at = now();

            if ((int) $model->jde_push_status === self::JDE_STATUS_SUCCESS && empty($model->jde_push_date)) {
                $model->jde_push_date = now()->format('Y-m-d');
            }

            // Ketika status pesanan menjadi Processing (3) atau lebih, otomatis ubah payment_status menjadi Paid (1)
            if ((int) $model->status >= self::STATUS_PROCESSING && (int) $model->status !== self::STATUS_CANCELLED) {
                if ((int) $model->payment_status === self::PAYMENT_UNPAID) {
                    $model->payment_status = self::PAYMENT_PAID;
                }
            }
        });

        static::updated(function ($model) {
            try {
                $username = \App\Traits\HasAuditUser::resolveCurrentUsername();

                if ($model->wasChanged('status')) {
                    $fromStatusLabel = \App\Models\Reff::getShow('StatusOrder', $model->getOriginal('status'), (string) $model->getOriginal('status'));
                    $toStatusLabel = \App\Models\Reff::getShow('StatusOrder', $model->status, (string) $model->status);

                    \App\Models\Order\OrderLog::create([
                        'order_id' => $model->id,
                        'action' => 'status_changed',
                        'status_from' => (string) $model->getOriginal('status'),
                        'status_to' => (string) $model->status,
                        'notes' => 'Status pesanan diubah dari ' . $fromStatusLabel . ' ke ' . $toStatusLabel,
                        'creator' => $username,
                        'editor' => $username,
                    ]);
                }

                if ($model->wasChanged('payment_status')) {
                    $fromPayLabel = \App\Models\Reff::getShow('PaymentStatus', $model->getOriginal('payment_status'), (string) $model->getOriginal('payment_status'));
                    $toPayLabel = \App\Models\Reff::getShow('PaymentStatus', $model->payment_status, (string) $model->payment_status);

                    \App\Models\Order\OrderLog::create([
                        'order_id' => $model->id,
                        'action' => 'payment_status_changed',
                        'status_from' => (string) $model->getOriginal('payment_status'),
                        'status_to' => (string) $model->payment_status,
                        'notes' => 'Status pembayaran diubah dari ' . $fromPayLabel . ' ke ' . $toPayLabel,
                        'creator' => $username,
                        'editor' => $username,
                    ]);
                }

                if ($model->wasChanged('jde_push_status')) {
                    $statusLabel = \App\Models\Reff::getShow('JdePushStatus', $model->jde_push_status, (string) $model->jde_push_status);
                    $pushTimestamp = !empty($model->meta['jde_pushed_at'])
                        ? \Carbon\Carbon::parse($model->meta['jde_pushed_at'])
                        : ($model->updated_at ?? now());

                    if ((int) $model->jde_push_status === self::JDE_STATUS_SUCCESS) {
                        $note = 'Status push JDE diubah ke ' . $statusLabel . ' (Tanggal: ' . $pushTimestamp->format('d/m/Y') . ', Waktu: ' . $pushTimestamp->format('H:i:s') . ')';
                    } elseif ((int) $model->jde_push_status === self::JDE_STATUS_FAILED) {
                        $note = 'Status push JDE diubah ke ' . $statusLabel . ' (Waktu: ' . $pushTimestamp->format('d/m/Y H:i:s') . ')';
                        if (!empty($model->getJdeErrorMessage())) {
                            $note .= ' - ' . \Illuminate\Support\Str::limit((string) $model->getJdeErrorMessage(), 250);
                        }
                    } else {
                        $note = 'Status push JDE diubah ke ' . $statusLabel;
                    }

                    \App\Models\Order\OrderLog::create([
                        'order_id' => $model->id,
                        'action' => 'jde_push_status_changed',
                        'status_from' => (string) $model->getOriginal('jde_push_status'),
                        'status_to' => (string) $model->jde_push_status,
                        'notes' => $note,
                        'creator' => $username,
                        'editor' => $username,
                    ]);
                }

                if ($model->wasChanged('courier_id') && !empty($model->courier_id)) {
                    $courierName = \App\Models\Shipping\Courier::find($model->courier_id)?->name ?? 'Kurir lain';
                    \App\Models\Order\OrderLog::create([
                        'order_id' => $model->id,
                        'action' => 'courier_changed',
                        'status_from' => (string) $model->getOriginal('courier_id'),
                        'status_to' => (string) $model->courier_id,
                        'notes' => 'Kurir pengiriman dipilih: ' . $courierName,
                        'creator' => $username,
                        'editor' => $username,
                    ]);
                }

                if ($model->wasChanged('meta')) {
                    $originalMeta = $model->getOriginal('meta') ?? [];
                    $newMeta = $model->meta ?? [];
                    $oldResi = $originalMeta['resi'] ?? ($originalMeta['tracking_number'] ?? null);
                    $newResi = $newMeta['resi'] ?? ($newMeta['tracking_number'] ?? null);
                    if ($newResi && $newResi !== $oldResi) {
                        \App\Models\Order\OrderLog::create([
                            'order_id' => $model->id,
                            'action' => 'resi_updated',
                            'status_from' => (string) ($oldResi ?: '-'),
                            'status_to' => (string) $newResi,
                            'notes' => 'Nomor resi pengiriman diinput: ' . $newResi,
                            'creator' => $username,
                            'editor' => $username,
                        ]);
                    }
                }

                // Otomatis buat Job Queue saat order memenuhi syarat push ke JDE (status 3 / Processing setelah bayar)
                $statusBecameProcessing = $model->wasChanged('status') && (int) $model->status >= self::STATUS_PROCESSING && (int) $model->getOriginal('status') < self::STATUS_PROCESSING;
                $paymentBecamePaid = $model->wasChanged('payment_status') && ((int) $model->payment_status === self::PAYMENT_PAID || (int) $model->payment_status === 2);

                if (($statusBecameProcessing || $paymentBecamePaid) && $model->isEligibleForJdePush()) {
                    \App\Jobs\PushOrderToJdeJob::dispatch($model->id, 'status_3_processing_trigger')->afterCommit();
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed logging order update / dispatching JDE job: ' . $e->getMessage());
            }
        });

        static::saved(function ($model) {
            try {
                // 1. Saat customer bayar / order masuk status Processing (3) atau lebih:
                $isPaidOrProcessing = ((int)$model->payment_status === self::PAYMENT_PAID || (int)$model->status >= self::STATUS_PROCESSING)
                    && (int)$model->status !== self::STATUS_CANCELLED
                    && (int)$model->status !== self::STATUS_DRAFT;

                if ($isPaidOrProcessing) {
                    $model->ensureCreditMemoRecorded();
                }

                // 2. Saat pesanan dikirimkan (Shipped / 4) atau diterima (Delivered / 5):
                $isShippedOrDelivered = in_array((int)$model->status, [self::STATUS_SHIPPED, self::STATUS_DELIVERED], true);
                if ($isShippedOrDelivered) {
                    $model->ensurePaymentRecorded();
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Failed ensuring CreditMemo / Payment for Order #{$model->order_number}: " . $e->getMessage());
            }
        });
    }

    public function logs(): HasMany
    {
        return $this->hasMany(OrderLog::class, 'order_id', 'id')->orderBy('created_at', 'desc');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Store\Store::class, 'store_id');
    }

    public function storeChannel(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Store\StoreChannel::class, 'store_channel_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id', 'id');
    }

    public function creditMemo(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\CreditMemo::class, 'order_id', 'id')->latest('created_at');
    }

    public function creditMemos(): HasMany
    {
        return $this->hasMany(\App\Models\CreditMemo::class, 'order_id', 'id');
    }

    public function jdeCreditMemo(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(JdeCreditMemo::class, 'order_id', 'id')->latest('created_at');
    }

    public function hasJdeInvoice(): bool
    {
        return !empty($this->jde_invoice_number);
    }

    public function hasJdeRm(): bool
    {
        return !empty($this->jde_rm_number) || (int) $this->jde_rm_status === JdeCreditMemo::STATUS_SUCCESS;
    }

    public function payment(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Payment::class, 'order_id', 'id')->latest('created_at');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'order_id', 'id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(\App\Models\PaymentMethod::class, 'payment_method', 'id')->withoutGlobalScope('active');
    }

    public function pickingList(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\Picking\PickingList::class, 'order_id');
    }

    public function packingSlip(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\Packing\PackingSlip::class, 'order_id');
    }

    public function packingOut(): \Illuminate\Database\Eloquent\Relations\HasOneThrough
    {
        return $this->hasOneThrough(
            \App\Models\Packing\PackingOut::class,
            \App\Models\Packing\PackingSlip::class,
            'order_id',
            'packing_slip_id',
            'id',
            'id'
        );
    }

    public function delivery(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\Packing\Delivery::class, 'order_id');
    }

    public function handover(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\Packing\Handover::class, 'order_id');
    }

    public function invoice(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\Invoice::class, 'order_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Shipping\Courier::class, 'courier_id');
    }

    public function getCourierIdAttribute($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        if (\Ramsey\Uuid\Uuid::isValid($value)) {
            return (string)$value;
        }

        static $courierCodeMap = null;
        if ($courierCodeMap === null) {
            $courierCodeMap = \App\Models\Shipping\Courier::withoutGlobalScopes()
                ->pluck('id', 'code')
                ->mapWithKeys(fn($id, $code) => [strtolower((string)$code) => (string)$id])
                ->toArray();
        }

        $code = strtolower(trim((string)$value));
        return $courierCodeMap[$code] ?? null;
    }

    public function setCourierIdAttribute($value): void
    {
        if (!empty($value) && !\Ramsey\Uuid\Uuid::isValid($value)) {
            static $courierCodeMap = null;
            if ($courierCodeMap === null) {
                $courierCodeMap = \App\Models\Shipping\Courier::withoutGlobalScopes()
                    ->pluck('id', 'code')
                    ->mapWithKeys(fn($id, $code) => [strtolower((string)$code) => (string)$id])
                    ->toArray();
            }

            $code = strtolower(trim((string)$value));
            $value = $courierCodeMap[$code] ?? null;
        }

        $this->attributes['courier_id'] = $value;
    }

    public function getSourcePlatformAttribute(): string
    {
        $platform = strtolower(trim((string) ($this->meta['platform'] ?? '')));
        if (in_array($platform, ['mobile_app', 'mobile', 'app', 'android', 'ios'])) {
            return 'mobile';
        }
        if (in_array($platform, ['website', 'web', 'store_web', 'frontend'])) {
            return 'web';
        }
        if (in_array($platform, ['pos', 'store', 'outlet', 'retail_pos'])) {
            return 'pos';
        }

        // Fallbacks based on order_number or creator patterns
        $orderNum = (string) ($this->order_number ?? '');
        if (str_starts_with($orderNum, 'MOB-') || str_starts_with($orderNum, 'ORD-260831')) {
            return 'mobile';
        }
        if (str_starts_with($orderNum, 'ORD-POS-') || str_starts_with((string)$this->creator, 'Store - ')) {
            return 'pos';
        }
        if (str_starts_with($orderNum, 'WEB-') || str_starts_with($orderNum, 'ORD.')) {
            return 'web';
        }

        return 'web';
    }

    public function getSourcePlatformLabelAttribute(): string
    {
        return match($this->source_platform) {
            'mobile' => 'Mobile',
            'pos' => 'POS',
            default => 'Web',
        };
    }

    public function getSourcePlatformBadgeClassAttribute(): string
    {
        return match($this->source_platform) {
            'mobile' => 'bg-emerald-50 text-emerald-700 border border-emerald-200',
            'pos' => 'bg-purple-50 text-purple-700 border border-purple-200',
            default => 'bg-blue-50 text-blue-700 border border-blue-200',
        };
    }

    public function getSourcePlatformIconAttribute(): string
    {
        return match($this->source_platform) {
            'mobile' => 'smartphone',
            'pos' => 'storefront',
            default => 'language',
        };
    }

    public function getResiAttribute(): ?string
    {
        if (!empty($this->meta['tracking_number'])) {
            return $this->meta['tracking_number'];
        }
        if (!empty($this->meta['resi'])) {
            return $this->meta['resi'];
        }
        if ($this->relationLoaded('delivery') && $this->delivery && !empty($this->delivery->tracking_number)) {
            return $this->delivery->tracking_number;
        }
        if ($this->relationLoaded('handover') && $this->handover && !empty($this->handover->tracking_number)) {
            return $this->handover->tracking_number;
        }
        if ($this->delivery && !empty($this->delivery->tracking_number)) {
            return $this->delivery->tracking_number;
        }
        if ($this->handover && !empty($this->handover->tracking_number)) {
            return $this->handover->tracking_number;
        }
        return null;
    }

    public function getCourierNameAttribute(): ?string
    {
        if ($this->relationLoaded('courier') && $this->courier) {
            return $this->courier->name;
        }
        if ($this->relationLoaded('delivery') && $this->delivery && $this->delivery->courier) {
            return $this->delivery->courier->name;
        }
        if ($this->relationLoaded('handover') && $this->handover && $this->handover->courier) {
            return $this->handover->courier->name;
        }
        if ($this->courier) {
            return $this->courier->name;
        }
        if (!empty($this->meta['courier_name'])) {
            return $this->meta['courier_name'];
        }
        return null;
    }

    public function getResiModalDataAttribute(): array
    {
        $recipientName = $this->meta['shipping_address']['recipient_name'] ?? null;
        $recipientPhone = $this->meta['shipping_address']['phone'] ?? null;
        $shippingAddressText = '';

        if (!empty($this->meta['shipping_address'])) {
            $addrParts = array_filter([
                $this->meta['shipping_address']['address'] ?? '',
                $this->meta['shipping_address']['sub_district'] ?? '',
                $this->meta['shipping_address']['city'] ?? '',
                $this->meta['shipping_address']['province'] ?? '',
                $this->meta['shipping_address']['postal_code'] ?? '',
            ]);
            $shippingAddressText = implode(', ', $addrParts);
        }

        if (!$shippingAddressText && $this->relationLoaded('customer') && $this->customer && method_exists($this->customer, 'addresses') && $this->customer->relationLoaded('addresses') && $this->customer->addresses->isNotEmpty()) {
            $firstAddr = $this->customer->addresses->first();
            $recipientName = $recipientName ?: ($firstAddr->recipient_name ?? $this->customer->name);
            $recipientPhone = $recipientPhone ?: ($firstAddr->phone ?? $this->customer->phone);
            $shippingAddressText = $firstAddr->address ?? '';
        }

        $recipientName = $recipientName ?: ($this->customer?->name ?? 'Guest');
        $recipientPhone = $recipientPhone ?: ($this->customer?->phone ?? '');

        $shippedAtText = '';
        if ($this->relationLoaded('delivery') && $this->delivery && $this->delivery->shipped_at) {
            $shippedAtText = is_numeric($this->delivery->shipped_at) ? date('d M Y H:i', $this->delivery->shipped_at) : \Carbon\Carbon::parse($this->delivery->shipped_at)->format('d M Y H:i');
        } elseif ($this->relationLoaded('handover') && $this->handover && $this->handover->handover_at) {
            $shippedAtText = $this->handover->handover_at->format('d M Y H:i');
        } elseif (!empty($this->meta['resi_updated_at'])) {
            $shippedAtText = \Carbon\Carbon::parse($this->meta['resi_updated_at'])->format('d M Y H:i');
        }

        $isKurirToko = $this->isKurirToko();
        $courierType = $isKurirToko ? 'toko' : ($this->courier?->courier_type ?? ($this->meta['courier_type'] ?? 'expedisi'));

        $serviceCode = strtolower(trim((string)(
            $this->meta['courier_service_type'] 
            ?? $this->meta['shipping_service_code'] 
            ?? $this->meta['biteship_shipment']['courier']['type']
            ?? $this->meta['biteship_payload']['courier_type'] 
            ?? $this->meta['shipping_address']['courier_service_code'] 
            ?? 'reg'
        )));

        $serviceName = $this->meta['shipping_service_name'] 
            ?? $this->meta['service_name'] 
            ?? $this->meta['shipping_address']['courier_service_name'] 
            ?? null;

        if (!$serviceName) {
            $serviceName = match($serviceCode) {
                'reg', 'standard' => 'Reguler / Standard',
                'ez' => 'EZ (J&T Regular)',
                'siuntung' => 'SiUntung (SiCepat)',
                'yes' => 'YES / Next Day',
                'cargo', 'trucking' => 'Kargo / Trucking',
                'instant' => 'Instant',
                'same_day', 'sameday' => 'Same Day',
                default => strtoupper($serviceCode),
            };
        }

        return [
            'id' => $this->id,
            'order_number' => $this->order_number ?? substr($this->id, 0, 8),
            'resi' => $this->resi,
            'courier_id' => $this->courier_id ?? ($this->relationLoaded('delivery') ? $this->delivery?->courier_id : null) ?? ($this->relationLoaded('handover') ? $this->handover?->courier_id : null),
            'courier_name' => $this->courier_name ?? 'Kurir Belum Ditentukan',
            'is_kurir_toko' => $isKurirToko,
            'courier_type' => $courierType,
            'shipping_service_code' => $serviceCode,
            'shipping_service_name' => $serviceName,
            'courier_service_type' => $serviceCode,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'status_badge_class' => $this->statusBadgeClass,
            'customer_name' => $recipientName,
            'customer_phone' => $recipientPhone,
            'shipping_address' => $shippingAddressText ?: 'Alamat tidak tersedia',
            'postal_code' => $this->meta['shipping_address']['postal_code'] ?? '',
            'courier_code' => $this->courier?->code ?? strtolower(explode(' ', (string)($this->courier_name ?? ''))[0] ?? 'jne'),
            'biteship_order_id' => $this->meta['biteship_order_id'] ?? null,
            'biteship_tracking_url' => $this->meta['biteship_tracking_url'] ?? null,
            'fulfillment_type' => $this->meta['fulfillment_type'] ?? null,
            'has_biteship_resi' => !empty($this->meta['biteship_order_id']) || (!empty($this->resi) && ($this->meta['fulfillment_type'] ?? '') === 'biteship'),
            'shipped_at' => $shippedAtText,
            'driver_name' => ($this->relationLoaded('delivery') ? $this->delivery?->driver_name : null) ?? ($this->relationLoaded('handover') ? $this->handover?->driver_name : null),
            'driver_phone' => ($this->relationLoaded('delivery') ? $this->delivery?->driver_phone : null) ?? ($this->relationLoaded('handover') ? $this->handover?->driver_phone : null),
            'delivery_status' => $this->delivery_status,
            'delivery_status_label' => $this->delivery_status_label,
            'delivery_status_badge_class' => $this->delivery_status_badge_class,
            'delivery_last_note' => $this->latest_delivery_log?->note ?? ($this->meta['biteship_last_note'] ?? null),
            'delivery_last_location' => $this->latest_delivery_log?->location ?? ($this->meta['biteship_last_location'] ?? null),
            'delivery_updated_at' => $this->latest_delivery_log?->created_at?->format('d M Y H:i') ?? null,
            'estimated_delivery_at' => $this->delivery?->estimated_delivery_at?->format('Y-m-d\TH:i') ?? null,
            'estimated_delivery_at_label' => $this->delivery?->estimated_delivery_at?->format('d M Y H:i') ?? null,
            'estimated_delivery_duration' => $this->delivery?->estimated_delivery_duration ?? ($this->meta['shipping_duration'] ?? null),
            'eta_source' => $this->delivery?->eta_source ?? null,
            'eta_source_label' => $this->delivery?->eta_source_label ?? null,
            'eta_label' => $this->delivery?->eta_label ?? ($this->meta['biteship_eta']['formatted_label'] ?? ($this->meta['shipping_eta_label'] ?? ($this->meta['shipping_duration'] ?? null))),
            'eta_notes' => $this->delivery?->eta_notes ?? null,
            'jde_push_status' => (int) $this->jde_push_status,
            'jde_push_status_label' => $this->jdePushStatusLabel(),
            'jde_push_status_badge_class' => $this->jde_push_status_badge_class,
            'jde_push_date' => $this->jde_push_date?->format('d/m/Y') ?? null,
        ];
    }

    public function isKurirToko(): bool
    {
        $courier = $this->relationLoaded('courier') ? $this->courier : $this->courier()->withoutGlobalScopes()->first();
        if ($courier) {
            if ($courier->courier_type === 'toko' || $courier->code === 'kurir_toko') {
                return true;
            }
        }

        $courierCode = strtolower(trim((string)($courier?->code ?? $this->meta['courier_code'] ?? '')));
        $courierName = strtolower(trim((string)($this->courier_name ?? $this->meta['courier_name'] ?? '')));

        return ($courierCode === 'kurir_toko') 
            || str_contains($courierName, 'kurir toko') 
            || str_contains($courierName, 'toko')
            || (($this->meta['courier_type'] ?? '') === 'toko');
    }

    public function isOnlineRetail(): bool
    {
        // 1. Jika tidak terikat ke store fisik manapun, berarti order dari official web store
        if (empty($this->store_id)) {
            return true;
        }

        // 2. Cek apakah tokonya adalah Official Store Online Retail
        $store = $this->relationLoaded('store') ? $this->store : $this->store;
        if ($store && in_array($store->code, ['ONLINE_RETAIL', 'WEB_IMG'], true)) {
            return true;
        }

        // 3. Cek apakah kanalnya adalah Web IMG
        $channel = $this->relationLoaded('storeChannel') ? $this->storeChannel : $this->storeChannel;
        if ($channel && in_array($channel->code, ['WEB_IMG', 'ONLINE_RETAIL'], true)) {
            return true;
        }

        // Selain di atas adalah pesanan Toko / Dealer B2B fisik
        return false;
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'voucher_id', 'id');
    }

    public function getProductVoucherDiscountAttribute(): float
    {
        $meta = is_array($this->meta) ? $this->meta : (json_decode($this->meta ?? '[]', true) ?: []);
        if (isset($meta['product_voucher_discount']) && (float)$meta['product_voucher_discount'] > 0) {
            return (float) $meta['product_voucher_discount'];
        }

        $voucherNominal = (float) ($this->voucher_nominal ?? 0);
        $shippingSubsidy = (float) ($this->shipping_cost_subsidy ?? 0);

        if ($this->voucher && (int) $this->voucher->type === 3) {
            return 0.0;
        }

        return max(0.0, $voucherNominal - $shippingSubsidy);
    }

    public function getShippingVoucherDiscountAttribute(): float
    {
        $meta = is_array($this->meta) ? $this->meta : (json_decode($this->meta ?? '[]', true) ?: []);
        if (isset($meta['shipping_voucher_discount']) && (float)$meta['shipping_voucher_discount'] > 0) {
            return (float) $meta['shipping_voucher_discount'];
        }
        return (float) ($this->shipping_cost_subsidy ?? 0);
    }

    public function getCatalogPromoDiscountAttribute(): float
    {
        $meta = is_array($this->meta) ? $this->meta : (json_decode($this->meta ?? '[]', true) ?: []);
        if (isset($meta['total_static_discount']) && (float)$meta['total_static_discount'] > 0) {
            return (float) $meta['total_static_discount'];
        }
        if (isset($meta['promo_discount']) && (float)$meta['promo_discount'] > 0) {
            return (float) $meta['promo_discount'];
        }

        $itemDisc = 0.0;
        if ($this->items) {
            foreach ($this->items as $item) {
                $itemDisc += (float) ($item->discount_nominal ?? 0) * (int) max(1, $item->quantity);
            }
        }
        if ($itemDisc > 0) {
            return $itemDisc;
        }

        return max(0.0, (float)($this->discount ?? 0) - $this->product_voucher_discount);
    }

    public function getAppliedVouchersListAttribute(): array
    {
        $meta = is_array($this->meta) ? $this->meta : (json_decode($this->meta ?? '[]', true) ?: []);
        if (!empty($meta['applied_vouchers']) && is_array($meta['applied_vouchers'])) {
            return $meta['applied_vouchers'];
        }

        $list = [];
        if ($this->voucher) {
            $isShipping = (int) $this->voucher->type === 3;
            $disc = $isShipping ? $this->shipping_voucher_discount : $this->product_voucher_discount;
            if ($disc <= 0) {
                $disc = (float) ($this->voucher_nominal ?? 0);
            }
            $list[] = [
                'id' => $this->voucher->id,
                'code' => $this->voucher->code,
                'title' => $this->voucher->title,
                'discount' => $disc,
                'is_shipping' => $isShipping,
                'discount_formatted' => 'Rp ' . number_format($disc, 0, ',', '.'),
            ];
        }

        return $list;
    }

    public function getEffectiveVoucherNominalAttribute(): float
    {
        $nominal = (float) ($this->voucher_nominal ?? 0);
        if ($nominal > 0) {
            return $nominal;
        }

        if ($this->voucher) {
            $subtotal = (float) ($this->subtotal ?? 0);
            if ((int) $this->voucher->type === 1) {
                return (float) ($subtotal * ((float) $this->voucher->value / 100));
            }
            return (float) $this->voucher->value;
        }

        return 0.0;
    }

    public function getPureDiscountAttribute(): float
    {
        $voucherNominal = $this->effective_voucher_nominal;

        $totalItemDiscount = 0;
        if ($this->items) {
            foreach ($this->items as $item) {
                $itemPrice = (float) ($item->unit_price ?? $item->total);
                if ($item->discount_nominal > 0) {
                    $totalItemDiscount += (float) $item->discount_nominal * (int) $item->quantity;
                } elseif ($item->discount_percent > 0) {
                    $totalItemDiscount += ($itemPrice * (float) $item->discount_percent / 100) * (int) $item->quantity;
                }
            }
        }

        $orderDiscountRemainder = max(0, (float) ($this->discount ?? 0) - $voucherNominal);
        return (float) max($totalItemDiscount, $orderDiscountRemainder);
    }

    public static function statusLabels(): array
    {
        $dbLabels = \App\Models\Reff::getOptions('StatusOrder');
        if (!empty($dbLabels)) {
            return $dbLabels;
        }

        return [
            self::STATUS_PENDING_APPROVAL => 'Ordered',
            self::STATUS_CONFIRMED => 'Confirmed',
            self::STATUS_PROCESSING => 'Processing',
            self::STATUS_SHIPPED => 'Shipped',
            self::STATUS_DELIVERED => 'Delivered',
            self::STATUS_CANCELLED => 'Cancelled',
            self::STATUS_RETURNED => 'Returned',
        ];
    }

    public function statusLabel(): string
    {
        return \App\Models\Reff::getShow('StatusOrder', $this->status, self::statusLabels()[$this->status] ?? 'Unknown');
    }

    public function statusLabelIndo(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING_APPROVAL => 'Menunggu Pembayaran',
            self::STATUS_CONFIRMED => 'Dikonfirmasi',
            self::STATUS_PROCESSING => 'Diproses',
            self::STATUS_SHIPPED => 'Dikirim',
            self::STATUS_DELIVERED => 'Terkirim',
            self::STATUS_CANCELLED => 'Dibatalkan',
            self::STATUS_RETURNED => 'Dikembalikan',
            default => 'Unknown',
        };
    }

    public function getStatusBadgeClassAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_DRAFT => 'bg-gray-100 text-gray-600',
            self::STATUS_PENDING_APPROVAL => 'bg-yellow-100 text-yellow-700',
            self::STATUS_CONFIRMED => 'bg-blue-100 text-blue-700',
            self::STATUS_PROCESSING => 'bg-indigo-100 text-indigo-700',
            self::STATUS_SHIPPED => 'bg-purple-100 text-purple-700',
            self::STATUS_DELIVERED => 'bg-green-100 text-green-700',
            self::STATUS_CANCELLED => 'bg-red-100 text-red-700',
            self::STATUS_RETURNED => 'bg-orange-100 text-orange-700',
            default => 'bg-gray-100 text-gray-600',
        };
    }

    public function isPaymentPaid(): bool
    {
        // Jika status masih Draft atau Ordered (Pending Approval), dan payment_status belum Paid
        if (in_array((int) $this->status, [self::STATUS_DRAFT, self::STATUS_PENDING_APPROVAL], true) && (int) $this->payment_status !== self::PAYMENT_PAID) {
            return false;
        }

        // Jika payment_status bukan Paid (misal Unpaid, Failed, Refunded) dan status belum mencapai Processing
        if ((int) $this->payment_status !== self::PAYMENT_PAID && (int) $this->status < self::STATUS_PROCESSING) {
            return false;
        }

        // Jika dibatalkan dan payment bukan Paid
        if ((int) $this->status === self::STATUS_CANCELLED && (int) $this->payment_status !== self::PAYMENT_PAID) {
            return false;
        }

        return (int) $this->payment_status === self::PAYMENT_PAID
            || (int) $this->status >= self::STATUS_PROCESSING;
    }

    public static function paymentStatusLabels(): array
    {
        $dbLabels = \App\Models\Reff::getOptions('PaymentStatus');
        if (!empty($dbLabels)) {
            return $dbLabels;
        }

        return [
            self::PAYMENT_UNPAID => 'Unpaid',
            self::PAYMENT_PAID => 'Paid',
            self::PAYMENT_FAILED => 'Failed',
            self::PAYMENT_REFUNDED => 'Refunded',
            self::PAYMENT_PARTIAL => 'Partial',
        ];
    }

    public function paymentStatusLabel(): string
    {
        if ((int) $this->status === self::STATUS_PENDING_APPROVAL && (int) $this->payment_status === self::PAYMENT_UNPAID) {
            return 'Unpaid';
        }

        if ($this->isPaymentPaid()) {
            return 'Paid';
        }

        return \App\Models\Reff::getShow('PaymentStatus', $this->payment_status, self::paymentStatusLabels()[$this->payment_status] ?? 'Unpaid');
    }

    public function getPaymentStatusBadgeClassAttribute(): string
    {
        if ((int) $this->status === self::STATUS_PENDING_APPROVAL && (int) $this->payment_status === self::PAYMENT_UNPAID) {
            return 'bg-gray-100 text-gray-600';
        }

        if ($this->isPaymentPaid()) {
            return 'bg-success/10 text-success';
        }

        return match ((int) $this->payment_status) {
            self::PAYMENT_PAID => 'bg-success/10 text-success',
            self::PAYMENT_FAILED => 'bg-danger/10 text-danger',
            self::PAYMENT_REFUNDED => 'bg-orange-100 text-orange-700',
            self::PAYMENT_PARTIAL => 'bg-warning/10 text-warning',
            default => 'bg-gray-100 text-gray-600',
        };
    }

    public function getPaymentMethodNameAttribute(): string
    {
        if (!empty($this->meta['payment_method_name'])) {
            return (string) $this->meta['payment_method_name'];
        }

        if ($this->relationLoaded('paymentMethod') && $this->paymentMethod) {
            return (string) $this->paymentMethod->name;
        }

        $raw = (string) ($this->payment_method ?? '');
        if (empty($raw)) {
            return 'N/A';
        }

        if (\Illuminate\Support\Str::isUuid($raw)) {
            $pm = \App\Models\PaymentMethod::withoutGlobalScope('active')->find($raw);
            if ($pm && !empty($pm->name)) {
                return (string) $pm->name;
            }
        }

        if (!empty($this->meta['payment_method_id']) && \Illuminate\Support\Str::isUuid((string)$this->meta['payment_method_id'])) {
            $pm = \App\Models\PaymentMethod::withoutGlobalScope('active')->find($this->meta['payment_method_id']);
            if ($pm && !empty($pm->name)) {
                return (string) $pm->name;
            }
        }

        $pmByCode = \App\Models\PaymentMethod::findByCodeOrBank($raw);
        if ($pmByCode && !empty($pmByCode->name)) {
            return (string) $pmByCode->name;
        }

        $code = strtolower($raw);
        if (in_array($code, ['transfer_manual', 'trf', 'manual'], true)) {
            return 'Transfer Bank Manual';
        }
        if ($code === '014' || str_contains($code, 'bca')) {
            return 'BCA Virtual Account';
        }
        if ($code === '008' || str_contains($code, 'mandiri')) {
            return 'Mandiri Virtual Account';
        }
        if ($code === '002' || str_contains($code, 'bri')) {
            return 'BRI Virtual Account';
        }
        if ($code === '009' || str_contains($code, 'bni')) {
            return 'BNI Virtual Account';
        }
        if ($code === '022' || str_contains($code, 'cimb')) {
            return 'CIMB Niaga Virtual Account';
        }
        if ($code === '011' || str_contains($code, 'danamon')) {
            return 'Danamon Virtual Account';
        }
        if ($code === '016' || str_contains($code, 'maybank') || str_contains($code, 'bii')) {
            return 'Maybank Virtual Account';
        }
        if ($code === '013' || str_contains($code, 'permata')) {
            return 'Permata Virtual Account';
        }
        if (str_contains($code, 'gopay')) {
            return 'GoPay';
        }
        if (str_contains($code, 'ovo')) {
            return 'OVO';
        }
        if (str_contains($code, 'qris')) {
            return 'QRIS';
        }
        if (str_contains($code, 'credit') || str_contains($code, 'card')) {
            return 'Kartu Kredit / Debit';
        }

        if (!\Illuminate\Support\Str::isUuid($raw)) {
            return ucwords(str_replace(['_', '-'], ' ', $raw));
        }

        return 'N/A';
    }

    public function getPaymentMethodCodeAttribute(): string
    {
        if (!empty($this->meta['payment_method_code'])) {
            return (string) $this->meta['payment_method_code'];
        }

        if ($this->relationLoaded('paymentMethod') && $this->paymentMethod) {
            return (string) $this->paymentMethod->code;
        }

        $raw = (string) ($this->payment_method ?? '');
        if (\Illuminate\Support\Str::isUuid($raw)) {
            $pm = \App\Models\PaymentMethod::withoutGlobalScope('active')->find($raw);
            if ($pm && !empty($pm->code)) {
                return (string) $pm->code;
            }
        }

        return $raw;
    }

    public function isManualTransfer(): bool
    {
        $code = strtolower($this->payment_method_code);
        $raw = strtolower((string)($this->payment_method ?? ''));
        return str_contains($code, 'transfer_manual')
            || str_contains($code, 'manual')
            || str_contains($raw, 'transfer_manual')
            || str_contains($raw, 'manual')
            || strtolower($this->payment_method_name) === 'transfer bank manual'
            || strtolower($this->payment_method_name) === 'bank transfers';
    }

    public static function jdePushStatusLabels(): array
    {
        return [
            self::JDE_STATUS_PENDING => 'Pending',
            self::JDE_STATUS_PROCESSING => 'Queued',
            self::JDE_STATUS_SUCCESS => 'Success',
            self::JDE_STATUS_FAILED => 'Failed',
        ];
    }

    public function jdePushStatusLabel(): string
    {
        return self::jdePushStatusLabels()[$this->jde_push_status] 
            ?? 'Pending';
    }

    public function getJdePushStatusLabelAttribute(): string
    {
        return $this->jdePushStatusLabel();
    }

    /**
     * Dapatkan pesan error JDE yang ramah bagi pengguna (bukan raw json/stacktrace).
     */
    public function getJdeErrorMessage(): ?string
    {
        $rawError = $this->meta['jde_push_error'] ?? null;
        if (!$rawError) {
            return null;
        }

        if (is_string($rawError) && (str_starts_with(trim($rawError), '{') || str_starts_with(trim($rawError), '['))) {
            try {
                return app(\App\Services\JdeService::class)->extractErrorMessage($rawError);
            } catch (\Throwable $e) {
                return 'Terjadi kendala pada integrasi JDE.';
            }
        }

        return (string) $rawError;
    }

    public function getJdePushStatusBadgeClassAttribute(): string
    {
        return match ((int)$this->jde_push_status) {
            self::JDE_STATUS_SUCCESS => 'bg-emerald-100 text-emerald-800 border-emerald-300',
            self::JDE_STATUS_PROCESSING => 'bg-blue-100 text-blue-800 border-blue-300',
            self::JDE_STATUS_FAILED => 'bg-rose-100 text-rose-800 border-rose-300',
            default => 'bg-slate-100 text-slate-700 border-slate-300',
        };
    }

    /**
     * Cek apakah status order sudah lunas dan sudah dimulai / diproses (Status >= 3 Processing).
     */
    public function isPaidOrStarted(): bool
    {
        // Toleransi perbedaan nilai payment_status antar modul (CMS: 1 = Paid, POS/Gateway: 2 = Paid)
        $isPaid = (int) $this->payment_status === self::PAYMENT_PAID || (int) $this->payment_status === 2;
        $isProcessingOrAbove = (int) $this->status >= self::STATUS_PROCESSING;

        return $isPaid && $isProcessingOrAbove && !in_array((int) $this->status, [self::STATUS_DRAFT, self::STATUS_CANCELLED, self::STATUS_RETURNED], true);
    }

    /**
     * Cek apakah order memenuhi kriteria pengiriman otomatis ke JDE.
     * Tidak membutuhkan nomor resi (flow dimajukan saat order sudah bayar / dimulai).
     */
    public function isEligibleForJdePush(): bool
    {
        // 1. Guard jika sudah sukses terkirim ke JDE
        if ((int) $this->jde_push_status === self::JDE_STATUS_SUCCESS) {
            return false;
        }

        // 2. Jangan kirim jika draft, dibatalkan, atau diretur
        if (in_array((int) $this->status, [self::STATUS_DRAFT, self::STATUS_CANCELLED, self::STATUS_RETURNED], true)) {
            return false;
        }

        // 3. Status harus sudah bayar (lunas) atau dimulai
        if (!$this->isPaidOrStarted()) {
            return false;
        }

        // 4. Harus memiliki item produk dan semua item wajib memiliki SKU JDE valid
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        if ($items->isEmpty()) {
            return false;
        }

        foreach ($items as $item) {
            $sku = method_exists($item, 'getJdeItemNumber') ? $item->getJdeItemNumber() : ($item->sku ?? null);
            if (empty(trim((string) $sku))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Catat pembayaran pelanggan ke tabel sales.credit_memos saat status pesanan Paid / Processing.
     */
    public function ensureCreditMemoRecorded(array $overrides = []): ?\App\Models\CreditMemo
    {
        $existing = \App\Models\CreditMemo::where('order_id', $this->id)->first();
        if ($existing) {
            return $existing;
        }

        $gateway = $overrides['gateway'] ?? null;
        if (!$gateway) {
            if ($this->relationLoaded('paymentMethod') && $this->paymentMethod) {
                $gateway = $this->paymentMethod->code ?? $this->paymentMethod->name;
            } elseif ($this->payment_method) {
                $pm = \App\Models\PaymentMethod::find($this->payment_method);
                $gateway = $pm?->code ?? ($pm?->name ?? 'manual');
            }
            $gateway = $gateway ?: ($this->meta['gateway'] ?? ($this->meta['payment_gateway'] ?? 'manual_transfer'));
        }

        $trxId = $overrides['transaction_id'] ?? ($this->meta['trx_id'] ?? ($this->meta['reference'] ?? ($this->meta['espay_reference'] ?? (string) \Illuminate\Support\Str::uuid())));
        $payload = $overrides['payload'] ?? ($this->meta ?? []);
        $amount = isset($overrides['amount']) ? (float) $overrides['amount'] : (float) ($this->total ?? 0);

        return \App\Models\CreditMemo::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'credit_memo_number' => \App\Models\CreditMemo::generateNumber(),
            'order_id' => $this->id,
            'gateway' => (string) $gateway,
            'transaction_id' => (string) $trxId,
            'amount' => $amount,
            'status' => 'paid',
            'payload' => $payload,
            'paid_at' => now(),
        ]);
    }

    /**
     * Pindahkan / catat pembayaran resmi ke sales.payments saat pesanan Dikirim (Shipped) atau Diterima (Delivered).
     */
    public function ensurePaymentRecorded(array $overrides = []): ?\App\Models\Payment
    {
        $existing = Payment::where('order_id', $this->id)->first();
        if ($existing) {
            return $existing;
        }

        $creditMemo = \App\Models\CreditMemo::where('order_id', $this->id)->first();
        if (!$creditMemo) {
            $creditMemo = $this->ensureCreditMemoRecorded($overrides);
        }

        return Payment::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'payment_number' => Payment::generateNumber(),
            'order_id' => $this->id,
            'gateway' => $overrides['gateway'] ?? ($creditMemo->gateway ?? 'manual'),
            'transaction_id' => $overrides['transaction_id'] ?? ($creditMemo->transaction_id ?? (string) \Illuminate\Support\Str::uuid()),
            'amount' => isset($overrides['amount']) ? (float) $overrides['amount'] : (float) ($creditMemo->amount ?? $this->total),
            'status' => 'settlement',
            'payload' => $overrides['payload'] ?? ($creditMemo->payload ?? ($this->meta ?? [])),
            'paid_at' => $creditMemo->paid_at ?: now(),
        ]);
    }

    public function deliveryLogs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Packing\DeliveryLog::class, 'order_id')->latest();
    }

    public static function statusStageWeight(?string $status): int
    {
        return match (strtolower(trim((string)$status))) {
            'order_created', 'created', 'order_placed' => -3,
            'payment_verified', 'paid', 'confirmed' => -2,
            'processing', 'diproses' => -1,
            'sedang_dikemas', 'packing' => 1,
            'dikemas', 'packed', 'siap_dikirim' => 2,
            'diserahkan_ke_kurir', 'handover', 'handed_over' => 3,
            'waybill_updated', 'waybill_issued' => 4,
            'price_updated' => 5,
            'allocated' => 6,
            'picking_up' => 7,
            'picked' => 8,
            'on_process', 'in_transit' => 9,
            'dropping_off', 'out_for_delivery' => 10,
            'delivered' => 11,
            'returned', 'return_in_transit' => 12,
            'cancelled', 'rejected' => 13,
            default => 0,
        };
    }

    public function getLatestDeliveryLogAttribute(): ?\App\Models\Packing\DeliveryLog
    {
        $logs = $this->relationLoaded('deliveryLogs')
            ? $this->deliveryLogs
            : \App\Models\Packing\DeliveryLog::where('order_id', $this->id)
                ->when(!empty($this->resi), fn($q) => $q->orWhere('waybill_id', $this->resi))
                ->orderBy('created_at', 'desc')
                ->get();

        if ($logs->isEmpty()) {
            return null;
        }

        return $logs->sort(function ($a, $b) {
            $timeCompare = ($b->created_at?->timestamp ?? 0) <=> ($a->created_at?->timestamp ?? 0);
            if ($timeCompare !== 0) {
                return $timeCompare;
            }
            return self::statusStageWeight($b->status) <=> self::statusStageWeight($a->status);
        })->first();
    }

    public static function deliveryStatusInfo(?string $rawStatus, ?string $event = null): array
    {
        $status = strtolower(trim((string) $rawStatus));

        return match ($status) {
            'order_created', 'created', 'order_placed' => [
                'label' => 'Pesanan Dibuat',
                'badge_class' => 'bg-slate-100 text-slate-800 border-slate-200',
                'icon' => 'shopping_bag',
            ],
            'payment_verified', 'paid', 'confirmed' => [
                'label' => 'Pembayaran Terverifikasi',
                'badge_class' => 'bg-emerald-100 text-emerald-800 border-emerald-200',
                'icon' => 'paid',
            ],
            'processing', 'diproses' => [
                'label' => 'Pesanan Diproses',
                'badge_class' => 'bg-blue-100 text-blue-800 border-blue-200',
                'icon' => 'inventory_2',
            ],
            'shipped', 'dikirim' => [
                'label' => 'Sedang Dikirim',
                'badge_class' => 'bg-indigo-100 text-indigo-800 border-indigo-200',
                'icon' => 'local_shipping',
            ],
            'delivered' => [
                'label' => 'Paket Diterima',
                'badge_class' => 'bg-emerald-100 text-emerald-800 border-emerald-200',
                'icon' => 'check_circle',
            ],
            'dropping_off', 'out_for_delivery' => [
                'label' => 'Sedang Diantar ke Tujuan',
                'badge_class' => 'bg-blue-100 text-blue-800 border-blue-200',
                'icon' => 'local_shipping',
            ],
            'diserahkan_ke_kurir', 'handover', 'handed_over' => [
                'label' => 'Diserahkan ke Kurir',
                'badge_class' => 'bg-indigo-100 text-indigo-800 border-indigo-200',
                'icon' => 'local_shipping',
            ],
            'dikemas', 'packed', 'siap_dikirim' => [
                'label' => 'Selesai Dikemas',
                'badge_class' => 'bg-teal-100 text-teal-800 border-teal-200',
                'icon' => 'inventory_2',
            ],
            'sedang_dikemas', 'packing' => [
                'label' => 'Sedang Dikemas',
                'badge_class' => 'bg-amber-100 text-amber-800 border-amber-200',
                'icon' => 'package',
            ],
            'picked' => [
                'label' => 'Paket Telah Dijemput Kurir',
                'badge_class' => 'bg-indigo-100 text-indigo-800 border-indigo-200',
                'icon' => 'inventory_2',
            ],
            'picking_up' => [
                'label' => 'Kurir Sedang Menjemput Paket',
                'badge_class' => 'bg-amber-100 text-amber-800 border-amber-200',
                'icon' => 'directions_run',
            ],
            'allocated' => [
                'label' => 'Kurir Telah Ditugaskan',
                'badge_class' => 'bg-sky-100 text-sky-800 border-sky-200',
                'icon' => 'assignment_ind',
            ],
            'in_transit', 'on_process' => [
                'label' => 'Dalam Perjalanan (Transit)',
                'badge_class' => 'bg-purple-100 text-purple-800 border-purple-200',
                'icon' => 'sync_alt',
            ],
            'returned', 'return_in_transit' => [
                'label' => 'Paket Retur',
                'badge_class' => 'bg-rose-100 text-rose-800 border-rose-200',
                'icon' => 'undo',
            ],
            'cancelled', 'rejected' => [
                'label' => 'Pengiriman Dibatalkan',
                'badge_class' => 'bg-red-100 text-red-800 border-red-200',
                'icon' => 'cancel',
            ],
            'waybill_updated', 'waybill_issued' => [
                'label' => 'Resi Diterbitkan',
                'badge_class' => 'bg-cyan-100 text-cyan-800 border-cyan-200',
                'icon' => 'receipt_long',
            ],
            'price_updated' => [
                'label' => 'Penyesuaian Ongkir',
                'badge_class' => 'bg-amber-100 text-amber-800 border-amber-200',
                'icon' => 'price_change',
            ],
            'pending' => [
                'label' => 'Menunggu Kurir',
                'badge_class' => 'bg-gray-100 text-gray-700 border-gray-200',
                'icon' => 'schedule',
            ],
            default => [
                'label' => !empty($status) ? ucwords(str_replace('_', ' ', $status)) : 'Menunggu Update',
                'badge_class' => 'bg-gray-100 text-gray-700 border-gray-200',
                'icon' => 'info',
            ],
        };
    }

    public function getDeliveryStatusAttribute(): string
    {
        $log = $this->latest_delivery_log;
        if ($log && !empty($log->status)) {
            return $log->status;
        }
        if (!empty($this->meta['biteship_status'])) {
            return $this->meta['biteship_status'];
        }
        if ((int)$this->status === self::STATUS_DELIVERED) {
            return 'delivered';
        }
        if ((int)$this->status === self::STATUS_SHIPPED) {
            return 'in_transit';
        }
        if (!empty($this->resi)) {
            return 'waybill_updated';
        }
        return 'pending';
    }

    public function getDeliveryStatusLabelAttribute(): string
    {
        if (empty($this->resi) && !$this->latest_delivery_log) {
            return 'Belum Ada Resi';
        }
        $info = self::deliveryStatusInfo($this->delivery_status);
        return $info['label'];
    }

    public function getDeliveryStatusBadgeClassAttribute(): string
    {
        if (empty($this->resi) && !$this->latest_delivery_log) {
            return 'bg-gray-100 text-gray-500 border-gray-200';
        }
        $info = self::deliveryStatusInfo($this->delivery_status);
        return $info['badge_class'];
    }

    /**
     * Dapatkan status aktif PPN order
     */
    public function getIsPpnActiveAttribute(): bool
    {
        if (isset($this->attributes['is_ppn_active'])) {
            return (bool) $this->attributes['is_ppn_active'];
        }
        if (isset($this->meta['is_ppn_active'])) {
            return (bool) $this->meta['is_ppn_active'];
        }
        return (float) ($this->attributes['ppn_rate'] ?? 0) > 0;
    }

    /**
     * Dapatkan tarif PPN order secara dinamis (0, 11, 12, 13, dll)
     */
    public function getPpnRateAttribute($value): float
    {
        if (isset($this->attributes['is_ppn_active']) && !$this->attributes['is_ppn_active']) {
            return 0.0;
        }

        if ($value !== null && $value !== '') {
            return (float) $value;
        }

        return (float) config('services.tax.ppn_rate', config('app.ppn_rate', env('PPN_RATE', 11.0)));
    }

    /**
     * Dapatkan Sub Total Produk Bersih (setelah Diskon Promo & Voucher Diskon Produk)
     * Mengikuti formula Excel "Cara Hitung PPN Website.xlsx":
     * Sub Total = Harga Produk - Diskon - Voucher
     */
    public function getNetProductSubtotal(): float
    {
        $hargaProduk = (float) ($this->subtotal ?? 0);
        $diskon = (float) ($this->catalog_promo_discount ?? 0);
        $voucher = (float) ($this->product_voucher_discount ?? 0);

        return max(0.0, round($hargaProduk - $diskon - $voucher, 2));
    }

    /**
     * Dapatkan total nilai Sebelum PPN (DPP)
     * Mengikuti formula Excel "Cara Hitung PPN Website.xlsx":
     * DPP = Sub Total / (1 + (ppn_rate / 100))
     */
    public function getDppAmountAttribute($value): float
    {
        $netSubtotal = $this->getNetProductSubtotal();
        if ($netSubtotal <= 0) {
            return 0.0;
        }

        $rate = (float) $this->ppn_rate;
        if ($rate <= 0) {
            return $netSubtotal;
        }

        return round($netSubtotal / (1 + ($rate / 100)), 2);
    }

    /**
     * Dapatkan total nominal PPN
     * Mengikuti formula Excel "Cara Hitung PPN Website.xlsx":
     * PPN = DPP * (ppn_rate / 100) atau Sub Total - DPP
     */
    public function getPpnAmountAttribute($value): float
    {
        $netSubtotal = $this->getNetProductSubtotal();
        if ($netSubtotal <= 0) {
            return 0.0;
        }

        $rate = (float) $this->ppn_rate;
        if ($rate <= 0) {
            return 0.0;
        }

        return round($netSubtotal - $this->dpp_amount, 2);
    }
}
