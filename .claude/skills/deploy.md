# deploy

Deploy to production — app.skyd.om on the shared DigitalOcean droplet (root@68.183.208.213, `/var/www/skydv3`).

## The script (read `deploy/deploy.sh` header before running — it documents its isolation guarantees)

```bash
./deploy/deploy.sh                # build + rsync + remote setup (migrate --force, NO seed)
./deploy/deploy.sh --no-build     # skip the local vite build
./deploy/deploy.sh --dry-run     # rsync preview only, no remote changes
./deploy/deploy.sh --seed=ref     # + reference data (TSR catalog, Gold template, 1 admin: admin@skyd.om)
./deploy/deploy.sh --seed=users   # + staff roster (UserSeeder, password 'password')
./deploy/deploy.sh --seed=full    # + full demo seed — NEVER on a live DB with real data
```

The droplet hosts other apps — the script only touches `/var/www/skydv3`, the `app.skyd.om` nginx vhost, the `skydv3` MySQL db/user, `/etc/cron.d/skydv3`, and its own LE cert. nginx/php-fpm are reloaded (config-validated), never restarted globally.

## Pre-flight

1. `php artisan test` — green.
2. Migration safety: non-nullable column on a populated table = two-step deploy (nullable first → backfill → constrain). Destructive drops ship one release after the code stops using the column.
3. New env vars → set in the server's `.env` BEFORE deploying. Remember prod runs `CACHE_STORE=file`.
4. `--dry-run` first when the diff is large.

## Post-deploy verification

```bash
# logs
ssh root@68.183.208.213 "tail -n 50 /var/www/skydv3/storage/logs/laravel.log"
# scheduler cron alive (drives holds:notify-expired + coordination:notify-cycles at 08:00)
ssh root@68.183.208.213 "cat /etc/cron.d/skydv3"
```
In the browser: log in → `/sheet` renders P/Q/S → `/rules` loads the overlay → bell works.

## Cache after config/factor changes
```bash
ssh root@68.183.208.213 "cd /var/www/skydv3 && php artisan cache:clear && php artisan config:cache"
```
`cache:clear` drops `app:factors:resolved` + `app:holidays:set` (file store) — they rebuild on first request. If factor defaults changed, also PATCH /rules once or run `php artisan schedules:recompute` remotely so stored K values catch up.

## Rollback
Prefer forward-only fixes. If forced:
```bash
ssh root@68.183.208.213 "cd /var/www/skydv3 && git log --oneline -3"   # confirm what's deployed
# revert code via a new deploy of the previous commit; only rollback migrations if destructive-safe:
ssh root@68.183.208.213 "cd /var/www/skydv3 && php artisan migrate:rollback --step=1 && php artisan config:cache"
```
Snapshot the `skydv3` DB before any risky deploy.
