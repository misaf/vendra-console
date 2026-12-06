<?php

declare(strict_types=1);

namespace Misaf\VendraConsole\Filament\Resources\StorefrontDeployments\Actions;

use Filament\Actions\Action;
use Misaf\VendraConsole\Filament\Resources\StorefrontDeployments\Actions\Concerns\RestartsDeployment;

final class RestartDeploymentTableAction extends Action
{
    use RestartsDeployment;
}
