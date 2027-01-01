<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class ProfileUpdateRequest extends FormRequest
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        if (config('fortify.lowercase_usernames') && is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower($this->input('email'))]);
        }

        if (is_string($this->input('username'))) {
            $this->merge(['username' => Str::lower(trim($this->input('username')))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->profileRules($this->user()->id),
            'profile_private' => ['sometimes', 'boolean'],
            'show_on_map' => ['sometimes', 'boolean'],
            'show_steam_profile' => ['sometimes', 'boolean'],
            // A new email address can reset the password, so it needs the current one (#7430).
            // Without a password, ProfileController asks for a recent confirmation instead.
            ...$this->changesEmail() && $this->user()->hasPassword()
                ? ['current_password' => $this->currentPasswordRules()]
                : [],
        ];
    }

    public function changesEmail(): bool
    {
        return $this->input('email') !== $this->user()->email;
    }
}
