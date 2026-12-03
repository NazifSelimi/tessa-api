<?php

namespace App\Console\Commands;

use App\Services\PriceList\PriceListReader;
use App\Services\PriceList\QuickEditor;
use Illuminate\Console\Command;

/** Loads a supplier price list for Admin -> Quick edit (same as the upload button there). */
class ImportPriceList extends Command
{
    protected $signature = 'price-list:import {file : .xlsx, .xls or .csv} {--name= : name shown on the page}';

    protected $description = 'Load a price list (code, name, retail, salon price) for Admin -> Quick edit';

    public function handle(PriceListReader $reader, QuickEditor $editor): int
    {
        $file = $this->argument('file');
        if (!is_file($file)) {
            $this->error("No file at {$file}");

            return self::FAILURE;
        }
        $rows = $reader->read($file, pathinfo($file, PATHINFO_EXTENSION));
        $count = $editor->replaceList($rows, $this->option('name') ?: basename($file));
        $this->info("{$count} price list rows loaded.");

        return self::SUCCESS;
    }
}
