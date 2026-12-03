<?php

namespace App\Services\Seo;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenAiSeoProvider implements SeoAiProvider
{
    private string $apiKey;
    private string $model;
    private int    $maxTokens;
    private float  $temperature;
    private int    $timeout;
    private int    $retries;

    public function __construct()
    {
        $this->apiKey      = config('seo.ai.api_key', '');
        $this->model       = config('seo.ai.model', 'gpt-4o-mini');
        $this->maxTokens   = config('seo.ai.max_tokens', 800);
        $this->temperature = config('seo.ai.temperature', 0.4);
        $this->timeout     = config('seo.ai.timeout', 30);
        $this->retries     = config('seo.ai.retries', 2);
    }

    public function generateProductSeo(array $productData): array
    {
        $prompt = $this->buildPrompt($productData);

        $attempt = 0;
        $lastError = null;

        while ($attempt <= $this->retries) {
            try {
                $response = Http::withToken($this->apiKey)
                    ->timeout($this->timeout)
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model'       => $this->model,
                        'messages'    => [
                            ['role' => 'system', 'content' => $this->systemPrompt()],
                            ['role' => 'user',   'content' => $prompt],
                        ],
                        'max_tokens'  => $this->maxTokens,
                        'temperature' => $this->temperature,
                        'response_format' => ['type' => 'json_object'],
                    ]);

                $response->throw();

                $content = $response->json('choices.0.message.content', '{}');
                $parsed  = json_decode($content, true);

                if (!is_array($parsed)) {
                    throw new \RuntimeException('AI returned non-JSON response: ' . substr($content, 0, 200));
                }

                return $this->normalise($parsed, $productData);

            } catch (RequestException $e) {
                $lastError = $e;
                $status    = $e->response?->status() ?? 0;

                // Rate limit — wait and retry
                if ($status === 429 && $attempt < $this->retries) {
                    sleep(min(2 ** $attempt * 2, 30));
                    $attempt++;
                    continue;
                }

                // Auth errors — no point retrying
                if (in_array($status, [401, 403])) {
                    Log::error('SEO AI: auth error', ['status' => $status, 'sku' => $productData['sku'] ?? '']);
                    throw new \RuntimeException('OpenAI authentication failed (HTTP ' . $status . ')');
                }

                break;

            } catch (\Throwable $e) {
                $lastError = $e;
                break;
            }
        }

        Log::error('SEO AI: generation failed', [
            'sku'   => $productData['sku'] ?? '',
            'error' => $lastError?->getMessage(),
        ]);

        throw new \RuntimeException('SEO AI generation failed: ' . $lastError?->getMessage());
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
Ты — SEO-копирайтер для казахстанского интернет-магазина NetBazar (Алматы).
Задача: написать SEO-контент на русском языке для конкретного товара.

Требования:
- Язык: русский, грамотный, без шаблонных рекламных фраз
- Целевой рынок: Казахстан, г. Алматы
- НЕ придумывай бренды, характеристики, гарантии и цены
- НЕ добавляй бренд "No brand" в тексты
- НЕ копируй одинаковые фразы во все поля
- seo_title: 50-70 символов
- meta_description: 120-160 символов
- h1: 30-80 символов, конкретное название товара
- editorial_description: полезный, информативный текст 100-250 слов на основе реальных данных

Верни JSON строго в формате:
{
  "seo_title": "...",
  "meta_description": "...",
  "h1": "...",
  "editorial_description": "...",
  "primary_keyword": "...",
  "secondary_keywords": ["...", "..."],
  "warnings": []
}
PROMPT;
    }

    private function buildPrompt(array $data): string
    {
        $brand = ($data['brand'] ?? null) && ($data['brand'] !== 'No brand') ? $data['brand'] : null;

        $lines = [
            'Название: ' . ($data['name'] ?? ''),
            'Артикул: '  . ($data['sku'] ?? ''),
        ];
        if ($brand)                     $lines[] = 'Бренд: '       . $brand;
        if (!empty($data['category']))  $lines[] = 'Категория: '   . $data['category'];
        if (!empty($data['model']))     $lines[] = 'Модель: '      . $data['model'];
        if (!empty($data['description'])) $lines[] = 'Описание из источника: ' . mb_substr($data['description'], 0, 600);
        if (!empty($data['attributes'])) {
            $attrStr = collect($data['attributes'])->take(10)
                ->map(fn($v, $k) => is_array($v) ? ($v['name'] ?? $k) . ': ' . ($v['value'] ?? '') : "$k: $v")
                ->join('; ');
            $lines[] = 'Характеристики: ' . $attrStr;
        }

        return implode("\n", $lines);
    }

    private function normalise(array $parsed, array $productData): array
    {
        $brand = ($productData['brand'] ?? null) && ($productData['brand'] !== 'No brand')
                     ? $productData['brand'] : null;

        // Ensure required fields exist
        $name = $productData['name'] ?? 'Товар';
        return [
            'seo_title'             => $this->str($parsed['seo_title'] ?? null) ?: ($brand ? $brand . ' ' : '') . $name . ' — NetBazar',
            'meta_description'      => $this->str($parsed['meta_description'] ?? null) ?: '',
            'h1'                    => $this->str($parsed['h1'] ?? null) ?: $name,
            'editorial_description' => $this->str($parsed['editorial_description'] ?? null) ?: '',
            'primary_keyword'       => $this->str($parsed['primary_keyword'] ?? null) ?: '',
            'secondary_keywords'    => (array) ($parsed['secondary_keywords'] ?? []),
            'warnings'              => (array) ($parsed['warnings'] ?? []),
        ];
    }

    private function str(?string $value): string
    {
        return trim($value ?? '');
    }
}
