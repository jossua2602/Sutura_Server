<?php

namespace App\Support;

use App\Models\JobOrder;
use App\Models\OnlineOrderPayment;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Notifications\PaymentReceivedNotification;
use App\Services\Xendit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Customers paying a shop's order with GCash online (panel revision, 2026-11-30).
 *
 * The money lands in SUTURA's gateway account; a paid checkout becomes a VERIFIED payment on the order right
 * away (the gateway already confirmed it, so the shop has nothing to check), and SUTURA then pays the shop out
 * to its GCash (payout_status pending → sent). The receipt-photo way of paying stays as a backup.
 */
class OnlineOrderPayments
{
    /** Not a payment from SUTURA's side: open checkouts and receipt photos awaiting the shop. */
    public static function outstanding(JobOrder $job): float
    {
        $pendingProofs = (float) $job->payments()->whereNull('verified_at')->whereNull('rejected_at')->sum('amount');

        return max(0.0, round((float) $job->balance - $pendingProofs, 2));
    }

    /** Opens a GCash checkout for part or all of what is left. Returns the row (with invoice_url). */
    public static function start(JobOrder $job, User $customer, float $amount): OnlineOrderPayment
    {
        if (! Xendit::configured()) {
            throw new RuntimeException('Online GCash payment isn’t available right now. Use one of the shop’s payment accounts below.');
        }
        if (in_array($job->status, ['cancelled', 'rejected'], true)) {
            throw new RuntimeException('This order is no longer active.');
        }
        // Pay after the shop accepts and confirms the price, so a declined order never needs a refund.
        if ($job->status === 'pending') {
            throw new RuntimeException('You can pay once the shop accepts your order and confirms the price.');
        }
        $left = self::outstanding($job);
        if ($left <= 0) {
            throw new RuntimeException('Nothing left to pay on this order.');
        }
        if ($amount < 1) {
            throw new RuntimeException('Enter at least ₱1.');
        }
        if ($amount > $left + 0.005) {
            throw new RuntimeException('That is more than what is left to pay (₱'.number_format($left, 2).').');
        }

        // An older unpaid checkout for this order would let the same balance be paid twice: close it first.
        OnlineOrderPayment::where('job_order_id', $job->id)->where('status', 'pending')->get()
            ->each(function (OnlineOrderPayment $old) {
                try {
                    if ($old->gateway_invoice_id) {
                        Xendit::expireInvoice($old->gateway_invoice_id);
                    }
                } catch (\Throwable) {
                    // Already paid or expired at the gateway: the sync below settles it.
                }
                self::sync($old);
            });

        $online = OnlineOrderPayment::create([
            'job_order_id' => $job->id,
            'store_id' => $job->store_id,
            'customer_id' => $customer->id,
            'amount' => round($amount, 2),
        ]);

        $back = rtrim((string) config('app.frontend_url'), '/').'/account/orders/'.$job->id.'?gcash='.$online->id;
        $shop = $job->store?->name ?? 'the shop';
        $invoice = Xendit::createInvoice(
            'order-'.$job->id.'-'.$online->id.'-'.Str::lower(Str::random(6)),
            (float) $online->amount,
            "Order {$job->order_number} at {$shop}",
            $back,
            $back.'&failed=1',
        );

        $online->update(['gateway_invoice_id' => $invoice['id'] ?? null, 'invoice_url' => $invoice['invoice_url'] ?? null]);

        return $online;
    }

    /**
     * Asks the gateway where a checkout stands and applies it once: PAID → a verified payment on the order, the
     * balance goes down and the shop is told. Safe to call again (webhook, the customer coming back, a retry).
     */
    public static function sync(OnlineOrderPayment $online): OnlineOrderPayment
    {
        if ($online->status !== 'pending' || ! $online->gateway_invoice_id) {
            return $online;
        }

        $invoice = Xendit::getInvoice($online->gateway_invoice_id);
        $status = strtoupper((string) ($invoice['status'] ?? ''));

        if ($status === 'EXPIRED') {
            $online->update(['status' => 'expired']);

            return $online;
        }
        if (! in_array($status, ['PAID', 'SETTLED'], true)) {
            return $online;
        }

        $applied = DB::transaction(function () use ($online, $invoice) {
            $row = OnlineOrderPayment::where('id', $online->id)->lockForUpdate()->first();
            if (! $row || $row->status !== 'pending') {
                return false; // another request already applied it
            }
            $job = JobOrder::where('id', $row->job_order_id)->lockForUpdate()->firstOrFail();
            $amount = (float) $row->amount;

            $payment = $job->payments()->create([
                'amount' => $amount,
                'payment_method' => 'gcash',
                'source' => 'online',
                'type' => Payment::inferType($job, $amount),
                'reference' => $invoice['id'] ?? $row->gateway_invoice_id,
                'gateway_invoice_id' => $row->gateway_invoice_id,
                'recorded_by' => $row->customer_id,
                'notes' => 'Paid online with GCash.',
                'verified_at' => now(),
            ]);

            // The money is already taken, so it always counts; the balance just never goes below zero.
            $newBalance = max(0.0, round((float) $job->balance - $amount, 2));
            $job->update(['balance' => $newBalance, 'payment_status' => $newBalance <= 0 ? 'paid' : 'partial']);

            $feePercent = max(0.0, (float) config('services.xendit.order_fee_percent', 0));
            $row->update([
                'status' => 'paid',
                'paid_at' => now(),
                'payment_id' => $payment->id,
                'platform_fee' => round($amount * $feePercent / 100, 2),
                'payout_status' => 'pending',
            ]);

            return true;
        });

        $online->refresh();
        if ($applied) {
            $job = $online->jobOrder;
            $job?->store?->owner?->notify(new PaymentReceivedNotification($job, (float) $online->amount, false));
        }

        return $online;
    }

    /** Where SUTURA sends the shop its money: the shop's GCash account (the order's branch first). */
    public static function payoutAccount(OnlineOrderPayment $online): ?array
    {
        $job = $online->jobOrder;
        $methods = PaymentMethod::where('store_id', $online->store_id)->where('kind', 'gcash')->where('is_active', true)
            ->whereNotNull('account_number')->get();
        $method = $methods->firstWhere('store_branch_id', $job?->store_branch_id)
            ?? $methods->firstWhere('store_branch_id', null)
            ?? $methods->first();
        if ($method) {
            return ['number' => $method->account_number, 'name' => $method->account_name ?: $online->store?->name];
        }
        $store = $online->store;
        if ($store?->gcash_number) {
            return ['number' => $store->gcash_number, 'name' => $store->gcash_account_name ?: $store->name];
        }

        return null;
    }

    /** Sends the shop its money through the gateway. Throws with a plain message when it can't. */
    public static function sendPayout(OnlineOrderPayment $online, User $admin): OnlineOrderPayment
    {
        if ($online->status !== 'paid' || ! in_array($online->payout_status, ['pending', 'failed'], true)) {
            throw new RuntimeException('This payment has nothing left to pay out.');
        }
        $account = self::payoutAccount($online);
        if (! $account) {
            throw new RuntimeException('This shop has no GCash account in Payment Methods yet. Ask them to add one, or pay them another way and mark it sent.');
        }

        $reference = 'payout-'.$online->id.'-'.($online->payout_status === 'failed' ? Str::lower(Str::random(4)) : 'a');
        try {
            $result = Xendit::createPayout(
                $reference,
                $online->payoutAmount(),
                $account['number'],
                $account['name'],
                'SUTURA payout: order '.($online->jobOrder?->order_number ?? $online->job_order_id),
            );
        } catch (\Throwable $e) {
            $online->update(['payout_status' => 'failed', 'payout_note' => $e->getMessage()]);
            throw new RuntimeException('The payout didn’t go through: '.$e->getMessage());
        }

        $failed = in_array(strtoupper((string) ($result['status'] ?? '')), ['FAILED', 'CANCELLED'], true);
        $online->update([
            'payout_status' => $failed ? 'failed' : 'sent',
            'payout_gateway_id' => $result['id'] ?? null,
            'payout_reference' => $reference,
            'payout_sent_at' => $failed ? null : now(),
            'payout_sent_by' => $admin->id,
            'payout_note' => $failed ? ($result['failure_code'] ?? 'Payout failed.') : 'Sent to GCash '.$account['number'],
        ]);

        return $online;
    }
}
