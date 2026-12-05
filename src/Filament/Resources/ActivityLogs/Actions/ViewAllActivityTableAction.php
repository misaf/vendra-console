<?php

declare(strict_types=1);

namespace Misaf\VendraConsole\Filament\Resources\ActivityLogs\Actions;

use Filament\Actions\Action;
use Misaf\VendraConsole\Filament\Resources\ActivityLogs\ActivityLogResource;

final class ViewAllActivityTableAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'viewAllActivity';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('vendra-console::actions.view_all'))
            ->link()
            ->url(fn (): string => ActivityLogResource::getUrl('index'));
    }
}
