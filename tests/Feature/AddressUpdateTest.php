<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AddressUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_STREET = 'Муратбаева, 134';
    private const NEW_OFFICE = 'офис 211';
    private const OLD_STREET = 'Муратбаева, 138';

    public function test_config_address_contains_new_street_number(): void
    {
        $address = config('netbazar.contact.address');
        $this->assertStringContainsString(self::NEW_STREET, $address,
            'config netbazar.contact.address must reference Муратбаева, 134');
        $this->assertStringContainsString(self::NEW_OFFICE, $address,
            'config netbazar.contact.address must include офис 211');
        $this->assertStringNotContainsString(self::OLD_STREET, $address,
            'config netbazar.contact.address must not reference old number 138');
    }

    public function test_config_address_full_contains_new_street_number(): void
    {
        $full = config('netbazar.contact.address_full');
        $this->assertStringContainsString(self::NEW_STREET, $full);
        $this->assertStringContainsString(self::NEW_OFFICE, $full);
        $this->assertStringNotContainsString(self::OLD_STREET, $full);
    }

    public function test_contacts_page_shows_new_address(): void
    {
        $response = $this->get(route('info.contacts'));
        $response->assertStatus(200);
        $response->assertSee(self::NEW_STREET, false);
        $response->assertSee(self::NEW_OFFICE, false);
        $response->assertDontSee(self::OLD_STREET, false);
    }

    public function test_contacts_meta_description_contains_new_address(): void
    {
        $content = $this->get(route('info.contacts'))->getContent();
        $this->assertMatchesRegularExpression(
            '/meta name="description"[^>]*134/',
            $content,
            'meta description must reference street number 134'
        );
        $this->assertStringNotContainsString(
            'Муратбаева, 138',
            $content,
            'meta description must not reference old street number 138'
        );
    }

    public function test_delivery_page_shows_new_address(): void
    {
        $response = $this->get(route('info.delivery'));
        $response->assertStatus(200);
        $response->assertSee(self::NEW_STREET, false);
        $response->assertSee(self::NEW_OFFICE, false);
        $response->assertDontSee(self::OLD_STREET, false);
    }

    public function test_homepage_footer_shows_new_address(): void
    {
        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertSee(self::NEW_STREET, false);
        $response->assertDontSee(self::OLD_STREET, false);
    }
}
