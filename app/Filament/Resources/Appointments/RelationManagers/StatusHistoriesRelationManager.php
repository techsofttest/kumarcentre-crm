<?php

namespace App\Filament\Resources\Appointments\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class StatusHistoriesRelationManager extends RelationManager
{
    protected static string $relationship = 'statusHistories';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('to_status')
            ->columns([
                TextColumn::make('from_status')
                    ->label('From')
                    ->badge()
                    ->color('gray')
                    ->placeholder('New'),
                TextColumn::make('to_status')
                    ->label('To')
                    ->badge()
                    ->color('info'),
                TextColumn::make('changedBy.name')
                    ->label('Changed By')
                    ->placeholder('System'),
                TextColumn::make('reason')
                    ->label('Reason / Notes')
                    ->limit(50),
                TextColumn::make('created_at')
                    ->label('Changed At')
                    ->dateTime(),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
