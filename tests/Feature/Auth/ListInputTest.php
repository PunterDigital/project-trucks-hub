<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 6362: a list where the account forms expect text (email[]=x) is a
 * validation error, not a TypeError further down (a 500 and a stack trace in
 * the log for every request).
 */
class ListInputTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function fields(): array
    {
        return [
            ['login.store', 'email'],
            ['login.store', 'password'],
            ['register.store', 'email'],
            ['register.store', 'password'],
            ['register.store', 'username'],
            ['register.store', 'name'],
            ['password.email', 'email'],
            ['password.update', 'email'],
            ['password.update', 'password'],
            ['password.update', 'token'],
            ['steam.store', 'username'],
            ['steam.store', 'name'],
            ['steam.store', 'email'],
        ];
    }

    #[DataProvider('fields')]
    public function test_a_list_where_text_belongs_is_refused(string $route, string $field): void
    {
        $user = User::factory()->create();

        $input = [
            'name' => 'Someone',
            'username' => 'someone',
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
            'token' => 'x',
            $field => ['x'],
        ];

        $this->postJson(route($route), $input)->assertUnprocessable()->assertJsonValidationErrorFor($field);
        $this->post(route($route), $input)->assertRedirect()->assertSessionHasErrors($field);
        $this->assertGuest();
    }

    /** @return list<array{0: string}> */
    public static function pages(): array
    {
        return [
            ['/drivers?search[]=x'],
            ['/companies?search[]=x'],
            ['/leaderboards?period[]=x'],
            ['/leaderboards?metric[]=x&board[]=x'],
            ['/link?code[]=x'],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_list_in_a_pages_address_counts_as_nothing(string $address): void
    {
        $this->actingAs(User::factory()->create())->get($address)->assertOk();
    }

    public function test_a_list_as_a_company_tag_is_refused(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('companies.store'), ['name' => 'List Lines', 'tag' => ['x'], 'recruitment' => 'open'])
            ->assertSessionHasErrors('tag');
    }

    public function test_lists_count_towards_the_sign_in_limit(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson(route('login.store'), ['email' => ['x'], 'password' => 'password'])->assertUnprocessable();
        }

        $this->postJson(route('login.store'), ['email' => ['x'], 'password' => 'password'])->assertTooManyRequests();
    }

    public function test_a_list_as_a_passkey_id_is_refused(): void
    {
        $this->postJson(route('passkey.login'), ['credential' => ['id' => ['x']]])->assertUnprocessable();
    }
}
