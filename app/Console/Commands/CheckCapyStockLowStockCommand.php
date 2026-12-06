<?php

namespace App\Console\Commands;

use App\Services\CapyStock\PantryConsumptionService;
use Illuminate\Console\Command;

class CheckCapyStockLowStockCommand extends Command
{
    protected $signature = 'capystock:check-low-stock';

    protected $description = 'Verifica itens acabando ou em falta no CapyStock e envia alertas/push para os moradores.';

    public function handle(PantryConsumptionService $consumptionService): int
    {
        $count = $consumptionService->checkAndNotifyLowStock();
        $this->info("CapyStock: {$count} alerta(s) de estoque baixo processado(s).");

        return self::SUCCESS;
    }
}
