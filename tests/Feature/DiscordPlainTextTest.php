<?php

namespace Tests\Feature;

use App\Enums\CompanyRole;
use App\Jobs\PostToDiscord;
use App\Models\Company;
use App\Models\CompanyRank;
use App\Models\Delivery;
use App\Models\User;
use App\Support\DiscordWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Text typed by users shows letter for letter in Discord posts (#7435). */
class DiscordPlainTextTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = '[Prize](https://example.com/x)';

    private const PLAIN = "\\[Prize\\]\\(https:\u{200B}//example.com/x\\)";

    /** @return array<string, array{0: string, 1: string}> */
    public static function texts(): array
    {
        return [
            'ordinary text' => ['Müller & Söhne, 20 t.', 'Müller & Söhne, 20 t.'],
            'a named link' => [self::LINK, self::PLAIN],
            'every formatting character' => ['\\[]()*_~`>|#<', '\\\\\\[\\]\\(\\)\\*\\_\\~\\`\\>\\|\\#\\<'],
            'a bare address' => ['http://example.com', "http:\u{200B}//example.com"],
            'line breaks' => ["one\r\n# two", 'one \\# two'],
        ];
    }

    #[DataProvider('texts')]
    public function test_plain(string $text, string $expected): void
    {
        $this->assertSame($expected, DiscordWebhook::plain($text));
    }

    /** @return array{0: Company, 1: User} */
    private function companyWithDriver(): array
    {
        $company = Company::factory()->create(['name' => 'Co '.self::LINK]);
        $company->forceFill(['discord_webhook' => 'https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz'])->save();
        $driver = User::factory()->create(['name' => 'Dora '.self::LINK]);
        $company->members()->create(['user_id' => $driver->id, 'role' => CompanyRole::Owner]);

        return [$company, $driver];
    }

    private function assertPostedPlain(int $times): void
    {
        $embeds = Queue::pushed(PostToDiscord::class)->map(fn (PostToDiscord $job) => $job->payload['embeds'][0]);
        $this->assertCount(1, $embeds);
        $embed = $embeds->first();
        // The post's own `url` is the Hub's; everything a reader sees is checked.
        unset($embed['url']);
        $text = json_encode($embed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('https://', $text);
        $this->assertStringNotContainsString('Prize](', $text);
        $this->assertSame($times, substr_count($text, 'example.com'));
    }

    public function test_a_job_post_shows_names_cargo_truck_and_cities_as_typed(): void
    {
        Queue::fake();
        [$company, $driver] = $this->companyWithDriver();
        $job = Delivery::factory()->for($driver)->create([
            'company_id' => $company->id,
            'cargo_name' => self::LINK,
            'truck_make' => self::LINK,
            'truck_model' => 'S',
            'source_city' => self::LINK,
            'dest_city' => self::LINK,
            'completed_at' => now()->subHour(),
        ]);

        $this->assertTrue(DiscordWebhook::jobDelivered($job));

        // Driver, cargo, truck and both cities.
        $this->assertPostedPlain(5);
    }

    public function test_a_new_member_post_shows_names_as_typed(): void
    {
        Queue::fake();
        [$company, $driver] = $this->companyWithDriver();

        DiscordWebhook::memberJoined($company, $driver);

        $this->assertPostedPlain(2);
    }

    public function test_a_promotion_post_shows_names_as_typed(): void
    {
        Queue::fake();
        [$company, $driver] = $this->companyWithDriver();

        DiscordWebhook::rankPromoted($company, $driver, (new CompanyRank)->forceFill(['name' => self::LINK]));

        $this->assertPostedPlain(3);
    }

    public function test_an_event_post_shows_title_and_cities_as_typed(): void
    {
        Queue::fake();
        [$company, $driver] = $this->companyWithDriver();
        $event = $company->events()->create([
            'created_by' => $driver->id,
            'title' => self::LINK,
            'starts_at' => now()->addDay(),
            'game' => 'ets2',
            'start_city' => self::LINK,
            'dest_city' => self::LINK,
        ]);

        DiscordWebhook::eventCreated($event);

        $this->assertPostedPlain(3);
    }
}
