<?php

namespace App\Console\Commands;

use App\Repositories\LegacyBusinessRepository;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

final class LinkLegacyBusinesses extends Command
{
    protected $signature = 'accounting:link-legacy {file? : Reviewed JSON list outside the web root} {--export= : Create a new private JSON template} {--apply : Write links in one transaction}';

    protected $description = 'Verify legacy owner and domain evidence and link existing tenants (dry run by default)';

    public function handle(LegacyBusinessRepository $repository): int
    {
        try {
            $file = $this->argument('file');
            $export = $this->option('export');
            if (($file && $export !== null) || (! $file && $this->option('apply'))) {
                throw new RuntimeException('Use --export alone or supply a reviewed file with --apply.');
            }
            if (! $file) {
                $rows = $repository->discover();
                $this->table(['Tenant', 'Domain', 'Owner ID'], array_map(static fn ($row) => [
                    $row['tenant_id'], $row['domain'] ?? 'Check domains', $row['owner_user_id'] ?? 'Missing or conflicting',
                ], $rows));
                $this->info(count($rows).' unlinked tenants.');
                if ($rows && $export !== null) {
                    $json = json_encode($rows, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
                    $directory = realpath(dirname($export));
                    if (! $directory || ! str_starts_with($export, '/') || str_starts_with($directory.'/', realpath(public_path()).'/')) {
                        throw new RuntimeException('Use an absolute file path outside the web root.');
                    }
                    $mask = umask(0077);
                    try {
                        $handle = @fopen($export, 'xb');
                        if (! $handle || fwrite($handle, $json) !== strlen($json)) {
                            throw new RuntimeException('Cannot create template. Use a new writable path.');
                        }
                    } finally {
                        umask($mask);
                        if (is_resource($handle ?? null)) {
                            fclose($handle);
                        }
                    }
                    $this->info('Verify names, domains and owners. Fill unique business emails and confirm active or inactive status.');
                }

                return self::SUCCESS;
            }
            if (! is_file($file) || ! is_readable($file)) {
                throw new RuntimeException('Cannot read mapping file.');
            }
            $rows = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $validator = Validator::make(['rows' => $rows], [
                'rows' => 'required|array|list|min:1',
                'rows.*' => 'array:tenant_id,domain,owner_user_id,name,email,status',
                'rows.*.tenant_id' => 'required|string|distinct:ignore_case',
                'rows.*.domain' => 'required|string|distinct:ignore_case',
                'rows.*.owner_user_id' => 'required|integer|min:1',
                'rows.*.name' => 'required|string|max:150|distinct:ignore_case',
                'rows.*.email' => 'required|email|max:255|distinct:ignore_case',
                'rows.*.status' => 'required|in:active,inactive',
            ]);
            if ($validator->fails() || count(array_unique(array_map(fn ($row) => Str::slug($row['name']), $rows))) !== count($rows)) {
                throw new RuntimeException('Invalid mapping or duplicate tenant, domain, business or email.');
            }
            $apply = $this->option('apply');
            $count = $repository->link($rows, $apply);
            $this->info(($apply ? 'Linked' : 'Would link')." {$count} of ".count($rows).' existing tenants.');

            return self::SUCCESS;
        } catch (JsonException|QueryException) {
            $this->error('Invalid JSON or database failure. Check central migrations and mapping.');
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());
        }

        return self::FAILURE;
    }
}
