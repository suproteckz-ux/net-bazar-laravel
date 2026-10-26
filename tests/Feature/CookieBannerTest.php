<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CookieBannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_cookie_banner_renders_on_homepage(): void
    {
        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertSee('nb-cookie-banner', false);
    }

    public function test_cookie_banner_has_correct_text(): void
    {
        $response = $this->get('/');
        $response->assertSee('Мы используем cookie для работы сайта и улучшения сервиса', false);
        $response->assertSee('Принять', false);
        $response->assertSee('Отклонить необязательные', false);
    }

    public function test_cookie_banner_does_not_have_duplicate_display_inline(): void
    {
        $response = $this->get('/');
        $content = $response->getContent();
        // The banner div must NOT have inline display: the CSS-only approach is used.
        // Specifically, the element's opening tag must not contain two "display:" tokens.
        preg_match('/<div id="nb-cookie-banner"[^>]*>/', $content, $matches);
        $this->assertNotEmpty($matches, 'Banner div not found in page output');
        $this->assertLessThanOrEqual(
            1,
            substr_count($matches[0], 'display:'),
            'Banner div must not have duplicate display: in its opening tag'
        );
    }

    public function test_footer_cookie_settings_link_uses_correct_label(): void
    {
        $response = $this->get('/');
        $response->assertSee('Настройки cookie', false);
        $response->assertDontSee('Настройки куки', false);
    }
}
