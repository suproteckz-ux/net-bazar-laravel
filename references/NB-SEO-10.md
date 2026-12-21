# NB-SEO-10 · NetBazar

Статус — кандидат на ручное развёртывание. Производственная приёмка открыта. База обоих master до выпуска — b5dfd460e5108e664a9f0c074f5ec441c17609fe. SHA кода — 8342c4bb70fc3e76bac4b9bc2d008371dbe97c29. Следующий коммит добавляет только этот отчёт. Итоговый SHA проверяется через git rev-parse HEAD и сверяется с обоими удалёнными master.

## Фактическая проверка до выпуска

В авторизованном Chrome открыт https://net-bazar.kz/admin/search-analytics. При выбранных 7 днях отображалось 20.09–18.12.2026. При переключениях 28 → 90 → 7 после обновления страницы основной POST /livewire/update отвечал 200, пакет виджетов с __dispatch получал HTTP 419 Page Expired. Console подтверждает 419. При повторе дата в родительском блоке могла уже обновиться до 12–18 декабря, хотя уведомление оставалось. Вход в админку оставался активным.

D16. Встроенные GscStatsWidget и GscClicksChartWidget не регистрировались под именами из HTML. При повторной гидратации Livewire не мог найти класс. Получен LivewireReleaseTokenMismatchException в ReleaseToken.php:20 на локальном POST со снимками из настоящего GET страницы. Тест, напрямую создающий виджет по классу, этого не ловил. Серверный журнал production не получен, основание диагноза — реальные Network, Console и локальная трассировка. Дополнительно воспроизведён двойной dispatch из Filament afterStateUpdated и Livewire updatedPeriod. Зарегистрированы оба имени, виджеты теперь получают диапазон через ключи при рендере родителя. CSRF и вход сохранены. Для Carbon используется включительная длина интервала, сравнение с равным предыдущим периодом, конец по последним данным активного подключения. Пустые и обратные интервалы обрабатываются отдельно. Снижение CTR и кликов красное, улучшение позиции при уменьшении значения зелёное.

В админке Kaspi фильтр «Нет SEO» вернул ноль, «Черновик» — одну категорию «Компьютерные и офисные кресла», ID 6de353f47065ba6c7f96a205, 49 товаров. Статус объясняет отсутствие в числе опубликованных. При открытии карточки хостинг вернул 508 Resource Limit Is Reached. Причина, по которой остался черновик, и пригодность текста к публикации не подтверждены. Ничего не публиковалось. В Plesk для netbazar.kz проверены master, папка /netbazar.kz и явный ручной режим «Развернуть сейчас».

## Сверка требований и ограничения

- Категории. Индивидуальные переключатели сохраняются. Обход активных веток считает товар один раз, учитывает потомков, готовые безопасные черновики обрабатываются до проверки квоты. Существующие заполненные категории пропускаются, новые slug создаёт штатная команда без принудительного обновления. Подключены ручные категории к сопоставлению и GSC-оптимизации. Массовая генерация на сервере не запускалась. Для новых режимов требуется действие владельца.
- D05 и D09. Общая блокировка проверки и резервирования расходов, учёт платных ошибок, лимит пакета и оптимизации. Для четырёх источников первичного SEO действует общий счётчик поставленных заданий. Ручные массовые операции разделяют блокировки сущностей и денежные лимиты. GSC имеет собственный лимит страниц. При ожидании бюджета предусмотрен перенос. Интервалы отклонения 7/14/365 дней сохранены. Отменённое задание может оставаться в суточном счётчике отправок. Это консервативный учёт, не полный возврат слота. Параллельность проверена на уровне конкурирующих резервов, нагрузочное испытание несколькими процессами MySQL не проводилось.
- D07. Уникальные URL за историю, выбранный и предыдущий периоды, текущие адреса, разбивка по типам, доля и причины отсутствия связи. Историческая классификация опирается на сохранённые связи и текущие пути. Оценки на 14, 28 и 56 день отделены от недостатка данных. Для старых записей перерасчёт истории не выполнялся.
- D13. Сохранены 10 базовых проверок. Выборка и полный обход используют очередь, историю, дедупликацию URL, ограничение параллелизма и частоты. По умолчанию 5 URL в пакете и 20 запросов в минуту. При 429/503/508 обход приостанавливается на 30 минут. Проверяются статусы, редиректы, canonical, noindex, карты, поля HTML, дубли, JSON-LD, наличие и цены, внутренние ссылки, alt и локальные изображения. Внешние домены не обходятся. HEAD не доказывает декодируемость картинки. Анализ robots.txt ограничен простыми Disallow, проверка отзывов требует подтверждения человеком. Фильтры и пагинация проверяются выборочно. Интерфейс показывает 10 последних обходов и первые 100 проблемных строк каждого. Непроверенное не является PASS. Полный обход production не запускался.
- Центр управления. 14 строк, диагностика перед включением, отметки очереди и планировщика. Показатели автопубликации и повторов выводятся по журналу общего цикла, отдельной истории каждого внутреннего шага нет. Отсутствующие времена показаны прочерком. Расходы за день и месяц показаны отдельно от включённости механизмов. Проверка готовности не вызывает AI.
- D14. Увеличены показатели, подписи и текст категорий, улучшен контраст. В сводке время Алматы UTC+5, в полях расписания UTC. Окончательная проверка 100% и 125% в браузере после развёртывания обязательна.
- Контент. Используются ассортимент, реальные бренды, иерархия, артикул при наличии и данные характеристик. В инструкциях запрещены неподтверждённые обещания. Для будущей проверки сохранены случаи широкого ассортимента при одном товаре, смазок в антикорах, LAVR / NO BRAND, пар bytovaya-tehnika и kulery-dlya-vody с суффиксом -2, одинаковых Title «АВТОХИМИЯ» и «Автохимия». Сами по себе совпадения не доказывают ошибку. Каталог не исправлялся.
- Ограничения. Деплой, записи в production, платежи AI, повторная синхронизация GSC и Indexing API не выполнялись. IO-05, Windows, Kaspi-импорт, DNS и лимиты хостинга не менялись.

## Локальная проверка

PHP 8.3, Laravel 12, Filament 4, SQLite в памяти. До изменений 856/856, 2298 проверок. Промежуточно 867/867. Следующий прогон 868/869 выявил ложное срабатывание проверки склеенных слов на NetBazar. После исправления 11/11 CategoryPublishActionsTest, 31 проверка. Итоговый прогон — 870/870, 2384 проверки, 63,6 с. Проверены schedule:list и git diff --check. Серверная MySQL и приёмка интерфейса остаются отдельным этапом.

## Расписание

Сервер работает в UTC. В Алматы первичное SEO в 05:30, ручные категории в 05:45, Kaspi в 05:55, GSC в 07:00. Новые товары ежечасно. Каждые пять минут проверяется очередь и возобновление обхода. Для ежедневного цикла, еженедельного отчёта, обновления и отправки Sitemap, технического аудита используются сохранённые настройки UTC с проверкой каждую минуту. Обновление Sitemap сбрасывает кэш, карты формируются при чтении. Новых команд Artisan нет.

## Выпуск владельцем

1. В Plesk → netbazar.kz убедиться, что 508 прекратился. Проверить резервную копию файлов и MySQL и возможность восстановления. Сверить текущий коммит и очередь. В Laravel Toolkit → Artisan выполнить migrate:status. Не применять посторонние миграции.
2. В Git → master проверить итоговый SHA отчёта и нажать «Развернуть сейчас» только по решению владельца. Дождаться завершения. В Laravel Toolkit → Artisan вводить по одной команде без php artisan. При ошибке остановиться.

```text
migrate --force --path=database/migrations/2026_12_20_000005_seo_automation.php
migrate --force --path=database/migrations/2026_12_20_000006_seo_crawls.php
migrate --force --path=database/migrations/2026_12_20_000007_ai_batch_limit.php
migrate:status
optimize
queue:restart
schedule:list
route:list --path=api/suppliers/io/daily
```

Миграции добавляют переключатель Kaspi, настройки и таблицы обхода seo_crawls / seo_checks, индексируемый seo_batch_id в ai_usage_logs. Не очищать общий кэш блокировок работающей очереди. Проверить сохранение cron и рабочего процесса default.

3. Проверить в Chrome 7/28/90/180/365 дней, все данные, произвольный и пустой интервал. Сравнить границы, карточки, график, таблицы и Network, исключить 419 и ошибки Console. Сверить настройки, статусы, квоты, обе категории, журнал аудита и время при 100% и 125%. На витрине проверить реальные Title, Description, H1, Canonical, JSON-LD, наличие, карточки, обе иерархии и Sitemap с дочерними картами. Проверить доступность IO-05, Kaspi, корзины и оформления без создания заказа.
4. Проверить 20 страниц GSC, 28 дней анализа и интервала, защиту успешных страниц, 500 сущностей, пакет 50, gpt-4o-mini, 1200 токенов, 45 секунд, 2 повтора, $1/$10 и $0,05. Сначала проверить работоспособность очереди, базовый и выборочный аудит. Ручной запуск аудита выполняет HTTP-запросы. Не запускать при перегрузке. После проверки владелец может отдельно подтвердить настройки публикации и кнопку «Включить полный SEO-автопилот». До этого не включать новые режимы.
5. Откат. Остановить новые SEO-запуски, дождаться завершения активных пакетов, не удалять задания других интеграций. Вернуть код b5dfd46 через согласованный обратный коммит и ручное развёртывание, выполнить optimize и queue:restart. Аддитивную схему оставить до проверки очередей и данных. Удаление таблиц уничтожит историю. При необходимости восстановления применять резервную копию с учётом новых заказов.

## Изменённые файлы кода

- app/Console/Commands/GenerateSeo.php
- app/Filament/Pages/ManualCategorySeoPage.php
- app/Filament/Pages/SearchAnalytics.php
- app/Filament/Pages/SeoAutopilot.php
- app/Filament/Pages/TechnicalSeoAuditPage.php
- app/Filament/Resources/CategoryResource/Pages/ListCategories.php
- app/Filament/Resources/ManualCategoryResource.php
- app/Filament/Resources/SeoProductResource.php
- app/Filament/Resources/SeoProductResource/Pages/ListSeoProducts.php
- app/Filament/Widgets/GscClicksChartWidget.php
- app/Filament/Widgets/GscStatsWidget.php
- app/Http/Controllers/SitemapController.php
- app/Jobs/CheckSeoPages.php
- app/Jobs/DiscoverKaspiCategoriesForSeoJob.php
- app/Jobs/GenerateCategorySeoJob.php
- app/Jobs/GenerateManualCategorySeoJob.php
- app/Jobs/GenerateProductSeoJob.php
- app/Jobs/ReservesSeoEntity.php
- app/Jobs/RunTechnicalSeoAuditJob.php
- app/Jobs/SeoWorkerHeartbeat.php
- app/Models/AiUsageLog.php
- app/Models/AutopilotSetting.php
- app/Providers/AppServiceProvider.php
- app/Services/Autopilot/AutopilotAiOptimizer.php
- app/Services/Autopilot/AutopilotOrchestrator.php
- app/Services/Autopilot/AutopilotPublisher.php
- app/Services/Autopilot/EffectivenessMonitor.php
- app/Services/Autopilot/GscDataSuitabilityChecker.php
- app/Services/Autopilot/SeoOpportunityAnalyzer.php
- app/Services/Seo/CategoryScope.php
- app/Services/Seo/IndexablePages.php
- app/Services/Seo/OpenAiSeoProvider.php
- app/Services/Seo/PageAudit.php
- app/Services/Seo/PrimarySeoPipelineService.php
- app/Services/Seo/SeoGenerationService.php
- app/Services/Seo/SeoStatus.php
- database/migrations/2026_12_20_000005_seo_automation.php
- database/migrations/2026_12_20_000006_seo_crawls.php
- database/migrations/2026_12_20_000007_ai_batch_limit.php
- resources/views/catalog/category.blade.php
- resources/views/filament/seo-crawls.blade.php
- resources/views/filament/seo-status.blade.php
- resources/views/manual-category/show.blade.php
- routes/console.php
- tests/Feature/AnalyticsPeriodTest.php
- tests/Feature/CatalogSlugTest.php
- tests/Feature/CategoryPublishActionsTest.php
- tests/Feature/ManualCategorySeoTest.php
- tests/Feature/MassGenerationTest.php
- tests/Feature/PrimarySeoPipelineTest.php
- tests/Feature/SeoPublicAuditTest.php
