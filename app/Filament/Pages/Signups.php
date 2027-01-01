<?php

namespace App\Filament\Pages;

use App\Admin\SignupSources;
use App\Filament\Widgets\SignupAccounts;
use App\Filament\Widgets\SignupCounts;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** Which link new drivers came from, what they say about it, and who became active (#8704). */
class Signups extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?int $navigationSort = 11;

    protected static ?string $title = 'Sign-ups';

    protected static ?string $slug = 'sign-ups';

    protected function getHeaderWidgets(): array
    {
        return [
            ...array_map(fn (string $group) => SignupCounts::make(['group' => $group]), array_keys(SignupSources::GROUPS)),
            SignupAccounts::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int
    {
        return 1;
    }
}
