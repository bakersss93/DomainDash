<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Services\Microsoft\Licensing\M365ProductNames;
use Illuminate\Console\Command;

class RefreshM365ProductNamesCommand extends Command
{
    protected $signature = 'm365:refresh-product-names';

    protected $description = "Download Microsoft's licensing product name list (SKU part number to product name) from Microsoft";

    public function handle(M365ProductNames $names): int
    {
        try {
            $count = $names->refresh();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        AuditLogger::logSystem('m365.product_names.refreshed', "Microsoft 365 product names refreshed ({$count} products).", ['function' => 'm365-product-names', 'automated' => false]);
        $this->info("Saved {$count} product names to ".M365ProductNames::refreshedPath().'.');

        return self::SUCCESS;
    }
}
