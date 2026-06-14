# fresh-db

Reset and reseed the local database safely.

## 1. Confirm the target
```bash
grep -E '^DB_(CONNECTION|DATABASE)' .env
```
Must be the local `skydv3` (or a test DB). **Never** run fresh against production.

## 2. Reset
```bash
php artisan migrate:fresh --seed
```
Seeders: UserSeeder (staff roster), ClientSeeder, ProjectSeeder, TsrSeeder (catalog incl. phase/subtask TSRs), WorkflowTemplateSeeder, WorkflowSeeder.

## 3. Post-seed hygiene
```bash
php artisan tinker --execute="Cache::forget('app:factors:resolved'); Cache::forget('app:holidays:set'); echo 'caches cleared';"
php artisan schedules:recompute     # non-destructive P/Q/S refresh for seeded tasks
```
The factor overlay table (`factor_settings`) is empty after fresh → pure config defaults apply (FactorRegistry guards the missing-table window during boot, so no errors).

## 4. Sanity
```bash
php artisan test --filter=SeederTest
php artisan serve   # log in, open /sheet and /rules
```

## Stuck migration?
```bash
php artisan migrate:status
php artisan migrate:rollback        # last batch — verify down() actually reverses
php artisan migrate --step=1
```

## Production reminder
Prod gets `php artisan migrate --force` via `deploy/deploy.sh` only. Reseeding prod reference data is `./deploy/deploy.sh --seed=ref` — read the script header first; `--seed=full` would inject demo data into the live ledger.
