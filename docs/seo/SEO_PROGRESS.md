# SEO Progress Log

## 2026-12-03 — Branch: feature/seo-implementation

### ЭТАП 1 — Технические SEO-ошибки: IN PROGRESS

#### Выполнено:

**1.1 Товарные страницы (product/show.blade.php)**
- [x] Исправлен H1 — теперь использует `seo_h1` из product_seo_overrides, fallback на `products.name`
- [x] Добавлен автоматический fallback для meta_description (генерируется из бренда, названия, категории)
- [x] Реализован Open Graph: og:type, og:title, og:description, og:url, og:image, og:site_name, og:locale
- [x] Реализованы Twitter Cards: twitter:card, twitter:title, twitter:description, twitter:image
- [x] Реализован JSON-LD Schema.org: Product + Offer + BreadcrumbList
- [x] Корректная обработка товаров без бренда (No brand не включается в метатеги)
- [x] Корректное отображение availability: InStock/PreOrder/OutOfStock по фактическому состоянию

**1.2 Layout (layouts/app.blade.php)**
- [x] Добавлен `@stack('meta_head')` для OG/Twitter тегов
- [x] Добавлен `@stack('json_ld')` для JSON-LD скриптов

**1.3 Главная страница (home.blade.php)**
- [x] Добавлена meta_description
- [x] Добавлены OG-теги (og:type=website)
- [x] Добавлен JSON-LD: Organization + WebSite (с SearchAction)

**1.4 Каталог (catalog/index.blade.php)**
- [x] Добавлена meta_description для страницы всего каталога
- [x] Добавлены OG-теги

**1.5 Категории Kaspi (catalog/category.blade.php)**
- [x] Добавлены OG-теги
- [x] Добавлены Twitter Cards
- [x] BreadcrumbList JSON-LD уже был реализован ранее ✓

**1.6 Ручные категории (manual-category/show.blade.php)**
- [x] Добавлены OG-теги
- [x] Добавлены Twitter Cards

**1.7 Грамматические ошибки**
- [x] CatalogController: исправлен шаблон fallback meta_description категорий
  - Было: `"Купить бытовая техника в Алматы..."` (грамматическая ошибка — именительный падеж после "Купить")
  - Стало: `"Бытовая техника в Алматы — широкий выбор, доставка по Казахстану. Лучшие цены в NetBazar."`
- [x] ManualCategoryController: аналогичное исправление

#### Новые миграции (требуют запуска на production):
1. `2026_12_01_000001_create_product_seo_overrides_table.php` — существующая (не запущена)
2. `2026_12_03_000001_extend_product_seo_overrides_add_workflow.php` — workflow поля
3. `2026_12_03_000002_create_seo_revisions_table.php` — история изменений
4. `2026_12_03_000003_create_seo_page_settings_table.php` — SEO настройки статических страниц

#### Новые модели:
- `app/Models/ProductSeoOverride.php`
- `app/Models/SeoRevision.php`
- `app/Models/SeoPageSetting.php`

---

### ЭТАП 2 — SEO-раздел административной панели: IN PROGRESS

#### Выполнено:

**Navigation group "SEO и продвижение"**
- [x] Добавлена группа в AdminPanelProvider

**SEO Обзор (SeoOverview Page)**
- [x] Создана страница с реальной статистикой из БД
- [x] Показывает: активные товары, SEO complete/partial/none, заполненность метатегов, категории, Sitemap

**SEO товаров (SeoProductResource)**
- [x] Таблица всех товаров с колонками SEO-статуса
- [x] Фильтры: активность, заполненность SEO, источник
- [x] Массовый сброс SEO
- [x] Быстрые действия: редактировать SEO, открыть страницу товара
- [x] Форма редактирования SEO для конкретного товара
- [x] Запись ревизий при сохранении

**SEO в карточке товара (ProductResource)**
- [x] Добавлена секция SEO с полями: seo_title, meta_description, h1, status
- [x] Использует relationship('seoOverride') — данные сохраняются в отдельную таблицу
- [x] SEO не затрагивается при редактировании коммерческих данных товара

**SEO страниц (SeoPageSettingResource)**
- [x] Редактирование SEO главной и коммерческих страниц
- [x] Поля: seo_title, meta_description, h1, intro_text

---

### Ожидают production deployment (Gate 1):

1. Запустить миграции (все 4 файла)
2. Проверить H1 на контрольном товаре: https://net-bazar.kz/product/mini-holodilnik-dlya-kosmetiki-maunfeld-mff43gn
3. Проверить meta_description на том же товаре
4. Проверить OG-теги через Facebook Debugger или og-checker
5. Проверить JSON-LD через Schema Markup Validator
6. Проверить SEO-раздел в /admin
7. Проверить что импорт не затрагивает seo_overrides

---

### Не выполнено (следующие этапы):

- ЭТАП 3: AI-генерация (OpenAI API) — ожидает согласования лимита расходов
- ЭТАП 4: Семантическое ядро — ожидает подключения GSC и Яндекс
- ЭТАП 5: Внутренняя перелинковка — частично есть
- ЭТАП 6: Google Search Console — ожидает OAuth авторизации владельца
- ЭТАП 7: Яндекс Вебмастер, GA4 — ожидает авторизации
- ЭТАП 8: Технический аудит в Laravel
- ЭТАП 9: Анализ конкурентов
- ЭТАП 10: Согласование и история (базовые ревизии реализованы)
- ЭТАП 11: Защита SEO от импорта (уже существует архитектурно)
- ЭТАП 12: Массовое заполнение каталога
- ЭТАП 13: Измерение эффективности
