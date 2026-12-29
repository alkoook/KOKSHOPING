# KOKILO production update (Hostinger)

Application: `~/kokilo-app`; web root: `~/domains/kokilo-sy.com/public_html`; branch: `feature/pixel-migrations-theme`. Do not run `DatabaseSeeder` or demo seeders in production.

**Schema-consolidation hold:** This release removes merchant code/tables from fresh installs and merges four historical `add_*` migrations into their creation files. Existing production migration history is not equivalent to a fresh install. Do **not** run the old deployment script or `migrate:fresh` on production. First obtain an independently restorable backup, compare the live schema/migration ledger with this release, approve a data-retention/disposal plan for obsolete merchant tables, and prepare explicit forward-only reconciliation reviewed by the operator. Only after that review may the updated deployment script be invoked with `KOKILO_APPROVE_SCHEMA_CONSOLIDATION=1`. No merchant production data is dropped by this release.

The new additive permission migration grants `promotions.manage` and daily-summary permissions to existing standard roles without resetting custom role assignments. The production initializer adds missing standard role grants without removing custom grants. It refuses to run if the restricted `Courier` role has unrelated permissions; review those manually rather than silently deleting them. Run `composer audit --no-dev` and resolve or explicitly risk-accept all applicable security advisories before approving a release.

Fresh-install compatibility: `2026_12_12_061148_grant_delivery_operations_permissions` now clears the Spatie permission cache before assigning its newly created permissions. It changes no schema or permission set; installations that already recorded this migration must not rerun it. The change only prevents a fresh-install cache-order failure.

1. Locally run `php artisan test --compact` and `npm run build`. After committing the release, put the exact output of `git rev-parse HEAD` in `public/build/.kokilo-commit`. Upload `public/build/` and `public/images/branding/KOKILO-Brand-Assets/` to the corresponding paths under `~/kokilo-app/public/`. Do not upload `.env`, storage, or a local database.
2. On the server, export the production database to a new file outside `public_html` using Hostinger's backup facility or `mysqldump` with an interactive password prompt. Check the file is nonempty and restorable. Review `cd ~/kokilo-app && php artisan migrate:status` before approving migrations.
3. After schema reconciliation is approved, execute `KOKILO_BACKUP_FILE=/absolute/path/to/verified-backup.sql KOKILO_APPROVE_MIGRATIONS=1 KOKILO_APPROVE_SCHEMA_CONSOLIDATION=1 ~/kokilo-deploy.sh`. The script requires a backup less than 24 hours old, puts the application into maintenance, fast-forwards the branch, installs locked Composer packages without scripts/plugins, runs migrations, checks readiness, copies built and branding assets, caches Laravel, and reopens only when it previously put the application down. A failure leaves maintenance in place for investigation.
4. For initial accounting setup, first run `php artisan production:initialize-accounting --actor=ADMIN_EMAIL --dry-run --no-interaction` and review the chart and policies with an accountant. The confirmed command requires `--confirm --activate-usd --approve-usd --approve-period=YEAR`, where YEAR is the current application year. It initializes missing standard records and mappings, activates USD, creates or reuses an open annual period, and enables USD and SYP cashboxes and wallets. It does not create opening balances or exchange rates. Do not execute it until the owner and accountant explicitly approve all of those effects. Alternatively, the Super Admin setup wizard provides separate confirmations for standard setup, currency, period and treasuries. Choose and review the intended workflow before use.
5. Execute `php artisan production:check --strict-finance --no-interaction` and `php artisan queue:failed --no-interaction`. Verify HTTPS checkout, shipping, branding assets, and the one-minute `schedule:run` cron entry. Do not print `.env` or Telegram credentials in logs or support messages.

## Background processing on Hostinger

After deploying the new migration, keep `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, and `QUEUE_FAILED_DRIVER=database-uuids` in the private `.env`. In Hostinger Cron Jobs, configure exactly one entry to run each minute (replace `PHP_BIN` with the actual PHP 8.5 CLI path shown by `which php`):

```cron
* * * * * cd /home/USER/kokilo-app && /usr/bin/php artisan schedule:run --no-interaction >> /home/USER/kokilo-app/storage/logs/scheduler.log 2>&1
```

Replace `/home/USER` with the account's absolute home path and `/usr/bin/php` with `which php` output; the application must remain outside `public_html`. The scheduler invokes `background:run` in-process, without `proc_open`, under database-cache overlap locks. Do not also run a separate `queue:work` cron or daemon. Verify after two minutes with:

```bash
cd ~/kokilo-app
php artisan schedule:list --no-interaction
php artisan production:check --no-interaction
php artisan queue:failed --no-interaction
```

The admin page `/admin/background-tasks` provides private genuine XLSX and PDF report exports. The release includes `phpoffice/phpspreadsheet` 5.12.0 and `dompdf/dompdf` 3.1.6; run `composer check-platform-reqs --no-dev` on PHP 8.5 before enabling workers. XLSX is capped at 10,000 rows and PDF at 300 rows to bound shared-hosting memory. Generated exports are pruned after 30 days by the daily scheduler; task history remains. Use `DB_QUEUE_RETRY_AFTER=180` and ensure PHP CLI memory allows a 256 MB worker. Financial postings, stock changes, and payment commits stay synchronous.

For an **isolated local rebuild only**, create a dedicated MariaDB database unrelated to the application's `.env` database, set `DB_CONNECTION=mysql` and `DB_DATABASE=<isolated_database>` in the test process, verify the names differ, then run `php artisan migrate:fresh --force --no-interaction` followed by `php artisan test --compact`. Never reuse this command against business or production data.
