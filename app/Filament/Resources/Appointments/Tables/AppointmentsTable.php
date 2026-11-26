<?php

namespace App\Filament\Resources\Appointments\Tables;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Services\AppointmentService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AppointmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label('Reference')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('patient.name')
                    ->label('Patient')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('patient.file_number')
                    ->label('File No.')
                    ->searchable()
                    ->placeholder('N/A'),
                TextColumn::make('doctor.name')
                    ->label('Doctor')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('appointment_type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state instanceof AppointmentType ? $state->label() : (AppointmentType::tryFrom($state)?->label() ?? $state)),
                TextColumn::make('appointment_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),
                TextColumn::make('start_time')
                    ->label('Start')
                    ->time('H:i'),
                TextColumn::make('end_time')
                    ->label('End')
                    ->time('H:i'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($state) => $state instanceof AppointmentStatus ? $state->color() : (AppointmentStatus::tryFrom($state)?->color() ?? 'gray'))
                    ->formatStateUsing(fn ($state) => $state instanceof AppointmentStatus ? $state->label() : (AppointmentStatus::tryFrom($state)?->label() ?? $state)),
            ])
            ->defaultSort('appointment_date', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'pending_confirmation' => 'Pending Confirmation',
                        'confirmed' => 'Confirmed',
                        'rejected' => 'Rejected',
                        'cancelled' => 'Cancelled',
                        'completed' => 'Completed',
                    ]),
                SelectFilter::make('appointment_type')
                    ->label('Type')
                    ->options([
                        'new_registration' => 'New Registration',
                        'review_consultation' => 'Review Consultation',
                        'procedure' => 'Procedure',
                    ]),
                SelectFilter::make('doctor_id')
                    ->label('Doctor')
                    ->options(fn () => Doctor::where('is_active', true)->pluck('name', 'id')),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (Appointment $record) => $record->status === AppointmentStatus::PendingConfirmation),
                Action::make('confirm')
                    ->label('Confirm')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Appointment $record) => $record->status === AppointmentStatus::PendingConfirmation)
                    ->action(fn (Appointment $record) => app(AppointmentService::class)->confirm($record)),
                Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->form([
                        Textarea::make('reason')
                            ->label('Cancellation Reason')
                            ->required(),
                    ])
                    ->visible(fn (Appointment $record) => in_array($record->status, [AppointmentStatus::PendingConfirmation, AppointmentStatus::Confirmed]))
                    ->action(fn (Appointment $record, array $data) => app(AppointmentService::class)->cancel($record, $data['reason'])),
                Action::make('complete')
                    ->label('Complete')
                    ->icon('heroicon-o-check-badge')
                    ->color('info')
                    ->requiresConfirmation()
                    ->visible(fn (Appointment $record) => $record->status === AppointmentStatus::Confirmed)
                    ->action(fn (Appointment $record) => app(AppointmentService::class)->complete($record)),
            ]);
    }
}
