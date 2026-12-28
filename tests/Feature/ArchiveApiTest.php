<?php

namespace Tests\Feature;

use App\Read\EventSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ArchiveApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['leiloes.api_key' => 'archive-test-key']);
    }

    public function test_combines_search_filters_and_paginates_tied_and_missing_values(): void
    {
        $this->event('LO1', ['valor_base' => 1000]);
        $this->event('LO2', ['valor_base' => 1000]);
        $this->event('LO3', ['valor_base' => null]);
        $this->event('LO4', ['valor_base' => null]);
        $this->event('LO5', ['longitude' => -16.9]);
        $this->event('LO6', ['titulo' => 'Loja']);
        $this->event('LO7', ['tipo_id' => null]);
        $this->event('NP1', ['modalidade' => 2]);

        $filters = [
            'q' => 'moradia',
            'modalidade' => 'LO',
            'dicofre' => '1214',
            'bbox' => '-8.5,38,-8,39',
            'fim_de' => '2026-07-14',
            'fim_ate' => '2026-07-14',
            'ordem' => 'valor_base',
            'limite' => 1,
        ];
        $headers = ['X-API-Key' => 'archive-test-key'];
        $cursor = null;
        foreach (['LO1', 'LO2', 'LO3', 'LO4'] as $reference) {
            $response = $this->getJson('/v1/eventos?'.http_build_query($filters + ['cursor' => $cursor]), $headers)
                ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.referencia', $reference);
            $cursor = $response->json('proximo_cursor');
        }
        $this->assertNull($cursor);

        $search = app(EventSearch::class);
        $first = $search->page($filters);
        $second = $search->page($filters + ['cursor' => $first->nextCursor()->encode()]);
        $third = $search->page($filters + ['cursor' => $second->nextCursor()->encode()]);
        $previous = $search->page($filters + ['cursor' => $third->previousCursor()->encode()]);
        $this->assertSame('LO2', $previous->items()[0]->referencia);
    }

    public function test_read_api_requires_key_and_returns_problem_details(): void
    {
        $this->get('/v1/eventos')
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 401);

        $headers = ['X-API-Key' => 'archive-test-key'];
        $this->get('/v1/eventos?bbox=-8,39,-9,38', $headers)
            ->assertBadRequest()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonValidationErrors('bbox');
        $this->get('/v1/eventos?cursor=eyJpZCI6MX0', $headers)
            ->assertBadRequest()->assertJsonValidationErrors('cursor');
        $this->get('/v1/eventos/LO987', $headers)
            ->assertNotFound()->assertJsonPath('status', 404);
    }

    public function test_event_versions_and_auction_history_use_public_fields(): void
    {
        $propertyId = DB::table('imovel')->insertGetId(['confianca' => 0.9]);
        $eventId = $this->event('LO1', [
            'imovel_id' => $propertyId,
            'num_porta' => '25',
            'processo_hmac' => 'private',
            'cobertura_lances' => 'parcial',
        ]);
        DB::table('lance')->insert([
            'evento_id' => $eventId,
            'valor' => 1200,
            'lance_id_origem' => 321,
            'visto_em' => '2026-07-14T09:00:00Z',
            'origem' => 'detalhe',
        ]);
        DB::table('versao')->insert([
            'evento_id' => $eventId,
            'observado_em' => '2026-07-14T09:00:00Z',
            'hash' => 'observation',
            'diff' => json_encode([
                'titulo' => ['anterior' => null, 'atual' => 'Moradia'],
                'moradaNumero' => ['anterior' => null, 'atual' => '25'],
                'descPredial' => ['anterior' => null, 'atual' => [['fracao' => 'A']]],
                'processo_hmac' => ['anterior' => null, 'atual' => 'private'],
            ], JSON_THROW_ON_ERROR),
            'bruto_uri' => 'archive/private.json.gz',
            'parser_versao' => '1',
        ]);

        $headers = ['X-API-Key' => 'archive-test-key'];
        $this->getJson('/v1/eventos/LO1', $headers)->assertOk()
            ->assertJsonPath('url_fonte', 'https://www.e-leiloes.pt/evento/LO1')
            ->assertJsonMissingPath('num_porta')->assertJsonMissingPath('processo_hmac');
        $this->getJson('/v1/eventos/LO1/versoes', $headers)->assertOk()
            ->assertJsonPath('0.diff.titulo.atual', 'Moradia')
            ->assertJsonMissingPath('0.diff.moradaNumero')->assertJsonMissingPath('0.diff.descPredial')
            ->assertJsonMissingPath('0.diff.processo_hmac');
        $this->getJson('/v1/eventos/LO1/lances', $headers)->assertOk()
            ->assertJsonPath('cobertura', 'parcial')
            ->assertJsonPath('lances.0.visto_em', '2026-07-14T10:00:00+01:00')
            ->assertJsonMissingPath('lances.0.lance_id_origem');
        $this->getJson("/v1/imoveis/$propertyId", $headers)->assertOk()
            ->assertJsonPath('eventos.0.referencia', 'LO1');
    }

    public function test_statistics_count_only_eligible_samples_and_report_area_fallback(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->event("LO$i", [
                'estado' => 'encerrado',
                'subtipo_id' => 2,
                'lance_atual' => $i * 10000,
                'area_privativa' => $i <= 3 ? 100 : 0,
                'area_total' => $i <= 3 ? 200 : 100,
            ]);
        }

        $quota = $this->event('LO6', ['estado' => 'encerrado', 'lance_atual' => 90000]);
        DB::table('atributo')->insert([
            'evento_id' => $quota,
            'chave' => 'quota_parte',
            'valor' => '1/5',
            'extrator_versao' => '1',
        ]);
        $this->event('LO7', ['estado' => 'encerrado', 'lance_atual' => 90000, 'tem_ficha_completa' => false]);
        $this->event('LO8', ['estado' => 'encerrado', 'lance_atual' => 90000, 'distrito' => 'Santarém']);
        $this->event('NP1', ['estado' => 'encerrado', 'lance_atual' => 90000, 'modalidade' => 2]);

        $this->getJson('/v1/estatisticas?metrica=preco_m2&agrupar=distrito&modalidade=LO', ['X-API-Key' => 'archive-test-key'])
            ->assertOk()->assertExactJson([[
                'grupo' => 'Portalegre',
                'n' => 5,
                'valor' => 300,
                'q1' => 200,
                'q3' => 400,
                'n_area_total' => 2,
            ]]);

        DB::table('codigo')->insert(['dominio' => 'subtipo', 'id' => 2, 'texto' => 'Moradia']);
        DB::table('referencia_mercado')->insert([
            'dicofre' => '1214',
            'periodo' => '2026-T3',
            'valor_m2' => 500,
            'fonte' => 'INE teste',
        ]);
        $benchmark = $this->getJson('/v1/estatisticas?metrica=desconto_mercado&agrupar=distrito&modalidade=LO', ['X-API-Key' => 'archive-test-key'])
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.n', 5)->assertJsonPath('0.n_area_total', 2);
        $this->assertEqualsWithDelta(0.4, $benchmark->json('0.valor'), 0.000001);
    }

    public function test_ine_sync_matches_grouped_typology_and_ignores_future_prices(): void
    {
        Http::fake(function ($request) {
            $id = $request['varcd'];
            $row = $id === '0012234'
                ? ['geocod' => '11B1214', 'dim_3_t' => 'Total', 'valor' => '1000']
                : ['geocod' => '11B121404', 'dim_3' => '1', 'valor' => '2000'];

            return Http::response([['IndicadorCod' => $id, 'UltimoPref' => '4.º Trimestre de 2026',
                'Dados' => [
                    '2.º Trimestre de 2026' => [$row, ['geocod' => '11B121405', 'ind_string' => '-']],
                    '4.º Trimestre de 2026' => [['valor' => '4000'] + $row],
                ]]]);
        });
        $this->artisan('archive:ine-sync')->assertSuccessful();
        $this->artisan('archive:ine-sync')->assertSuccessful();
        $this->assertDatabaseCount('referencia_mercado', 4);
        DB::table('codigo')->insert([
            ['dominio' => 'subtipo', 'id' => 2, 'texto' => 'Apartamento'],
            ['dominio' => 'tipologia', 'id' => 1, 'texto' => 'T1'],
        ]);
        for ($i = 1; $i <= 5; $i++) {
            $this->event("LO$i", ['estado' => 'encerrado', 'subtipo_id' => 2, 'tipologia_id' => 1, 'lance_atual' => 100000]);
        }
        $url = '/v1/estatisticas?metrica=desconto_mercado&agrupar=distrito&modalidade=LO';
        $this->getJson($url, ['X-API-Key' => 'archive-test-key'])->assertOk()
            ->assertJsonPath('0.ine_de', '2026-T2')->assertJsonPath('0.valor', 0.5);
        DB::table('evento')->update(['dicofre' => '121405']);
        $this->getJson($url, ['X-API-Key' => 'archive-test-key'])->assertOk()->assertJsonPath('0.valor', 0);
    }

    private function event(string $reference, array $fields = []): int
    {
        return DB::table('evento')->insertGetId($fields + [
            'referencia' => $reference,
            'modalidade' => 1,
            'tipo_id' => 1,
            'titulo' => 'Moradia em Portalegre',
            'dicofre' => '121404',
            'distrito' => 'Portalegre',
            'concelho' => 'Portalegre',
            'latitude' => 38.5,
            'longitude' => -8.25,
            'data_fim' => '2026-07-13T23:30:00Z',
            'area_privativa' => 100,
            'tem_ficha_completa' => true,
        ]);
    }
}
