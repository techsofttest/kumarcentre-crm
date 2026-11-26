<?php

namespace App\Filament\Resources\Patients\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PatientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Patient Name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('mobile_number')
                    ->label('Mobile Number')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('alternate_contact_number')
                    ->label('Alt Contact')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('file_number')
                    ->label('File No.')
                    ->searchable()
                    ->badge()
                    ->color('gray')
                    ->placeholder('N/A'),
                TextColumn::make('appointments_count')
                    ->counts('appointments')
                    ->label('Appointments')
                    ->badge()
                    ->color('info')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Registered')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
