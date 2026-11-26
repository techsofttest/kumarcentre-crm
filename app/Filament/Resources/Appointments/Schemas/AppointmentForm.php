<?php

namespace App\Filament\Resources\Appointments\Schemas;

use App\Models\Doctor;
use App\Models\Patient;
use App\Services\PatientLookupService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

class AppointmentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Patient Details')
                    ->columns(1)
                    ->schema([
                        // ── Step 1: Quick Lookup ─────────────────────────────
                        TextInput::make('patient_lookup')
                            ->label('Quick Patient Lookup')
                            ->placeholder('Enter patient file number or mobile number')
                            ->helperText('Search by file number or mobile number to auto-select the patient below.')
                            ->live(debounce: 600)
                            ->afterStateUpdated(function (?string $state, callable $set) {
                                if (blank($state)) {
                                    $set('patient_id', null);
                                    $set('patient_lookup_result', null);

                                    return;
                                }

                                /** @var PatientLookupService $service */
                                $service = app(PatientLookupService::class);
                                $matches = $service->findByIdentifier($state);

                                if ($matches->count() === 1) {
                                    $patient = $matches->first();
                                    $set('patient_id', $patient->id);
                                    $set('patient_lookup_result', 'found:'.$patient->id);
                                } elseif ($matches->count() === 0) {
                                    $set('patient_id', null);
                                    $set('patient_lookup_result', 'none');
                                } else {
                                    // Multiple matches — do NOT auto-select; let admin pick via dropdown
                                    $set('patient_id', null);
                                    $set('patient_lookup_result', 'multiple:'.$matches->pluck('id')->join(','));
                                }
                            })
                            ->dehydrated(false), // never saved to DB

                        // Hidden helper state to drive conditional hints
                        TextInput::make('patient_lookup_result')
                            ->hidden()
                            ->dehydrated(false),

                        // ── Step 2: Patient Select ───────────────────────────
                        Select::make('patient_id')
                            ->label('Patient')
                            ->searchable()
                            ->required()
                            ->live()
                            ->getSearchResultsUsing(function (string $search): array {
                                return Patient::query()
                                    ->where(function ($q) use ($search) {
                                        $q->where('name', 'like', "%{$search}%")
                                            ->orWhere('file_number', 'like', "%{$search}%")
                                            ->orWhere('mobile_number', 'like', "%{$search}%");
                                    })
                                    ->limit(20)
                                    ->get()
                                    ->mapWithKeys(fn (Patient $p) => [
                                        $p->id => self::patientOptionLabel($p),
                                    ])
                                    ->all();
                            })
                            ->getOptionLabelUsing(fn ($value): ?string => Patient::find($value) !== null
                                ? self::patientOptionLabel(Patient::find($value))
                                : null
                            )
                            ->createOptionForm([
                                TextInput::make('name')
                                    ->label('Patient Name')
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('mobile_number')
                                    ->label('Mobile Number')
                                    ->tel()
                                    ->required()
                                    ->maxLength(20),
                                TextInput::make('file_number')
                                    ->label('File Number')
                                    ->maxLength(50)
                                    ->helperText('Clinic internal file or MRN number'),
                                TextInput::make('email')
                                    ->label('Email Address')
                                    ->email()
                                    ->maxLength(255),
                            ])
                            ->createOptionUsing(function (array $data, callable $set): int {
                                /** @var PatientLookupService $service */
                                $service = app(PatientLookupService::class);

                                // Duplicate file number check
                                if (filled($data['file_number'] ?? null)) {
                                    if ($service->fileNumberExists($data['file_number'])) {
                                        throw ValidationException::withMessages([
                                            'file_number' => 'A patient with this file number already exists. Please search for them above instead of creating a duplicate.',
                                        ]);
                                    }
                                }

                                // Possible duplicate mobile check (warn but don't block — family members may share)
                                // We proceed silently; the admin saw the lookup results before reaching this modal.

                                $patient = Patient::create([
                                    'name' => $data['name'],
                                    'mobile_number' => $data['mobile_number'],
                                    'file_number' => $data['file_number'] ?? null,
                                    'email' => $data['email'] ?? null,
                                ]);

                                // Clear the lookup field so it doesn't conflict with the new selection
                                $set('patient_lookup', null);
                                $set('patient_lookup_result', 'found:'.$patient->id);

                                return $patient->id;
                            })
                            ->noSearchResultsMessage('No patients found. Use the + button to add a new patient.')
                            ->helperText('Search by name, file number or mobile number. Or use the + button to create a new patient.'),

                        // ── Selected patient info card ───────────────────────
                        Placeholder::make('patient_info_card')
                            ->label('')
                            ->content(function (callable $get): string {
                                $patientId = $get('patient_id');

                                if (! $patientId) {
                                    return '';
                                }

                                $patient = Patient::find($patientId);

                                if (! $patient) {
                                    return '';
                                }

                                $file = $patient->file_number ? "File #: {$patient->file_number}" : 'No file number';
                                $mobile = "Mobile: {$patient->mobile_number}";

                                return "✓ Selected: {$patient->name} — {$file} — {$mobile}";
                            })
                            ->visible(fn (callable $get): bool => filled($get('patient_id'))),
                    ]),

                Section::make('Appointment Schedule')
                    ->columns(2)
                    ->schema([
                        Select::make('appointment_type')
                            ->label('Appointment Type')
                            ->options([
                                'new_registration' => 'New Registration',
                                'review_consultation' => 'Review Consultation',
                                'procedure' => 'Procedure',
                            ])
                            ->required()
                            ->columnSpanFull(),

                        Select::make('doctor_id')
                            ->label('Doctor')
                            ->options(fn () => Doctor::where('is_active', true)
                                ->with('specialization')
                                ->get()
                                ->mapWithKeys(fn ($d) => [
                                    $d->id => "{$d->name} ({$d->specialization?->name})",
                                ])
                            )
                            ->searchable()
                            ->preload()
                            ->required(),

                        DatePicker::make('appointment_date')
                            ->label('Appointment Date')
                            ->minDate(today())
                            ->default(today())
                            ->required(),

                        TimePicker::make('start_time')
                            ->label('Start Time')
                            ->seconds(false)
                            ->required(),

                        TimePicker::make('end_time')
                            ->label('End Time')
                            ->seconds(false)
                            ->after('start_time')
                            ->required(),
                    ]),

                Section::make('Notes')
                    ->schema([
                        Textarea::make('internal_notes')
                            ->label('Internal Notes')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Format a patient record for display in the Select dropdown.
     */
    private static function patientOptionLabel(Patient $patient): string
    {
        $parts = [$patient->name];

        if ($patient->file_number) {
            $parts[] = "File #{$patient->file_number}";
        }

        $parts[] = $patient->mobile_number;

        return implode(' — ', $parts);
    }
}
