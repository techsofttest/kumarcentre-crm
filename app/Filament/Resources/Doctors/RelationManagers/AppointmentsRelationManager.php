<?php

namespace App\Filament\Resources\Doctors\RelationManagers;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AppointmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'appointments';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('reference')
            ->columns([
                TextColumn::make('reference')
                    ->label('Reference')
                    ->badge()
                    ->color('primary')
                    ->searchable(),
                TextColumn::make('patient.name')
                    ->label('Patient')
                    ->searchable(),
                TextColumn::make('appointment_type')
                    ->label('Type')
                    ->formatStateUsing(fn ($state) => $state instanceof AppointmentType ? $state->label() : (AppointmentType::tryFrom($state)?->label() ?? $state))
                    ->badge(),
                TextColumn::make('appointment_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),
                TextColumn::make('start_time')
                    ->label('Time')
                    ->time('H:i'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($state) => $state instanceof AppointmentStatus ? $state->color() : (AppointmentStatus::tryFrom($state)?->color() ?? 'gray'))
                    ->formatStateUsing(fn ($state) => $state instanceof AppointmentStatus ? $state->label() : (AppointmentStatus::tryFrom($state)?->label() ?? $state)),
            ])
            ->defaultSort('appointment_date', 'desc');
    }
}
