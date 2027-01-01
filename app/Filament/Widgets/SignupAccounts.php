<?php

namespace App\Filament\Widgets;

use App\Admin\SignupSources;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\SignupLabel;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** One row per account: where it came from and its first and last delivery (#8704). */
class SignupAccounts extends TableWidget
{
    public function table(Table $table): Table
    {
        return $table
            ->heading('Accounts')
            ->query(fn (): Builder => SignupSources::accounts())
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (User $record): string => UserResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('name')->label('Driver')
                    ->description(fn (User $record): ?string => $record->username)
                    ->searchable(['name', 'username']),
                TextColumn::make('created_at')->label('Signed up')->date()->dateTimeTooltip()->sortable(),
                TextColumn::make('link')->label('Link')
                    ->state(fn (User $record): string => SignupLabel::name($record->signup_label)),
                TextColumn::make('answer')->label('How they heard about us')
                    ->state(fn (User $record): ?string => $record->heard_from?->label())
                    ->placeholder('—'),
                TextColumn::make('first_delivery_at')->label('First delivery')->date()->dateTimeTooltip()->placeholder('—'),
                TextColumn::make('last_delivery_at')->label('Last delivery')->date()->dateTimeTooltip()->placeholder('—'),
                IconColumn::make('active')->label('Active')->boolean()
                    ->state(fn (User $record): bool => SignupSources::isActive($record->getAttribute('last_delivery_at'))),
            ]);
    }
}
