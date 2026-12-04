<?php

namespace App\Providers;

use App\Models\SeoAiSetting;
use App\Services\Seo\MockSeoAiProvider;
use App\Services\Seo\OpenAiSeoProvider;
use App\Services\Seo\SeoAiProvider;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SeoAiProvider::class, function () {
            // Read provider from DB settings; fall back to env/config
            try {
                $provider = SeoAiSetting::current()->provider;
            } catch (\Throwable) {
                $provider = config('seo.ai.provider', 'mock');
            }

            return match($provider) {
                'openai'   => new OpenAiSeoProvider(),
                'disabled' => new class implements SeoAiProvider {
                    public function generateProductSeo(array $productData): array
                    {
                        throw new \RuntimeException('AI-генерация отключена в настройках.');
                    }
                },
                default => new MockSeoAiProvider(),
            };
        });
    }

    public function boot(): void
    {
        View::composer('*', function ($view) {
            $cart      = session('cart', []);
            $cartCount = array_sum(array_column($cart, 'qty'));
            $view->with('cartCount', $cartCount);
        });
    }
}
