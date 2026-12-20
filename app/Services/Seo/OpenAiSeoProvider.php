<?php

namespace App\Services\Seo;

use App\Exceptions\BatchCancelledException;
use App\Exceptions\BudgetLimitException;
use App\Models\AiUsageLog;
use App\Models\SeoAiSetting;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Uses OpenAI Chat Completions with JSON Schema Structured Outputs.
// Ref: https://platform.openai.com/docs/guides/structured-outputs
class OpenAiSeoProvider implements SeoAiProvider
{
    private string  $apiKey;
    private string  $model;
    private int     $maxTokens;
    private float   $temperature;
    private int     $timeout;
    private int     $retries;
    private float   $dailyLimit   = 0.0;
    private float   $monthlyLimit = 0.0;
    private ?string $customProductPrompt   = null;
    private ?string $customCategoryPrompt  = null;

    public const PROMPT_VERSION = '3.0';

    // JSON Schema for Structured Outputs (strict=true).
    // ALL properties must be listed in required; additionalProperties=false on every object.
    private const RESPONSE_SCHEMA = [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => [
            'seo_title', 'meta_description', 'h1', 'editorial_description',
            'primary_keyword', 'secondary_keywords', 'search_intent',
            'warnings', 'missing_information',
        ],
        'properties' => [
            'seo_title'             => ['type' => 'string'],
            'meta_description'      => ['type' => 'string'],
            'h1'                    => ['type' => 'string'],
            'editorial_description' => ['type' => 'string'],
            'primary_keyword'       => ['type' => 'string'],
            'secondary_keywords'    => ['type' => 'array', 'items' => ['type' => 'string']],
            'search_intent'         => ['type' => 'string'],
            'warnings'              => ['type' => 'array', 'items' => ['type' => 'string']],
            'missing_information'   => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

    public function __construct()
    {
        try {
            $s = SeoAiSetting::current();
            $this->apiKey               = $s->resolvedApiKey();
            $this->model                = $s->model;
            $this->maxTokens            = $s->max_tokens;
            $this->timeout              = $s->timeout_seconds;
            $this->retries              = $s->retries;
            $this->dailyLimit           = (float) ($s->daily_limit_usd ?? 0);
            $this->monthlyLimit         = (float) ($s->monthly_limit_usd ?? 0);
            $this->customProductPrompt  = $s->system_prompt_product ?: null;
            $this->customCategoryPrompt = $s->system_prompt_category ?: null;
        } catch (\Throwable) {
            $this->apiKey    = config('seo.ai.api_key', '');
            $this->model     = config('seo.ai.model', 'gpt-4o-mini');
            $this->maxTokens = config('seo.ai.max_tokens', 1200);
            $this->timeout   = config('seo.ai.timeout', 45);
            $this->retries   = config('seo.ai.retries', 2);
        }
        $this->temperature = 0.3;
    }

    public function generateProductSeo(array $productData, ?\Closure $cancelCheck = null): array
    {
        $prompt    = $this->buildProductPrompt($productData);
        if (filled($productData['article'] ?? null)) $prompt .= "\nАртикул производителя: ".$productData['article'];
        $systemMsg = $this->customProductPrompt ?? $this->defaultProductSystemPrompt();
        $systemMsg .= "\nИспользуй только подтверждённые входные данные. Не обещай наличие, доставку, гарантию, широкий ассортимент, модели или характеристики без прямого подтверждения. Примеры товаров не определяют весь ассортимент.";
        return $this->callApi($prompt, $systemMsg, 'product', $productData['sku'] ?? null, $productData, $cancelCheck);
    }

    public function generateCategorySeo(array $categoryData, ?\Closure $cancelCheck = null): array
    {
        $prompt    = $this->buildCategoryPrompt($categoryData);
        $systemMsg = $this->customCategoryPrompt ?? $this->defaultCategorySystemPrompt();
        $systemMsg .= "\nИспользуй только подтверждённые входные данные. Не обещай наличие, доставку, гарантию, широкий ассортимент, модели или характеристики без прямого подтверждения. Примеры товаров не определяют весь ассортимент.";
        return $this->callApi($prompt, $systemMsg, 'category', 'category-' . ($categoryData['id'] ?? 'unknown'), $categoryData, $cancelCheck);
    }

    // ─────────────────────────────────────────────────────────────────
    // Core API call with retry, budget reservation, error handling
    // ─────────────────────────────────────────────────────────────────

    private function callApi(string $prompt, string $systemMsg, string $entityType, ?string $entityId, array $data, ?\Closure $cancelCheck = null): array
    {
        if (empty($this->apiKey)) {
            throw new \RuntimeException('OpenAI API Key не задан. Введите ключ в «Настройки AI».');
        }

        // Atomic budget check + reservation under a single cache lock — prevents double-spend
        // between concurrent queue workers that both pass the check at the same millisecond.
        $reservationId = $this->checkAndReserve($entityType, $entityId, $systemMsg, $prompt);

        $attempt          = 0;
        $lastError        = null;
        $leaveReservation = false; // set true on connection errors — reservation expires naturally
        $startTime        = microtime(true);

        while ($attempt <= $this->retries) {
            // Check for batch cancellation before each API attempt (including retries after 429)
            if ($cancelCheck && ($cancelCheck)()) {
                $this->resolveReservation($reservationId, 0, 0, 'error', 'Batch cancelled');
                throw new BatchCancelledException('Batch отменён во время генерации');
            }

            try {
                $response = Http::withToken($this->apiKey)
                    ->timeout($this->timeout)
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model'    => $this->model,
                        'messages' => [
                            ['role' => 'system', 'content' => $systemMsg],
                            ['role' => 'user',   'content' => $prompt],
                        ],
                        'max_tokens'      => $this->maxTokens,
                        'temperature'     => $this->temperature,
                        'response_format' => [
                            'type'        => 'json_schema',
                            'json_schema' => [
                                'name'   => 'product_seo',
                                'strict' => true,
                                'schema' => self::RESPONSE_SCHEMA,
                            ],
                        ],
                    ]);

                $response->throw();

                $usage        = $response->json('usage', []);
                $inputTokens  = (int) ($usage['prompt_tokens'] ?? 0);
                $outputTokens = (int) ($usage['completion_tokens'] ?? 0);
                $durationMs   = (int) ((microtime(true) - $startTime) * 1000);
                $finishReason = $response->json('choices.0.finish_reason', 'stop');

                if ($finishReason === 'refusal') {
                    $refusalMsg = $response->json('choices.0.message.refusal', '');
                    $this->resolveReservation($reservationId, $inputTokens, $outputTokens, 'error', 'Refusal: ' . $refusalMsg);
                    throw new \RuntimeException('AI отказался от генерации: ' . mb_substr($refusalMsg, 0, 200));
                }

                if ($finishReason === 'length') {
                    $this->resolveReservation($reservationId, $inputTokens, $outputTokens, 'error', 'finish_reason=length');
                    throw new \RuntimeException('AI ответ обрезан (finish_reason=length). Уменьшите max_tokens или сократите промпт.');
                }

                $content = $response->json('choices.0.message.content', '{}');
                $parsed  = json_decode($content, true);

                if (!is_array($parsed)) {
                    $this->resolveReservation($reservationId, $inputTokens, $outputTokens, 'error', 'Invalid JSON response');
                    throw new \RuntimeException('AI вернул не-JSON ответ: ' . mb_substr($content, 0, 200));
                }

                $this->resolveReservation($reservationId, $inputTokens, $outputTokens, 'success', null, $durationMs);

                return $this->normalise($parsed, $data);

            } catch (RequestException $e) {
                $lastError = $e;
                $status    = $e->response?->status() ?? 0;

                if ($status === 400) {
                    $apiMsg    = $e->response?->json('error.message', 'Invalid request');
                    $lastError = new \RuntimeException('OpenAI отклонил запрос (HTTP 400): ' . $apiMsg);
                    Log::error('SEO AI: bad request (HTTP 400)', ['entity_id' => $entityId, 'api_msg' => $apiMsg]);
                    break;
                }

                if ($status === 429 && $attempt < $this->retries) {
                    sleep(min(2 ** $attempt * 3, 30));
                    $attempt++;
                    continue;
                }

                if (in_array($status, [401, 403])) {
                    Log::error('SEO AI: auth error', ['status' => $status, 'entity_id' => $entityId]);
                    break;
                }

                break;

            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                // On connection timeout the API may have received and processed the request.
                // Leave the reservation as 'reserved' — it expires naturally after 10 min.
                $lastError        = new \RuntimeException('Таймаут или недоступность api.openai.com: ' . $e->getMessage());
                $leaveReservation = true;
                break;

            } catch (\Throwable $e) {
                $lastError = $e;
                break;
            }
        }

        $errMsg = $lastError?->getMessage();
        if (!$leaveReservation) {
            $this->resolveReservation($reservationId, $inputTokens ?? 0, $outputTokens ?? 0, 'error', $errMsg);
        }

        Log::error('SEO AI: generation failed', ['entity_id' => $entityId, 'error' => $errMsg]);
        throw new \RuntimeException('SEO AI генерация не удалась: ' . $errMsg);
    }

    // ─────────────────────────────────────────────────────────────────
    // Budget reservation helpers
    // ─────────────────────────────────────────────────────────────────

    /**
     * Atomically check budget limits and create a reservation under a single cache lock.
     * Worst-case cost = (retries+1) attempts × (input + output) tokens.
     */
    private function checkAndReserve(string $entityType, ?string $entityId, string $systemMsg, string $prompt): ?int
    {
        $estimatedInput = $this->estimateInputTokens($systemMsg, $prompt);
        // Reserve for worst case: all retry attempts consume full tokens
        $estimatedCost  = AiUsageLog::estimateCost($this->model, $estimatedInput, $this->maxTokens)
                        * ($this->retries + 1);

        $lock     = Cache::lock('seo-budget-check', 10);
        if (!$lock->block(5)) {
            throw new \RuntimeException('Не удалось получить блокировку бюджета');
        }
        try {
            if ($this->dailyLimit > 0) {
                $today = AiUsageLog::todayCostUsd();
                if ($today + $estimatedCost > $this->dailyLimit) {
                    throw new BudgetLimitException(
                        "Дневной лимит расходов \${$this->dailyLimit} достигнут (потрачено \$" . number_format($today, 4) . ').'
                    );
                }
            }
            if ($this->monthlyLimit > 0) {
                $month = AiUsageLog::monthCostUsd();
                if ($month + $estimatedCost > $this->monthlyLimit) {
                    throw new BudgetLimitException(
                        "Месячный лимит расходов \${$this->monthlyLimit} достигнут."
                    );
                }
            }
            $batchId=\Illuminate\Support\Facades\Context::getHidden('seo_batch_id');
            $cap=(float) SeoAiSetting::current()->job_limit_usd;
            if($batchId && $cap>0) {
                $spent=AiUsageLog::where('seo_batch_id',$batchId)->where(fn ($q) => $q->whereIn('status',['success','error'])
                    ->orWhere(fn ($r)=>$r->where('status','reserved')->where('created_at','>=',now()->subMinutes(10))))->sum('cost_usd');
                if ($spent+$estimatedCost>$cap) throw new \RuntimeException('Достигнут лимит пакетного задания SEO');
            }
            $log = AiUsageLog::create([
                'seo_batch_id' => $batchId,
                'entity_type'    => $entityType,
                'entity_id'      => $entityId,
                'provider'       => 'openai',
                'model'          => $this->model,
                'input_tokens'   => 0,
                'output_tokens'  => 0,
                'cost_usd'       => $estimatedCost,
                'status'         => 'reserved',
                'prompt_version' => self::PROMPT_VERSION,
            ]);
            return $log->id;
        } finally {
            $lock->release();
        }
    }

    private function estimateInputTokens(string $systemMsg, string $prompt): int
    {
        return (int) ceil((mb_strlen($systemMsg) + mb_strlen($prompt)) / 3.5);
    }

    private function resolveReservation(?int $reservationId, int $input, int $output, string $status, ?string $error, int $durationMs = 0): void
    {
        if (!$reservationId) {
            return;
        }
        try {
            AiUsageLog::where('id', $reservationId)->update([
                'input_tokens'  => $input,
                'output_tokens' => $output,
                'cost_usd'      => AiUsageLog::estimateCost($this->model, $input, $output),
                'duration_ms'   => $durationMs,
                'status'        => $status,
                'error_message' => $error,
            ]);
        } catch (\Throwable) {
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // System prompts
    // ─────────────────────────────────────────────────────────────────

    private function defaultProductSystemPrompt(): string
    {
        return <<<'PROMPT'
Ты — опытный SEO-копирайтер для казахстанского интернет-магазина NetBazar (Алматы, Казахстан).

ЗАДАЧА: написать SEO-контент на русском языке для конкретного товара.

ТРЕБОВАНИЯ К ЯЗЫКУ И СТИЛЮ:
- Русский язык, грамотный, естественный, без шаблонных фраз
- Целевой рынок: Казахстан, г. Алматы
- НЕ придумывай бренды, характеристики, цены, гарантии или технические данные, которых нет в исходных данных
- НЕ добавляй текст "No brand" в SEO-контент — если бренда нет, просто опусти
- Пиши конкретно о товаре, избегай размытых обобщений

ЗАПРЕЩЁННЫЕ ФРАЗЫ (не использовать нигде):
- "лучшая цена", "самая низкая цена", "отличная цена"
- "официальный дилер", "официальный магазин", "авторизованный дистрибьютор"
- "гарантированное наличие", "всегда в наличии"
- "бесплатная доставка" (если это не подтверждено в данных)
- "оригинальный товар", "оригинал"
- "№1 в Казахстане", "лучший в Казахстане"
- "заказывайте прямо сейчас", "не пропустите шанс", "успейте купить"
- "высокое качество", "отличное качество" (без подтверждённых фактов)

ПРОТИВОРЕЧИЯ: если в данных товара есть противоречие (например, в названии «60×80 см», а в описании «80×60»), добавь в поле warnings конкретное предупреждение.

ТРЕБОВАНИЯ К ПОЛЯМ:
- seo_title: 50–70 символов, конкретный товар + бренд (если есть) + NetBazar; не копировать h1
- meta_description: 120–160 символов, 2–3 ключевых параметра + мягкий призыв к действию
- h1: 30–80 символов, понятный покупателю заголовок страницы товара
- editorial_description: 100–300 слов — что это, зачем нужно, ключевые особенности; только из подтверждённых данных
- primary_keyword: главный поисковый запрос под этот товар
- secondary_keywords: 2–5 дополнительных запросов
- search_intent: "commercial" / "informational" / "navigational"
- warnings: предупреждения если данных недостаточно, есть противоречия или сомнения в фактах
- missing_information: чего не хватает для качественного SEO (пустой массив если всё есть)

ПОВЕДЕНИЕ ПРИ СКУДНЫХ ДАННЫХ:
Если товар без бренда, без описания и без характеристик — опирайся только на название и категорию.
Добавь в missing_information конкретный список недостающих данных.
Не придумывай характеристики — лучше короткий точный текст, чем длинный неточный.
PROMPT;
    }

    private function defaultCategorySystemPrompt(): string
    {
        return <<<'PROMPT'
Ты — опытный SEO-копирайтер для казахстанского интернет-магазина NetBazar (Алматы, Казахстан).

ЗАДАЧА: написать SEO-контент для страницы категории товаров.

ТРЕБОВАНИЯ:
- Русский язык, грамотный, естественный
- Контент должен описывать ассортимент категории, а не один конкретный товар
- НЕ перечисляй конкретные SKU или внутренние артикулы
- Целевой рынок: Казахстан, г. Алматы

ЗАПРЕЩЁННЫЕ ФРАЗЫ: "лучшая цена", "самая низкая цена", "официальный дилер", "№1 в Казахстане", "заказывайте прямо сейчас"

ТРЕБОВАНИЯ К ПОЛЯМ:
- seo_title: 50–70 символов, "Купить [категория] в Алматы — NetBazar" или вариация
- meta_description: 120–160 символов, что найдёт покупатель + призыв; НЕ указывай конкретное количество товаров — эта цифра меняется и устаревает
- h1: 30–60 символов, понятный заголовок категории или страницы
- editorial_description: 80–200 слов — для чего нужны товары, на что обращать внимание при выборе; только из переданных данных, без домыслов
- primary_keyword: главный запрос для этой категории или страницы
- secondary_keywords: 2–4 дополнительных запроса
- search_intent: "commercial"
- warnings: предупреждения если данных недостаточно
- missing_information: пустой массив если всё есть

ЗАПРЕЩЕНО: указывать конкретные числа товаров ("более 2000", "свыше 500"), выдумывать ассортимент которого нет, добавлять шаблонные рекламные фразы.
PROMPT;
    }

    // ─────────────────────────────────────────────────────────────────
    // Prompt builders
    // ─────────────────────────────────────────────────────────────────

    private function buildProductPrompt(array $data): string
    {
        $brand = ($data['brand'] ?? null) && ($data['brand'] !== 'No brand') ? $data['brand'] : null;

        $lines = [
            'ТОВАР ДЛЯ SEO-ОПТИМИЗАЦИИ:',
            'Название: '  . ($data['name'] ?? ''),
            'Артикул: '   . ($data['sku'] ?? ''),
        ];

        if ($brand) {
            $lines[] = 'Бренд: ' . $brand;
        }
        if (!empty($data['category'])) {
            $lines[] = 'Основная категория: ' . $data['category'];
        }
        if (!empty($data['category_path'])) {
            $lines[] = 'Иерархия категорий: ' . $data['category_path'];
        }
        if (!empty($data['manual_categories'])) {
            $lines[] = 'Категории сайта: ' . implode(', ', (array) $data['manual_categories']);
        }
        if (!empty($data['description'])) {
            $lines[] = 'Описание: ' . mb_substr($data['description'], 0, 800);
        }
        if (!empty($data['editorial_description'])) {
            $lines[] = 'Редакционное описание (есть, улучши или оставь): '
                     . mb_substr($data['editorial_description'], 0, 500);
        }
        if (!empty($data['existing_seo'])) {
            $lines[] = 'Текущее SEO (не копировать, только для контекста): '
                     . json_encode($data['existing_seo'], JSON_UNESCAPED_UNICODE);
        }
        if (!empty($data['attributes'])) {
            $attrStr = collect($data['attributes'])->take(15)
                ->map(fn ($v, $k) => is_array($v)
                    ? (($v['name'] ?? $k) . ': ' . ($v['value'] ?? ''))
                    : "$k: $v")
                ->filter(fn ($s) => trim($s) !== ':')
                ->join('; ');
            if ($attrStr) {
                $lines[] = 'Характеристики: ' . $attrStr;
            }
        }

        return implode("\n", $lines);
    }

    private function buildCategoryPrompt(array $data): string
    {
        $lines = [
            'КАТЕГОРИЯ ДЛЯ SEO-ОПТИМИЗАЦИИ:',
            'Название категории: ' . ($data['name'] ?? ''),
        ];

        if (!empty($data['path'])) {
            $lines[] = 'Путь в дереве: ' . $data['path'];
        }
        if (!empty($data['subcategories'])) {
            $lines[] = 'Подкатегории: ' . implode(', ', array_slice((array) $data['subcategories'], 0, 10));
        }
        if (!empty($data['product_count'])) {
            $lines[] = 'Товаров в категории: ' . $data['product_count'];
        }
        if (!empty($data['top_brands'])) {
            $lines[] = 'Топ-бренды: ' . implode(', ', array_slice((array) $data['top_brands'], 0, 8));
        }
        if (!empty($data['price_min_kzt']) && !empty($data['price_max_kzt'])) {
            $min = number_format((int) $data['price_min_kzt'], 0, '.', ' ');
            $max = number_format((int) $data['price_max_kzt'], 0, '.', ' ');
            $lines[] = "Диапазон цен: от {$min} до {$max} тенге";
        }
        if (!empty($data['sample_products'])) {
            $lines[] = 'Примеры товаров (от дешёвых): ' . implode(', ', array_slice((array) $data['sample_products'], 0, 8));
        }

        return implode("\n", $lines);
    }

    // ─────────────────────────────────────────────────────────────────
    // Response normalisation
    // ─────────────────────────────────────────────────────────────────

    private function normalise(array $parsed, array $data): array
    {
        $brand = ($data['brand'] ?? null) && ($data['brand'] !== 'No brand') ? $data['brand'] : null;
        $name  = $data['name'] ?? 'Товар';

        return [
            'seo_title'             => $this->str($parsed['seo_title'] ?? null) ?: mb_substr(($brand ? $brand . ' ' : '') . $name . ' — NetBazar', 0, 70),
            'meta_description'      => $this->str($parsed['meta_description'] ?? null) ?: '',
            'h1'                    => $this->str($parsed['h1'] ?? null) ?: $name,
            'editorial_description' => $this->str($parsed['editorial_description'] ?? null) ?: '',
            'primary_keyword'       => $this->str($parsed['primary_keyword'] ?? null) ?: '',
            'secondary_keywords'    => (array) ($parsed['secondary_keywords'] ?? []),
            'search_intent'         => $this->str($parsed['search_intent'] ?? 'commercial'),
            'warnings'              => (array) ($parsed['warnings'] ?? []),
            'missing_information'   => (array) ($parsed['missing_information'] ?? []),
        ];
    }

    private function str(?string $value): string
    {
        return trim($value ?? '');
    }
}
