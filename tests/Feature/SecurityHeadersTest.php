<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Security headers from the app (#5533): every kind of response gets the same set. */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private function assertSecured(TestResponse $response): void
    {
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $response->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        // Forge's nginx already sends X-Frame-Options; a second one from the app would clash.
        $response->assertHeaderMissing('X-Frame-Options');
    }

    public function test_pages_api_answers_errors_and_feeds_all_carry_the_headers(): void
    {
        $this->assertSecured($this->get(route('home'))->assertOk());
        $this->assertSecured($this->get('/sitemap.xml')->assertOk());
        $this->assertSecured($this->get('/blog/feed')->assertOk());
        $this->assertSecured($this->get('/up')->assertOk());
        $this->assertSecured($this->get('/no-such-page')->assertNotFound());
        $this->assertSecured($this->getJson('/api/v1/me')->assertUnauthorized());
        $this->assertSecured($this->get(route('login'))->assertOk());

        $this->assertSecured($this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk());
    }

    public function test_pages_carry_a_script_policy_that_only_reports(): void
    {
        $first = $this->get(route('home'))->assertOk();
        $nonce = $this->nonceOf($first);
        $first->assertHeader('Content-Security-Policy-Report-Only', "script-src 'self' 'nonce-{$nonce}'");

        // Every script that runs carries the code; blocks of data need none.
        preg_match_all('/<script\b([^>]*)>/', (string) $first->getContent(), $tags);
        $running = array_filter($tags[1], fn (string $tag): bool => ! str_contains($tag, 'json"'));
        $this->assertNotEmpty($running);
        foreach ($running as $tag) {
            $this->assertStringContainsString("nonce=\"{$nonce}\"", $tag);
        }

        // Not once more for each of the preloaded files, or the headers get too long for nginx.
        $this->assertStringContainsString('modulepreload', (string) $first->headers->get('Link'));
        $this->assertStringNotContainsString('nonce', (string) $first->headers->get('Link'));

        // A new code for each page, which stays as uncacheable as it was.
        $second = $this->get(route('home'))->assertOk();
        $this->assertNotSame($nonce, $this->nonceOf($second));
        $this->assertSame('no-cache, private', $second->headers->get('Cache-Control'));

        $this->nonceOf($this->get('/no-such-page')->assertNotFound());
    }

    public function test_the_admin_panel_has_its_own_script_policy(): void
    {
        $staff = User::factory()->withTwoFactor()->create();
        $staff->forceFill(['is_staff' => true])->save();

        $response = $this->actingAs($staff)->get('/admin')->assertOk();
        $response->assertHeader('Content-Security-Policy-Report-Only', "script-src 'self' 'nonce-{$this->nonceOf($response)}' 'unsafe-eval'");
    }

    public function test_answers_that_are_not_pages_have_no_script_policy(): void
    {
        $this->get('/sitemap.xml')->assertOk()->assertHeaderMissing('Content-Security-Policy-Report-Only');
        $this->get('/blog/feed')->assertOk()->assertHeaderMissing('Content-Security-Policy-Report-Only');
        $this->getJson('/api/v1/me')->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    private function nonceOf(TestResponse $response): string
    {
        $policy = (string) $response->headers->get('Content-Security-Policy-Report-Only');
        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9]{40})'/", $policy, $match), $policy);

        return $match[1];
    }

    public function test_hsts_has_no_preload_yet(): void
    {
        $this->assertStringNotContainsString('preload', SecurityHeaders::HEADERS['Strict-Transport-Security']);
    }
}
