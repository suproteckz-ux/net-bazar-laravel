<?php

namespace Tests\Feature;

use App\Filament\Pages\SearchAnalytics;
use App\Filament\Widgets\GscStatsWidget;
use App\Models\GscSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AnalyticsPeriodTest extends TestCase
{
    use RefreshDatabase;

    public function test_period_updates(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $g = GscSetting::create(['site_url' => 'https://example.org', 'is_active' => true, 'service_account_email' => 'test@example.org', 'encrypted_key_json' => 'unused']);
        DB::table('gsc_daily_stats')->insert(['gsc_setting_id' => $g->id, 'date' => '2026-12-18', 'clicks' => 3, 'impressions' => 60, 'position' => 5, 'ctr' => 0.05]);
        $page = Livewire::test(SearchAnalytics::class);
        foreach ([90, 7, 28, 180, 365] as $days) {
            $page->set('period', (string) $days)->assertSet('period', (string) $days);
            $from = Carbon::parse('2026-12-18')->subDays($days - 1);
            $page->assertSet('dateTo', '2026-12-18')->assertSet('dateFrom', $from->toDateString())->assertSee($from->format('d.m.Y').' — 18.12.2026')
                ->assertSeeHtml('gsc-chart-widget-'.$from->toDateString())->assertSeeHtml('gsc-stats-widget-'.$from->toDateString());
            $this->assertCount(0, collect($page->effects['dispatches'] ?? [])->where('name', 'gscPeriodChanged'));
        }
        $page->set('period', 'all')->assertSet('dateFrom', '2026-12-18')->set('period', 'custom')->set('dateFrom', '2026-12-19')->assertSee('Укажите обе даты')->set('dateTo', '2026-12-20')->assertSee('Нет данных за выбранный период');
    }

    public function test_widget_requests(): void
    {
        config(['app.debug' => true]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        GscSetting::create(['site_url' => 'https://example.org', 'is_active' => true]);
        $components = [];
        $html = $this->get('/admin/search-analytics')->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        foreach ($matches[1] as $escaped) {
            $snapshot = html_entity_decode($escaped, ENT_QUOTES);
            $name = json_decode($snapshot, true)['memo']['name'];
            if (! str_contains($name, 'widgets.gsc-')) {
                continue;
            }

            $call = ['path' => '', 'method' => '__dispatch', 'params' => ['gscPeriodChanged', ['dateFrom' => '2026-12-12', 'dateTo' => '2026-12-18']]];
            $components[] = ['snapshot' => $snapshot, 'updates' => [], 'calls' => [$call, $call]];
        }
        $this->assertCount(2, $components);
        $this->withoutExceptionHandling()->postJson(app('livewire')->getUpdateUri(), ['components' => $components], ['X-Livewire' => 'true'])->assertOk();
    }

    public function test_comparison(): void
    {
        $g = GscSetting::create(['site_url' => 'https://example.org', 'is_active' => true]);
        for ($i = 1; $i <= 14; $i++) {
            DB::table('gsc_daily_stats')->insert(['gsc_setting_id' => $g->id, 'date' => sprintf('2026-12-%02d', $i), 'clicks' => $i <= 7 ? 8 : 4, 'impressions' => 100, 'position' => $i <= 7 ? 15 : 8, 'ctr' => 0.05]);
        }
        $widget = Livewire::test(GscStatsWidget::class, ['dateFrom' => '2026-12-08', 'dateTo' => '2026-12-14'])->assertSee('-50.0%')->assertSee('Позиция улучшилась');
        $stats = (new \ReflectionMethod($widget->instance(), 'getStats'))->invoke($widget->instance());
        $this->assertSame(['danger', 'gray', 'danger', 'success'], array_map(fn ($s) => $s->getColor(), $stats));
    }
}
