<?php

declare(strict_types=1);

namespace Misaf\VendraConsole\Filament\Resources\Resellers\Actions;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Misaf\VendraConsole\Filament\Resources\Invoices\InvoiceResource;
use Misaf\VendraReseller\Models\Reseller;

final class ViewResellerInvoicesPageAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'viewInvoices';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('vendra-console::attributes.view_invoices'))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->url(fn (Reseller $record): string => InvoiceResource::getUrl('index', [
                'filters' => ['reseller' => ['value' => $record->id]],
            ]));
    }
}
