<?php

namespace App\Filament\Resources\Workspaces\Tables;

use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class WorkspacesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Lega')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('members_count')
                    ->counts('members')
                    ->label('Membri')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Aggiornata')
                    ->since()
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make()->label('Membri'),
            ])
            ->defaultSort('name');
    }
}
