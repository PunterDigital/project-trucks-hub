<?php

namespace Tests\Feature;

use App\Admin\Housekeeping;
use App\Models\Company;
use App\Models\CompanyEvent;
use App\Models\Delivery;
use App\Models\Post;
use App\Models\User;
use App\Support\ClientNetwork;
use App\Support\ImageStore;
use App\Support\LinkPreview;
use App\Support\PublicLimits;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Limits, cache and clean-up for the public pages that cost the most work (#7445). */
class PublicLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ImageStore::DISK);
    }

    private function disk(): Filesystem
    {
        return Storage::disk(ImageStore::DISK);
    }

    private function visitor(string $visitor): self
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '162.158.10.20'])
            ->withHeaders(['X-Forwarded-For' => $visitor, 'X-Forwarded-Proto' => 'https']);
    }

    private function event(Company $company): CompanyEvent
    {
        $event = new CompanyEvent(['title' => 'Friday convoy', 'starts_at' => now()->addDays(2), 'game' => 'ets2', 'start_city' => 'Calais', 'dest_city' => 'Duisburg']);
        $event->company_id = $company->id;
        $event->save();

        return $event;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function limitedPages(): array
    {
        return [
            'preview image' => ['preview-image', '/og/driver/999999.png'],
            'sitemap' => ['sitemap', '/sitemap.xml'],
            'driver search' => ['public-search', '/drivers?search=x'],
            'company search' => ['public-search', '/companies?search=x'],
            'event calendar' => ['event-calendar', '/events/999999.ics'],
            'invite page' => ['invite-page', '/invite/'.str_repeat('a', 40)],
        ];
    }

    #[DataProvider('limitedPages')]
    public function test_each_page_counts_requests_per_visitor(string $limiter, string $path): void
    {
        $max = PublicLimits::PER_MINUTE[$limiter];

        $first = $this->visitor('203.0.113.5')->get($path);
        $first->assertHeader('X-RateLimit-Limit', (string) $max)
            ->assertHeader('X-RateLimit-Remaining', (string) ($max - 1));
        $this->visitor('203.0.113.5')->get($path)->assertHeader('X-RateLimit-Remaining', (string) ($max - 2));

        // Someone else behind the same Cloudflare edge has their own count.
        $this->visitor('203.0.113.6')->get($path)->assertHeader('X-RateLimit-Remaining', (string) ($max - 1));
    }

    public function test_over_the_limit_is_a_429_until_the_minute_is_over(): void
    {
        for ($i = 0; $i < PublicLimits::PER_MINUTE['sitemap']; $i++) {
            $this->visitor('203.0.113.5')->get('/sitemap.xml')->assertOk();
        }
        $this->visitor('203.0.113.5')->get('/sitemap.xml')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->visitor('203.0.113.6')->get('/sitemap.xml')->assertOk();

        $this->travel(61)->seconds();
        $this->visitor('203.0.113.5')->get('/sitemap.xml')->assertOk();
    }

    public function test_signed_in_drivers_on_one_connection_do_not_share_the_search_limit(): void
    {
        $max = PublicLimits::PER_MINUTE['public-search'];
        [$ana, $ben] = User::factory()->count(2)->create()->all();

        $this->actingAs($ana)->visitor('203.0.113.5')->get('/drivers')->assertHeader('X-RateLimit-Remaining', (string) ($max - 1));
        $this->actingAs($ben)->visitor('203.0.113.5')->get('/drivers')->assertHeader('X-RateLimit-Remaining', (string) ($max - 1));
        $this->actingAs($ana)->visitor('203.0.113.9')->get('/drivers')->assertHeader('X-RateLimit-Remaining', (string) ($max - 2));
    }

    public function test_an_ipv6_block_counts_as_one_visitor(): void
    {
        $this->assertSame('2001:db8:1:2::/64', ClientNetwork::of('2001:db8:1:2:ffff::9'));
        $this->assertSame('2001:db8:1:3::/64', ClientNetwork::of('2001:0DB8:0001:0003::1'));
        $this->assertSame('203.0.113.5', ClientNetwork::of('203.0.113.5'));
        $this->assertSame('203.0.113.5', ClientNetwork::of('::ffff:203.0.113.5'));
        $this->assertSame('', ClientNetwork::of(null));

        $max = PublicLimits::PER_MINUTE['sitemap'];
        $this->visitor('2001:db8:1:2::1')->get('/sitemap.xml')->assertHeader('X-RateLimit-Remaining', (string) ($max - 1));
        $this->visitor('2001:db8:1:2:ffff::9')->get('/sitemap.xml')->assertHeader('X-RateLimit-Remaining', (string) ($max - 2));
        $this->visitor('2001:db8:1:3::1')->get('/sitemap.xml')->assertHeader('X-RateLimit-Remaining', (string) ($max - 1));
    }

    public function test_the_sitemap_is_built_once_an_hour(): void
    {
        $this->get('/sitemap.xml')->assertOk();
        User::factory()->create(['username' => 'late-larry']);

        DB::enableQueryLog();
        $this->assertStringNotContainsString('late-larry', (string) $this->get('/sitemap.xml')->assertOk()->getContent());
        $this->assertSame([], DB::getQueryLog());

        $this->travel(61)->minutes();
        $this->assertStringContainsString('late-larry', (string) $this->get('/sitemap.xml')->assertOk()->getContent());
    }

    public function test_a_profile_that_goes_private_or_away_leaves_the_sitemap_at_once(): void
    {
        $pia = User::factory()->create(['username' => 'pia']);
        $dan = User::factory()->create(['username' => 'dan']);
        $xml = (string) $this->get('/sitemap.xml')->getContent();
        $this->assertStringContainsString('/drivers/pia<', $xml);
        $this->assertStringContainsString('/drivers/dan<', $xml);

        $pia->forceFill(['profile_private' => true])->save();
        $this->assertStringNotContainsString('/drivers/pia<', (string) $this->get('/sitemap.xml')->getContent());

        $dan->delete();
        $this->assertStringNotContainsString('/drivers/dan<', (string) $this->get('/sitemap.xml')->getContent());
    }

    public function test_deleting_an_item_deletes_its_preview_image(): void
    {
        $company = Company::factory()->create();
        $event = $this->event($company);
        $driver = User::factory()->create();
        [$first, $second] = Delivery::factory()->count(2)->for($driver)->create()->all();
        $post = Post::factory()->create();
        $other = Delivery::factory()->create();

        $cards = ['company' => $company->id, 'event' => $event->id, 'driver' => $driver->id, 'post' => $post->id];
        foreach ($cards as $type => $id) {
            $this->disk()->put("og/{$type}/{$id}/a.png", 'x');
        }
        foreach ([$first, $second, $other] as $job) {
            $this->disk()->put("og/job/{$job->id}/a.png", 'x');
        }

        $first->delete();
        $this->disk()->assertMissing("og/job/{$first->id}/a.png");
        $this->disk()->assertExists("og/job/{$second->id}/a.png");

        $company->delete();
        $post->delete();
        // The account's other jobs go with it, by cascade.
        $driver->delete();

        foreach ($cards as $type => $id) {
            $this->disk()->assertMissing("og/{$type}/{$id}/a.png");
        }
        $this->disk()->assertMissing("og/job/{$second->id}/a.png");
        $this->disk()->assertExists("og/job/{$other->id}/a.png");
    }

    public function test_deleting_all_synced_jobs_deletes_their_preview_images(): void
    {
        $driver = User::factory()->create();
        $job = Delivery::factory()->for($driver)->create();
        $this->disk()->put("og/job/{$job->id}/a.png", 'x');

        LinkPreview::forgetJobsOf(User::factory()->create());
        $this->disk()->assertExists("og/job/{$job->id}/a.png");

        $this->actingAs($driver)->delete(route('privacy-settings.jobs.destroy'))->assertRedirect();
        $this->assertDatabaseCount('deliveries', 0);
        $this->disk()->assertMissing("og/job/{$job->id}/a.png");
    }

    public function test_a_card_that_is_no_longer_public_is_deleted_when_asked_for(): void
    {
        $driver = User::factory()->create();
        $this->get("/og/driver/{$driver->id}.png")->assertOk();
        $this->assertCount(1, $this->disk()->files("og/driver/{$driver->id}"));

        $driver->forceFill(['profile_private' => true])->save();
        $this->get("/og/driver/{$driver->id}.png")->assertNotFound();
        $this->assertSame([], $this->disk()->allFiles('og'));
    }

    public function test_old_preview_images_are_pruned_and_drawn_again_when_asked_for(): void
    {
        $driver = User::factory()->create();
        $this->get("/og/driver/{$driver->id}.png")->assertOk();
        $card = $this->disk()->files("og/driver/{$driver->id}")[0];
        $this->disk()->put('og/job/7/new.png', 'x');
        $this->disk()->put('og/job/7-abc.png', 'x'); // The layout before #7445.
        $this->disk()->put('avatars/keep.webp', 'x');
        touch($this->disk()->path($card), now()->subDays(Housekeeping::PREVIEW_KEEP_DAYS + 1)->getTimestamp());
        touch($this->disk()->path('avatars/keep.webp'), now()->subYear()->getTimestamp());

        $this->artisan('hub:prune')->expectsOutput('Link-preview images deleted: 2')->assertSuccessful();

        $this->assertSame(['og/job/7/new.png'], $this->disk()->allFiles('og'));
        $this->assertFalse($this->disk()->directoryExists("og/driver/{$driver->id}"));
        $this->disk()->assertExists('avatars/keep.webp');

        $this->get("/og/driver/{$driver->id}.png")->assertOk();
        $this->disk()->assertExists($card);
    }
}
