<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FactorCalculator::kpiPoint treats method="leave" as a zero-KPI gate
     * (paid leave / off days), and TaskScheduler::delayToTaskRatio drops
     * tasks with method="Client Meeting" from the T column. Both values
     * were documented in CLAUDE.md but never made it into the enum, so any
     * attempt to actually save them as a TSR method died with
     * `Data truncated`. Add them now so those branches stop being dead code.
     */
    public function up(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('method', [
                'Resp', 'waterfall', 'agile', 'ops', 'Finance',
                'leave', 'Client Meeting',
            ])->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('method', ['Resp', 'waterfall', 'agile', 'ops', 'Finance'])
                ->nullable()->change();
        });
    }
};
