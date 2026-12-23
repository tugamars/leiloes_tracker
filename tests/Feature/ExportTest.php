<?php

namespace Tests\Feature;

use App\Exports\GenerateExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_is_queued_then_downloadable_by_the_requesting_key(): void
    {
        config(['leiloes.api_key' => 'key-one', 'leiloes.storage_disk' => 'local']);
        Storage::fake('local');
        Queue::fake();

        DB::table('evento')->insert([
            ['referencia' => 'LO100', 'modalidade' => 1, 'tipo_id' => 1, 'num_porta' => '987654', 'titulo' => 'Apartamento'],
            ['referencia' => 'NP101', 'modalidade' => 2, 'tipo_id' => 1, 'num_porta' => null, 'titulo' => 'Moradia'],
            ['referencia' => 'LO102', 'modalidade' => 1, 'tipo_id' => null, 'num_porta' => null, 'titulo' => null],
        ]);

        $headers = ['X-API-Key' => 'key-one'];
        $request = $this->postJson('/v1/exportacoes', [
            'formato' => 'geojson',
            'filtros' => ['modalidade' => 'LO'],
        ], $headers)->assertAccepted();
        $id = $request->json('id');
        $statusUrl = "/v1/exportacoes/$id";

        $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('estado', 'pendente');
        Queue::assertPushedOn('exports', GenerateExport::class, fn (GenerateExport $job) => $job->exportId === $id);
        app()->call([new GenerateExport($id), 'handle']);

        $status = $this->getJson($statusUrl, $headers)->assertOk()->assertJsonPath('estado', 'pronta');
        $manifest = $this->getJson($status->json('url_dicionario'), $headers)
            ->assertOk()->assertJsonPath('eventos', 1)->assertJsonPath('filtros.modalidade', 'LO');
        self::assertNotNull($manifest->json('extraido_em'));

        $file = $this->get($status->json('url'), $headers)->assertOk();
        $data = json_decode($file->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['LO100'], array_column($data['features'], 'id'));
        self::assertArrayNotHasKey('num_porta', $data['features'][0]['properties']);

        config(['leiloes.api_key' => 'key-two']);
        $this->getJson($statusUrl, ['X-API-Key' => 'key-two'])->assertNotFound();
        $this->actingAs(User::factory()->create())->get(route('exports.download', $id))->assertNotFound();
    }
}
