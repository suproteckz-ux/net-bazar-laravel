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
        // Embedded widgets are outside App\Livewire and are not dashboard widgets.
        // Register their snapshot names on both initial GET and /livewire/update.
        \Livewire\Livewire::component('app.filament.widgets.gsc-stats-widget', \App\Filament\Widgets\GscStatsWidget::class);
        \Livewire\Livewire::component('app.filament.widgets.gsc-clicks-chart-widget', \App\Filament\Widgets\GscClicksChartWidget::class);

        View::composer('*', function ($view) {
            $cart      = session('cart', []);
            $cartCount = array_sum(array_column($cart, 'qty'));
            $view->with('cartCount', $cartCount);
        });
    }
}
