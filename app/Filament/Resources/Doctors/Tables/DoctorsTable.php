<?php

namespace App\Filament\Resources\Doctors\Tables;

use App\Models\Doctor;
use App\Models\Specialization;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class DoctorsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('profile_photo')
                    ->label('Photo')
                    ->circular()
                    ->defaultImageUrl(fn () => 'https://ui-avatars.com/api/?background=0D8ABC&color=fff&name=Dr'),
                TextColumn::make('name')
                    ->label('Doctor Name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('specialization.name')
                    ->label('Specialization')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('mobile_number')
                    ->label('Mobile')
                    ->searchable(),
                TextColumn::make('email')
                    ->label('Email')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('default_appointment_duration')
                    ->label('Duration')
                    ->suffix(' min')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('todays_appointment_count')
                    ->label("Today's Appts")
                    ->badge()
                    ->color('warning'),
            ])
            ->filters([
                SelectFilter::make('is_active')
                    ->label('Status')
                    ->options([
                        '1' => 'Active',
                        '0' => 'Inactive',
                    ]),
                SelectFilter::make('specialization_id')
                    ->label('Specialization')
                    ->options(fn () => Specialization::where('is_active', true)->pluck('name', 'id')),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('activate')
                    ->label('Activate')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Doctor $record) => ! $record->is_active)
                    ->action(fn (Doctor $record) => $record->update(['is_active' => true])),
                Action::make('deactivate')
                    ->label('Deactivate')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Doctor $record) => $record->is_active)
                    ->action(fn (Doctor $record) => $record->update(['is_active' => false])),
            ]);
    }
}
