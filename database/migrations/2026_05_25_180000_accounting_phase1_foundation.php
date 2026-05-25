<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 1 of the accounting enhancement (see accounting_enhance.md):
     * the foundation columns the later phases depend on. Every column is
     * nullable or has a safe default so existing data keeps working with
     * no migration step. Subsequent phases (2, 5, 6, 7) only add code —
     * the schema is in place after this lands.
     *
     *   projects.contract_value : total quoted value, anchors Won Contract %
     *   projects.currency       : char(3), defaults OMR (Oman firm)
     *
     *   payments.payment_method       : cash / bank / cheque / card / other
     *   payments.reference_number     : wire ref / cheque number / txn id
     *   payments.receipt_number       : the receipt issued to the client
     *   payments.received_amount      : partial-payment support; null = full
     *                                   amount received when received_at set
     *   payments.vat_rate             : 0..100 percent, default 5 for Oman
     *   payments.last_edited_by_user_id : audit who last touched the row
     *                                     beyond just the activity log
     */
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->decimal('contract_value', 14, 2)->nullable()->after('priority');
            $table->char('currency', 3)->default('OMR')->after('contract_value');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->enum('payment_method', ['cash', 'bank', 'cheque', 'card', 'other'])
                ->nullable()
                ->after('currency');
            $table->string('reference_number', 80)->nullable()->after('payment_method');
            $table->string('receipt_number', 80)->nullable()->after('reference_number');
            $table->decimal('received_amount', 12, 2)->nullable()->after('amount');
            $table->decimal('vat_rate', 5, 2)->default(5)->after('received_amount');
            $table->foreignId('last_edited_by_user_id')
                ->nullable()
                ->after('received_by_user_id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['last_edited_by_user_id']);
            $table->dropColumn([
                'payment_method', 'reference_number', 'receipt_number',
                'received_amount', 'vat_rate', 'last_edited_by_user_id',
            ]);
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['contract_value', 'currency']);
        });
    }
};
