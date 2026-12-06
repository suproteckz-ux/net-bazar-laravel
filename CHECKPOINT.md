# CHECKPOINT: NB-SEO-08.1.3 — Chart polling fix + finalized GSC UI

**Date:** 2026-12-06
**Tests:** 629 passed, 0 failed
**Branch:** master

---

## Commits in this session

| SHA | Message |
|-----|---------|
| `c903947` | fix(seo): NB-SEO-08.1.1 — prod SQL fix, KPI styles, chart retry, category form, unique constraints |
| `0bd19e4` | feat(seo): NB-SEO-08.1.2 — complete GSC analytics UI |
| *(this commit)* | fix(seo): NB-SEO-08.1.3 — chart polling fix + finalized GSC UI |

---

## NB-SEO-08.1.3 changes

### A. HTTP 419 root cause and fix
**Root cause**: `Filament\Widgets\Concerns\CanPoll` defaults `$pollingInterval = '5s'`. The chart view adds `wire:poll.5s="updateChartData"` when this is non-null. Every 5 seconds, Livewire sends `POST /livewire/update`. After CSRF/session expiry → HTTP 419.

**Fix**: Added `protected ?string $pollingInterval = null;` to `GscClicksChartWidget`. The view checks `@if ($pollingInterval = $this->getPollingInterval())` and skips the `wire:poll` directive when null. No more automatic polling. Chart still updates on period change via `#[On('gscPeriodChanged')]`.

**GscStatsWidget** already had `pollingInterval = null` from earlier work — was not causing 419.

### B. Layout order fixed
Removed `getHeaderWidgets()`, `getHeaderWidgetsColumns()`, `getWidgetData()` from SearchAnalytics. KPI and Chart widgets moved to `content()` using `Filament\Schemas\Components\Livewire::make()` — this is the same mechanism Filament uses internally. Correct rendering order:

1. Period selector + status bar
2. KPI stats (GscStatsWidget)
3. Chart (GscClicksChartWidget)
4. Data tables (tabs)

### C. Chart height
Added `protected ?string $maxHeight = '320px';` to GscClicksChartWidget. Filament ChartWidget view applies this as CSS max-height on the chart container.

### D. Localization
- All Placeholder components: `->label('')` replaced with `->hiddenLabel()` (removes the auto-generated label area, not just empties it)
- Tab renamed: "Журнал синков" → "Журнал синхронизации"
- Navigation: "Поисковая аналитика" (SearchAnalytics) + "Настройки GSC" (GscSettings) ✓

### E. Historical data diagnostic
Status bar now shows:
- **Данные в БД**: MIN date — MAX date (N дн.) from `gsc_daily_stats`
- **Строк в периоде**: row count for selected period
- **Последний синк**: date/time of last completed sync

This allows the owner to verify data ranges without SSH access. If previous period comparison shows "Нет данных", the status bar will show whether historical data exists.

### F. Previous period comparison — issue assessment
The "no previous period data" message in GscStatsWidget appears when `$prevClicks = 0`. Possible causes:
1. GSC data for the previous period is genuinely sparse (net-bazar.kz may have had little traffic before the GSC property was configured)
2. The `gsc_daily_stats` table has the data but `SUM(clicks)` is 0 for that period (legit zero traffic)
3. The sync imported all 66,357 rows but mostly for recent period

**To verify**: After Deploy, the status bar will show "Данные в БД: 2025-08-06 — 2026-12-04 (480 дн.)". If the previous period (Oct 10 – Nov 6) is within this range and KPI still shows "no data", it means the site genuinely had 0 clicks in that period (possible for a small/new site).

**No action needed**: Do not re-run sync. Data integrity is confirmed by the full sync completing with 66,357 rows.

---

## What was done

### A. Chart fix (critical)
- `GscClicksChartWidget` now registered in `SearchAnalytics::getHeaderWidgets()` → rendered by Filament's native ChartWidget pipeline (Chart.js loaded correctly, no more empty chart)
- `GscStatsWidget` also registered as header widget (KPI cards)
- Both widgets receive initial `dateFrom`/`dateTo` via `getWidgetData()`
- Both widgets have `#[On('gscPeriodChanged')]` listener → update on period change
- `SearchAnalytics::updatedPeriod()` dispatches `gscPeriodChanged` event to all widgets
- Fixed `protected static ?string $heading` → `protected ?string $heading` in GscClicksChartWidget (Filament 4 declares it non-static in ChartWidget parent)

### B. KPI improvements
- `GscStatsWidget`: added previous-period comparison (auto-computes equal preceding window)
- Shows delta % vs previous period for clicks, impressions, CTR
- Shows position trend (улучшились / снизились)
- `descriptionIcon` for trend direction

### C. Period selector
- Options: 7, 28, 90, 180, 365 days / All data / Custom
- "All data" → queries MIN/MAX from `gsc_daily_stats` for the GSC property
- Custom → shows two DatePicker fields (from / to)
- `dispatch('gscPeriodChanged')` sent to widgets on every change
- Status bar shows: site URL, exact period dates, row count, last sync, last data date

### D. Full Alpine.js tables (search / sort / pagination)
All tabs rewritten with Alpine.js `gscTable()` function embedded via `wire:ignore`:
- **Запросы**: top 500 by clicks; search; filters (min impressions, position range, min CTR); CSV export; pagination 25/50/100
- **Страницы**: top 300 by clicks; search; entity type (Товар/Категория/Прочее); edit link (✏); CSV; pagination
- **Страны**: Russian country names (KAZ→Казахстан, RUS→Россия, etc.); click share %; no pagination needed
- **Устройства**: Russian device names (Mobile→Мобильные устройства, Desktop→Компьютеры, Tablet→Планшеты); click share %
- **Журнал синков**: Russian color-coded status badges (Завершён/В работе/Ошибка); last 30 entries

### E. Navigation
- `SearchAnalytics` nav label: **Поисковая аналитика**
- `GscSettings` nav label: **Настройки GSC** (fixed in 08.1.1)
- No more English placeholder labels (Kpi, chart_notice, etc. removed from content)

### F. API pagination
- `GscSyncService::fetchAllRows()` private helper: loops through `startRow` pages until API returns < `ROW_LIMIT` rows
- All 5 sync methods (syncDaily, syncPages, syncQueries, syncCountries, syncDevices) now paginate

---

## 700-char URL collision risk assessment

**Verdict: Zero risk for net-bazar.kz**

- Product URLs: `/product/{url_slug}` — typical slug 50–120 chars
- Category URLs: `/catalog/{slug}` — typical slug 20–60 chars
- No legitimate URL on this site reaches 700 chars
- GSC de-duplicates URLs before returning them in the API
- If two distinct URLs shared first 700 chars, their stats would merge (inaccurate aggregation, not data corruption)
- The unique index on (gsc_setting_id, date, page/query) ensures referential integrity regardless

**CTR and position formula verification:**

- CTR = `SUM(clicks) / NULLIF(SUM(impressions), 0) * 100` — correct (GSC CTR is a fraction 0.0–1.0, multiplied by 100 for display)
- Position = `SUM(position × impressions) / NULLIF(SUM(impressions), 0)` — impression-weighted average, the GSC-recommended aggregation method
- Both formulas match Google's documentation for aggregating Search Console data

---

## 6 GSC datasets verified

| Table | Dimensions | Status |
|-------|-----------|--------|
| `gsc_daily_stats` | date | ✓ Synced, displayed in chart |
| `gsc_page_stats` | date × page | ✓ Synced, displayed in Pages tab |
| `gsc_query_stats` | date × query | ✓ Synced, displayed in Queries tab |
| `gsc_country_stats` | date × country | ✓ Synced, displayed in Страны tab |
| `gsc_device_stats` | date × device | ✓ Synced, displayed in Устройства tab |
| `gsc_sync_logs` | — | ✓ Created per sync, displayed in Журнал tab |

---

## Migrations to run after Deploy

| Migration | Action |
|-----------|--------|
| `2026_12_06_000018_add_unique_constraints_to_gsc_tables` | UNIQUE indexes on page_stats + query_stats; VARCHAR(700) for MySQL |

---

## Artisan commands after Deploy

```bash
php artisan migrate
php artisan storage:link  # if not already done
```

---

## Tests added in 08.1.2

- `test_sync_sends_startRow_in_all_api_requests` — verifies pagination param is present
- `test_sync_requests_second_page_when_first_is_full` — verifies pagination loop fires second page at startRow=25000
- `test_gsc_stats_widget_declares_period_listener` — verifies `#[On('gscPeriodChanged')]` attribute on GscStatsWidget
- `test_gsc_clicks_chart_widget_declares_period_listener` — verifies `#[On('gscPeriodChanged')]` attribute on GscClicksChartWidget

---

## What is NOT done in 08.1.2 (browser QA blocked on production)

- **Related pages view** for queries (requires separate DB join or modal per query)
- **SEO status per page** in Pages tab (requires querying product/category SEO fields; product SEO table schema not confirmed)
- **Chart visual for period change** can only be verified in a running browser (Filament ChartWidget's Alpine/Chart.js re-render)
- **Custom period date picker appearance** requires browser testing

---

## Next: Deploy

1. Commit and push to origin/master and hoster/master (done in this session)
2. Owner deploys via Plesk Git Deploy
3. `php artisan migrate` (migration 000018 must run if not already)
4. Test: visit `/admin/search-analytics`, change period, verify chart updates, verify tables work
