<?php

namespace App\Filament\Resources\Patients\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class PatientForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Personal Information')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Patient Name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('mobile_number')
                            ->label('Mobile Number')
                            ->tel()
                            ->required()
                            ->maxLength(20),
                        TextInput::make('alternate_contact_number')
                            ->label('Alternate Contact Number')
                            ->tel()
                            ->maxLength(20),
                        TextInput::make('email')
                            ->label('Email Address')
                            ->email()
                            ->maxLength(255),
                    ]),

                Section::make('Clinical Details')
                    ->columns(2)
                    ->schema([
                        TextInput::make('file_number')
                            ->label('Patient File Number')
                            ->unique(ignoreRecord: true)
                            ->maxLength(50)
                            ->helperText('Clinic internal file or MRN number'),
                        Textarea::make('notes')
                            ->label('Additional Notes')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
