# CHECKPOINT: NB-SEO-09.7 — Autopilot execution safety and report retention

**Date:** 2026-12-07
**Tests:** 745 passed, 0 failed
**Branch:** master

---

## Commits in this session

| SHA | Message |
|-----|---------|
| `080f6aa` | feat(seo): NB-SEO-09 — autonomous SEO autopilot |
| `2771fd5` | fix(seo): NB-SEO-09.1 — fix Filament autopilot page rendering |
| `ce61daa` | fix(seo): NB-SEO-09.2 — report export fix and autopilot acceptance |
| `d0e6c98` | fix(seo): NB-SEO-09.3 — restore GSC data completeness and secure report downloads |
| `e38e0b7` | fix(seo): NB-SEO-09.4 — memory-efficient resumable GSC page-query import |
| `499b94f` | fix(seo): NB-SEO-09.5 — fix GSC coverage and autopilot candidate selection |
| `e937e02` | fix(seo): NB-SEO-09.6 — final autopilot diagnostics and execution readiness |
| *(this commit)* | fix(seo): NB-SEO-09.7 — autopilot execution safety and report retention |

---

## NB-SEO-09.6 — Root causes and fixes

### 1. P0 — dryRun() shows "Возможностей: 0" despite 35 pending in DB

**Root cause:** `SeoOpportunityAnalyzer::runScenariosForPage()` built `$base` without a `'status'` key. `AutopilotOpportunity::create($base)` persists to DB (DB column defaults to `'pending'`), but the **returned in-memory model** has `status = null` since the key was absent from the create array. `dryRun()` then filtered `$o->status === 'pending'` on the in-memory collection and got 0.

**Fix:** Added `'status' => 'pending'` to `$base` in `SeoOpportunityAnalyzer::runScenariosForPage()`. Now the in-memory model and DB both have `status = 'pending'` for non-blocked scenarios.

### 2. P0 — dryRun() shows flat 3-part notification instead of 7-point breakdown

**Fix:** `dryRun()` now computes per-scenario counts (`low_ctr`, `position_growth`, `keyword_gap`, `performance_drop`) and builds a 7-point notification. The count is NOT limited by `max_pages_per_day` — full picture shown. Scenario counts also saved to `metadata.scenario_counts` on the AutopilotRun.

### 3. P0 — Multiple dry-runs accumulate 'pending' opportunities in DB

**Root cause:** Each `dryRun()` call creates new DB records via `analyze()`, leaving them as `pending`. Future monitoring queries could be confused by stale pending records from many runs.

**Fix:** After counting, `dryRun()` bulk-updates all `run_id` opps to `status='blocked'` with `skip_reason='Предварительный анализ — не требует действий.'`. Cycle runs are unaffected (they create their own fresh records via `analyze()`).

### 4. P1 — SEO_OPPORTUNITIES.csv missing run_id column

**Fix:** `exportSeoOpportunities()` now selects `run_id` and adds it as column 2 ("ID запуска"). MANIFEST.json columnMap updated.

### 5. P1 — ANALYSIS_PROMPT.md false statement "всегда имеют меньше"

**Root cause:** The prompt said "GSC_PAGES и GSC_QUERIES всегда имеют меньше показов, чем GSC_DAILY" which is not always true (data above anonymity threshold can match).

**Fix:** Changed "всегда" to "как правило". Added clarifying note "Расхождение не означает ошибку."

### 6. P1 — ERRORS.csv only showed period-scoped errors

**Fix:** `exportErrorsStr()` now fetches ALL historical errors (removed `whereBetween` filter). Added `'Период'` column: `'текущий'` if within report period, `'исторический'` otherwise. Analyst can filter the column to see current-period issues only or full history. MANIFEST.json updated.

### 7. P1 — Entity mapping diagnostic: null count is now rows AND URLs

**Fix:** `gscCoverageStats()` already used `COUNT(DISTINCT page)` for `mapped_null`. Added `null_rows` = raw `COUNT(*)` for null entity rows (not distinct). `buildSummary()` now shows "null: X URL (Y строк)" — both numbers visible. Also added `recent_mapping_pct` = mapping % for the last 28 days.

### 8. P1 — Baseline reset mechanism

**Root cause:** The existing baseline was locked before the analysis period fix (NB-SEO-09.5). The owner needs to re-lock with corrected data.

**Fix:** Added `relockBaseline()` action to `SeoAutopilot` Filament page. Clears `baseline_date`/`baseline_stats`, then calls `AutopilotOrchestrator::lockBaseline()` which re-locks using `MAX(date)` from `gsc_daily_stats`. A "⟳ Базовые данные" button appears in the status bar only when a baseline exists.

---

## Owner actions after NB-SEO-09.6 Deploy

1. `php artisan migrate` (no new migrations in this release)
2. Click **"⟳ Базовые данные"** in the SEO Автопилот status bar to re-lock baseline with corrected data
3. Run **"🔍 Предварительный анализ"** — notification should now show correct opportunity counts
4. Regenerate ZIP report to get corrected ERRORS.csv (historical errors), SEO_OPPORTUNITIES.csv (run_id column), SUMMARY.md (null rows + recent mapping %)

> **Category URL slugs (separate):** `kaspi_categories.url_slug` is still NULL for all categories — the command `php artisan netbazar:generate-category-slugs` has never been run. Until then, GscUrlResolver cannot match `/catalog/{slug}` URLs and category pages remain unresolved. This is a data-population task, not a code fix.

---

## NB-SEO-09.5 — Root causes and fixes

### 1. GSC page_stats / query_stats capped at exactly 25000 rows

**Root cause:** `syncPages()` and `syncQueries()` used `fetchAllRows()` with the full 16-month date range. For the `['date', 'page']` and `['date', 'query']` dimensions over 16 months, the GSC Search Analytics API's internal aggregate result set is exhausted at ~25000 unique combinations. A second `startRow=25000` request returns 0 rows — not because the page is empty, but because the API's pre-computed sorted result set ends there. The ровно 25000 строк in both tables is the diagnostic indicator of this cap.

**Fix:** Refactored `syncPages()` and `syncQueries()` to use the same day-by-day streaming architecture built in NB-SEO-09.4 for page+query. Each calendar day is queried separately; the API's per-day result set is small and never hits the aggregate cap.

**Architecture:** Extracted generic `syncForDate()` and `syncForDateRange()` private helpers. `syncPageQueries()`, `syncPages()`, and `syncQueries()` all use `syncForDateRange()` — no code duplication. `fetchAllRows()` is kept for small-cardinality dimensions: `['date']`, `['date','country']`, `['date','device']`.

**New recovery commands:**
- `php artisan gsc:sync-page-stats --months=16` — re-imports page stats day-by-day, checkpoint-resumable
- `php artisan gsc:sync-query-stats --months=16` — re-imports query stats day-by-day, checkpoint-resumable

Checkpoint keys: `gsc_ps_ckpt_{id}` and `gsc_qs_ckpt_{id}` (30-day TTL, same contract as NB-SEO-09.4).

### 2. URL entity mapping — existing stale null rows

**Root cause:** Rows imported before NB-SEO-09.3 (before Satu URL and SKU fallback were added) have `entity_type=NULL` even for URLs the resolver can now handle. 3632/3787 unresolved rows from the initial sync remain null.

**Fix:** Added `GscSyncService::remapEntities()` — pure DB operation that re-runs GscUrlResolver on all `gsc_page_stats` rows with `entity_type IS NULL`, batched in 500-row chunks to avoid memory issues.

**New command:** `php artisan gsc:remap-entities`

### 3. Analysis period uses `today - 2` instead of last available GSC date

**Root cause:** `SeoOpportunityAnalyzer::analyze()` set `$dateTo = Carbon::today()->subDays(2)`. When GSC data lags more than 2 days (common on Mondays and after weekends), the full 28-day analysis window falls partially outside actual data. With `dateTo = 2026-12-05` but GSC data ending `2026-12-04`, the effective window is 27 data-days rather than 28.

**Fix:** `$dateTo` is now `MAX(date)` from `gsc_daily_stats`. Falls back to `today - 2` if the table is empty. Ensures the analysis window always sits inside available data.

### 4. Category name empty in SEO_PRODUCTS.csv

**Root cause:** `exportSeoProducts()` joined `kaspi_categories` via `products.source_category_id`. The `products.source_category_id` column references `source_categories.id` (a string slug), NOT `kaspi_categories.id`. The join never matched.

**Fix:** Replaced with a correlated subquery through the `product_kaspi_categories` junction table:
```sql
(SELECT kc.name FROM product_kaspi_categories pkc
 JOIN kaspi_categories kc ON kc.id = pkc.category_id
 WHERE pkc.sku = p.sku LIMIT 1) as category_name
```

### 5. Product count in SEO_CATEGORIES.csv used wrong table

**Root cause:** Subquery `SELECT COUNT(*) FROM products WHERE source_category_id = kco.category_id` — same wrong join as above; `source_category_id` doesn't reference `kaspi_categories`.

**Fix:** `SELECT COUNT(*) FROM product_kaspi_categories WHERE category_id = kco.category_id`

### 6. GSC_PAGES / GSC_QUERIES lacked daily granularity

**Root cause:** `exportGscPages()` and `exportGscQueries()` grouped all history into one row per URL/query, losing the temporal dimension. This prevented analysts from detecting trends and comparing time periods.

**Fix:** Changed to daily-granular export — one row per `(date, page)` or `(date, query)`. `gsc_page_stats` and `gsc_query_stats` already store data at daily granularity; no aggregation needed. Same change applied to `GSC_QUERY_PAGE.csv`. Column headers updated (`Дата` as first column); MANIFEST.json columnMap updated.

### 7. Stale "running" sync log after OOM/timeout

**Root cause:** An OOM crash from the original page+query sync left a sync log with `status='running'` and no `completed_at`. This appeared as an active sync in the admin logs.

**Fix:** Added `GscSyncService::markStaleSyncLogs()` — marks any `running` logs older than `LOCK_TTL` (2 hours) as `interrupted` with an explanatory error message. Called at the start of `runSync()` and `runStandaloneSync()`. Logs are NOT deleted — history is preserved.

### 8. Daily GSC sync missing from scheduler

**Root cause:** `routes/console.php` had no schedule for GSC incremental sync. Data was only updated manually via the admin panel "Запустить синхронизацию" button.

**Fix:**
- Created `app/Console/Commands/GscIncrementalSync.php` — wraps `runIncrementalSync()`, exits gracefully if no active setting
- Added to scheduler: `gsc:sync-incremental` daily at 02:00 with `withoutOverlapping(60)->runInBackground()`

---

## Changes summary

| File | Type | Change |
|------|------|--------|
| `app/Services/Gsc/GscSyncService.php` | Modified | Day-by-day for pages+queries; generic helpers; recovery methods; stale log cleanup |
| `app/Console/Commands/GscSyncPageStats.php` | New | Recovery for gsc_page_stats |
| `app/Console/Commands/GscSyncQueryStats.php` | New | Recovery for gsc_query_stats |
| `app/Console/Commands/GscIncrementalSync.php` | New | Daily scheduler trigger |
| `app/Console/Commands/GscRemapPageEntities.php` | New | Entity re-resolution (no API) |
| `app/Services/Autopilot/SeoOpportunityAnalyzer.php` | Modified | Use MAX(date) as dateTo |
| `app/Services/Autopilot/WeeklyReportExporter.php` | Modified | Category join fix, product_count fix, daily GSC granularity |
| `routes/console.php` | Modified | Daily gsc:sync-incremental at 02:00 |
| `tests/Feature/GscSyncServiceTest.php` | Modified | 8 new tests (699→707) |

---

## Tests added (`tests/Feature/GscSyncServiceTest.php`)

8 new tests (699 → 707 total):
1. `test_sync_pages_sends_single_day_requests` — each page-stats API call spans exactly one day
2. `test_sync_queries_sends_single_day_requests` — each query-stats API call spans exactly one day
3. `test_stale_running_sync_log_is_marked_interrupted` — stale running log cleaned up at next sync start
4. `test_page_stats_recovery_uses_checkpoint` — checkpoint cleared on successful page-stats recovery
5. `test_query_stats_recovery_uses_checkpoint` — checkpoint cleared on successful query-stats recovery
6. `test_remap_entities_resolves_null_rows` — remapEntities() resolves resolvable URLs, skips unknowns
7. `test_opportunity_analyzer_uses_last_available_gsc_date` — dateTo = MAX(date) from gsc_daily_stats
8. `test_incremental_sync_is_scheduled` — gsc:sync-incremental present in Laravel scheduler

**Modified test:**
- `test_sync_requests_second_page_when_first_is_full` — updated to use PQ_PAGE_SIZE (1000) instead of ROW_LIMIT (25000) since syncQueries() now uses day-by-day with 1000-row pages

---

## Owner actions after Deploy

1. `php artisan migrate` (no new migrations in NB-SEO-09.5)
2. Mark stale log manually if needed (or just wait — `markStaleSyncLogs()` runs on next sync)
3. `php artisan gsc:sync-page-stats --months=16` — re-import page stats day-by-day (recovers from 25K cap)
4. `php artisan gsc:sync-query-stats --months=16` — re-import query stats day-by-day (recovers from 25K cap)
5. `php artisan gsc:remap-entities` — resolve entity mapping for null rows (no API calls, fast)
6. Regenerate ZIP report via SEO Автопилот → Отчёты (new daily granularity, correct category names)
7. Run «Предварительный анализ» to verify candidate count has improved

**Recovery command pattern** (same as page+query):
```
php artisan gsc:sync-page-stats --months=16
# If interrupted, re-run without --reset to resume from checkpoint
php artisan gsc:sync-query-stats --months=16
```

## Статус браузерной проверки

**BLOCKED** — нет доступа к запущенному браузеру и dev-серверу в данном окружении.

---

# CHECKPOINT: NB-SEO-09.4 — Memory-efficient resumable GSC page-query import

**Date:** 2026-12-06
**Tests:** 699 passed, 0 failed
**Branch:** master

---

## Commits in this session

| SHA | Message |
|-----|---------|
| `080f6aa` | feat(seo): NB-SEO-09 — autonomous SEO autopilot |
| `2771fd5` | fix(seo): NB-SEO-09.1 — fix Filament autopilot page rendering |
| `ce61daa` | fix(seo): NB-SEO-09.2 — report export fix and autopilot acceptance |
| `d0e6c98` | fix(seo): NB-SEO-09.3 — restore GSC data completeness and secure report downloads |
| *(this commit)* | fix(seo): NB-SEO-09.4 — memory-efficient resumable GSC page-query import |

---

## NB-SEO-09.4 — Root cause and fix

### OOM: `Allowed memory size of 134217728 bytes exhausted`

**Root cause:** `fetchAllRows()` accumulates ALL API pages in a single PHP array before returning. For `['date', 'page', 'query']` over 16 months, this can reach tens of millions of rows (1000 pages × 100 queries/day × 480 days) → hundreds of MB.

**Fix strategy:** Process one calendar day per loop iteration. Each day's API pages are streamed directly to the DB and freed before the next fetch. Peak memory per iteration ≤ `PQ_PAGE_SIZE × ~200 bytes = ~200 KB`.

### Changes

**`app/Services/Gsc/GscSyncService.php`**
- Added constants `PQ_PAGE_SIZE = 1000`, `PQ_UPSERT_SIZE = 500`, `PQ_CKPT_TTL = 2592000`
- Rewrote private `syncPageQueries()` — day-by-day loop, checkpoint support, progress callback
- Added private `syncPageQueriesForDate()` — single-day stream: one API page fetched, upserted, freed before the next
- Updated `runPageQuerySync()` — added `$pageSize`, `$resume`, `$progress` params; checkpoint reset on `$resume=false`
- Added private `pqCheckpointKey(int $settingId)` — cache key `gsc_pq_ckpt_{id}`
- Checkpoint is scoped to standalone recovery (`useCheckpoint=true`); regular `runSync()` path uses `useCheckpoint=false` to avoid cross-contamination with the daily incremental sync

**`app/Console/Commands/GscSyncPageQueries.php`**
- Added `--page-size=1000` option
- Added `--reset` option (clears checkpoint)
- Added progress output: date | saved | total | peak MB

### Memory analysis of other sync methods

| Method | Dimensions | Max rows (16 months) | Risk |
|--------|-----------|----------------------|------|
| `syncDaily` | `['date']` | ~480 | None |
| `syncCountries` | `['date','country']` | ~4800 | None |
| `syncDevices` | `['date','device']` | ~1440 | None |
| `syncPages` | `['date','page']` | ~50K | Low — initial sync ran without OOM |
| `syncQueries` | `['date','query']` | ~50K | Low — initial sync ran without OOM |
| `syncPageQueries` | `['date','page','query']` | Millions | **Fixed** — was OOM cause |

`syncPages` and `syncQueries` still use `fetchAllRows()` but the initial sync at d0e6c98 completed successfully, confirming they are within memory limits for this site. Future-proofing them is out of scope per NB-SEO-09.4 constraints.

### Checkpoint resume logic

- Key: `gsc_pq_ckpt_{setting_id}` in cache (array store / 30-day TTL)
- Written: after each successfully processed day
- Read: at the start of `syncPageQueries()` to resume from `checkpoint + 1 day`
- Cleared: after successful completion of full range
- Preserved: on exception (crash/OOM) — next run with `--resume` continues from last good day
- Reset: `--reset` clears checkpoint before starting

### Recovery command (for production after Deploy)

```
php artisan gsc:sync-page-queries --months=16
```

If interrupted, resume without `--reset`. Check peak memory in output — target < 100 MB.

### Tests added (`tests/Feature/GscSyncServiceTest.php`)

8 new tests (691 → 699 total):
1. `test_page_query_sync_sends_single_day_api_requests` — structural: each API call spans exactly one day
2. `test_page_query_sync_paginates_within_a_single_day` — pagination within a day, all rows saved
3. `test_page_query_sync_saves_checkpoint_after_each_day` — checkpoint cleared on success
4. `test_page_query_sync_resumes_from_checkpoint` — pre-seeded checkpoint skips prior days
5. `test_page_query_sync_reset_clears_checkpoint` — `--reset` processes all days
6. `test_page_query_sync_preserves_checkpoint_on_failure` — checkpoint NOT cleared on API failure
7. `test_page_query_sync_stores_zero_click_rows` — 0 clicks / 42 impressions saved correctly
8. `test_page_query_sync_upsert_is_idempotent` — re-import updates rows, no duplicates

**Carbon/cache TTL note (test infrastructure):** Laravel's array cache driver uses `Carbon::now()->getTimestamp()` for TTL checks. Any cache assertion that runs after `Carbon::setTestNow()` reset must read the cache value BEFORE resetting, otherwise entries appear expired.

---

## NB-SEO-09.3 — Root causes and fixes

### 1. ZIP download 404

**Root cause:** `AutopilotReport::downloadUrl()` used `Storage::url($file_path)` which returns a public URL (`/storage/autopilot_reports/...`). Files are stored on the private `local` disk at `storage/app/private/autopilot_reports/...`. Public URL results in HTTP 404.

**Fix:**
- Created `app/Http/Controllers/AutopilotReportDownloadController.php` — streams file from private disk with admin auth check, path traversal protection (`..` or leading `/` rejected), existence check, `download_count` increment
- Added route: `GET /admin/reports/{id}/download` with `auth` middleware → `route('admin.reports.download', $id)`
- Updated `AutopilotReport::downloadUrl()` → `route('admin.reports.download', $this->id)`
- Updated `renderReportsTable()` download link to use the new route

### 2. GSC data discrepancy (pages 265 vs daily 2433 impressions)

**Root cause:** This is **штатное поведение Google Search Console**, не баг импорта.

- `gsc_daily_stats` (dimensions: `['date']`) → property-level aggregate, includes ALL impressions
- `gsc_page_stats` (dimensions: `['date', 'page']`) → GSC filters out pages below privacy/threshold cutoffs; impressions for low-traffic pages are suppressed at the API level
- **No click>0 filter exists in import code** — zero-click rows ARE stored when GSC returns them. The discrepancy is caused by GSC's own aggregation rules, not by the import pipeline.

**Action required:** None. Discrepancy is documented in ANALYSIS_PROMPT.md.

### 3. gsc_page_query_stats пуста (page+query данные недоступны)

**Root cause:** `GscSyncService::runSync()` calls 5 sync methods but **never called `syncPageQueries()`**. The `gsc_page_query_stats` table was created in migration 000017 but was never populated.

**Fix:**
- Added `syncPageQueries()` to `GscSyncService` (dimensions: `['date','page','query']`)
- `runSync()` now calls `syncPageQueries()` as the 6th step (all future incremental+full syncs will populate it)
- Created migration `000021` to add UNIQUE constraint on `(gsc_setting_id, date, page, query)` with VARCHAR(400)/VARCHAR(200) to fit MySQL key size limits
- Added `runPageQuerySync()` public method for standalone recovery
- Created Artisan command `gsc:sync-page-queries` for owner to recover historical data

**Owner action:** After Deploy, run:
```
php artisan gsc:sync-page-queries --months=16
```

### 4. Сопоставление URL 4% (entity mapping)

**Root cause:** Two issues:
1. **GscUrlResolver didn't handle Satu legacy URLs** (`/p{id}-{slug}.html`) — these appeared in the initial 16-month sync but resolved to `entity_type=null`
2. **GscUrlResolver only tried `url_slug` for `/product/` URLs** — products without url_slug (accessed as `/product/{sku}`) also got `entity_type=null`
3. **Historical scale:** `checkEntityMapping()` counts distinct URLs across all 16 months of history. The initial sync contained many different page+date combinations. Even if 35/43 recent URLs are mapped, the full 16-month history may have 500+ distinct URLs with many null-entity rows from before url_slugs were generated.

**Fix:**
- Added Satu URL pattern to `GscUrlResolver`: `/p{satuId}-{slug}.html` → lookup in `satu_product_redirects` → product SKU
- Added SKU fallback for `/product/{val}`: tries `sku` column directly when `url_slug IS NULL` (products that never got a slug use SKU as their canonical URL per `SatuRedirectController` logic)
- Mapping % shown separately for all history vs recent period in SUMMARY.md

**Note:** Unmapped historical rows from before url_slug generation will NOT be retroactively fixed. Future incremental syncs will resolve NEW rows correctly. Old rows can be re-synced with `php artisan gsc:sync-page-queries`.

### 5. WeeklyReportExporter — исторические данные и состав

**Root cause:** All GSC exports were filtered to `whereBetween($periodFrom, $periodTo)`. The spec requires historical CSVs to contain full accumulated data.

**Fixes:**
- `GSC_DAILY.csv` → full history (all dates, ordered)
- `GSC_PAGES.csv` → full history, grouped by URL, with `date_min`/`date_max` columns
- `GSC_QUERIES.csv` → full history, grouped by query, with date range
- `GSC_QUERY_PAGE.csv` → new file, from `gsc_page_query_stats` (full history, grouped)
- `GSC_COUNTRIES.csv`, `GSC_DEVICES.csv`, `GSC_LOGS.csv` → full history
- `SEO_REVISIONS.csv` → full history (was period-filtered), now includes `old_value`, `new_value`, `changed_by`
- Added `SEO_OPPORTUNITIES.csv` — from `autopilot_opportunities` (all history)
- Added `SEO_MONITORING.csv` — from `autopilot_monitoring` with all checkpoints

**Enhanced exports:**
- `SEO_PRODUCTS.csv`: +URL slug, +публичный URL, +бренд, +доступность, +категория, +autopilot exclusion flag
- `SEO_CATEGORIES.csv`: +URL slug, +публичный URL, +родительская категория, +seo_text, +кол-во товаров
- `SEO_REVISIONS.csv`: +old_value, +new_value, +changed_by

**ZIP now contains 20 files** (was 17):

| Файл | Охват |
|------|-------|
| SUMMARY.md | Период отчёта |
| ANALYSIS_PROMPT.md | Полное задание для ChatGPT/Claude (замена заглушки 162 байт) |
| SETTINGS.json | Текущие настройки |
| GSC_DAILY.csv | Полная история |
| GSC_PAGES.csv | Полная история, агрегировано по URL |
| GSC_QUERIES.csv | Полная история, агрегировано по запросу |
| GSC_QUERY_PAGE.csv | Полная история (новый файл, пуст до восстановления) |
| GSC_COUNTRIES.csv | Полная история |
| GSC_DEVICES.csv | Полная история |
| GSC_LOGS.csv | Последние 200 синхронизаций |
| SEO_PRODUCTS.csv | Полная история (расширен) |
| SEO_CATEGORIES.csv | Полная история (расширен) |
| SEO_REVISIONS.csv | Полная история с old/new values |
| SEO_PAGES.csv | Статические страницы |
| SEO_BATCHES.csv | Период отчёта |
| SEO_OPPORTUNITIES.csv | Все возможности (новый файл) |
| SEO_MONITORING.csv | Все контрольные точки (новый файл) |
| AI_USAGE.csv | Период отчёта |
| ERRORS.csv | Период отчёта |
| MANIFEST.json | format_version 2.0 + диапазоны дат + completeness |

### 6. ANALYSIS_PROMPT.md — был заглушкой 162 байт

**Root cause:** `exportAnalysisPrompt()` returned only the system prompt text (or placeholder). The spec requires a full independent analysis task.

**Fix:** Replaced with a 9-section analysis task including: проверку качества данных, анализ динамики, эффективности изменений, перспективных запросов, ошибок алгоритма, расходов AI, проверку гипотез о нулевом результате, рекомендации по периоду и моделям.

### 7. MANIFEST.json — обновлён до формата 2.0

Добавлено: `format_version`, `domain`, `scope` (full_history/period), `date_range`, `complete`, `columns`, `notes` (для пустых исторических файлов).

### 8. Новые тесты (13 новых, итого 691)

| Тест | Покрытие |
|------|----------|
| `test_gsc_sync_imports_zero_click_rows` | Строки с clicks=0, impressions>0 сохраняются |
| `test_gsc_page_query_stats_table_exists_and_has_correct_schema` | Схема таблицы |
| `test_gsc_sync_service_has_sync_page_queries_method` | Метод восстановления существует |
| `test_gsc_url_resolver_handles_satu_product_url` | Satu URL → product SKU |
| `test_gsc_url_resolver_handles_product_by_sku_fallback` | Fallback SKU (только для url_slug=NULL) |
| `test_gsc_url_resolver_returns_null_for_unknown_url` | Неизвестный URL → null |
| `test_weekly_report_exporter_zip_contains_all_required_files` | Полный состав 20 файлов |
| `test_weekly_report_manifest_has_format_version_2` | MANIFEST.json v2.0 |
| `test_autopilot_report_download_requires_auth` | Неавторизованный → не 200 |
| `test_autopilot_report_download_returns_zip_for_authed_user` | Авторизованный → 200 + application/zip |
| `test_autopilot_report_download_rejects_path_traversal` | `../..` → 400 |
| `test_seo_revisions_export_includes_old_and_new_values` | Схема seo_revisions |
| `test_analysis_prompt_md_is_not_a_stub` | ANALYSIS_PROMPT.md > 500 байт, содержит GSC_DAILY |

---

## Миграции после Deploy

```
php artisan migrate
```

Новые миграции:
- `2026_12_06_000020_create_failed_jobs_table` (из NB-SEO-09.2)
- `2026_12_06_000021_add_unique_to_gsc_page_query_stats`

## Действия владельца после Deploy

1. `php artisan migrate`
2. `php artisan gsc:sync-page-queries --months=16` — восстановление page+query данных (займёт несколько минут, читает GSC API за 16 месяцев)
3. Перегенерировать ZIP-отчёт через страницу SEO Автопилот → вкладка «Отчёты» — новый архив будет содержать полную историю и `GSC_QUERY_PAGE.csv`
4. Запустить «Предварительный анализ» для проверки актуального числа кандидатов

## Статус браузерной проверки

**BLOCKED** — нет доступа к запущенному браузеру и dev-серверу в данном окружении.

---



## NB-SEO-09.2 — What was fixed

### A. `failed_jobs` table missing (migration `2026_12_06_000020`)

**Root cause:** `config/queue.php` uses `driver = 'database-uuids'` pointing to `failed_jobs` table, but that table had no migration. When `GenerateAutopilotReportJob` called `$this->fail($e)` on error, Laravel tried to write to the missing table, causing `SQLSTATE[42S02]: Base table 'failed_jobs' doesn't exist`.

**Fix:** Created `2026_12_06_000020_create_failed_jobs_table.php` with the standard `database-uuids` schema (`uuid UNIQUE`, `connection`, `queue`, `payload`, `exception`, `failed_at`).

### B. `WeeklyReportExporter` SQL errors and limits

**Root cause 1:** `exportSeoBatches()` queried columns `name` and `total` which don't exist. Actual columns: `filter_description`, `total_items`.

**Root cause 2:** `exportErrors()` computed `$allRows` correctly-mapped but then discarded it, writing raw DB objects with wrong column names.

**Root cause 3:** Arbitrary `LIMIT 100` on batches, `LIMIT 2000` on queries, `LIMIT 1000` on pages — inappropriate for historical/full exports.

**Fixes:**
- Fixed `exportSeoBatches()` columns to `filter_description`, `total_items`
- Fixed `exportErrors()` to use proper source/entity/message/date mapping
- Added `writeLazyCsv()` helper for streaming large exports (no limit)
- Converted 6 large exports to `->lazy()`: GSC_PAGES, GSC_QUERIES, SEO_PRODUCTS, SEO_CATEGORIES, SEO_REVISIONS, SEO_BATCHES
- Manifest now reads from files on disk (not from in-memory strings) for correctness with large files
- `endOfDay()` added to all `periodTo` range queries (was missing)

### C. UI fixes (SeoAutopilot page)

| Fix | Detail |
|-----|--------|
| Page title | Added `getTitle()` → 'SEO Автопилот' (was derived as "Seo Autopilot") |
| Navigation group | Added `getNavigationGroup()` → 'SEO и продвижение' |
| KPI Оптимизировано | Changed from monthly to last 7 days |
| KPI AI расходы | Changed from monthly to last 7 days |
| Положительная динамика | Shows "Нет данных" when no monitored items (was "0%") |
| Status bar | Shows pages_analyzed, opportunities_found, entity mapping warning, UTC note on run_time |
| Reports table | Fixed text colors for light background (dark text instead of near-white) |
| Failed report error | Strips server paths before displaying (regex removes /path/to/file.php patterns) |

### D. Предварительный анализ (dry run)

Added `dryRun()` Livewire action + "🔍 Предварительный анализ" button in status bar.

- Works when autopilot is **disabled**
- Runs `GscDataSuitabilityChecker` + `SeoOpportunityAnalyzer`
- Zero OpenAI calls, zero publishing, zero budget spend
- Creates `type='analysis'` run in `autopilot_runs` for history
- Shows notification: "Возможностей: N. Защищённых успешных: M."
- Shows entity mapping warning if mapping < 30%

### E. Diagnostics improvement

`AutopilotOrchestrator::runDailyCycle()` now stores `entity_mapping` in run metadata (alongside existing `data_warnings`, `available_days`). The status bar reads and displays it, flagging low mapping as a potential cause for 0 optimizations.

### F. Tests added (6 new, 678 total)

| Test | Coverage |
|------|----------|
| `test_weekly_report_exporter_generates_zip_with_empty_autopilot_history` | Full ZIP generation, status=ready |
| `test_weekly_report_exporter_uses_correct_batches_columns` | Schema verification for seo_generation_batches |
| `test_failed_jobs_migration_exists` | Migration recorded + table exists |
| `test_failed_jobs_table_has_uuid_column` | Table schema (uuid, payload, exception, failed_at) |
| `test_dry_run_analysis_works_when_autopilot_disabled` | dryRun accessible when autopilot off |
| `test_dry_run_does_not_dispatch_ai_requests` | Zero HTTP calls during analysis-only run |

---

## Autopilot cycle diagnostic: first run (0 optimizations)

The first production run on 2026-12-06 found 0 optimizations. Confirmed causes to investigate after Deploy:

1. **Entity mapping** — if `gsc_page_stats.entity_type` is NULL for most pages, `SeoOpportunityAnalyzer` finds 0 candidates (requires `entity_type IN ('product','category')`). Check entity mapping % in the new status bar after next run.

2. **Impressions threshold** — Scenario A requires ≥100 impressions per page (28 days). With 236 total site clicks, most individual pages get <50 impressions and won't qualify.

3. **"Successful" protection** — Pages at position ≤10 with CTR > expected×1.2 are blocked. With average position 8.8, many pages may be classified as "successful".

**Action:** Use "Предварительный анализ" button to run analysis without enabling autopilot. The notification will show how many candidates are found.

## Migrations to run after Deploy

```
php artisan migrate
```

Migrations: `000019` (autopilot tables, if not yet run) + `000020` (failed_jobs).

---

## NB-SEO-09 — What was built

### A. Database (1 migration, 6 tables)

Migration: `2026_12_06_000019_create_autopilot_tables.php`

| Table | Purpose |
|-------|---------|
| `autopilot_settings` | Single-row config (on/off, models, budgets, thresholds, schedule) |
| `autopilot_runs` | Per-cycle run log (queued→running→completed/failed) |
| `autopilot_opportunities` | Pages identified by analysis (5 scenarios) |
| `autopilot_optimizations` | AI-generated SEO changes with full provenance |
| `autopilot_monitoring` | 7/14/28/56-day effectiveness checkpoints per optimization |
| `autopilot_reports` | Weekly ZIP archive metadata + download links |

### B. 6 Models

- `AutopilotSetting` — `current()`, `isEnabled()`, `resolvedModel()`, `resolvedQualityModel()`, `isExcluded()`
- `AutopilotRun` — `markRunning()`, `markCompleted()`, `markFailed()`
- `AutopilotOpportunity` — `markProcessing()`, `markOptimized()`, `markSkipped()`, `markBlocked()`
- `AutopilotOptimization` — with AI provenance fields (model, role, tokens, cost, prompt version)
- `AutopilotMonitoring` — `pendingCheckpoints()`, `daysSinceOptimization()`
- `AutopilotReport` — `markReady()`, `markFailed()`, `downloadUrl()`

### C. 8 Services (`app/Services/Autopilot/`)

| Service | Responsibility |
|---------|---------------|
| `GscDataSuitabilityChecker` | Pre-flight: data ranges, entity mapping, "no previous period" diagnosis |
| `SeoOpportunityAnalyzer` | 5 scenarios: low_ctr, position_growth, keyword_gap, performance_drop, successful |
| `AutopilotAiOptimizer` | OpenAI call with **separate prompt+model** (autopilot-1.0, independent of mass-gen) |
| `SeoChangeValidator` | Structure, lengths, forbidden phrases, HTML injection, keyword stuffing |
| `AutopilotPublisher` | Version-conflict check, publish to live SEO, SeoRevision records, monitoring creation |
| `EffectivenessMonitor` | 7/14/28/56-day checkpoint queries, positive/neutral/negative status |
| `WeeklyReportExporter` | 17-file ZIP (SUMMARY.md + 6 GSC CSV + 5 SEO CSV + AI_USAGE + ERRORS + SETTINGS + MANIFEST + ANALYSIS_PROMPT) |
| `AutopilotOrchestrator` | Coordinates full daily cycle: check → analyze → optimize → publish → monitor |

### D. 2 Jobs

- `RunAutopilotCycleJob` — daily cycle, Cache::lock prevents duplicates, timeout=540s
- `GenerateAutopilotReportJob` — weekly report generation, uniqueId by period_to date

### E. Filament page: SEO Автопилот

Located at: `app/Filament/Pages/SeoAutopilot.php`
Navigation: rocket icon, sort=40

**4 KPI cards:** Оптимизировано (месяц), Положительная динамика %, AI расходы (месяц), Страниц в мониторинге

**Status bar:** On/off indicator, run_time, last run summary, baseline date, "Запустить сейчас" button

**3 tabs:**
- Последние изменения — table of recent optimizations with model, status, cost
- Эффективность — monitoring table with baseline vs cp14/cp28/cp56 click deltas (color-coded)
- Отчёты — ZIP generation controls + download table

**Collapsible settings block:**
- General: on/off, run_time, analysis period, max pages/day, min days between changes, scope toggles
- Analysis thresholds: min impressions per scenario, CTR threshold, position range, decline weeks
- AI model settings: primary model (text, any name), quality model (text, optional), enable quality toggle, max_tokens/timeout/retries
- Budget: daily/monthly autopilot budget ($), max per optimization ($) — all within global AI budget
- Weekly report: enabled, day, time
- Custom system prompt (overrides built-in autopilot prompt)

### F. Amendment (AI model independence + scaling control)

All requirements from the amendment are addressed:

1. **Independent model settings** — `ai_model` and `ai_model_quality` are free-text fields in `autopilot_settings`, never tied to mass-generation model. `resolvedModel()` falls back to `SeoAiSetting.model` only if `ai_model` is null.

2. **Budget controls** — `daily_budget_usd`, `monthly_budget_usd`, `max_cost_per_optimization` in `autopilot_settings`. All autopilot AI costs are recorded in `ai_usage_logs` with `entity_type = 'autopilot-product'` or `'autopilot-category'` — counted inside global AI budget but filterable separately.

3. **Effectiveness scaling (4 checkpoints)** — 7/14/28/56 days in `autopilot_monitoring`. Baseline locked in when autopilot is first enabled.

4. **Per-optimization AI provenance** — `autopilot_optimizations` stores: `ai_model`, `ai_model_role` (primary/quality), `ai_prompt_version`, `ai_input_tokens`, `ai_output_tokens`, `ai_cost_usd`. `AutopilotAiOptimizer::PROMPT_VERSION = 'autopilot-1.0'` ≠ `OpenAiSeoProvider::PROMPT_VERSION = '3.0'`.

5. **Model comparison data** — All optimizations record which model tier was used. Weekly report exports `AI_USAGE.csv` with per-model breakdown.

6. **Scaling recommendations** — `EffectivenessMonitor::buildScalingRecommendations()` generates text recommendations included in `SUMMARY.md` and stored in `autopilot_reports.scaling_recommendations`. System cannot autonomously increase limits.

7. **UI** — All settings in one collapsible block on the SEO Автопилот page. No extra pages or menu items.

### G. Scheduler

`routes/console.php` — two new `Schedule::call()` entries, both `everyMinute()`:
- `autopilot-daily-trigger` — fires when `is_enabled=true` AND `now()->format('H:i') === run_time`
- `autopilot-weekly-report-trigger` — fires on matching day + time from settings

### H. Tests: 41 new tests (670 total)

| Group | Tests |
|-------|-------|
| AutopilotSetting | 7 |
| GscDataSuitabilityChecker | 4 |
| SeoOpportunityAnalyzer | 5 |
| SeoChangeValidator | 5 |
| AutopilotPublisher | 3 |
| EffectivenessMonitor | 4 |
| AutopilotRun lifecycle | 2 |
| Orchestrator | 2 |
| Jobs | 2 |
| Budget | 2 |
| AutopilotReport | 2 |
| Prompt isolation | 2 (prompt version separation + entity_type prefix in logs) |

---

## Architecture decisions

### Prompt isolation
AutopilotAiOptimizer has its own JSON schema (adds `action`, `skip_reason`, `optimization_reason`, `query_integration` fields). The AI can return `action="skip"` if current SEO is already optimal — this is recorded as `status='rejected'` with `rejection_reason='AI счёл текущее SEO оптимальным'`.

### Version-conflict detection
AutopilotPublisher snapshots current SEO before creating the optimization record. At publish time, it compares the current DB state against that snapshot. If mismatch (manual edit happened), it rejects with `rejection_reason='Конфликт версий'`.

### Entity exclusion
Owner can set `excluded_entity_keys = ["product:SKU123", "category:456"]` in settings. The analyzer filters these before analysis, not after.

### Not optimized (by design)
- entity_type = null (unresolved URLs)
- Pages identified as "successful" (high CTR + good position) → blocked with `protect_successful_pages`
- Recently changed pages (within `min_days_between_changes`)
- Explicitly excluded entities

---

## Migrations to run after Deploy

| Migration | Action |
|-----------|--------|
| `2026_12_06_000018_add_unique_constraints_to_gsc_tables` | UNIQUE indexes (from 08.1.1) |
| `2026_12_06_000019_create_autopilot_tables` | 6 new autopilot tables |

```bash
php artisan migrate
```

---

## After Deploy: initial setup

1. Navigate to `/admin/seo-autopilot`
2. Expand "Настройки SEO Автопилота"
3. Set `ai_model` (or leave blank to use the same model as mass generation)
4. Set budget limits if desired
5. Set `max_pages_per_day` = 1–3 for initial testing
6. Enable autopilot → baseline stats are locked in automatically
7. Wait for first run at `run_time` (or click "Запустить сейчас")
8. Check "Последние изменения" tab for results

**Important:** Autopilot starts in disabled state (`is_enabled=false`). No optimization runs until explicitly enabled by the owner.
