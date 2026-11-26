<?php

namespace App\Filament\Resources\Appointments\Pages;

use App\Filament\Resources\Appointments\AppointmentResource;
use App\Services\AppointmentService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CreateAppointment extends CreateRecord
{
    protected static string $resource = AppointmentResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        // Strip UI-only lookup fields that must not be persisted
        unset($data['patient_lookup'], $data['patient_lookup_result']);

        $data['created_by'] = Auth::id();

        return app(AppointmentService::class)->create($data);
    }
}
