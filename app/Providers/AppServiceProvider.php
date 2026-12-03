<?php

namespace App\Providers;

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
            $provider = config('seo.ai.provider', 'mock');
            return $provider === 'openai' ? new OpenAiSeoProvider() : new MockSeoAiProvider();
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
