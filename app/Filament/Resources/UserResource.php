<?php

namespace App\Filament\Resources;

use App\Enums\PermissionEnum;
use App\Enums\RolesEnum;
use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Permission;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationGroup = 'User Management';

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 100;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Forms\Components\TextInput::make('email')
                    ->email()
                    ->required()
                    ->maxLength(255),
                Forms\Components\TextInput::make('slack_user_id')
                    ->label('Slack Member ID')
                    ->helperText('Example: U012AB3CD. In Slack, open the user profile menu and choose Copy member ID.')
                    ->maxLength(32),
                Forms\Components\Toggle::make('slack_notifications_enabled')
                    ->label('Slack Notifications')
                    ->default(true),
                Forms\Components\Select::make('roles')
                    ->label('Role')
                    ->relationship(
                        'roles',
                        'name',
                        fn ($query) => $query->when(
                            ! Auth::user()?->hasRole(RolesEnum::SuperAdmin->value),
                            fn ($q) => $q->where('name', '!=', RolesEnum::SuperAdmin->value)
                        )
                    )
                    ->multiple()
                    ->maxItems(1)
                    ->preload()
                    ->required(),
                Forms\Components\Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),
                Forms\Components\CheckboxList::make('permissions')
                    ->label('Extra Permissions')
                    ->relationship('permissions', 'name')
                    ->options(fn (): array => Permission::query()
                        ->whereIn('name', [
                            PermissionEnum::InventoryUpdate->value,
                            PermissionEnum::InventoryStatusUpdate->value,
                            PermissionEnum::ManagerReportAccess->value,
                            PermissionEnum::ShopifyImageImportAccess->value,
                            PermissionEnum::CollectionMappingAccess->value,
                            PermissionEnum::ProcurementEtaManage->value,
                        ])
                        ->get(['id', 'name'])
                        ->mapWithKeys(fn (Permission $permission): array => [
                            $permission->id => match ($permission->name) {
                                PermissionEnum::InventoryUpdate->value => 'Inventory Update',
                                PermissionEnum::InventoryStatusUpdate->value => 'Inventory Status Update',
                                PermissionEnum::ManagerReportAccess->value => 'Is Manager',
                                PermissionEnum::ShopifyImageImportAccess->value => 'Shopify Image Imports',
                                PermissionEnum::CollectionMappingAccess->value => 'Collection Mapping Report',
                                PermissionEnum::ProcurementEtaManage->value => 'Procurement ETA Management',
                                default => $permission->name,
                            },
                        ])
                        ->all())
                    ->descriptions(fn (): array => Permission::query()
                        ->whereIn('name', [
                            PermissionEnum::InventoryUpdate->value,
                            PermissionEnum::InventoryStatusUpdate->value,
                            PermissionEnum::ManagerReportAccess->value,
                            PermissionEnum::ShopifyImageImportAccess->value,
                            PermissionEnum::CollectionMappingAccess->value,
                            PermissionEnum::ProcurementEtaManage->value,
                        ])
                        ->get(['id', 'name'])
                        ->mapWithKeys(fn (Permission $permission): array => [
                            $permission->id => match ($permission->name) {
                                PermissionEnum::InventoryUpdate->value => 'Allows updating tracked inventory and quantity.',
                                PermissionEnum::InventoryStatusUpdate->value => 'Allows updating product status from inventory.',
                                PermissionEnum::ManagerReportAccess->value => 'Allows access to the manager movement report, on-demand generation and exports.',
                                PermissionEnum::ShopifyImageImportAccess->value => 'Allows uploading Shopify product images and viewing successful or failed import results.',
                                PermissionEnum::CollectionMappingAccess->value => 'Allows access to the collection mapping report, full Shopify refresh, downloads, and Google Sheets exports.',
                                PermissionEnum::ProcurementEtaManage->value => 'Allows access to the ETA Management page, updating expected arrival dates, cancelling outstanding quantities and closing purchase orders. Super admins always have this access.',
                                default => '',
                            },
                        ])
                        ->all())
                    ->visible(fn (): bool => Auth::user()?->hasRole(RolesEnum::SuperAdmin->value) ?? false)
                    ->dehydrated(fn (): bool => Auth::user()?->hasRole(RolesEnum::SuperAdmin->value) ?? false)
                    ->columns(1),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable(),
                Tables\Columns\TextColumn::make('email')
                    ->searchable(),
                Tables\Columns\TextColumn::make('slack_user_id')
                    ->label('Slack ID')
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('roles.name')
                    ->label('Role')
                    ->badge()
                    ->separator(', '),
                Tables\Columns\TextColumn::make('permissions.name')
                    ->label('Extra Permissions')
                    ->badge()
                    ->separator(', ')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->trueColor('success')
                    ->falseColor('gray'),
                Tables\Columns\TextColumn::make('email_verified_at')
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('two_factor_confirmed_at')
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->visible(fn (User $record): bool => static::canEdit($record)),
                Tables\Actions\Action::make('toggleActive')
                    ->label(fn (User $record): string => $record->is_active ? 'Deactivate' : 'Activate')
                    ->requiresConfirmation()
                    ->visible(fn (User $record): bool => static::canEdit($record))
                    ->action(function (User $record): void {
                        $record->forceFill(['is_active' => ! $record->is_active])->save();
                    }),
                Tables\Actions\Action::make('forcePasswordReset')
                    ->label('Force Password Reset')
                    ->requiresConfirmation()
                    ->visible(fn (User $record): bool => static::canEdit($record))
                    ->action(function (User $record): void {
                        $record->forceFill(['force_password_change' => true])->save();

                        $status = Password::sendResetLink(['email' => $record->email]);
                        if ($status === Password::RESET_LINK_SENT) {
                            Notification::make()
                                ->title('Reset email sent')
                                ->success()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title('Failed to send reset email')
                            ->danger()
                            ->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn (): bool => Auth::user()?->hasRole(RolesEnum::SuperAdmin->value) ?? false),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        return Auth::user()?->can(PermissionEnum::UserManage->value) ?? false;
    }

    public static function canCreate(): bool
    {
        return Auth::user()?->can(PermissionEnum::UserManage->value) ?? false;
    }

    public static function canEdit($record): bool
    {
        $user = Auth::user();
        if (! $user || ! $user->can(PermissionEnum::UserManage->value)) {
            return false;
        }

        if ((int) $record->getKey() === (int) $user->getKey()) {
            return false;
        }

        if ($record->hasRole(RolesEnum::SuperAdmin->value) && ! $user->hasRole(RolesEnum::SuperAdmin->value)) {
            return false;
        }

        return true;
    }

    public static function canDelete($record): bool
    {
        return static::canEdit($record);
    }

    public static function canDeleteAny(): bool
    {
        return Auth::user()?->can(PermissionEnum::UserManage->value) ?? false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (Auth::user()?->hasRole(RolesEnum::SuperAdmin->value)) {
            return $query;
        }

        return $query->whereDoesntHave(
            'roles',
            fn (Builder $roleQuery) => $roleQuery->where('name', RolesEnum::SuperAdmin->value)
        );
    }
}
