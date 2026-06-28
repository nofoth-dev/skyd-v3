<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hard guard against duplicate auto-created instalments.
 *
 * WorkflowTask::autoCreateContractPayment() parses a "Won Contract - NN" task
 * into a single Payment row per project. A unique (project_id, label) index
 * makes a second insert of the same milestone impossible at the DB level, so a
 * re-synced template or a double "Mark done" can never double-bill a project.
 *
 * PROD SAFETY — REQUIRES DE-DUPLICATED DATA: if any project already has two
 * rows sharing the same `label`, adding this index will FAIL. De-duplication
 * is application-judgement (which row to keep, whether one is already received,
 * adjustments attached, etc.) and cannot be safely automated here. Before
 * deploying this migration, collapse existing duplicates by hand:
 *
 *     SELECT project_id, label, COUNT(*) c FROM payments
 *     GROUP BY project_id, label HAVING c > 1;
 *
 * then keep the canonical row (prefer the received / adjusted one) and delete
 * the stragglers. Only then run migrate --force.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unique(['project_id', 'label'], 'payments_project_id_label_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_project_id_label_unique');
        });
    }
};
