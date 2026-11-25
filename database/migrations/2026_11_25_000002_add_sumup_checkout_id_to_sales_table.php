<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The SumUp checkout a sale was last sent to pay.
     *
     * SumUp's webhook says only "checkout X changed", and the buyer's return says nothing at all, so
     * the checkout id is what both paths re-read from SumUp before the sale is marked paid. It is
     * NOT the transaction id that ends up in transaction_reference once the checkout is paid. Stored
     * on the row rather than in the cache, as paypal_order_id is, because a payment can arrive after
     * a cache entry would have been pruned.
     *
     * No ->after() anchor, for the reason the payfast users migration spells out.
     */
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->string('sumup_checkout_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('sumup_checkout_id');
        });
    }
};
