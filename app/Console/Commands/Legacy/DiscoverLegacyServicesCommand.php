<?php

namespace App\Console\Commands\Legacy;

use App\Models\Organization;
use App\Services\LegacyMigration\LegacyServiceMapperService;
use Illuminate\Console\Command;

class DiscoverLegacyServicesCommand extends Command
{
    protected $signature = 'legacy:discover-services {--org=bcf : Target organization slug, UUID, or ID} {--export= : Optional file path to write JSON map} {--import= : Optional JSON map file to import}';
    protected $description = 'Discover legacy services & options and auto-match against the target organization catalog';

    public function handle(LegacyServiceMapperService $mapper): int
    {
        $org = $this->resolveOrg((string) $this->option('org'));
        if (!$org) {
            $this->error('Target organization not found.');
            return self::FAILURE;
        }

        if ($importPath = $this->option('import')) {
            if (!file_exists($importPath)) {
                $this->error("Import file not found: {$importPath}");
                return self::FAILURE;
            }
            $payload = json_decode((string) file_get_contents($importPath), true);
            if (!is_array($payload)) {
                $this->error('Invalid JSON file.');
                return self::FAILURE;
            }
            $res = $mapper->importJson($org->id, $payload);
            $this->info("Imported {$res['imported']} legacy service mapping(s) into {$org->name}.");
            return self::SUCCESS;
        }

        $res = $mapper->discoverAndSync($org->id);
        $this->info("Discovery complete for {$org->name}: {$res['created']} created, {$res['updated']} updated.");

        if ($exportPath = $this->option('export')) {
            $json = $mapper->exportJson($org->id);
            file_put_contents($exportPath, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->info("Exported service map JSON to: {$exportPath}");
        }

        $summary = $res['mappings']['summary'];
        $this->table(['Metric', 'Count'], [
            ['Total legacy services', $summary['total']],
            ['Verified mappings', $summary['verified']],
            ['Unverified active mappings', $summary['unverified_active']],
        ]);

        return self::SUCCESS;
    }

    protected function resolveOrg(string $ref): ?Organization
    {
        return is_numeric($ref)
            ? Organization::find((int) $ref)
            : Organization::where('slug', $ref)->orWhere('uuid', $ref)->first()
                ?? Organization::where('name', 'like', '%BC Floor%')->first()
                ?? Organization::first();
    }
}
