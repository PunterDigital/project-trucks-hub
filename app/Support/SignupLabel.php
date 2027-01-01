<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The label of the link someone signed up from (#8704): `?from=reddit_01`, one of
 * `config/signup.php`. It travels only in the page address, the links on that page and the
 * sign-up form, never in a cookie, browser storage or the session, and is saved once, when the
 * account is created.
 */
class SignupLabel
{
    /** The query parameter and the form's hidden field. */
    public const FIELD = 'from';

    /** `users.signup_label` of an account created without a label. Null = from before #8704. */
    public const NONE = 'none';

    /** The pages that read a label from their address and pass it on. */
    private const PAGES = ['home', 'download', 'register', 'steam.complete'];

    /** The label when it is on the list, else null. */
    public static function valid(mixed $label): ?string
    {
        return is_string($label) && in_array($label, self::all(), true) ? $label : null;
    }

    /** The label in this request's address or form. */
    public static function in(Request $request): ?string
    {
        return self::valid($request->input(self::FIELD));
    }

    /** The label this page passes on to its links, for the pages that do. */
    public static function forPage(Request $request): ?string
    {
        return $request->routeIs(...self::PAGES) ? self::valid($request->query(self::FIELD)) : null;
    }

    /**
     * Route parameters that carry the label on.
     *
     * @return array<string, string>
     */
    public static function query(?string $label): array
    {
        return $label === null ? [] : [self::FIELD => $label];
    }

    /** What a new account stores. */
    public static function toStore(mixed $label): string
    {
        return self::valid($label) ?? self::NONE;
    }

    /** How staff and the driver's own data export read a stored value. */
    public static function name(?string $stored): string
    {
        return match ($stored) {
            null => 'not recorded',
            self::NONE => 'no label',
            default => $stored,
        };
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_values((array) config('signup.labels'));
    }
}
