<?php

namespace App\Filament\Resources\Concerns;

use Filament\Actions\Action;

trait HasResetFormHeaderAction
{
    protected function getResetFormHeaderAction(): Action
    {
        return Action::make('reset')
            ->hiddenLabel()
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->tooltip(__('actions.reset'))
            ->action(fn () => $this->fillForm());
    }
}
