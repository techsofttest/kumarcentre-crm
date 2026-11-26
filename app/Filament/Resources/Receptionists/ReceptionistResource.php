<?php

namespace App\Filament\Resources\Receptionists;

use App\Enums\UserRole;
use App\Filament\Resources\Receptionists\Pages\CreateReceptionist;
use App\Filament\Resources\Receptionists\Pages\EditReceptionist;
use App\Filament\Resources\Receptionists\Pages\ListReceptionists;
use App\Filament\Resources\Receptionists\Schemas\ReceptionistForm;
use App\Filament\Resources\Receptionists\Tables\ReceptionistsTable;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReceptionistResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'Receptionists';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return ReceptionistForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ReceptionistsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('role', UserRole::Receptionist);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReceptionists::route('/'),
            'create' => CreateReceptionist::route('/create'),
            'edit' => EditReceptionist::route('/{record}/edit'),
        ];
    }
}
