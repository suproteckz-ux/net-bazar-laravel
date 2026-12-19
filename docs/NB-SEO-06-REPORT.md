# NB-SEO-06 Report — SEO Module Modernisation

**Branch:** `codex/seo-06`  
**Date:** 2026-12-19  
**Tests:** 799 passed, 0 failed

---

## 1. Root Cause Analysis

| Issue | Root Cause | Fix |
|---|---|---|
| Only 6 pages optimised/cycle | `max_pages_per_day` defaulted to 5; UI clamped to `min(20,…)` | Default → 50; UI clamp → 500 |
| No primary SEO pipeline | No mechanism to scan products without SEO | `PrimarySeoPipelineService` + scheduler |
| No sitemap submission | `GscApiClient` had no sitemap PUT endpoint | `submitSitemap()` + `SitemapSubmissionService` |
| No technical SEO audit | No audit component existed | `TechnicalSeoAuditService` (10 checks) + Filament page |
| `SeoOpportunityAnalyzer` processed only 500 pages | Hard-coded limit | Increased to 2 000 |

---

## 2. New Files

### Migrations

| File | Purpose |
|---|---|
| `database/migrations/2026_12_19_000026_extend_autopilot_settings_add_primary_seo.php` | Adds 10 columns to `autopilot_settings`; bumps `max_pages_per_day` default from 5 → 50 |
| `database/migrations/2026_12_19_000027_create_primary_seo_discovery_runs_table.php` | Creates `primary_seo_discovery_runs` and `sitemap_submission_logs` tables |
| `database/migrations/2026_12_19_000028_create_technical_seo_audits_table.php` | Creates `technical_seo_audits` table |

### Models

| File | Purpose |
|---|---|
| `app/Models/PrimarySeodiscoveryRun.php` | Tracks each discovery cycle (found / dispatched / skipped) |
| `app/Models/SitemapSubmissionLog.php` | Tracks GSC sitemap submission attempts |
| `app/Models/TechnicalSeoAudit.php` | Stores full technical audit results (10 checks, JSON) |

### Services

| File | Purpose |
|---|---|
| `app/Services/Seo/PrimarySeoPipelineService.php` | Cursor-based catalog scan for products needing SEO; dispatches `GenerateProductSeoJob`; respects `daily_primary_limit` |
| `app/Services/Seo/TechnicalSeoAuditService.php` | Runs 10 technical SEO checks (robots.txt, sitemap, HTTPS, canonical, structured data, OG, URL slugs, SEO coverage, slug coverage, domain consistency) |
| `app/Services/Gsc/SitemapSubmissionService.php` | Wraps `GscApiClient::submitSitemap()`; records `SitemapSubmissionLog` |

### Jobs

| File | Unique ID | Purpose |
|---|---|---|
| `app/Jobs/DiscoverProductsForPrimarySeoJob.php` | `primary-seo-discovery-{date}` | Triggers `PrimarySeoPipelineService::runDiscovery()` |
| `app/Jobs/DetectNewProductsJob.php` | — | Triggers `runNewProductDetection()` for products imported in last 2 h |
| `app/Jobs/RunTechnicalSeoAuditJob.php` | `tech-seo-audit-{date}` | Triggers `TechnicalSeoAuditService::run()` |
| `app/Jobs/SubmitSitemapToGscJob.php` | `sitemap-submit-{date}` | Triggers `SitemapSubmissionService::submitIndex()` |

### Artisan Commands

| File | Signature | Purpose |
|---|---|---|
| `app/Console/Commands/SeoDiscoverPrimary.php` | `seo:discover-primary {--auto}` | Manual trigger for primary discovery |
| `app/Console/Commands/SeoDetectNewProducts.php` | `seo:detect-new-products` | Manual trigger for new-product detection |
| `app/Console/Commands/SeoTechnicalAudit.php` | `seo:technical-audit {--auto}` | Manual trigger for technical audit |

### Filament Pages

| File | Navigation | Purpose |
|---|---|---|
| `app/Filament/Pages/TechnicalSeoAuditPage.php` | SEO и продвижение → Технический SEO аудит | Shows audit KPIs, results table, history; Run button |

### Tests

| File | Tests |
|---|---|
| `tests/Feature/PrimarySeoPipelineTest.php` | 13 tests covering discovery, new-product detection, limits, tracking |
| `tests/Feature/SitemapSubmissionTest.php` | 9 tests covering API client, service, job, log model |
| `tests/Feature/TechnicalSeoAuditTest.php` | 10 tests covering service, job, model |
| `tests/Feature/NbSeo06Test.php` | 14 integration tests covering settings, budget, stale recovery, Import Oils compatibility |

---

## 3. Modified Files

| File | Change |
|---|---|
| `app/Models/AutopilotSetting.php` | +10 fillable fields; +4 casts; updated `current()` defaults |
| `app/Services/Gsc/GscApiClient.php` | Added `submitSitemap()` and `getSitemapStatus()` |
| `app/Services/Autopilot/SeoOpportunityAnalyzer.php` | `loadPageStats()` limit 500 → 2 000 |
| `app/Filament/Pages/SeoAutopilot.php` | +15 properties; new settings sections; 7 manual-action buttons |
| `app/Filament/Pages/GscSettings.php` | Sitemap submission log section; "Submit sitemap" header action |
| `routes/console.php` | 4 new scheduler entries + stale-job recovery |
| `tests/Feature/AutopilotTest.php` | Updated default assertion 5 → 50 |
| `tests/TestCase.php` | Added `insertProduct()` helper (all required product columns) |

---

## 4. Migration Instructions

Run after merging to staging:

```sh
php artisan migrate
```

No destructive changes. All new columns are nullable or have defaults. The only data mutation is updating `autopilot_settings.max_pages_per_day` from 5 → 50 for existing rows that still have the old default value.

---

## 5. Configuration

After migration, the new settings in **Autopilot → Settings** are:

| Setting | Default | Notes |
|---|---|---|
| Первичное SEO каталога (Primary pipeline) | Disabled | Enable to auto-generate SEO for all products |
| Лимит в сутки | 500 | Products per day for primary pipeline |
| Автопубликация | Enabled | Auto-publish generated SEO |
| Новые товары | Disabled | Hourly detection of newly imported products |
| Размер пакета | 50 | Products per cursor chunk |
| Время обновления sitemap | 01:00 | Daily sitemap cache refresh |
| День отправки sitemap в GSC | monday | Weekly GSC submission |
| Время отправки sitemap в GSC | 01:30 | — |
| Автоотправка sitemap | Disabled | Enable for weekly GSC submit |
| Время технического аудита | 04:00 | Daily audit time |
| Макс. GSC-оптимизаций в сутки | 50 | Increased from 5 |

---

## 6. Scheduler Entries Added (`routes/console.php`)

| Schedule | Action |
|---|---|
| Daily at 00:30 | `DiscoverProductsForPrimarySeoJob` (if primary_seo_enabled) |
| Hourly | `DetectNewProductsJob` (if new_products_enabled) |
| Every minute | `RunTechnicalSeoAuditJob` at configured `tech_audit_time` |
| Every minute | `SubmitSitemapToGscJob` on configured day/time (if sitemap_auto_submit) |
| Hourly | Stale-job recovery: marks discovery runs stuck >2 h as failed |

---

## 7. Known Limitations

- **Sitemap auto-submit** requires a valid GSC service account with `Webmaster` permission on the site.
- **Primary pipeline** only discovers products where `present=1` AND `url_slug IS NOT NULL`. Products without slugs are silently skipped.
- **Technical audit** makes HTTP requests to the production domain; on local/staging the checks for HTTPS redirect, robots.txt, and canonical will likely warn.
- **URL mapping improvement** (§12, target 95%+) requires GSC to report the new slug URLs; mapping will improve passively as GSC indexes new pages — no code change needed beyond the slug infrastructure already in place.
- **SeoStatsWidget** (§14 extended stats) has not been updated in this sprint — it remains out of scope pending design sign-off.

---

## 8. Security Notes

- No API keys or secrets are written to logs.
- No real AI calls in automated tests (all jobs dispatched to `Queue::fake()`).
- No production migrations, deployments, or SSH attempted.
- Parser repository (`Net-Bazar.kz`) not modified.
