<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Append-only audit trail. Used for the handful of operations where "who
 * changed what when" matters more than write throughput — user role/block
 * changes, password resets, payment edits, TSR catalog edits.
 *
 * Intentionally NOT a generic "log every Eloquent save" helper: that scale
 * would dwarf workflow_tasks. Callers explicitly choose what to log.
 *
 * Stores a snapshot of actor_name and subject_label so the audit row stays
 * legible even after the actor user or the subject model is deleted.
 */
class ActivityLogger
{
    /**
     * Log an action. `$changes` should be the diff in
     * ['field' => ['old' => x, 'new' => y]] shape; pass `null` for
     * pure-event logs (delete, password reset).
     */
    public static function log(
        string $action,
        ?Model $subject = null,
        ?array $changes = null,
        ?string $subjectLabel = null,
        ?array $context = null,
    ): void {
        $actor = Auth::user();

        DB::table('activity_logs')->insert([
            'actor_user_id' => $actor?->id,
            'actor_name'    => $actor?->name,
            'action'        => $action,
            'subject_type'  => $subject ? $subject::class : null,
            'subject_id'    => $subject?->getKey(),
            'subject_label' => $subjectLabel,
            'changes'       => $changes !== null ? json_encode($changes, JSON_UNESCAPED_UNICODE) : null,
            'context'       => $context !== null ? json_encode($context, JSON_UNESCAPED_UNICODE) : null,
            'created_at'    => now(),
        ]);
    }

    /**
     * Helper: diff two Eloquent attribute arrays into the
     * ['field' => ['old' => x, 'new' => y]] shape, dropping unchanged
     * fields and the noisy auto-managed columns.
     *
     * @param array<string, mixed> $original
     * @param array<string, mixed> $updated
     */
    public static function diff(array $original, array $updated, array $ignore = ['updated_at', 'created_at']): array
    {
        $out = [];
        foreach ($updated as $key => $newValue) {
            if (in_array($key, $ignore, true)) continue;
            $oldValue = $original[$key] ?? null;
            if ($oldValue !== $newValue) {
                $out[$key] = ['old' => $oldValue, 'new' => $newValue];
            }
        }
        return $out;
    }
}
