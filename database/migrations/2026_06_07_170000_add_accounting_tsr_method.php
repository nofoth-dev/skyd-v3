<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds an "accounting" TSR method for payment-milestone work (e.g. "2nd
 * Payment", "3ird Payment") that the accountant owns — and routes those TSRs
 * onto it. Additive + data-preserving: the enum gains a value (existing rows
 * stay valid) and only the two payment TSRs change method.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('method', [
                'Resp', 'waterfall', 'agile', 'ops', 'Finance',
                'leave', 'Client Meeting', 'Complain', 'accounting',
            ])->nullable()->change();
        });

        DB::table('tsrs')
            ->whereIn('name', ['2nd Payment', '3ird Payment'])
            ->update(['method' => 'accounting']);
    }

    public function down(): void
    {
        // Move the payment TSRs off the value before removing it from the enum.
        DB::table('tsrs')
            ->whereIn('name', ['2nd Payment', '3ird Payment'])
            ->where('method', 'accounting')
            ->update(['method' => null]);

        DB::table('tsrs')->where('method', 'accounting')->update(['method' => null]);

        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('method', [
                'Resp', 'waterfall', 'agile', 'ops', 'Finance',
                'leave', 'Client Meeting', 'Complain',
            ])->nullable()->change();
        });
    }
};
