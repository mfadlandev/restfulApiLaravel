<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transaction extends Model
{
    protected $primaryKey = 'transaction_id';

    protected $fillable = [
        'outlet_id',
        'user_id',
        'invoice_number',
        'subtotal',
        'discount_amount',
        'voucher_code',
        'total',
        'payment_method',
        'paid_amount',
        'change_amount',
        'transaction_status',
        'midtrans_transaction_id',
        'qr_url',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'change_amount' => 'decimal:2',
    ];

    // Transaksi milik outlet
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'outlet_id');
    }

    // User/kasir yang membuat transaksi
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    // Detail produk dalam transaksi
    public function details(): HasMany
    {
        return $this->hasMany(
            TransactionDetail::class,
            'transaction_id',
            'transaction_id'
        );
    }
}
