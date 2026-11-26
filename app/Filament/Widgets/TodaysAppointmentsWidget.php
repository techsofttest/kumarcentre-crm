<?php

namespace App\Filament\Widgets;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Models\Appointment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class TodaysAppointmentsWidget extends BaseWidget
{
    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = [
        'md' => 2,
        'xl' => 2,
    ];

    public function table(Table $table): Table
    {
        return $table
            ->heading("Today's Appointments")
            ->query(
                Appointment::query()
                    ->whereDate('appointment_date', today())
                    ->with(['patient', 'doctor'])
                    ->orderBy('start_time', 'asc')
            )
            ->columns([
                TextColumn::make('start_time')
                    ->label('Time')
                    ->time('H:i')
                    ->weight('bold'),
                TextColumn::make('patient.name')
                    ->label('Patient')
                    ->searchable(),
                TextColumn::make('doctor.name')
                    ->label('Doctor')
                    ->searchable(),
                TextColumn::make('appointment_type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state instanceof AppointmentType ? $state->label() : (AppointmentType::tryFrom($state)?->label() ?? $state)),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($state) => $state instanceof AppointmentStatus ? $state->color() : (AppointmentStatus::tryFrom($state)?->color() ?? 'gray'))
                    ->formatStateUsing(fn ($state) => $state instanceof AppointmentStatus ? $state->label() : (AppointmentStatus::tryFrom($state)?->label() ?? $state)),
            ])
            ->emptyStateHeading('No appointments scheduled for today')
            ->emptyStateDescription('New appointments booked for today will appear here.')
            ->emptyStateIcon('heroicon-o-calendar-days')
            ->recordUrl(fn (Appointment $record) => route('filament.admin.resources.appointments.view', ['record' => $record]));
    }
}
