<?php

namespace App\Http\Controllers\Auth;

use App\Enums\HeardFrom;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "How did you hear about us?" (#8704), straight after sign-up and nowhere else. Optional: Skip
 * saves nothing. An answer is saved once and never changed.
 */
class SignupQuestionController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        if (! self::open($request->user())) {
            return to_route('dashboard');
        }

        return Inertia::render('auth/SignupQuestion', [
            'options' => array_map(fn (HeardFrom $h) => ['value' => $h->value, 'label' => $h->label()], HeardFrom::cases()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['answer' => ['nullable', Rule::enum(HeardFrom::class)]]);

        if (isset($data['answer']) && self::open($request->user())) {
            $request->user()->forceFill(['heard_from' => $data['answer']])->save();
        }

        return redirect()->intended(route('dashboard'));
    }

    /** Accounts from before the question never get it. */
    private static function open(User $user): bool
    {
        return $user->signup_label !== null && $user->heard_from === null;
    }
}
