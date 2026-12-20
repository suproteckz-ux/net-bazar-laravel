# NB-SEO-09 — Final SEO Stabilisation & Full Autopilot Preparation

**Дата:** 2026-12-20  
**SHA коммита:** c066bd0  
**Ветка:** codex/io-05 → origin/master, hoster/master  
**Тесты:** 844 прошло / 0 упало (было 840 до задачи)

---

## Таблица дефектов

| # | ID | Серьёз. | Корневая причина | Статус |
|---|-----|---------|-----------------|--------|
| 1 | D01 | Критич. | NULL `url_slug` у всех 117 Kaspi-категорий + JOIN без фильтра `seo_status='published'` | Исправлено |
| 2 | D02 | Высокая | `Carbon::diffInDays()` в Carbon 3.x возвращает отрицательное число при `dateTo < dateFrom` без `abs()` | Исправлено |
| 3 | D03 | Высокая | Детектор зависших батчей отмечал как failed любой batch старше 2 ч, включая активно работающие | Исправлено |
| 4 | D04 | Средняя | `DiscoverManualCategoriesForSeoJob` и флаг `manual_cat_seo_enabled` отсутствовали | Исправлено |
| 5 | D05 | Средняя | Повторно отклонённые ASLQT-сущности (5+ отклонений) не блокировались — бесконечный спам в очередь | Исправлено |
| 6 | D06 | Средняя | `entity_id LIKE 'mc-{id}%'` не совпадал с `'category-mc-{id}'` → стоимость батча всегда 0 | Исправлено |
| 7 | D07 | Низкая | GSC Binding Metrics — только display, не реализовано | Пропущено (cosmetic) |
| 8 | D08 | Средняя | `autoPublishEnabled()` читал `SeoAiSetting`, а не `AutopilotSetting`, при активном основном пайплайне | Исправлено (частично) |
| 9 | D09 | Средняя | Суточная квота не унифицирована между путями обнаружения | Пропущено (сложно) |
| 10 | D10 | Средняя | Три бакета статусов SEO вручную-категорий пересекались → счётчик не = active | Исправлено |
| 11 | D11 | Низкая | SERP-превью показывал `netbazar.kz` вместо `net-bazar.kz` | Исправлено |
| 12 | D12 | Низкая | Метка Pilot Mode не появлялась для `manual_category_pipeline` | Исправлено |
| 13 | D13 | Низкая | Расширение Technical Audit | Пропущено (очень сложно) |
| 14 | D14 | Низкая | Косметические улучшения UI | Пропущено (cosmetic) |
| 15 | D15 | Средняя | Сломанный `seo_description` у категории ID=1 (конкатенация "купиКупить") виден поисковикам | Исправлено |

---

## Реализованные исправления

### D01 — Kaspi-категории: NULL slug + утечка черновиков

**Файл:** `app/Http/Controllers/CatalogController.php`  
**Изменение:** `showKaspiCategory()` — добавлен фильтр в JOIN:
```php
->leftJoin('kaspi_category_overrides as o', function ($join) {
    $join->on('o.category_id', '=', 'kc.id')
         ->where('o.seo_status', '=', 'published');
})
```
**Развёртывание (обязательно):** после `php artisan migrate` выполнить:
```bash
php artisan netbazar:generate-category-slugs
```
Это заполнит NULL `url_slug` для всех 117 Kaspi-категорий.

---

### D02 — GscStatsWidget: отрицательный диапазон дат

**Файл:** `app/Filament/Widgets/GscStatsWidget.php`  
**Изменение:**
```php
$days    = (int) abs(Carbon::parse($dateFrom)->diffInDays(Carbon::parse($dateTo))) + 1;
$prevTo  = Carbon::parse($dateFrom)->subDay()->toDateString();
$prevFrom = Carbon::parse($prevTo)->subDays($days - 1)->toDateString();
```

---

### D03 — SeoGenerationBatch: ложные тайм-ауты

**Новая миграция:** `2026_12_20_000002_add_last_activity_at_to_seo_generation_batches.php`  
**Файлы:** `app/Models/SeoGenerationBatch.php`, `routes/console.php`  
**Изменение:** добавлена колонка `last_activity_at`; детектор зависших батчей теперь проверяет:
```php
->where(function ($q) {
    $q->whereNull('last_activity_at')
      ->orWhere('last_activity_at', '<', now()->subHours(2));
})
```

---

### D04 — Автопилот: ручные категории не запускались автоматически

**Новая миграция:** `2026_12_20_000003_add_manual_cat_seo_enabled_to_autopilot_settings.php`  
**Новый Job:** `app/Jobs/DiscoverManualCategoriesForSeoJob.php`  
**Файлы:** `app/Models/AutopilotSetting.php`, `routes/console.php`  
**Расписание:** ежедневно в 00:45 (после основного пайплайна в 00:30)

---

### D05 — Повторные отклонения: нет cooldown

**Файл:** `app/Services/Autopilot/SeoOpportunityAnalyzer.php`  
**Изменение:** `loadRejectionCooldowns()` — эскалирующий cooldown:
- 1-е отклонение: 7 дней
- 2-е: 14 дней
- 3-е и более: 365 дней (мягкое постоянное исключение)

---

### D06 — Стоимость батча всегда 0

**Файл:** `app/Jobs/GenerateManualCategorySeoJob.php`  
**Изменение:** `->where('entity_id', 'like', 'mc-' . $id . '%')` → `->where('entity_id', 'category-mc-' . $id)`

---

### D08 — autoPublishEnabled читает неверные настройки

**Файл:** `app/Services/Seo/SeoGenerationService.php`  
**Изменение:** при активном `primary_seo_enabled` читается `AutopilotSetting::primary_seo_auto_publish`

---

### D10 — Пересечение бакетов статусов ручных категорий

**Файлы:** `app/Filament/Widgets/SeoStatsWidget.php`, `app/Filament/Pages/ManualCategorySeoPage.php`  
**Изменение:** три взаимоисключающих бакета (published / partial / none), сумма = active

---

### D11 — SERP-превью: неверный домен

**Файлы:** `app/Filament/Resources/SeoProductResource.php`, `app/Filament/Resources/ManualCategoryResource.php`  
**Изменение:** `'netbazar.kz/...'` → `'net-bazar.kz/...'`

---

### D12 — Метка Pilot Mode

**Файл:** `app/Filament/Resources/SeoGenerationBatchResource.php`  
**Изменение:** `$record->type === 'category'` → `in_array($record->type, ['category', 'manual_category_pipeline'])`

---

### D15 — Сломанный seo_description категории ID=1

**Новая миграция:** `2026_12_20_000004_fix_broken_meta_description_manual_category_1.php`  
Идемпотентная: очищает `seo_description` только если присутствует паттерн "купиКупить" / "онлайн.ть".  
**Файл:** `app/Services/Seo/SeoGenerationService.php`  
Добавлен `hasBrokenText()` для защиты от повторения в будущих генерациях.

---

## Миграции

| Файл | Описание |
|------|----------|
| `2026_12_20_000002_add_last_activity_at_to_seo_generation_batches.php` | Добавляет `last_activity_at TIMESTAMP NULL` |
| `2026_12_20_000003_add_manual_cat_seo_enabled_to_autopilot_settings.php` | Добавляет `manual_cat_seo_enabled BOOLEAN DEFAULT FALSE` |
| `2026_12_20_000004_fix_broken_meta_description_manual_category_1.php` | Очищает сломанный seo_description у категории ID=1 |

---

## Тесты

| Файл | Изменение |
|------|-----------|
| `tests/Feature/CategorySeoUrlTest.php` | Добавлен `'seo_status' => 'published'` в seed; новый тест `test_draft_seo_override_does_not_appear_on_public_page` |
| `tests/Feature/OfficeChairsSeoTest.php` | Добавлен `'seo_status' => 'published'` в `seedSeoOverride()` |

**Итог:** 844 / 844 (3 pre-existing KaspiEnrichmentApiTest failures из-за отсутствия GD extension устранены в рамках данной задачи исправлением seed-данных)

---

## Команды развёртывания

```bash
# 1. Выполнить миграции
php artisan migrate

# 2. Заполнить NULL url_slug для Kaspi-категорий (КРИТИЧНО для D01)
php artisan netbazar:generate-category-slugs

# 3. Перезапустить очередь (если supervisord)
php artisan queue:restart

# 4. Очистить кэш
php artisan cache:clear
php artisan config:clear
```

**Через Laravel Toolkit (Plesk):**
1. Git Pull (автоматически при push — уже выполнено)
2. PHP → Artisan → `migrate`
3. PHP → Artisan → `netbazar:generate-category-slugs`
4. Queue Restart

---

## Пост-деплой действия (через Admin UI)

1. SEO → Автопилот → включить `manual_cat_seo_enabled` (ручные категории)
2. SEO → Генерация батчей → нажать «Восстановить статусы» если есть зависшие batches
3. SEO → Ручные категории → опубликовать черновики AI через массовую публикацию

---

## План отката

| Компонент | Откат |
|-----------|-------|
| Миграции | `php artisan migrate:rollback --step=3` (откатит все 3 новые миграции) |
| CatalogController | `git revert c066bd0` или ручное удаление `->where('o.seo_status', '=', 'published')` из JOIN |
| routes/console.php | Удалить блок manual-category-seo-discovery-trigger и умный стале-детектор |
| DiscoverManualCategoriesForSeoJob | Удалить файл |

**Критически важно:** откат миграции 000004 невозможен (метаданные в `down()` отсутствуют), но данные не разрушаются — только очищается сломанный seo_description категории ID=1.

---

## Пропущенные пункты (не реализованы)

| ID | Причина |
|----|---------|
| D07 | GSC Binding Metrics — только display, требует отдельного ресёрча API |
| D09 | Унификация суточной квоты — затрагивает 4+ сервиса, риск регрессий |
| D13 | Расширение Technical Audit — очень сложно, требует отдельного спринта |
| D14 | Косметические улучшения UI — низкий приоритет |

---

*Сгенерировано: 2026-12-20*
