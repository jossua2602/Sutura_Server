<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One GCash checkout for a customer's order. Paid → it has made a verified Payment on the order, and SUTURA owes
 * the shop that amount minus the platform fee (payout_status pending → sent).
 */
class OnlineOrderPayment extends Model
{
    protected $fillable = [
        'job_order_id', 'store_id', 'customer_id', 'amount', 'gateway_invoice_id', 'invoice_url', 'status', 'paid_at',
        'payment_id', 'platform_fee', 'payout_status', 'payout_reference', 'payout_gateway_id', 'payout_sent_at',
        'payout_sent_by', 'payout_note',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'paid_at' => 'datetime',
        'payout_sent_at' => 'datetime',
    ];

    public function jobOrder()
    {
        return $this->belongsTo(JobOrder::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function customer()
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    /** What the shop receives: the amount paid minus SUTURA's fee. */
    public function payoutAmount(): float
    {
        return round((float) $this->amount - (float) $this->platform_fee, 2);
    }
}
