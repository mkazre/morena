<?php

namespace App\Console\Commands;

use App\Services\Insights\Importers;
use Illuminate\Console\Command;

/**
 * Big public datasets (a metro's valuation roll can be 100MB+) are too large to upload through the browser on cPanel.
 * Upload the file with File Manager, then run this once from a cron, e.g.
 *   php artisan insights:import valuation_roll storage/app/imports/cpt-gv2025.csv --preset=cape_town
 */
class InsightsImport extends Command
{
    protected $signature = 'insights:import {kind : valuation_roll | crime | census | schools | boundaries} {path : CSV or GeoJSON file}
        {--preset= : valuation roll preset (cape_town, johannesburg, tshwane, ekurhuleni, ethekwini, other)}
        {--municipality= : municipality name (other municipalities)} {--year= : roll year} {--roll= : roll name e.g. GV2025}
        {--level=municipality : census level (municipality | ward | district)} {--area-kind=suburb : boundaries kind (suburb | ward | precinct | municipality)}
        {--name-field= : boundaries: which property holds the area name}';

    protected $description = 'Import a public property dataset into Property Insights';

    public function handle(Importers $importers): int
    {
        $path = $this->argument('path');
        if (! is_file($path) && is_file(base_path($path))) {
            $path = base_path($path);
        }
        if (! is_file($path)) {
            $this->error('File not found: '.$path);

            return self::FAILURE;
        }
        $this->info('Importing '.basename($path).' …');
        $import = $importers->run($this->argument('kind'), $path, array_filter([
            'preset' => $this->option('preset'), 'municipality' => $this->option('municipality'), 'year' => $this->option('year'), 'roll' => $this->option('roll'),
            'level' => $this->option('level'), 'kind' => $this->option('area-kind'), 'name_field' => $this->option('name-field'), 'label' => basename($path),
        ]));
        $this->info("Done: {$import->rows} rows — {$import->created} new, {$import->updated} updated, {$import->skipped} skipped.");

        return self::SUCCESS;
    }
}
