<?php

namespace App\Exports;

use App\Read\EventSearch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class GenerateExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 900;

    public int $backoff = 30;

    public function __construct(public readonly string $exportId)
    {
        $this->onQueue('exports');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->exportId))->expireAfter(930)->dontRelease()];
    }

    public function handle(EventSearch $search, DatasetWriter $writer): void
    {
        $export = ExportRequest::find($this->exportId);

        if ($export === null || $export->estado !== 'pendente') {
            return;
        }

        $path = tempnam(sys_get_temp_dir(), 'leiloes-export-');

        if ($path === false) {
            throw new RuntimeException('Não foi possível criar o ficheiro temporário da exportação.');
        }

        try {
            [$extractedAt, $count] = DB::transaction(function () use ($search, $writer, $export, $path): array {
                if (DB::transactionLevel() === 1 && DB::getDriverName() === 'pgsql') {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                }

                $extractedAt = CarbonImmutable::now('Europe/Lisbon');
                $owner = str_starts_with($export->owner, 'web:') ? (int) substr($export->owner, 4) : null;
                $query = $search->query($export->filtros, $owner)->select('id', ...array_keys(ExportDataset::COLUMNS));
                $rows = $query->lazyById(1000)->map(ExportDataset::row(...));

                return [$extractedAt, $writer->write($path, $export->formato, $rows)];
            });

            $target = "exportacoes/{$export->id}.{$export->formato->value}";
            $this->upload($path, $target);

            $export->update([
                'estado' => 'pronta',
                'ficheiro' => $target,
                'manifesto' => ExportDataset::manifest($export, $extractedAt, $count),
            ]);
        } finally {
            unlink($path);
        }
    }

    private function upload(string $path, string $target): void
    {
        $file = fopen($path, 'rb');

        if ($file === false) {
            throw new RuntimeException('Não foi possível ler o ficheiro temporário da exportação.');
        }

        try {
            if (! Storage::disk(config('leiloes.storage_disk', 'local'))->put($target, $file)) {
                throw new RuntimeException('Não foi possível guardar a exportação.');
            }
        } finally {
            fclose($file);
        }
    }

    public function failed(): void
    {
        ExportRequest::whereKey($this->exportId)->where('estado', 'pendente')->update(['estado' => 'falhou']);
    }
}
