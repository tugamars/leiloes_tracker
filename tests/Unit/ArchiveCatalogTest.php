<?php

namespace Tests\Unit;

use App\Collector\ArchiveCatalog;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

final class ArchiveCatalogTest extends TestCase
{
    public function test_catalog_can_be_read_without_a_database(): void
    {
        config(['leiloes.storage_disk' => 'local']);
        $disk = Storage::fake('local');
        $disk->put(ArchiveCatalog::PATH, "{\"entrada\":{\"id\":1}}\n{\"fim\":true}\n");

        $records = iterator_to_array((new ArchiveCatalog)->records());
        self::assertSame(1, $records[0]->entrada->id);

        $disk->put(ArchiveCatalog::PATH, "{\"entrada\":{\"id\":1}}\n");
        $this->expectException(RuntimeException::class);
        iterator_to_array((new ArchiveCatalog)->records());
    }
}
