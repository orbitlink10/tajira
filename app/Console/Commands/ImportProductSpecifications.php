<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;

class ImportProductSpecifications extends Command
{
    protected $signature = 'catalogue:import-specifications {file : Reviewed JSON specification records} {--dry-run}';

    protected $description = 'Fill missing product specifications from reviewed model-specific research, preserving existing specifications';

    public function handle(AuditLogger $audit): int
    {
        $records = json_decode(File::get($this->argument('file')), true, 512, JSON_THROW_ON_ERROR);
        Validator::make(['records' => $records], [
            'records' => ['required', 'array', 'min:1'],
            'records.*.sku' => ['required', 'string', 'distinct'],
            'records.*.source' => ['required', 'url:http,https'],
            'records.*.source_type' => ['required', 'in:manufacturer,secondary'],
            'records.*.rows' => ['required', 'array', 'min:1'],
            'records.*.rows.*.label' => ['required', 'string', 'max:120'],
            'records.*.rows.*.value' => ['required', 'string', 'max:6000'],
        ])->validate();

        // Validate every SKU before writing any product.
        foreach ($records as $record) {
            Product::where('sku', $record['sku'])->sole();
        }

        $backup = [];
        $updated = 0;
        $skipped = 0;
        $dryRun = (bool) $this->option('dry-run');
        $backupPath = storage_path('app/private/specification-imports/'.now()->format('Ymd-His').'-'.Str::random(8).'.json');
        if (! $dryRun) {
            File::ensureDirectoryExists(dirname($backupPath), 0700, true);
        }

        DB::transaction(function () use ($records, $audit, $dryRun, &$updated, &$skipped, &$backup, $backupPath) {
            foreach ($records as $record) {
                $product = Product::where('sku', $record['sku'])->lockForUpdate()->sole();
                $existing = array_filter($product->specificationRows(), fn ($row) => ! Str::contains(Str::lower($row['label']), ['source', 'provenance']));
                if ($existing !== []) {
                    $skipped++;
                    continue;
                }
                $updated++;
                if ($dryRun) {
                    continue;
                }

                $before = $product->only(['technical_specifications', 'source_notes', 'updated_at']);
                $backup[] = ['id' => $product->id, 'sku' => $product->sku, 'before' => $before, 'research' => $record];
                // Persist the rollback snapshot before mutating this record.
                File::put($backupPath, json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                chmod($backupPath, 0600);
                $product->technical_specifications = array_map(fn ($row) => [
                    'label' => $row['label'], 'value' => $row['value'],
                ], $record['rows']);
                $product->source_notes = trim(($product->source_notes ?? '')."\nSpecification research (".$record['source_type'].', '.now()->toDateString().'): '.$record['source']);
                $product->save();
                $audit->log('product.specifications.imported', $product, $before, [
                    'source' => $record['source'], 'source_type' => $record['source_type'],
                    'technical_specifications' => $product->technical_specifications,
                ]);
            }
        });

        $this->info(($dryRun ? 'Dry run: ' : '')."{$updated} products ".($dryRun ? 'eligible' : 'updated')."; {$skipped} existing specification records preserved.");
        if (! $dryRun) {
            $this->line('Rollback snapshot: '.$backupPath);
        }

        return self::SUCCESS;
    }
}
