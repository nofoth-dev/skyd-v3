# payment-audit

Audit a project's payment state — totals, VAT, adjustments, status badge, frozen rules. For deep dives use the `payment-auditor` agent.

## Access (exact — from User.php)
- **Mutate payments/expenses**: `canManagePayments()` / `canManageExpenses()` = **accountant ONLY** (not admin, not PM).
- **View payments**: admin, pm, accountant. **View expenses**: admin, accountant (PM excluded).

## Semantics cheat-sheet
- `amount` = VAT-inclusive gross. `vatBreakdown()` → net = gross ÷ (1 + rate/100); never store net.
- `effectiveReceivedAmount()` = 0 until `received_at` is set; then `received_amount ?? amount` (null = full receipt).
- `isOverdue()` — strictly past due_date; **due today = not overdue** (daysOverdue 0).
- Adjustments (append-only, positive amounts): `refund` −received · `discount`/`write_off` −billed.
- `financialStatus()`: none (no rows) → paid (`outstanding ≤ 0` and any money moved — discounts can settle a project) → partial (received > 0) → pending.
- Frozen after receipt (PATCH → 422 + `frozen_fields[]`): `amount, received_amount, vat_rate, currency, payment_method, reference_number, receipt_number`. No-op writes pass. `label/due_date/notes/sort_order` stay editable.
- Auto contract payments: task `created` hook, TSR method `Finance` + name ending 1–100 + `contract_value > 0`, idempotent per (project, label), vat_rate 5.

## Quick audit
```bash
php artisan tinker --execute="
\$p = App\Models\Project::with('payments.adjustments')->find(ID);
echo \$p->financialStatus() . PHP_EOL; dump(\$p->paymentTotals());
\$p->payments->each(function (\$pay) {
  echo '#' . \$pay->id . ' ' . \$pay->label . ' gross=' . \$pay->amount
     . ' recv=' . \$pay->effectiveReceivedAmount()
     . ' overdue=' . (\$pay->isOverdue() ? \$pay->daysOverdue() . 'd' : 'no')
     . ' vat=' . json_encode(\$pay->vatBreakdown()) . PHP_EOL;
  \$pay->adjustments->each(fn(\$a) => print('   adj ' . \$a->type . ' -' . \$a->amount . PHP_EOL));
});"
```

## History (audit log)
`activity_logs` has no Eloquent model — query raw:
```bash
php artisan tinker --execute="
DB::table('activity_logs')->where('subject_type', App\Models\Payment::class)->where('subject_id', ID)
  ->orderByDesc('created_at')->limit(20)->get()
  ->each(fn(\$l) => print(\$l->created_at . ' ' . \$l->action . ' by ' . \$l->actor_name . ' ' . \$l->changes . PHP_EOL));"
```

## UI mismatch?
Alpine `recalc()` in `payments.blade.php` must mirror `Project::paymentTotals()` exactly. Diff them — any totals change must land in both.
