# CHECKPOINT: NB-SEO-09.1 — Fix Filament autopilot page rendering

**Date:** 2026-12-06
**Tests:** 672 passed, 0 failed
**Branch:** master

---

## Commits in this session

| SHA | Message |
|-----|---------|
| `c903947` | fix(seo): NB-SEO-08.1.1 — prod SQL fix, KPI styles, chart retry, category form, unique constraints |
| `0bd19e4` | feat(seo): NB-SEO-08.1.2 — complete GSC analytics UI |
| `1c59dc4` | fix(seo): NB-SEO-08.1.3 — chart polling fix + finalized GSC UI |
| `080f6aa` | feat(seo): NB-SEO-09 — autonomous SEO autopilot |
| *(this commit)* | fix(seo): NB-SEO-09.1 — fix Filament autopilot page rendering |

---

## NB-SEO-09.1 — What was fixed

### Root cause

`app/Filament/Pages/SeoAutopilot.php` had two wrong Filament 4 namespace imports:

| Import | Was | Fixed to |
|--------|-----|----------|
| `Placeholder` | `Filament\Schemas\Components\Placeholder` (does not exist) | `Filament\Forms\Components\Placeholder` |
| `Section` | `Filament\Forms\Components\Section` (Forms, not Schemas) | `Filament\Schemas\Components\Section` |

The class `Filament\Schemas\Components\Placeholder` does not exist in Filament 4 — only `Filament\Forms\Components\Placeholder` does. This caused an HTTP 500 on every page load.

The `Section` import was from the wrong namespace: outer page sections belong to `Filament\Schemas\Components\Section`, not `Filament\Forms\Components\Section`. The `Grid` and `Tabs` imports were already correct (`Filament\Schemas\Components`).

### Reference

Pattern taken from the working `SearchAnalytics.php` page which uses `\Filament\Forms\Components\Placeholder` (fully qualified inline) and `Filament\Schemas\Components\Section` (imported).

### Tests added (2 new, 672 total)

| Test | Coverage |
|------|----------|
| `test_seo_autopilot_page_renders_for_admin_with_empty_db` | HTTP 200, empty DB, autopilot off |
| `test_seo_autopilot_page_all_tabs_accessible_when_autopilot_off` | HTTP 200 + all 3 tab labels visible |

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
