<?php

namespace App\Filament\Pages;

use App\Services\ClinicSettingsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * @property-read Schema $form
 */
class ManageSettings extends Page
{
    protected string $view = 'filament.pages.manage-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?string $navigationLabel = 'Settings';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 99;

    protected static ?string $title = 'General Settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $settings = app(ClinicSettingsService::class);

        $this->form->fill([
            'clinic_name' => $settings->get('clinic', 'name', ''),
            'clinic_contact_number' => $settings->get('clinic', 'contact_number', ''),
            'clinic_email' => $settings->get('clinic', 'email', ''),
            'clinic_address' => $settings->get('clinic', 'address', ''),
            'appointment_default_duration' => $settings->get('appointment', 'default_duration', 15),
            'appointment_default_slot_interval' => $settings->get('appointment', 'default_slot_interval', 15),
            'appointment_minimum_booking_notice' => $settings->get('appointment', 'minimum_booking_notice', 60),
            'appointment_maximum_advance_booking_days' => $settings->get('appointment', 'maximum_advance_booking_days', 30),
            'regional_timezone' => $settings->get('regional', 'timezone', 'UTC'),
            'regional_date_format' => $settings->get('regional', 'date_format', 'Y-m-d'),
            'regional_time_format' => $settings->get('regional', 'time_format', 'H:i'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Section::make('Clinic Information')
                        ->description('Basic information about the clinic.')
                        ->icon('heroicon-o-building-office-2')
                        ->columns(2)
                        ->schema([
                            TextInput::make('clinic_name')
                                ->label('Clinic Name')
                                ->required()
                                ->maxLength(255)
                                ->columnSpanFull(),
                            TextInput::make('clinic_contact_number')
                                ->label('Contact Number')
                                ->tel()
                                ->maxLength(30),
                            TextInput::make('clinic_email')
                                ->label('Clinic Email')
                                ->email()
                                ->maxLength(255),
                            Textarea::make('clinic_address')
                                ->label('Address')
                                ->rows(3)
                                ->columnSpanFull(),
                        ]),

                    Section::make('Appointment Settings')
                        ->description('Default durations and booking notice periods.')
                        ->icon('heroicon-o-calendar-days')
                        ->columns(2)
                        ->schema([
                            TextInput::make('appointment_default_duration')
                                ->label('Default Appointment Duration')
                                ->required()
                                ->numeric()
                                ->minValue(5)
                                ->maxValue(480)
                                ->suffix('minutes')
                                ->default(15),
                            TextInput::make('appointment_default_slot_interval')
                                ->label('Default Slot Interval')
                                ->required()
                                ->numeric()
                                ->minValue(5)
                                ->maxValue(120)
                                ->suffix('minutes')
                                ->default(15)
                                ->helperText('Interval between bookable slots.'),
                            TextInput::make('appointment_minimum_booking_notice')
                                ->label('Minimum Booking Notice')
                                ->required()
                                ->numeric()
                                ->minValue(0)
                                ->suffix('minutes')
                                ->default(60),
                            TextInput::make('appointment_maximum_advance_booking_days')
                                ->label('Maximum Advance Booking Period')
                                ->required()
                                ->numeric()
                                ->minValue(1)
                                ->suffix('days')
                                ->default(30),
                        ]),

                    Section::make('Regional Settings')
                        ->description('Timezone, date and time display formats.')
                        ->icon('heroicon-o-globe-alt')
                        ->columns(2)
                        ->schema([
                            Select::make('regional_timezone')
                                ->label('Clinic Timezone')
                                ->required()
                                ->searchable()
                                ->options(function () {
                                    return collect(timezone_identifiers_list())
                                        ->mapWithKeys(fn ($tz) => [$tz => $tz])
                                        ->toArray();
                                })
                                ->default('UTC'),
                            Select::make('regional_date_format')
                                ->label('Date Format')
                                ->required()
                                ->options([
                                    'd/m/Y' => 'DD/MM/YYYY (31/01/2025)',
                                    'm/d/Y' => 'MM/DD/YYYY (01/31/2025)',
                                    'Y-m-d' => 'YYYY-MM-DD (2025-01-31)',
                                    'd-m-Y' => 'DD-MM-YYYY (31-01-2025)',
                                    'd M Y' => 'DD Mon YYYY (31 Jan 2025)',
                                ])
                                ->default('Y-m-d'),
                            Select::make('regional_time_format')
                                ->label('Time Format')
                                ->required()
                                ->options([
                                    'H:i' => '24-hour (14:30)',
                                    'h:i A' => '12-hour (02:30 PM)',
                                ])
                                ->default('H:i'),
                        ]),
                ])
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Save Settings')
                                ->submit('save')
                                ->icon('heroicon-o-check')
                                ->keyBindings(['mod+s']),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();

        $settingsService = app(ClinicSettingsService::class);

        $settingsService->setMany([
            'clinic' => [
                'name' => $data['clinic_name'],
                'contact_number' => $data['clinic_contact_number'],
                'email' => $data['clinic_email'],
                'address' => $data['clinic_address'],
            ],
            'appointment' => [
                'default_duration' => $data['appointment_default_duration'],
                'default_slot_interval' => $data['appointment_default_slot_interval'],
                'minimum_booking_notice' => $data['appointment_minimum_booking_notice'],
                'maximum_advance_booking_days' => $data['appointment_maximum_advance_booking_days'],
            ],
            'regional' => [
                'timezone' => $data['regional_timezone'],
                'date_format' => $data['regional_date_format'],
                'time_format' => $data['regional_time_format'],
            ],
        ]);

        Notification::make()
            ->success()
            ->title('Settings saved successfully.')
            ->send();
    }
}
