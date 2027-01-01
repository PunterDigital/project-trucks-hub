<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Tests\TestCase;

/** The Hub answers on APP_URL's host only, and its mails link there (#7428). */
class TrustedHostTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://hub.example.com']);
    }

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);

        parent::tearDown();
    }

    public function test_only_the_hubs_own_host_is_answered(): void
    {
        // The middleware does this itself, except in unit tests.
        $hosts = $this->app->make(TrustHosts::class)->hosts();
        $this->assertSame(['^hub\\.example\\.com$'], $hosts);
        Request::setTrustedHosts($hosts);

        $this->get('https://hub.example.com/up')->assertOk();
        $this->get('https://hub.example.com/login')->assertOk();
        foreach (['other.example', 'www.hub.example.com', 'hub.example.com.other.example', 'hubxexample.com'] as $host) {
            $this->get("https://{$host}/login")->assertBadRequest();
        }
    }

    public function test_the_new_password_link_is_on_the_hubs_own_address(): void
    {
        $user = User::factory()->create(['email' => 'driver@example.com']);
        $this->get('http://other.example/login');

        $mail = (new ResetPassword('the-token'))->toMail($user);

        $this->assertSame('https://hub.example.com/reset-password/the-token?email=driver%40example.com', $mail->actionUrl);
    }
}
