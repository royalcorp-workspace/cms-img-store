<?php

namespace App\Models\Order;

use App\Traits\HasSchemaTable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JdeCreditMemo extends Model
{
    use HasSchemaTable;
    use HasUuids;

    protected $table = 'jde_credit_memos';

    public const STATUS_PENDING = 0;
    public const STATUS_PROCESSING = 1;
    public const STATUS_SUCCESS = 2;
    public const STATUS_FAILED = 3;

    protected $fillable = [
        'order_id',
        'order_number',
        'voucher_id',
        'voucher_code',
        'doc_type',
        'doc_company',
        'business_unit',
        'customer_number',
        'jde_so_number',
        'jde_invoice_number',
        'jde_rm_number',
        'remark_sku',
        'gross_amount',
        'taxable_amount',
        'tax_amount',
        'reference',
        'channel_code',
        'channel_desc',
        'invoice_date',
        'due_date',
        'status',
        'error_message',
        'pushed_at',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'gross_amount' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'invoice_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'status' => 'integer',
            'pushed_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }
}
