<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Support\Guides;
use App\Support\ImageStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Help guides at /guides (#5151). */
class GuideTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ImageStore::DISK);
        Http::fake(['api.github.com/*' => Http::response([], 404)]);
        config(['app.url' => 'https://hub.example.test', 'app.name' => 'Project Trucks']);
    }

    /** @return list<array<string, mixed>> */
    private function jsonLd(TestResponse $response): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', (string) $response->getContent(), $m);

        return array_map(fn (string $json) => (array) json_decode($json, true, flags: JSON_THROW_ON_ERROR), $m[1]);
    }

    public function test_there_are_guides_and_each_one_is_complete(): void
    {
        $guides = Guides::all();
        $this->assertGreaterThanOrEqual(6, count($guides));

        $titles = [];
        foreach ($guides as $guide) {
            $slug = $guide['slug'];
            $this->assertNotSame('', trim($guide['title']), $slug);
            $this->assertLessThanOrEqual(70, mb_strlen($guide['title']), "{$slug}: title too long for search results");
            $this->assertGreaterThanOrEqual(70, mb_strlen($guide['description']), $slug);
            $this->assertLessThanOrEqual(160, mb_strlen($guide['description']), "{$slug}: description over 160 characters");
            $this->assertNotSame('', trim($guide['answer'] ?? 'no short answer'), $slug);
            if (isset($guide['faq'])) {
                $this->assertGreaterThanOrEqual(3, count($guide['faq']), "{$slug}: needs at least three questions");
            }
            foreach ($guide['faq'] ?? [] as [$question, $answer]) {
                $this->assertStringEndsWith('?', $question, $slug);
                $this->assertNotSame('', trim($answer), $slug);
            }
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $guide['updated'], $slug);
            $titles[] = $guide['title'];
        }

        $this->assertSame(count($titles), count(array_unique($titles)), 'every guide has its own title');
    }

    public function test_the_index_lists_every_guide_in_order(): void
    {
        $this->get('/guides')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('guides/Index')
                ->where('guides', array_map(Guides::summary(...), Guides::all())));
    }

    public function test_each_guide_has_its_search_tags_and_faq_data(): void
    {
        foreach (Guides::all() as $guide) {
            $url = 'https://hub.example.test/guides/'.$guide['slug'];
            $response = $this->get('/guides/'.$guide['slug'])->assertOk();
            $html = (string) $response->getContent();

            $this->assertStringContainsString('<title>'.e($guide['title']).' - Project Trucks</title>', $html);
            $this->assertStringContainsString('<meta name="description" content="'.e($guide['description']).'">', $html);
            $this->assertStringContainsString('<link rel="canonical" href="'.$url.'">', $html);
            $this->assertStringNotContainsString('name="robots"', $html);

            $questions = $guide['faq'] ?? [];
            $data = $this->jsonLd($response);
            $article = $data[0];
            $this->assertSame('Article', $article['@type']);
            $this->assertSame($guide['title'], $article['headline']);
            $this->assertSame($url, $article['url']);
            if ($questions === []) {
                $this->assertCount(1, $data, "{$guide['slug']}: no questions, so no FAQPage");
            } else {
                $faq = $data[1];
                $this->assertSame('FAQPage', $faq['@type']);
                $this->assertSame(
                    array_map(fn (array $qa) => $qa[0], $questions),
                    array_map(fn (array $q) => $q['name'], $faq['mainEntity']),
                );
                $this->assertSame(
                    array_map(fn (array $qa) => Guides::plain($qa[1]), $questions),
                    array_map(fn (array $q) => $q['acceptedAnswer']['text'], $faq['mainEntity']),
                );
            }

            $response->assertInertia(fn (Assert $page) => $page
                ->component('guides/Show')
                ->where('guide.slug', $guide['slug'])
                ->where('guide.title', $guide['title'])
                ->where('guide.heading', $guide['heading'] ?? $guide['title'])
                ->has('guide.faq', count($questions))
                ->has('others', count(Guides::all()) - 1));
        }
    }

    public function test_an_unknown_guide_is_a_404(): void
    {
        $this->get('/guides/no-such-guide')->assertNotFound();
        $this->get('/guides/Not_A_Slug')->assertNotFound();
    }

    public function test_guide_bodies_link_only_to_pages_that_exist(): void
    {
        Post::factory()->create(['slug' => 'monthly-goals-for-your-vtc']);

        foreach (Guides::all() as $guide) {
            $page = Guides::page($guide);
            $html = $page['html'].$page['html_after'].$page['more'].implode('', array_column($page['faq'], 'answer'));
            $this->assertStringNotContainsString('<script', $html, $guide['slug']);

            preg_match_all('# id="([^"]+)"#', $html, $ids);
            $this->assertSame(array_unique($ids[1]), $ids[1], "{$guide['slug']}: two headings with one link target");

            preg_match_all('#href="([^"]+)"#', $html, $m);
            foreach ($m[1] as $href) {
                $href = html_entity_decode($href, ENT_QUOTES);
                if (str_starts_with($href, '#')) {
                    $this->assertContains(substr($href, 1), $ids[1], "{$guide['slug']}: {$href}");
                } elseif (str_starts_with($href, '/')) {
                    $status = $this->get(strtok($href, '#'))->status();
                    $this->assertContains($status, [200, 302], "{$guide['slug']} links to {$href} ({$status})");
                } else {
                    $this->assertStringStartsWith('https://', $href, "{$guide['slug']}: {$href}");
                }
            }
        }
    }

    public function test_the_vtc_rules_guide_has_its_pictures_and_a_template_to_copy(): void
    {
        $guide = Guides::find('vtc-rules');
        $this->assertNotNull($guide);
        $page = Guides::page($guide);
        $html = $page['html'].$page['html_after'];

        preg_match_all('#<figure><img src="([^"]+)" alt="[^"]{40,}" width="2400" height="1260"( loading="lazy")?><figcaption>(.+?)</figcaption></figure>#', $html, $m);
        $this->assertSame(['cover', 'distance', 'flight', 'weight'], array_map(fn (string $src) => basename($src, '.png'), $m[1]));
        $this->assertSame(['', ' loading="lazy"', ' loading="lazy"', ' loading="lazy"'], $m[2]);
        $this->assertSame(4, substr_count($html, '<img'));
        foreach ($m[1] as $i => $src) {
            $file = (string) file_get_contents(public_path($src));
            $ai = ! str_ends_with($src, 'distance.png');
            $this->assertSame($ai, str_contains($m[3][$i], 'Illustration made with AI'), $src);
            // The image tool's licence: its label stays in the file.
            $this->assertSame($ai, str_contains($file, 'caBX') && str_contains($file, 'XML:com.adobe.xmp'), $src);
        }

        $copy = (string) $page['copy'];
        $this->assertStringStartsWith("[Company name] rules\nLast changed: [date]\n\n1. Be decent in chat", $copy);
        $this->assertStringEndsWith("\n10. Changes: [name] asks the group, then posts the new version in [place].", $copy);
        $this->assertCount(13, explode("\n", $copy));
        $this->assertDoesNotMatchRegularExpression('/[*>\\\\]/', $copy);

        $cover = 'https://hub.example.test/images/guides/vtc-rules/cover.png';
        $response = $this->get('/guides/vtc-rules')->assertOk()
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
            ->assertSee('<meta name="twitter:image" content="'.$cover.'">', false)
            ->assertSee('<meta property="og:image" content="'.$cover.'">', false);
        $this->assertSame($cover, $this->jsonLd($response)[0]['image']);

        $this->get('/guides/start-or-join-a-vtc')->assertOk()
            ->assertSee('<meta name="twitter:card" content="summary">', false)
            ->assertDontSee('og:image', false);
    }

    public function test_the_convoys_guide_has_its_own_headline_and_pictures(): void
    {
        $guide = Guides::find('ets2-convoys-and-events');
        $this->assertNotNull($guide);
        $page = Guides::page($guide);
        $this->assertSame('Does Euro Truck Simulator 2 have multiplayer? How to play with friends', $page['heading']);
        $this->assertSame([], $page['faq']);
        $this->assertStringContainsString('<h3 id="add-a-route-map">', $page['html']);
        $this->assertSame(1, substr_count($page['html'], '<div class="guide-table"><table>'));

        preg_match_all('#<figure><img src="([^"]+)" alt="[^"]{40,}" width="2400" height="1260"( loading="lazy")?><figcaption>(.+?)</figcaption></figure>#', $page['html'], $m);
        $this->assertSame(['cover', 'players', 'host'], array_map(fn (string $src) => basename($src, '.png'), $m[1]));
        $this->assertSame(3, substr_count($page['html'], '<img'));
        foreach ($m[1] as $i => $src) {
            $file = (string) file_get_contents(public_path($src));
            $ai = ! str_ends_with($src, 'players.png');
            $this->assertSame($ai, str_contains($m[3][$i], 'Illustration made with AI'), $src);
            // The image tool's licence: its label stays in the file.
            $this->assertSame($ai, str_contains($file, 'caBX') && str_contains($file, 'XML:com.adobe.xmp'), $src);
        }

        $cover = 'https://hub.example.test/images/guides/ets2-convoys-and-events/cover.png';
        $this->get('/guides/ets2-convoys-and-events')->assertOk()
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
            ->assertSee('<meta property="og:image" content="'.$cover.'">', false);
    }

    public function test_guides_are_in_the_sitemap(): void
    {
        $xml = (string) $this->get('/sitemap.xml')->assertOk()->getContent();

        $this->assertStringContainsString('<loc>https://hub.example.test/guides</loc>', $xml);
        foreach (Guides::all() as $guide) {
            $this->assertStringContainsString(
                '<loc>https://hub.example.test/guides/'.$guide['slug'].'</loc><lastmod>'.$guide['updated'].'T00:00:00Z</lastmod>',
                $xml,
            );
        }
    }
}
