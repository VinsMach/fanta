<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Models\Workspace;
use App\Sale\SalaManager;
use Filament\Actions\Action;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    protected static ?string $title = 'Membri';

    protected static ?string $recordTitleAttribute = 'email';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nome')->searchable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('pivot.role')
                    ->label('Ruolo')
                    ->formatStateUsing(fn (?string $state): string => $state === 'owner' ? 'Manager' : 'Membro'),
            ])
            ->headerActions([
                Action::make('invite')
                    ->label('Invita')
                    ->schema([
                        TextInput::make('name')->label('Nome')->required()->maxLength(80),
                        TextInput::make('email')->label('Email')->email()->required()->maxLength(120),
                        TextInput::make('password')
                            ->label('Password')
                            ->password()
                            ->revealable()
                            ->helperText('Obbligatoria solo se l\'account non esiste ancora. Almeno 8 caratteri.')
                            ->minLength(8),
                        Select::make('role')
                            ->label('Ruolo')
                            ->options([
                                'owner' => 'Manager',
                                'member' => 'Membro',
                            ])
                            ->default('owner')
                            ->required(),
                    ])
                    ->action(function (array $data): void {
                        /** @var Workspace $sala */
                        $sala = $this->getOwnerRecord();

                        try {
                            $user = app(SalaManager::class)->invite(
                                $sala,
                                $data['name'],
                                $data['email'],
                                $data['password'] ?? null,
                                $data['role'] ?? 'member',
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->title($exception->validator->errors()->first())
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title("{$user->name} può entrare con {$user->email}.")
                            ->success()
                            ->send();
                    }),
                AttachAction::make()
                    ->label('Account già esistente')
                    ->preloadRecordSelect()
                    ->recordSelectSearchColumns(['name', 'email'])
                    ->schema(fn (AttachAction $action): array => [
                        $action->getRecordSelect(),
                        Select::make('role')
                            ->label('Ruolo')
                            ->options([
                                'owner' => 'Manager',
                                'member' => 'Membro',
                            ])
                            ->default('member')
                            ->required(),
                    ]),
            ])
            ->recordActions([
                DetachAction::make()->label('Rimuovi'),
            ]);
    }
}
