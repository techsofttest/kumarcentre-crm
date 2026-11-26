<?php

namespace App\Filament\Widgets;

use App\Models\Appointment;
use App\Models\Patient;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverviewWidget extends BaseWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $today = today();

        $todaysCount = Appointment::whereDate('appointment_date', $today)
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->count();

        $totalPatients = Patient::count();
        $totalAppointments = Appointment::count();

        return [
            Stat::make("Today's Appointments", $todaysCount)
                ->description('Scheduled for today')
                ->descriptionIcon('heroicon-m-calendar')
                ->color('primary')
                ->url(route('filament.admin.resources.appointments.index')),

            Stat::make('Patients', $totalPatients)
                ->description('Total registered patients')
                ->descriptionIcon('heroicon-m-user-group')
                ->color('success')
                ->url(route('filament.admin.resources.patients.index')),

            Stat::make('Total Appointments', $totalAppointments)
                ->description('All recorded bookings')
                ->descriptionIcon('heroicon-m-clipboard-document-list')
                ->color('info')
                ->url(route('filament.admin.resources.appointments.index')),
        ];
    }
}
