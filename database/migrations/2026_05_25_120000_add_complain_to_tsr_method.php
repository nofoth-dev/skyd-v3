<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The firm's TSR catalog includes a "Complain" method for problem-solving
     * / complaint-handling work (e.g. "prob. Solving"). The enum didn't allow
     * it, so seeding the real catalog died with `Data truncated`. Add it now.
     */
    public function up(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('method', [
                'Resp', 'waterfall', 'agile', 'ops', 'Finance',
                'leave', 'Client Meeting', 'Complain',
            ])->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('method', [
                'Resp', 'waterfall', 'agile', 'ops', 'Finance',
                'leave', 'Client Meeting',
            ])->nullable()->change();
        });
    }
};
