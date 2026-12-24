<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T-240: budget figures only on the password-protected /admin page. T-243: headings carry their real text. */
class AdminPageTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-staple';

    private function withPassword(?string $pw): void
    {
        config(['planner.env_keys.ADMIN_PASSWORD' => $pw, 'planner.vault_enabled' => false]);
    }

    public function test_home_page_shows_no_budget(): void
    {
        $this->get('/')->assertOk()->assertDontSee('Paid backup')->assertDontSee('$2.00');
    }

    public function test_admin_does_not_exist_without_a_password(): void
    {
        $this->withPassword(null);
        $this->get('/admin')->assertNotFound();
    }

    public function test_admin_asks_for_a_login_and_rejects_a_wrong_password(): void
    {
        $this->withPassword(self::PASSWORD);
        $this->get('/admin')->assertStatus(401)->assertHeader('WWW-Authenticate');
        $this->withBasicAuth('admin', 'wrong-password-123')->get('/admin')->assertStatus(401);
        $this->withBasicAuth('someone', self::PASSWORD)->get('/admin')->assertStatus(401);
    }

    public function test_admin_shows_the_budget_with_the_right_password(): void
    {
        $this->withPassword(self::PASSWORD);
        $this->withBasicAuth('admin', self::PASSWORD)->get('/admin')
            ->assertOk()
            ->assertSee('Paid backup AI this month')
            ->assertSee('of $'.number_format((float) config('planner.fire.monthly_budget_usd'), 2).' used')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_letter_tile_heading_has_its_real_text_with_spaces(): void
    {
        $html = $this->get('/')->getContent();
        $this->assertStringContainsString('<span class="sr-only">plan a trip</span>', $html);
        $this->assertStringContainsString('<span class="tiles" aria-hidden="true">', $html);
        $this->assertStringNotContainsString('aria-label="plan a trip"', $html);
    }
}
