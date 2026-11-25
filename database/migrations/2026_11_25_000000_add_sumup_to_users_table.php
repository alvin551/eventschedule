<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * SumUp credentials, per schedule OWNER like every other gateway's.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // An identifier, not a secret (it is printed in the payment dropdown), so plaintext.
            $table->string('sumup_merchant_code', 32)->nullable();

            // The secret API key, so text to hold the ciphertext the EncryptedString cast writes.
            $table->text('sumup_api_key')->nullable();

            // The currency the merchant account settles in. A SumUp checkout is made in one
            // currency, so the gateway is offered only on events priced in it.
            $table->string('sumup_currency', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['sumup_merchant_code', 'sumup_api_key', 'sumup_currency']);
        });
    }
};
