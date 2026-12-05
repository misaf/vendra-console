<?php

declare(strict_types=1);

namespace Misaf\VendraConsole\Filament\Widgets;

use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Misaf\VendraActivityLog\Models\ActivityLog;
use Misaf\VendraConsole\Filament\Resources\ActivityLogs\Actions\ViewAllActivityTableAction;
use Misaf\VendraConsole\Filament\Resources\ActivityLogs\Tables\ActivityLogTable;
use Misaf\VendraSupport\Filament\Tables\Columns\CreatedAtColumn;

final class RecentActivity extends TableWidget
{
    private const int ROWS = 8;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('vendra-console::attributes.recent_activity'))
            ->query(fn (): Builder => ActivityLog::query()->latest('id')->limit(self::ROWS))
            ->columns([
                ...ActivityLogTable::activityColumns(),

                CreatedAtColumn::make(),
            ])
            ->headerActions([
                ViewAllActivityTableAction::make(),
            ])
            ->paginated(false);
    }
}
