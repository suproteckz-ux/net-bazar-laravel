# Gate 1 — Ручная приёмка технического SEO

**Ветка:** `feature/seo-implementation`  
**Дата:** 2026-12-03  
**Выполнить до deployment на production**

---

## Шаг 1 — Запуск миграций (на production)

```bash
php artisan migrate --step
```

Миграции должны применяться в следующем порядке:

| Файл | Что создаёт |
|---|---|
| `2026_12_01_000001_create_product_seo_overrides_table` | Таблица product_seo_overrides |
| `2026_12_03_000001_extend_product_seo_overrides_add_workflow` | Поля status, ai_generated, ai_model, generated_at |
| `2026_12_03_000002_create_seo_revisions_table` | Таблица seo_revisions |
| `2026_12_03_000003_create_seo_page_settings_table` | Таблица seo_page_settings + 5 дефолтных записей |

**Если product_seo_overrides уже существует на production:**
- Пропустить первую миграцию (добавить в список выполненных вручную или исправить down/up)
- Проверить через: `SHOW TABLES LIKE 'product_seo_overrides'`

---

## Шаг 2 — Деплой

```bash
git push hoster feature/seo-implementation:master
```

Или merge в master + push.

После деплоя проверить HTTP 200 на основных URL.

---

## Шаг 3 — Проверка контрольного товара

**URL:** https://net-bazar.kz/product/mini-holodilnik-dlya-kosmetiki-maunfeld-mff43gn

### Чек-лист:

#### Метатеги в `<head>`:
- [ ] `<title>`: содержит название товара и "NetBazar" (или SEO override)
- [ ] `<meta name="description">`: присутствует, содержит описание товара (НЕ пустой)
- [ ] `<link rel="canonical">`: точный URL товара с https://
- [ ] `<meta property="og:title">`: присутствует
- [ ] `<meta property="og:description">`: присутствует
- [ ] `<meta property="og:type">`: равно `product`
- [ ] `<meta property="og:url">`: абсолютный URL товара
- [ ] `<meta property="og:image">`: присутствует (если у товара есть фото)
- [ ] `<meta name="twitter:card">`: присутствует, `summary_large_image`
- [ ] `<meta name="twitter:title">`: присутствует

#### Контент страницы:
- [ ] `<h1>`: содержит название товара
- [ ] H1 НЕ дублирует буквально `<title>` (может совпадать, но проверить что не "MAUNFELD MFF43GN — NetBazar" вместо "Мини-холодильник для косметики MAUNFELD MFF43GN")
- [ ] Цена отображается
- [ ] Хлебные крошки работают

#### JSON-LD Schema.org (View Source):
- [ ] Присутствует `<script type="application/ld+json">` перед `</body>`
- [ ] Содержит `"@type": "Product"`
- [ ] `name` совпадает с H1
- [ ] `sku` совпадает с артикулом
- [ ] `offers` присутствует: price, priceCurrency: "KZT", availability
- [ ] `brand` НЕ присутствует (если бренд "No brand") или содержит правильный бренд MAUNFELD
- [ ] `"@type": "BreadcrumbList"` присутствует

**Инструменты проверки:**
- Schema: https://validator.schema.org/ (вставить URL)
- OG: https://www.opengraph.xyz/ (вставить URL)
- Rich Results: https://search.google.com/test/rich-results (вставить URL)

---

## Шаг 4 — Проверка других страниц

### Главная страница:
- [ ] `<meta name="description">` присутствует
- [ ] `<meta property="og:type">` равно `website`
- [ ] `<script type="application/ld+json">` содержит Organization и WebSite

### Каталог (`/catalog`):
- [ ] `<meta name="description">` присутствует
- [ ] OG-теги присутствуют

### Категория (`/catalog/kresla`):
- [ ] `<meta name="description">` присутствует (не "Купить кресла" в именительном падеже)
- [ ] OG-теги присутствуют

### О компании (`/about`):
- [ ] `<meta name="description">` присутствует
- [ ] OG-теги присутствуют

---

## Шаг 5 — Проверка admin-панели

**URL:** https://net-bazar.kz/admin

- [ ] Навигационная группа "SEO и продвижение" видна в меню
- [ ] "SEO Обзор" открывается и показывает реальные числа (не 0/0 для активных товаров)
- [ ] "SEO товаров" открывается и показывает таблицу товаров
- [ ] Фильтр "Активность: Активен" работает
- [ ] Редактирование SEO товара сохраняется (Edit → ввести seo_title → Save)
- [ ] "SEO страниц" показывает 5 записей (home, catalog, about, contacts, delivery)
- [ ] В форме товара в ProductResource появилась секция "SEO"

---

## Шаг 6 — Проверка после штатного импорта

После следующего штатного обновления цен/остатков:

- [ ] Meta Title товаров с overrides НЕ изменился
- [ ] Meta Description товаров с overrides НЕ изменился
- [ ] H1 товаров с overrides НЕ изменился
- [ ] Цены обновились корректно

---

## Критерии приёмки Gate 1

**Пропустить в production:** Когда ВСЕ следующие пункты подтверждены:

- [ ] meta_description присутствует на всех 3+ проверенных страницах (ранее отсутствовал)
- [ ] JSON-LD Product валиден (Schema.org validator)
- [ ] OG-теги видны в Facebook/OG debugger
- [ ] Admin-панель: SEO-раздел открывается
- [ ] Регрессия отсутствует: корзина, оформление заказа, импорт работают

---

## Откат (если что-то пошло не так)

```bash
# Вернуться на предыдущий коммит
git revert HEAD

# Или полный откат ветки
git checkout master
git push hoster master --force  # только в крайнем случае
```

Миграции откатываются:
```bash
php artisan migrate:rollback --step=4
```

**НЕ удалять product_seo_overrides если в ней есть данные!**
