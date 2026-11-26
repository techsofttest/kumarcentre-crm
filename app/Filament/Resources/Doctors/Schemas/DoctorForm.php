<?php

namespace App\Filament\Resources\Doctors\Schemas;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class DoctorForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Basic Information')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Doctor Name')
                            ->required()
                            ->maxLength(255),
                        Select::make('specialization_id')
                            ->label('Specialization')
                            ->relationship('specialization', 'name', modifyQueryUsing: fn ($query) => $query->where('is_active', true))
                            ->searchable()
                            ->preload()
                            ->required(),
                        TextInput::make('mobile_number')
                            ->label('Mobile Number')
                            ->tel()
                            ->required()
                            ->maxLength(20),
                        TextInput::make('email')
                            ->label('Email Address')
                            ->email()
                            ->maxLength(255),
                        FileUpload::make('profile_photo')
                            ->label('Profile Photo')
                            ->image()
                            ->disk('public')
                            ->directory('doctors')
                            ->columnSpanFull(),
                    ]),

                Section::make('Appointment Settings')
                    ->columns(2)
                    ->schema([
                        TextInput::make('default_appointment_duration')
                            ->label('Default Duration (Minutes)')
                            ->numeric()
                            ->default(15)
                            ->minValue(5)
                            ->maxValue(180)
                            ->required()
                            ->helperText('Standard appointment slot duration in minutes'),
                        Toggle::make('show_on_public_booking')
                            ->label('Display on Public Booking Page')
                            ->default(false),
                        Textarea::make('public_profile_description')
                            ->label('Public Profile Description')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),

                Section::make('Status')
                    ->schema([
                        Toggle::make('is_active')
                            ->label('Active Status')
                            ->default(true)
                            ->required(),
                    ]),
            ]);
    }
}
