<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Behind Cloudflare (#5703): only Cloudflare's ranges are trusted, so `$request->ip()` is the
 * visitor's address for per-IP limits, and a forged X-Forwarded-For from anyone else changes
 * nothing.
 */
class TrustedProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/ip', fn (Request $request) => response()->json([
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
            'host' => $request->getHost(),
        ]));
    }

    public function test_a_cloudflare_edge_passes_the_visitor_address_on(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '162.158.10.20'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.5', 'X-Forwarded-Proto' => 'https'])
            ->getJson('/_test/ip')
            ->assertJson(['ip' => '203.0.113.5', 'secure' => true]);

        // Over an IPv6 edge the last entry counts, the one Cloudflare added.
        $this->withServerVariables(['REMOTE_ADDR' => '2606:4700::1'])
            ->withHeaders(['X-Forwarded-For' => '10.0.0.1, 203.0.113.5'])
            ->getJson('/_test/ip')
            ->assertJson(['ip' => '203.0.113.5']);
    }

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function cloudflareHeaders(): array
    {
        return [
            'the header alone' => [['CF-Connecting-IP' => '203.0.113.5'], '203.0.113.5'],
            'the header over the list' => [['X-Forwarded-For' => '198.51.100.99, 2a06:98c0:3600::103', 'CF-Connecting-IP' => '203.0.113.5'], '203.0.113.5'],
            'the header over a bad list' => [['X-Forwarded-For' => 'nonsense', 'CF-Connecting-IP' => '203.0.113.5'], '203.0.113.5'],
            'an IPv6 visitor' => [['X-Forwarded-For' => '2001:db8::7', 'CF-Connecting-IP' => '2001:db8::7'], '2001:db8::7'],
            'a Cloudflare address last' => [['X-Forwarded-For' => '198.51.100.99, 2a06:98c0:3600::103'], '2a06:98c0:3600::103'],
            'nothing usable' => [['X-Forwarded-For' => 'nonsense'], '162.158.10.20'],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('cloudflareHeaders')]
    public function test_the_address_is_the_one_cloudflare_gives(array $headers, string $ip): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '162.158.10.20'])
            ->withHeaders($headers)
            ->getJson('/_test/ip')
            ->assertJson(['ip' => $ip]);
    }

    public function test_anyone_else_keeps_their_own_address(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.5', 'X-Forwarded-Proto' => 'https'])
            ->getJson('/_test/ip')
            ->assertJson(['ip' => '198.51.100.7', 'secure' => false]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeaders(['CF-Connecting-IP' => '203.0.113.5'])
            ->getJson('/_test/ip')
            ->assertJson(['ip' => '198.51.100.7']);
    }

    public function test_a_forwarded_host_is_never_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '162.158.10.20'])
            ->withHeaders(['X-Forwarded-Host' => 'evil.example'])
            ->getJson('/_test/ip')
            ->assertJson(['host' => parse_url((string) config('app.url'), PHP_URL_HOST)]);
    }
}
