<?php

namespace App\Services\Seo;

use App\Models\AiUsageLog;
use App\Models\SeoAiSetting;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Uses OpenAI Chat Completions with JSON Schema Structured Outputs.
// Ref: https://platform.openai.com/docs/guides/structured-outputs
class OpenAiSeoProvider implements SeoAiProvider
{
    private string $apiKey;
    private string $model;
    private int    $maxTokens;
    private float  $temperature;
    private int    $timeout;
    private int    $retries;

    public const PROMPT_VERSION = '2.1';

    // JSON Schema for Structured Outputs (strict=true).
    // Rules: ALL properties must be in required; additionalProperties=false on every object;
    // nullable fields use anyOf:[{type:null},{...}].
    // Ref: https://platform.openai.com/docs/guides/structured-outputs
    private const RESPONSE_SCHEMA = [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => [
            'seo_title', 'meta_description', 'h1', 'editorial_description',
            'primary_keyword', 'secondary_keywords', 'search_intent',
            'warnings', 'missing_information',
        ],
        'properties'           => [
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
        // Read from DB settings first, fall back to .env / config
        try {
            $s = SeoAiSetting::current();
            $this->apiKey      = $s->resolvedApiKey();
            $this->model       = $s->model;
            $this->maxTokens   = $s->max_tokens;
            $this->timeout     = $s->timeout_seconds;
            $this->retries     = $s->retries;
        } catch (\Throwable) {
            $this->apiKey      = config('seo.ai.api_key', '');
            $this->model       = config('seo.ai.model', 'gpt-4o-mini');
            $this->maxTokens   = config('seo.ai.max_tokens', 1200);
            $this->timeout     = config('seo.ai.timeout', 45);
            $this->retries     = config('seo.ai.retries', 2);
        }
        $this->temperature = 0.3;
    }

    public function generateProductSeo(array $productData): array
    {
        if (empty($this->apiKey)) {
            throw new \RuntimeException('OpenAI API Key не задан. Введите ключ в «Настройки AI».');
        }

        $prompt  = $this->buildPrompt($productData);
        $attempt = 0;
        $lastError = null;
        $startTime = microtime(true);

        while ($attempt <= $this->retries) {
            try {
                $response = Http::withToken($this->apiKey)
                    ->timeout($this->timeout)
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model'    => $this->model,
                        'messages' => [
                            ['role' => 'system', 'content' => $this->systemPrompt()],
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

                // Refusal: model declined to generate
                if ($finishReason === 'refusal') {
                    $refusalMsg = $response->json('choices.0.message.refusal', '');
                    throw new \RuntimeException('AI отказался от генерации: ' . mb_substr($refusalMsg, 0, 200));
                }

                // length: output was truncated — JSON will likely be malformed
                if ($finishReason === 'length') {
                    throw new \RuntimeException('AI ответ обрезан (finish_reason=length). Уменьшите max_tokens или сократите промпт.');
                }

                $content = $response->json('choices.0.message.content', '{}');
                $parsed  = json_decode($content, true);

                if (!is_array($parsed)) {
                    throw new \RuntimeException('AI вернул не-JSON ответ: ' . mb_substr($content, 0, 200));
                }

                $result = $this->normalise($parsed, $productData);

                // Track usage
                try {
                    AiUsageLog::record(
                        provider:      'openai',
                        model:         $this->model,
                        inputTokens:   $inputTokens,
                        outputTokens:  $outputTokens,
                        status:        'success',
                        entityType:    'product',
                        entityId:      $productData['sku'] ?? null,
                        promptVersion: self::PROMPT_VERSION,
                        durationMs:    $durationMs,
                    );
                } catch (\Throwable) {
                    // Non-fatal: usage tracking failure must not stop generation
                }

                return $result;

            } catch (RequestException $e) {
                $lastError = $e;
                $status    = $e->response?->status() ?? 0;

                // HTTP 400: bad request — schema or parameter error, retrying won't help
                if ($status === 400) {
                    $apiMsg = $e->response?->json('error.message', 'Invalid request');
                    Log::error('SEO AI: bad request (HTTP 400)', [
                        'sku'     => $productData['sku'] ?? '',
                        'api_msg' => $apiMsg,
                    ]);
                    $lastError = new \RuntimeException('OpenAI отклонил запрос (HTTP 400): ' . $apiMsg);
                    break;
                }

                // HTTP 429: rate limited — exponential back-off, then give up
                if ($status === 429 && $attempt < $this->retries) {
                    sleep(min(2 ** $attempt * 3, 30));
                    $attempt++;
                    continue;
                }

                if (in_array($status, [401, 403])) {
                    Log::error('SEO AI: auth error', ['status' => $status, 'sku' => $productData['sku'] ?? '']);
                    break;
                }

                break;

            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $lastError = new \RuntimeException('Таймаут или недоступность api.openai.com: ' . $e->getMessage());
                break;

            } catch (\Throwable $e) {
                $lastError = $e;
                break;
            }
        }

        // Track failure
        try {
            AiUsageLog::record(
                provider:    'openai',
                model:       $this->model,
                inputTokens: 0, outputTokens: 0,
                status:      'error',
                entityType:  'product',
                entityId:    $productData['sku'] ?? null,
                errorMessage: $lastError?->getMessage(),
                promptVersion: self::PROMPT_VERSION,
            );
        } catch (\Throwable) {}

        Log::error('SEO AI: generation failed', [
            'sku'   => $productData['sku'] ?? '',
            'error' => $lastError?->getMessage(),
        ]);

        throw new \RuntimeException('SEO AI генерация не удалась: ' . $lastError?->getMessage());
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
Ты — опытный SEO-копирайтер для казахстанского интернет-магазина NetBazar (Алматы, Казахстан).

ЗАДАЧА: Написать SEO-контент на русском языке для конкретного товара из каталога.

ОБЯЗАТЕЛЬНЫЕ ТРЕБОВАНИЯ:
- Язык: русский, грамотный, естественный
- Целевой рынок: Казахстан, г. Алматы
- НЕ придумывай бренды, характеристики, цены или гарантии, которых нет в исходных данных
- НЕ добавляй текст "No brand" в SEO-контент
- НЕ используй неподтверждённые утверждения: "лучшая цена", "самая низкая цена", "официальный дилер", "гарантированное наличие", "бесплатная доставка", "оригинальный товар", "№1 в Казахстане"
- НЕ копируй одинаковые фразы во все поля
- НЕ перечисляй все характеристики в meta_description — выбери 2–3 ключевых

ТРЕБОВАНИЯ К ПОЛЯМ:
- seo_title: 50–70 символов, конкретное название + бренд (если есть) + NetBazar
- meta_description: 120–160 символов, конкретный товар + ключевые характеристики + призыв
- h1: 30–80 символов, понятный покупателю заголовок
- editorial_description: 100–300 слов, полезный текст для покупателя (что это, зачем, особенности)
- primary_keyword: главный поисковый запрос
- secondary_keywords: 2–5 дополнительных запросов
- search_intent: "commercial" / "informational" / "navigational"
- warnings: массив предупреждений если данных недостаточно или есть сомнения
PROMPT;
    }

    private function buildPrompt(array $data): string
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

    private function normalise(array $parsed, array $productData): array
    {
        $brand = ($productData['brand'] ?? null) && ($productData['brand'] !== 'No brand')
                     ? $productData['brand'] : null;
        $name  = $productData['name'] ?? 'Товар';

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
