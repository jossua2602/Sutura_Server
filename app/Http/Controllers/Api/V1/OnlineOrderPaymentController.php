<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\JobOrder;
use App\Models\OnlineOrderPayment;
use App\Services\GatewayException;
use App\Services\Xendit;
use App\Support\OnlineOrderPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A customer paying their own order with GCash online: open a checkout, then (back from it) check the result.
 * The webhook applies payments too; the check here makes it instant and also works where the gateway can't
 * reach the server (local testing).
 */
class OnlineOrderPaymentController extends Controller
{
    public function store(Request $request, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->customer_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
        $validated = $request->validate(['amount' => ['required', 'numeric', 'min:1']]);

        try {
            $online = OnlineOrderPayments::start($jobOrder, $request->user(), (float) $validated['amount']);
        } catch (GatewayException) {
            return response()->json(['success' => false, 'message' => 'GCash checkout couldn’t be opened. Try again in a minute.'], 502);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => [
            'id' => $online->id,
            'checkout_url' => $online->invoice_url,
            'test_mode' => Xendit::testMode(),
        ]], 201);
    }

    public function show(Request $request, JobOrder $jobOrder, OnlineOrderPayment $onlinePayment): JsonResponse
    {
        if ($jobOrder->customer_id !== $request->user()->id || $onlinePayment->job_order_id !== $jobOrder->id) {
            return response()->json(['success' => false, 'message' => 'Payment not found.'], 404);
        }

        try {
            $onlinePayment = OnlineOrderPayments::sync($onlinePayment);
        } catch (\Throwable $e) {
            logger()->warning('Online order payment check failed', ['id' => $onlinePayment->id, 'error' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'data' => [
            'id' => $onlinePayment->id,
            'status' => $onlinePayment->status, // pending | paid | expired
            'amount' => (float) $onlinePayment->amount,
        ]]);
    }
}
