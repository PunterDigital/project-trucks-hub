<?php

namespace Tests\Feature;

use App\Admin\SignupSources;
use App\Enums\HeardFrom;
use App\Http\Controllers\Settings\PrivacyController;
use App\Models\User;
use App\Support\SignupLabel;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as SteamAnswer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\JobSyncTest;
use Tests\TestCase;

/** Which link a new driver signed up from, and the question after sign-up (#8704). */
class SignupSourceTest extends TestCase
{
    use RefreshDatabase;

    private const STEAM_ID = '76561198000000001';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.steam.enabled' => true, 'services.steam.client_secret' => null]);
    }

    /** @param  array<string, mixed>  $extra */
    private function signUp(array $extra = []): TestResponse
    {
        return $this->withHeader('Referer', route('register', ['from' => 'test_01']))->post(route('register.store'), [
            'name' => 'Dave',
            'username' => 'dave',
            'email' => 'dave@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            ...$extra,
        ]);
    }

    private function dave(): User
    {
        return User::query()->where('email', 'dave@example.com')->sole();
    }

    private function fakeSteam(): void
    {
        Socialite::fake('steam', (new SocialiteUser)->map(['id' => self::STEAM_ID, 'nickname' => 'Dave', 'avatar' => null]));
    }

    private function assertNoLabelInSession(): void
    {
        $this->assertDoesNotMatchRegularExpression('/(test|reddit)_01/', (string) json_encode(session()->all()));
    }

    public function test_the_list_holds_usable_labels(): void
    {
        $this->assertSame(['test_01', 'reddit_01', 'discord_01', 'steam_01', 'truckersmp_01', 'youtube_01', 'instagram_01', 'scs_01', 'haulmp_01', 'guide_01'], SignupLabel::all());
        foreach (SignupLabel::all() as $label) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_]{1,32}$/', $label);
            $this->assertNotSame(SignupLabel::NONE, $label);
        }
    }

    public function test_an_email_sign_up_saves_the_label(): void
    {
        $this->signUp(['from' => 'test_01'])->assertRedirect(route('signup-question.show'));

        $this->assertSame('test_01', $this->dave()->signup_label);
    }

    public function test_a_test_account_becomes_active_after_a_tracked_delivery(): void
    {
        $this->signUp(['from' => 'test_01']);
        $this->dave()->markEmailAsVerified();
        $active = fn () => SignupSources::counts('test')['test_01']['active'];
        $this->assertSame(0, $active());

        $token = $this->dave()->createToken('ProjectTrucks', ['sync'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/jobs', ['jobs' => [JobSyncTest::job([
            'started_at' => now()->subHours(3)->toIso8601String(),
            'completed_at' => now()->subHour()->toIso8601String(),
        ])]])->assertOk();

        cache()->flush();
        $this->assertSame(1, $active());
    }

    /** @return array<string, array{mixed}> */
    public static function otherLabels(): array
    {
        return [
            'no label' => [null],
            'not on the list' => ['reddit_99'],
            'other case' => ['TEST_01'],
            'a list' => [['test_01']],
            'the stored word for none' => ['none'],
        ];
    }

    #[DataProvider('otherLabels')]
    public function test_any_other_label_saves_nothing_and_sign_up_still_works(mixed $label): void
    {
        $this->signUp($label === null ? [] : ['from' => $label])->assertRedirect(route('signup-question.show'));

        $this->assertSame(SignupLabel::NONE, $this->dave()->signup_label);
        $this->assertSame('no label', SignupLabel::name($this->dave()->signup_label));
    }

    public function test_only_the_pages_that_pass_it_on_read_a_label_and_only_a_listed_one(): void
    {
        foreach (['home', 'download', 'register'] as $page) {
            $this->get(route($page, ['from' => 'reddit_01']))->assertOk()
                ->assertInertia(fn ($p) => $p->where('signupLabel', 'reddit_01'));
            $this->get(route($page, ['from' => 'reddit_99']))->assertInertia(fn ($p) => $p->where('signupLabel', null));
            $this->get(route($page).'?from[]=reddit_01')->assertOk()->assertInertia(fn ($p) => $p->where('signupLabel', null));
            $this->get(route($page))->assertInertia(fn ($p) => $p->where('signupLabel', null));
        }
        $this->get(route('login', ['from' => 'reddit_01']))->assertInertia(fn ($p) => $p->where('signupLabel', null));
        $this->get(route('home', ['from' => 'reddit_01']))
            ->assertInertia(fn ($p) => $p->where('downloadUrl', route('download', ['from' => 'reddit_01'])));
    }

    public function test_the_label_is_not_kept_in_the_session_or_a_cookie(): void
    {
        foreach (['home', 'download', 'register'] as $page) {
            $names = fn (TestResponse $r) => array_map(fn ($c) => $c->getName(), $r->headers->getCookies());
            $plain = $names($this->get(route($page)));
            $labelled = $names($this->get(route($page, ['from' => 'reddit_01', 'x' => 'y'])));

            $this->assertSame($plain, $labelled);
            $this->assertNoLabelInSession();
            // The rest of the address is still kept for "back".
            $this->assertStringContainsString('x=y', (string) session()->previousUrl());
        }

        // A form with an error goes back to the page with the label, and flashes no copy of it.
        $this->signUp(['from' => 'test_01', 'password_confirmation' => 'other'])
            ->assertRedirect(route('register', ['from' => 'test_01']))
            ->assertSessionHasErrors('password');
        $this->assertSame('dave', session()->getOldInput('username'));
        $this->assertNoLabelInSession();
    }

    public function test_a_labelled_page_is_not_cached_and_search_engines_get_the_plain_address(): void
    {
        foreach (['home', 'download'] as $page) {
            $response = $this->get(route($page, ['from' => 'reddit_01']))->assertOk();
            $cache = (string) $response->headers->get('Cache-Control');
            $this->assertStringContainsString('private', $cache);
            $this->assertStringContainsString('no-cache', $cache);

            $head = (string) strstr((string) $response->getContent(), '</head>', true);
            $this->assertMatchesRegularExpression('/<link[^>]+rel="canonical"/', $head);
            preg_match_all('/<(?:link|meta)[^>]*reddit_01[^>]*>/', $head, $found);
            $this->assertSame([], $found[0]);
        }
        $this->assertStringNotContainsString('from=', (string) $this->get(route('sitemap'))->getContent());
    }

    public function test_a_steam_sign_up_carries_the_label_through_the_return_address(): void
    {
        $location = (string) $this->get(route('steam.redirect', ['from' => 'test_01']))->assertRedirect()->headers->get('Location');
        $callback = route('steam.callback', ['state' => session('steam_state'), 'from' => 'test_01']);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $sent);
        $this->assertSame($callback, $sent['openid_return_to']);
        $this->assertNoLabelInSession();

        $this->fakeSteam();
        $this->get($callback)->assertRedirect(route('steam.complete', ['from' => 'test_01']));
        $this->get(route('steam.complete', ['from' => 'test_01']))->assertInertia(fn ($p) => $p->where('signupLabel', 'test_01'));
        $this->assertNoLabelInSession();

        $this->post(route('steam.store'), ['name' => 'Dave', 'username' => 'dave', 'email' => 'dave@example.com', 'from' => 'test_01'])
            ->assertRedirect(route('signup-question.show'));
        $this->assertSame('test_01', $this->dave()->signup_label);
        $this->assertSame(self::STEAM_ID, $this->dave()->steam_id);
    }

    public function test_steam_gets_no_label_that_is_not_on_the_list_and_none_when_linking(): void
    {
        $this->assertStringNotContainsString('reddit_99', (string) $this->get(route('steam.redirect', ['from' => 'reddit_99']))->headers->get('Location'));

        $location = (string) $this->actingAs(User::factory()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('steam.redirect', ['from' => 'test_01']))->headers->get('Location');
        $this->assertStringStartsWith('https://steamcommunity.com/openid/login?', $location);
        $this->assertStringNotContainsString('test_01', $location);
    }

    /** @return array<string, array{array<string, string>, array<string, string>, bool}> */
    public static function returnedLabels(): array
    {
        return [
            'the same label' => [['from' => 'test_01'], ['from' => 'test_01'], true],
            'no label' => [[], [], true],
            'another label' => [['from' => 'test_01'], ['from' => 'reddit_01'], false],
            'label removed' => [['from' => 'test_01'], [], false],
            'label added' => [[], ['from' => 'test_01'], false],
        ];
    }

    /**
     * Steam signs the return address, label included. With the real provider and a stand-in for
     * Steam's own answer: an address whose label changed is refused like one with another state.
     *
     * @param  array<string, string>  $sent
     * @param  array<string, string>  $returned
     */
    #[DataProvider('returnedLabels')]
    public function test_a_label_changed_on_the_way_back_is_refused(array $sent, array $returned, bool $accepted): void
    {
        $steam = new MockHandler([new SteamAnswer(200, [], "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n")]);
        config(['services.steam.guzzle' => ['handler' => HandlerStack::create($steam)]]);

        $location = (string) $this->get(route('steam.redirect', $sent))->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        Socialite::forgetDrivers();

        $claimed = 'https://steamcommunity.com/openid/id/'.self::STEAM_ID;
        $response = $this->get(route('steam.callback', [
            'state' => session('steam_state'),
            ...$returned,
            'openid.ns' => 'http://specs.openid.net/auth/2.0',
            'openid.mode' => 'id_res',
            'openid.op_endpoint' => 'https://steamcommunity.com/openid/login',
            'openid.claimed_id' => $claimed,
            'openid.identity' => $claimed,
            'openid.return_to' => $query['openid_return_to'],
            'openid.response_nonce' => gmdate('Y-m-d\TH:i:s\Z').bin2hex(random_bytes(6)),
            'openid.assoc_handle' => '1234567890',
            'openid.signed' => 'signed,op_endpoint,claimed_id,identity,return_to,response_nonce,assoc_handle',
            'openid.sig' => 'c2ln',
        ]));

        $response->assertRedirect($accepted ? route('steam.complete', $returned) : route('login'));
        $this->assertSame($accepted ? self::STEAM_ID : null, session('steam_signup.steam_id'));
        $this->assertSame($accepted ? 0 : 1, $steam->count(), 'a changed address is refused before Steam is asked');
    }

    public function test_a_later_sign_in_with_a_label_changes_nothing(): void
    {
        $old = User::factory()->create();
        $labelled = User::factory()->create();
        $labelled->forceFill(['signup_label' => 'reddit_01', 'steam_id' => self::STEAM_ID])->save();

        $this->post(route('login.store'), ['email' => $old->email, 'password' => 'password', 'from' => 'test_01'])->assertRedirect(route('dashboard'));
        $this->get(route('home', ['from' => 'test_01']))->assertOk();
        $this->assertNull($old->fresh()->signup_label);
        auth()->logout();

        $this->get(route('steam.redirect', ['from' => 'test_01']));
        $callback = route('steam.callback', ['state' => session('steam_state'), 'from' => 'test_01']);
        $this->fakeSteam();
        $this->get($callback)->assertRedirect(route('dashboard'));
        $this->assertSame('reddit_01', $labelled->fresh()->signup_label);
    }

    public function test_the_question_saves_one_answer_and_goes_on_to_where_the_driver_was_heading(): void
    {
        $this->withSession(['url.intended' => route('companies.index')]);
        $this->signUp();

        $this->get(route('signup-question.show'))->assertOk()->assertInertia(fn ($p) => $p
            ->component('auth/SignupQuestion')
            ->where('options', fn ($options) => collect($options)->pluck('label')->all() === [
                'A friend or my VTC', 'Reddit', 'Discord', 'Steam', 'TruckersMP', 'YouTube', 'Instagram', 'SCS forum', 'Search engine', 'AI assistant', 'Somewhere else',
            ]));
        $this->post(route('signup-question.store'), ['answer' => 'pigeon'])->assertSessionHasErrors('answer');
        $this->post(route('signup-question.store'), ['answer' => 'ai'])->assertRedirect(route('companies.index'));
        $this->assertSame(HeardFrom::AiAssistant, $this->dave()->heard_from);

        // Once: it isn't shown again, and the answer stays.
        $this->get(route('signup-question.show'))->assertRedirect(route('dashboard'));
        $this->post(route('signup-question.store'), ['answer' => 'reddit'])->assertRedirect(route('dashboard'));
        $this->assertSame(HeardFrom::AiAssistant, $this->dave()->heard_from);
    }

    public function test_skip_saves_no_answer(): void
    {
        $this->signUp();

        $this->post(route('signup-question.store'))->assertRedirect(route('dashboard'));
        $this->assertNull($this->dave()->heard_from);
    }

    public function test_guests_and_older_accounts_do_not_get_the_question(): void
    {
        $this->get(route('signup-question.show'))->assertRedirect(route('login'));

        $old = User::factory()->create();
        $this->actingAs($old)->get(route('signup-question.show'))->assertRedirect(route('dashboard'));
        $this->post(route('signup-question.store'), ['answer' => 'reddit']);
        $this->assertNull($old->fresh()->heard_from);
    }

    public function test_the_export_holds_both_and_deleting_the_account_removes_them(): void
    {
        $user = User::factory()->create();
        $this->assertSame('not recorded', PrivacyController::exportFor($user->fresh())['account']['signup_label']);

        $user->forceFill(['signup_label' => 'reddit_01', 'heard_from' => HeardFrom::Friend])->save();
        $data = json_decode($this->actingAs($user)->get(route('privacy-settings.export'))->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('reddit_01', $data['account']['signup_label']);
        $this->assertSame('A friend or my VTC', $data['account']['heard_about_us_from']);

        $this->delete(route('profile.destroy'), ['password' => 'password']);
        $this->assertModelMissing($user);
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $this->assertStringNotContainsString('reddit_01', (string) json_encode(DB::table($table)->get()), $table);
        }
    }

    public function test_no_page_or_api_answer_shows_the_label_or_the_answer(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['signup_label' => 'youtube_01', 'heard_from' => HeardFrom::Friend])->save();
        $this->assertStringNotContainsString('youtube_01', (string) json_encode($user));

        foreach ([null, User::factory()->create(), $user] as $viewer) {
            if ($viewer !== null) {
                $this->actingAs($viewer);
            }
            foreach ([route('drivers.show', $user), route('drivers.index'), route('home')] as $url) {
                $body = (string) $this->get($url)->assertOk()->getContent();
                $this->assertDoesNotMatchRegularExpression('/youtube_01|signup_label|heard_from/', $body);
            }
        }

        $token = $user->createToken('ProjectTrucks', ['sync'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $api = (string) $this->withToken($token)->getJson(route('api.me'))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/youtube_01|signup|heard/', $api);
    }
}
