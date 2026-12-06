<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Filament\Resources\Concerns\HasResetFormHeaderAction;
use App\Filament\Resources\Roles\RoleResource;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole as BaseEditRole;
use Filament\Actions\DeleteAction;

class EditRole extends BaseEditRole
{
    use HasResetFormHeaderAction;

    protected static string $resource = RoleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->getResetFormHeaderAction(),
            DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
