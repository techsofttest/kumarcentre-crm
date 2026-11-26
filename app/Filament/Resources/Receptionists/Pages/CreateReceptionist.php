<?php

namespace App\Filament\Resources\Receptionists\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\Receptionists\ReceptionistResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Hash;

class CreateReceptionist extends CreateRecord
{
    protected static string $resource = ReceptionistResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['role'] = UserRole::Receptionist;
        if (! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        }

        return $data;
    }
}
