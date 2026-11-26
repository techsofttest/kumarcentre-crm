<x-filament-widgets::widget>
    @once
    <style>
        .qa-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 14px;
            border-radius: 12px;
            border: 1px solid #e5e7eb;
            background: #ffffff;
            text-decoration: none;
            transition: background 0.15s ease, border-color 0.15s ease;
        }
        .qa-item:hover { background: #f9fafb; border-color: #d1d5db; }

        .dark .qa-item {
            background: #111827;
            border-color: rgba(255,255,255,0.07);
        }
        .dark .qa-item:hover {
            background: rgba(255,255,255,0.04);
            border-color: rgba(255,255,255,0.12);
        }

        .qa-inner { display: flex; align-items: center; gap: 12px; }

        .qa-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 40px;
            height: 40px;
            border-radius: 10px;
            flex-shrink: 0;
            transition: background 0.15s ease;
        }

        .qa-icon--emerald { background: #ecfdf5; color: #059669; }
        .dark .qa-icon--emerald { background: rgba(5,150,105,0.15); color: #34d399; }
        .qa-item:hover .qa-icon--emerald { background: #d1fae5; }
        .dark .qa-item:hover .qa-icon--emerald { background: rgba(5,150,105,0.25); }

        .qa-icon--sky { background: #e0f2fe; color: #0284c7; }
        .dark .qa-icon--sky { background: rgba(2,132,199,0.15); color: #38bdf8; }
        .qa-item:hover .qa-icon--sky { background: #bae6fd; }
        .dark .qa-item:hover .qa-icon--sky { background: rgba(2,132,199,0.25); }

        .qa-icon--purple { background: #f3e8ff; color: #9333ea; }
        .dark .qa-icon--purple { background: rgba(147,51,234,0.15); color: #c084fc; }
        .qa-item:hover .qa-icon--purple { background: #e9d5ff; }
        .dark .qa-item:hover .qa-icon--purple { background: rgba(147,51,234,0.25); }

        .qa-icon--amber { background: #fef3c7; color: #d97706; }
        .dark .qa-icon--amber { background: rgba(217,119,6,0.15); color: #fbbf24; }
        .qa-item:hover .qa-icon--amber { background: #fde68a; }
        .dark .qa-item:hover .qa-icon--amber { background: rgba(217,119,6,0.25); }

        .qa-label {
            font-size: 14px;
            font-weight: 600;
            color: #111827;
            line-height: 1.3;
        }
        .dark .qa-label { color: #f9fafb; }

        .qa-sub {
            font-size: 12px;
            color: #6b7280;
            margin-top: 1px;
        }
        .dark .qa-sub { color: #9ca3af; }

        .qa-chevron { color: #9ca3af; flex-shrink: 0; }
        .dark .qa-chevron { color: #6b7280; }
        .qa-item:hover .qa-chevron { color: #6b7280; }
        .dark .qa-item:hover .qa-chevron { color: #9ca3af; }
    </style>
    @endonce

    <x-filament::section>
        <x-slot name="heading">Quick Actions</x-slot>

        <div style="display:flex; flex-direction:column; gap:10px;">

            {{-- New Patient --}}
            <a href="{{ route('filament.admin.resources.patients.create') }}" class="qa-item">
                <div class="qa-inner">
                    <div class="qa-icon qa-icon--emerald">
                        <x-filament::icon icon="heroicon-o-user-plus" style="width:20px;height:20px;" />
                    </div>
                    <div>
                        <div class="qa-label">New Patient</div>
                        <div class="qa-sub">Add a new patient to the system</div>
                    </div>
                </div>
                <div class="qa-chevron">
                    <x-filament::icon icon="heroicon-m-chevron-right" style="width:16px;height:16px;" />
                </div>
            </a>

            {{-- Schedule Appointment --}}
            <a href="{{ route('filament.admin.resources.appointments.create') }}" class="qa-item">
                <div class="qa-inner">
                    <div class="qa-icon qa-icon--sky">
                        <x-filament::icon icon="heroicon-o-calendar-days" style="width:20px;height:20px;" />
                    </div>
                    <div>
                        <div class="qa-label">Schedule Appointment</div>
                        <div class="qa-sub">Book a new appointment</div>
                    </div>
                </div>
                <div class="qa-chevron">
                    <x-filament::icon icon="heroicon-m-chevron-right" style="width:16px;height:16px;" />
                </div>
            </a>

            {{-- Add Doctor --}}
            <a href="{{ route('filament.admin.resources.doctors.create') }}" class="qa-item">
                <div class="qa-inner">
                    <div class="qa-icon qa-icon--purple">
                        <x-filament::icon icon="heroicon-o-user-circle" style="width:20px;height:20px;" />
                    </div>
                    <div>
                        <div class="qa-label">Add Doctor</div>
                        <div class="qa-sub">Create doctor profile &amp; schedule</div>
                    </div>
                </div>
                <div class="qa-chevron">
                    <x-filament::icon icon="heroicon-m-chevron-right" style="width:16px;height:16px;" />
                </div>
            </a>

            {{-- View Appointments --}}
            <a href="{{ route('filament.admin.resources.appointments.index') }}" class="qa-item">
                <div class="qa-inner">
                    <div class="qa-icon qa-icon--amber">
                        <x-filament::icon icon="heroicon-o-clipboard-document-list" style="width:20px;height:20px;" />
                    </div>
                    <div>
                        <div class="qa-label">View Appointments</div>
                        <div class="qa-sub">Browse all clinical bookings</div>
                    </div>
                </div>
                <div class="qa-chevron">
                    <x-filament::icon icon="heroicon-m-chevron-right" style="width:16px;height:16px;" />
                </div>
            </a>

        </div>
    </x-filament::section>
</x-filament-widgets::widget>
