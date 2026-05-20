<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Subtask TSRs inherit method from their parent main TSR. Method is
        // only meaningful for main TSRs now, so let it be nullable.
        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('method', ['Resp', 'waterfall', 'agile', 'ops', 'Finance'])
                ->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('method', ['Resp', 'waterfall', 'agile', 'ops', 'Finance'])
                ->nullable(false)->change();
        });
    }
};
