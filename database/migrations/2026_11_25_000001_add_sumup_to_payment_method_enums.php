<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add 'sumup' to the two payment_method enums.
     *
     * Restates each enum in full, exactly as 2026_10_10_000001 (Razorpay) left it, plus 'sumup' at
     * the end. See the PayPal migration (2026_09_08_000001) for why neither column is NOT NULL and
     * why the lists differ.
     *
     * A later migration that MODIFYs either enum must restate 'sumup' too, or every SumUp row is
     * orphaned. SumUpGatewayTest::test_payment_method_enums_include_sumup catches that.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE `events` MODIFY `payment_method`
            ENUM('cash','stripe','invoiceninja','payment_url','payfast','paypal','razorpay','sumup')
            DEFAULT 'cash'");

        DB::statement("ALTER TABLE `sales` MODIFY `payment_method`
            ENUM('cash','stripe','invoiceninja','payment_url','rsvp','import','payfast','box_office','paypal','razorpay','sumup')
            NULL DEFAULT 'cash'");
    }

    public function down(): void
    {
        // Not reversed, for the reason the PayPal migration gives: narrowing would first have
        // to rewrite SumUp rows to 'cash', misreporting money taken online.
    }
};
