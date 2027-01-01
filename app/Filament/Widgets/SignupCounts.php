<?php

namespace App\Filament\Widgets;

use App\Admin\SignupSources;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Livewire\Attributes\Locked;

/** Sign-ups, first deliveries and active drivers per link, for one group of accounts (#8704). */
class SignupCounts extends TableWidget
{
    #[Locked]
    public string $group = 'all';

    public function table(Table $table): Table
    {
        return $table
            ->heading(SignupSources::GROUPS[$this->group])
            ->description(match ($this->group) {
                'all' => 'Active is a delivery in the last '.SignupSources::ACTIVE_DAYS.' days. Counts can be a minute old. Each account is also in the first group below that fits.',
                'staff' => 'Has staff access.',
                'test' => 'Signed up from a test_01 link.',
                'bot' => 'Signed up by email, never confirmed it, and no delivery.',
                default => 'Everyone else.',
            })
            ->records(fn (): array => SignupSources::counts($this->group))
            ->paginated(false)
            ->columns([
                TextColumn::make('label')->label('Link'),
                TextColumn::make('signups')->label('Sign-ups')->numeric(),
                TextColumn::make('delivered')->label('With a first delivery')->numeric(),
                TextColumn::make('active')->label('Active')->numeric(),
            ]);
    }
}
