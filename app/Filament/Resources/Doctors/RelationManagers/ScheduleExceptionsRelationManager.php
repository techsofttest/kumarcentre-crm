<?php

namespace App\Filament\Resources\Doctors\RelationManagers;

use App\Enums\ScheduleExceptionType;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ScheduleExceptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'scheduleExceptions';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('date')
                    ->label('Exception Date')
                    ->required(),
                Select::make('exception_type')
                    ->label('Exception Type')
                    ->options([
                        'leave' => 'Doctor Leave',
                        'public_holiday' => 'Public Holiday',
                        'blocked_date' => 'Blocked Date',
                        'blocked_period' => 'Blocked Time Period',
                        'additional_hours' => 'Additional Working Hours',
                    ])
                    ->required(),
                TimePicker::make('start_time')
                    ->label('Start Time (Optional for full day)')
                    ->seconds(false),
                TimePicker::make('end_time')
                    ->label('End Time (Optional for full day)')
                    ->seconds(false),
                Textarea::make('reason')
                    ->label('Reason / Notes')
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('date')
            ->columns([
                TextColumn::make('date')
                    ->label('Date')
                    ->date()
                    ->sortable(),
                TextColumn::make('exception_type')
                    ->label('Type')
                    ->badge()
                    ->color(fn ($state) => match ($state instanceof ScheduleExceptionType ? $state->value : $state) {
                        'leave' => 'danger',
                        'public_holiday' => 'warning',
                        'blocked_date' => 'danger',
                        'blocked_period' => 'warning',
                        'additional_hours' => 'success',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => $state instanceof ScheduleExceptionType ? $state->label() : (ScheduleExceptionType::tryFrom($state)?->label() ?? $state)),
                TextColumn::make('start_time')
                    ->label('Start')
                    ->time('H:i')
                    ->placeholder('Full Day'),
                TextColumn::make('end_time')
                    ->label('End')
                    ->time('H:i')
                    ->placeholder('Full Day'),
                TextColumn::make('reason')
                    ->label('Reason')
                    ->limit(40),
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
