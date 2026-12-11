<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\OnlineOrderPayment;
use App\Support\OnlineOrderPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin → Payouts: customers' online GCash payments that SUTURA holds, and paying each shop its share.
 * Payouts are transfers, never revenue: the shop's revenue already counted the customer's payment.
 */
class OrderPayoutController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->input('status', 'pending'); // pending | sent | all
        $query = OnlineOrderPayment::query()
            ->where('status', 'paid')
            ->when($status === 'pending', fn ($q) => $q->whereIn('payout_status', ['pending', 'failed']))
            ->when($status === 'sent', fn ($q) => $q->where('payout_status', 'sent'))
            ->with(['store:id,name,slug', 'jobOrder:id,order_number,store_branch_id', 'customer:id,name'])
            ->latest('paid_at');

        $totals = OnlineOrderPayment::where('status', 'paid')->whereIn('payout_status', ['pending', 'failed'])
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(amount - platform_fee), 0) as owed')->first();

        $rows = $query->limit(300)->get()->map(fn (OnlineOrderPayment $p) => [
            'id' => $p->id,
            'shop' => $p->store ? ['id' => $p->store->id, 'name' => $p->store->name] : null,
            'order_number' => $p->jobOrder?->order_number,
            'customer' => $p->customer?->name,
            'amount' => (float) $p->amount,
            'platform_fee' => (float) $p->platform_fee,
            'payout_amount' => $p->payoutAmount(),
            'paid_at' => $p->paid_at,
            'payout_status' => $p->payout_status,
            'payout_sent_at' => $p->payout_sent_at,
            'payout_note' => $p->payout_note,
            'payout_account' => OnlineOrderPayments::payoutAccount($p),
        ]);

        return response()->json(['success' => true, 'data' => $rows, 'meta' => [
            'pending_count' => (int) ($totals->count ?? 0),
            'pending_total' => round((float) ($totals->owed ?? 0), 2),
        ]]);
    }

    /** Sends this payment's share to the shop's GCash through the gateway. */
    public function send(Request $request, OnlineOrderPayment $onlinePayment): JsonResponse
    {
        try {
            $onlinePayment = OnlineOrderPayments::sendPayout($onlinePayment, $request->user());
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        $this->log($request, $onlinePayment, 'order_payout_sent');

        return response()->json(['success' => true, 'message' => 'Payout sent to the shop’s GCash.', 'data' => $onlinePayment]);
    }

    /** Paid the shop another way (bank, cash): record it so it leaves the list. */
    public function markSent(Request $request, OnlineOrderPayment $onlinePayment): JsonResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:255']]);
        if ($onlinePayment->status !== 'paid' || $onlinePayment->payout_status === 'sent') {
            return response()->json(['success' => false, 'message' => 'This payment has nothing left to pay out.'], 422);
        }
        $onlinePayment->update([
            'payout_status' => 'sent',
            'payout_sent_at' => now(),
            'payout_sent_by' => $request->user()->id,
            'payout_note' => $validated['note'],
        ]);
        $this->log($request, $onlinePayment, 'order_payout_marked_sent');

        return response()->json(['success' => true, 'message' => 'Marked as paid out.', 'data' => $onlinePayment]);
    }

    private function log(Request $request, OnlineOrderPayment $p, string $action): void
    {
        try {
            AuditLog::create([
                'store_id' => $p->store_id,
                'user_id' => $request->user()->id,
                'action' => $action,
                'model_type' => OnlineOrderPayment::class,
                'model_id' => $p->id,
                'ip_address' => $request->ip(),
                'payload' => [
                    'amount' => $p->payoutAmount(),
                    'note' => $p->payout_note,
                    'description' => 'System Admin: paid out ₱'.number_format($p->payoutAmount(), 2).' for an online GCash payment',
                ],
            ]);
        } catch (\Throwable) {
            // The payout itself is what matters; a failed log line shouldn't undo it.
        }
    }
}
