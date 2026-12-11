<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customers can pay a shop's order with GCash online (panel revision, 2026-11-30).
 *
 * online_order_payments: one row per GCash checkout. Once paid it points at the verified payments row it made,
 * and tracks SUTURA's payout of that money to the shop's GCash (the money lands in SUTURA's gateway account
 * first). payments.gateway_invoice_id marks a payment that came through the checkout, so the shop's Payments
 * page can say "GCash · Online" instead of asking for a receipt photo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_order_id')->constrained('job_orders')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('gateway_invoice_id')->nullable()->unique();
            $table->text('invoice_url')->nullable();
            $table->string('status', 20)->default('pending'); // pending | paid | expired
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->decimal('platform_fee', 10, 2)->default(0);
            $table->string('payout_status', 20)->default('not_due'); // not_due | pending | sent | failed
            $table->string('payout_reference')->nullable();
            $table->string('payout_gateway_id')->nullable();
            $table->timestamp('payout_sent_at')->nullable();
            $table->foreignId('payout_sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('payout_note')->nullable();
            $table->timestamps();

            $table->index(['job_order_id', 'status']);
            $table->index(['payout_status', 'store_id']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('gateway_invoice_id')->nullable()->after('reference');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('gateway_invoice_id');
        });
        Schema::dropIfExists('online_order_payments');
    }
};
