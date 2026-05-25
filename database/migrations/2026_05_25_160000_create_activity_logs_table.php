<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only audit trail for sensitive operations. The need came up
     * during the second-round audit: an admin can change a user's roles,
     * reset their password, edit a Payment row, or delete a TSR — and
     * nothing outside of `updated_at` records that it happened. If a
     * problem surfaces later ("who lowered this payment from 10k to 5k?"),
     * `updated_at` doesn't help; you need the old/new values + actor.
     *
     * Scope is deliberately narrow — we don't log every model save (would
     * dwarf the workflow_tasks table in writes). Only the operations
     * listed in ActivityLogger's `LOGGED_*` constants land here.
     *
     * Append-only by convention: no model lives over this table, so no
     * application code can edit or delete entries. If the row needs to
     * grow into a model later, keep the no-update no-delete invariant.
     */
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 120)->nullable();   // snapshot, survives user deletion
            $table->string('action', 80);                    // 'user.update', 'payment.update', etc.
            $table->string('subject_type', 120)->nullable(); // model class name (App\Models\User)
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 200)->nullable();// short human description, survives subject deletion
            $table->json('changes')->nullable();             // ['field' => ['old' => x, 'new' => y]]
            $table->json('context')->nullable();             // free-form extra metadata
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
            $table->index('action');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
