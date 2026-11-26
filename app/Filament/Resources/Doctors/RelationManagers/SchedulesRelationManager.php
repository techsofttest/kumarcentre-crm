<?php

namespace App\Filament\Resources\Doctors\RelationManagers;

use App\Enums\DayOfWeek;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SchedulesRelationManager extends RelationManager
{
    protected static string $relationship = 'schedules';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('day_of_week')
                    ->label('Day of Week')
                    ->options([
                        0 => 'Sunday',
                        1 => 'Monday',
                        2 => 'Tuesday',
                        3 => 'Wednesday',
                        4 => 'Thursday',
                        5 => 'Friday',
                        6 => 'Saturday',
                    ])
                    ->required(),
                Toggle::make('is_working')
                    ->label('Working Day')
                    ->default(true)
                    ->required(),
                TimePicker::make('period_start')
                    ->label('Start Time')
                    ->seconds(false)
                    ->required(),
                TimePicker::make('period_end')
                    ->label('End Time')
                    ->seconds(false)
                    ->after('period_start')
                    ->required(),
                TextInput::make('sort_order')
                    ->label('Period Order')
                    ->numeric()
                    ->default(0),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('day_of_week')
            ->columns([
                TextColumn::make('day_of_week')
                    ->label('Day')
                    ->formatStateUsing(fn ($state) => $state instanceof DayOfWeek ? $state->label() : (DayOfWeek::tryFrom($state)?->label() ?? $state))
                    ->sortable(),
                IconColumn::make('is_working')
                    ->label('Working')
                    ->boolean(),
                TextColumn::make('period_start')
                    ->label('Start Time')
                    ->time('H:i'),
                TextColumn::make('period_end')
                    ->label('End Time')
                    ->time('H:i'),
                TextColumn::make('sort_order')
                    ->label('Order'),
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
