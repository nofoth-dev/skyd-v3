<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

#[Fillable(['name', 'email', 'password', 'role', 'is_blocked'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLES = [
        'admin',
        'engineer',
        'accountant',
        'freelancer',
        'freelancer_lead',
        'pm',
        'business developer',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'is_blocked'        => 'boolean',
        ];
    }

    public function assignedTasks(): HasMany
    {
        return $this->hasMany(WorkflowTask::class, 'assigned_to');
    }

    public function eligibleTsrs(): BelongsToMany
    {
        return $this->belongsToMany(Tsr::class, 'tsr_user', 'user_id', 'tsr_id')->withTimestamps();
    }

    /**
     * Additional roles beyond the primary `users.role` enum.
     * Combined with the primary role via roleList().
     */
    public function secondaryRoles(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    /**
     * Combined list of roles this user holds (primary + secondary).
     * Always includes at least one entry (the primary role).
     */
    public function roleList(): array
    {
        $primary = $this->role ? [$this->role] : [];
        $extras  = $this->relationLoaded('secondaryRoles')
            ? $this->secondaryRoles->pluck('role')->all()
            : $this->secondaryRoles()->pluck('role')->all();

        return array_values(array_unique(array_merge($primary, $extras)));
    }

    public function hasRole(string ...$roles): bool
    {
        return count(array_intersect($this->roleList(), $roles)) > 0;
    }

    /**
     * Set the user's roles, using the first as primary and the rest as secondaries.
     * Always keeps at least one role (defaults to 'engineer').
     */
    public function syncRoleList(array $roles): void
    {
        $roles = array_values(array_unique(array_filter(array_map('strval', $roles), fn ($r) => $r !== '')));
        if (empty($roles)) {
            $roles = ['engineer'];
        }

        $primary = $roles[0];
        $extras  = array_slice($roles, 1);

        // All three writes (primary role, drop old secondaries, insert new
        // secondaries) belong to one logical "set this user's roles" event.
        // Without the transaction, a partial failure (e.g. unique violation
        // on a stray UserRole row) would leave the user with the new
        // primary but no secondaries — an unintended state that's hard to
        // diagnose because it looks like a successful update from the UI.
        DB::transaction(function () use ($primary, $extras) {
            $this->role = $primary;
            $this->save();

            $this->secondaryRoles()->delete();
            foreach ($extras as $r) {
                $this->secondaryRoles()->create(['role' => $r]);
            }
        });
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /**
     * Create / edit / hold projects + inline CRM status edits. Business
     * developer is intentionally NOT here — BD is read-only firm-wide and
     * may only view projects/CRM (see ProjectController::authorizeReader).
     */
    public function canManageProjects(): bool
    {
        return $this->hasRole('admin', 'pm');
    }

    public function canEditTaskBudget(): bool
    {
        return $this->hasRole('admin', 'pm', 'accountant');
    }

    /**
     * Can OPEN /payments-page and read every project's ledger. Admins/PMs
     * use this for oversight; accountant uses it for actual work. Strictly
     * read-only — every mutation gate goes through canManagePayments below.
     */
    public function canViewPayments(): bool
    {
        return $this->hasRole('admin', 'pm', 'accountant');
    }

    /**
     * Can CREATE / EDIT / DELETE payment rows and mark instalments received.
     * Restricted to the accountant — admin/PM can see what's happening but
     * shouldn't be moving money figures around the ledger. Keep these two
     * gates in lockstep with PaymentController and the payments view.
     */
    public function canManagePayments(): bool
    {
        return $this->hasRole('accountant');
    }

    /**
     * Expense ledger access — tighter than payments by design. PM doesn't
     * see the expense section: outgoings (fuel, supplier receipts) are not
     * part of the PM's delivery workflow. Admin sees for oversight; only
     * the accountant writes.
     */
    public function canViewExpenses(): bool
    {
        return $this->hasRole('admin', 'accountant');
    }

    public function canManageExpenses(): bool
    {
        return $this->hasRole('accountant');
    }

    /**
     * Read-only oversight of freelancer queues on /sheet. The freelancer
     * lead supervises the freelancer pool — they can flip between any
     * freelancer's queue (plus their own) to monitor delivery, but they
     * cannot assign, edit, or close tasks. Mutation paths stay admin/PM.
     * Admin/PM keep their existing "see everyone" power.
     */
    public function canViewFreelancerQueues(): bool
    {
        return $this->hasRole('admin', 'pm', 'freelancer_lead');
    }
}
