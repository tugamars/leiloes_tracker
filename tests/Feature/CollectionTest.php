<?php

namespace Tests\Feature;

use App\Collector\Archive;
use App\Collector\ArchiveCatalog;
use App\Collector\Ingest;
use App\Collector\Media;
use App\Collector\Signals;
use App\Collector\Sweep;
use App\Collector\Tasks;
use App\Collector\Worker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class CollectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['collector.process_hmac_key' => 'segredo-exclusivo-do-teste', 'collector.normal_rps' => 1000]);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_catalog_preserves_territories_across_batches(): void
    {
        config(['leiloes.storage_disk' => 'local']);
        foreach (range(100001, 100023) as $code) {
            DB::table('territorio')->insert([
                'dicofre' => $code, 'distrito' => 'A', 'concelho' => 'B', 'freguesia' => 'C',
            ]);
        }

        $catalog = app(ArchiveCatalog::class);
        $catalog->snapshot();
        $codes = [];
        foreach ($catalog->records() as $record) {
            if (isset($record->territorio)) {
                $codes[] = (int) $record->territorio->dicofre;
            }
        }
        self::assertSame(range(100001, 100023), $codes);
    }

    public function test_matricial_territory_takes_precedence_over_historical_registry_code(): void
    {
        $item = $this->fixture('detail-active')['item'];
        $item['descPredial'][0]['freguesiaDesc'] = '08 - Venteira';
        $item['descPredial'][0]['distritoDesc'] = '11 - Lisboa';
        $item['descPredial'][0]['concelhoDesc'] = '15 - Amadora';
        $item['descPredial'][0]['artigos'][0]['distritoDesc'] = '11 - Lisboa';
        $item['descPredial'][0]['artigos'][0]['concelhoDesc'] = '15 - Amadora';
        $item['descPredial'][0]['artigos'][0]['freguesiaDesc'] = '17 - Venteira';

        $event = app(Ingest::class)->detail($item, CarbonImmutable::now(), schedule: false);

        self::assertSame('111517', $event->dicofre);
        $this->assertDatabaseHas('registo_predial', ['evento_id' => $event->id, 'dicofre' => '111508']);
        $this->assertDatabaseHas('artigo_matricial', ['dicofre' => '111517']);
        $this->assertDatabaseMissing('alerta', ['tipo' => 'territorio', 'chave' => $item['referencia']]);
    }

    public function test_different_matricial_codes_still_raise_a_territory_alert(): void
    {
        $item = $this->fixture('detail-active')['item'];
        $article = $item['descPredial'][0]['artigos'][0];
        $article['numero'] = '2079';
        $article['freguesiaDesc'] = '05 - Outra';
        $item['descPredial'][0]['artigos'][] = $article;

        app(Ingest::class)->detail($item, CarbonImmutable::now(), schedule: false);

        $this->assertDatabaseHas('alerta', ['tipo' => 'territorio', 'chave' => $item['referencia'], 'detalhe' => 'Divergência entre códigos de freguesia, nomes ou ponto.']);
    }

    public function test_unknown_field_alert_keeps_recent_distinct_source_examples(): void
    {
        $item = $this->fixture('detail-active')['item'];
        $item['links'] = [['url' => 'https://example.test']];
        app(Ingest::class)->detail($item, CarbonImmutable::now(), schedule: false);

        $alert = DB::table('alerta')->where('tipo', 'campo_desconhecido')->where('chave', 'links')->first();
        $this->assertDatabaseHas('alerta_exemplo', [
            'alerta_id' => $alert->id, 'referencia' => $item['referencia'], 'id_origem' => $item['id'],
        ]);
        self::assertArrayNotHasKey('links', app(Archive::class)->read(DB::table('arquivo')->first()->uri));

        for ($i = 1; $i <= 11; $i++) {
            app(Signals::class)->raise('campo_desconhecido', 'links', 'Campo da fonte pendente de revisão.', 'LO'.$i, $i);
        }
        app(Signals::class)->raise('campo_desconhecido', 'links', 'Campo da fonte pendente de revisão.', 'LO11');

        self::assertSame(10, DB::table('alerta_exemplo')->where('alerta_id', $alert->id)->count());
        $this->assertDatabaseHas('alerta_exemplo', ['alerta_id' => $alert->id, 'referencia' => 'LO11', 'id_origem' => 11]);
        $this->assertDatabaseMissing('alerta_exemplo', ['alerta_id' => $alert->id, 'referencia' => 'LO1']);
    }

    public function test_daily_collection_reports_media_backlog_without_failing_a_successful_sweep(): void
    {
        Storage::fake('s3');
        config(['collector.enabled' => true, 'leiloes.storage_disk' => 's3', 'collector.media_backlog_limit' => 1]);
        Http::fake(['*' => Http::response(['errors' => false, 'exception' => false, 'list' => [], 'pagination' => ['first' => 0, 'rows' => 12, 'total' => 0]])]);
        app(Tasks::class)->enqueue('media', '123');

        $this->artisan('collector:daily')->assertSuccessful();

        $this->assertDatabaseHas('tarefa', ['tipo' => 'media', 'chave' => '123']);
        $this->assertDatabaseHas('alerta', ['tipo' => 'atraso_media', 'chave' => 'fila']);
        $this->assertDatabaseHas('varrimento', ['total' => 0, 'erro' => null]);
    }

    public function test_active_file_is_filtered_versioned_and_kept_after_closing(): void
    {
        $at = CarbonImmutable::parse('2026-12-22T20:21:42Z');
        $item = $this->fixture('detail-active')['item'];
        $item['cerimoniaData'] = '2027-02-10T14:30:00';
        $item['descricao'] = 'Pessôa Exêmplo ou Gestor Exemplo. Contacto: exemplo@example.com, 210 000 000. NIF 123456789.';
        $ingest = app(Ingest::class);
        $active = $ingest->detail($item, $at, schedule: false);

        self::assertTrue($active->tem_ficha_completa);
        self::assertSame('2027-02-10T14:30:00', json_decode($active->extra, true)['cerimoniaData']);
        $this->assertDatabaseMissing('alerta', ['tipo' => 'campo_desconhecido', 'chave' => 'cerimoniaData']);
        self::assertSame('121404', $active->dicofre);
        self::assertNotNull($active->imovel_id);
        self::assertSame('[nome] ou [nome]. Contacto: [email], [telefone]. NIF [nif].', $active->descricao);
        self::assertStringContainsString('€ 269.000,00', $active->observacoes);
        $this->assertDatabaseHas('registo_predial', ['evento_id' => $active->id, 'numero' => '701']);
        $this->assertDatabaseHas('atributo', ['evento_id' => $active->id, 'chave' => 'ocupacao', 'valor' => 'desocupado']);
        $this->assertDatabaseCount('media', 4);

        $raw = app(Archive::class)->read(DB::table('arquivo')->first()->uri);
        self::assertArrayNotHasKey('processoNumero', $raw);
        self::assertArrayNotHasKey('gestorNome', $raw);
        self::assertArrayNotHasKey('executados', $raw);
        self::assertSame(1, $raw['num_executados']);
        $item['dataServidor'] = '2026-12-22T20:25:42';
        $ingest->detail($item, $at->addMinutes(4), schedule: false);
        $this->assertDatabaseCount('versao', 1);
        $ended = [...$this->fixture('detail-ended')['item'], 'referencia' => $item['referencia'], 'modalidadeId' => 2];
        $closed = $ingest->detail($ended, $at->addDay(), 'fecho', schedule: false);
        self::assertSame('encerrado', $closed->estado);
        self::assertSame($active->titulo, $closed->titulo);
        self::assertSame($active->rua, $closed->rua);
        $this->assertDatabaseCount('media', 4);
        $this->assertDatabaseCount('versao', 2);
        self::assertNull(DB::table('lance')->where('evento_id', $active->id)->value('submetido_em_inferido'));
    }

    public function test_reduced_file_keeps_final_only_coverage_and_estimates_lo_extension(): void
    {
        $item = $this->fixture('detail-ended')['item'];
        $at = CarbonImmutable::parse('2026-12-22T20:21:42Z');
        $event = app(Ingest::class)->detail($item, $at, 'fecho', schedule: false);
        self::assertFalse($event->tem_ficha_completa);
        self::assertNull($event->tipo_id);
        self::assertSame('so_final', $event->cobertura_lances);
        $bid = DB::table('lance')->where('evento_id', $event->id)->first();
        self::assertSame(194139, $bid->lance_id_origem);
        self::assertSame('2026-10-21T10:11:33+00:00', CarbonImmutable::parse($bid->submetido_em_inferido)->utc()->toIso8601String());
    }

    public function test_a_sweep_preserves_changed_bids_but_does_not_confirm_withdrawals_below_coverage(): void
    {
        $at = CarbonImmutable::now('UTC')->subDay();
        $page = $this->fixture('list-page');
        $first = $page['list'][0];
        $missing = $page['list'][1];
        app(Ingest::class)->listing([$missing], $at, schedule: false);

        $page['list'] = [$first, $first];
        $page['pagination']['total'] = 13;
        $second = $page;
        $second['pagination']['first'] = 12;
        $second['list'][0]['lanceAtual'] = 100;
        $second['list'][1]['lanceAtual'] = 200;

        Http::fakeSequence()->push($page)->push([...$second, 'errors' => true])->push($second);
        $sweep = app(Sweep::class)->start();
        $worker = app(Worker::class);
        $worker->runOne();
        $worker->runOne();
        self::assertNull(DB::table('evento')->where('referencia', $missing['referencia'])->value('saida_em'));
        $this->assertDatabaseHas('tarefa', ['tipo' => 'varrimento', 'chave' => "$sweep:12", 'ultimo_erro' => 'envelope']);
        DB::table('tarefa')->where('tipo', 'varrimento')->update(['executar_em' => now()]);
        $worker->runOne();

        $this->assertDatabaseCount('evento', 2);
        $this->assertDatabaseHas('varrimento', ['id' => $sweep, 'vistos' => 1, 'erro' => 'cobertura_insuficiente']);
        self::assertNull(DB::table('evento')->where('referencia', $missing['referencia'])->value('saida_em'));
        $this->assertDatabaseMissing('tarefa', ['tipo' => 'final', 'chave' => $missing['referencia'].':0']);
        $event = DB::table('evento')->where('referencia', $first['referencia'])->first();
        $this->assertDatabaseHas('lance', ['evento_id' => $event->id, 'valor' => 100]);
        $this->assertDatabaseHas('lance', ['evento_id' => $event->id, 'valor' => 200]);
    }

    public function test_late_full_detail_preserves_the_latest_bid_and_records_the_earlier_bid_once(): void
    {
        $at = CarbonImmutable::now('UTC');
        $item = $this->fixture('detail-active')['item'];
        $ingest = app(Ingest::class);
        $listed = array_intersect_key($item, array_flip(['referencia', 'modalidadeId', 'tipoId', 'dataInicio', 'dataFim', 'iniciado']));
        $ingest->listing([[...$listed, 'lanceAtual' => 200]], $at, schedule: false);
        $earlier = [...$item, 'lanceAtual' => 100];
        $event = $ingest->detail($earlier, $at->subMinute(), schedule: false);
        $ingest->detail($earlier, $at->subMinute(), schedule: false);

        self::assertTrue($event->tem_ficha_completa);
        self::assertSame(200.0, (float) $event->lance_atual);
        $this->assertDatabaseHas('registo_predial', ['evento_id' => $event->id, 'numero' => '701']);
        $this->assertDatabaseCount('lance', 2);
        $this->assertDatabaseCount('versao', 1);
    }

    public function test_thin_detail_is_quarantined_and_can_be_retried_after_exhaustion(): void
    {
        $detail = $this->fixture('detail-active');
        $reference = $detail['item']['referencia'];
        unset($detail['item']['titulo']);
        $tasks = app(Tasks::class);
        $tasks->enqueue('detalhe_novo', $reference);
        Http::fakeSequence()->push($detail);
        app(Worker::class)->runOne();

        $this->assertDatabaseMissing('evento', ['referencia' => $reference]);
        $this->assertDatabaseHas('tarefa', ['chave' => $reference, 'ultimo_erro' => 'esquema_invalido']);
        DB::table('tarefa')->where('chave', $reference)->update([
            'tentativas' => config('collector.attempts'), 'executar_em' => now()->subMinute(),
        ]);
        $tasks->enqueue('detalhe_novo', $reference);
        $this->assertDatabaseHas('tarefa', ['chave' => $reference, 'tentativas' => 0, 'ultimo_erro' => null]);
    }

    public function test_a_complete_sweep_schedules_departure_confirmation(): void
    {
        $page = $this->fixture('list-page');
        [$present, $departed] = $page['list'];
        $at = CarbonImmutable::now('UTC');
        app(Ingest::class)->listing([$departed], $at->subHour(), schedule: false);
        $page['list'] = [$present];
        $page['pagination']['total'] = 1;
        Http::fakeSequence()->push($page);

        $id = app(Sweep::class)->start();
        app(Worker::class)->runOne();

        $this->assertDatabaseHas('varrimento', ['id' => $id, 'vistos' => 1, 'erro' => null]);
        $this->assertDatabaseHas('tarefa', ['tipo' => 'final', 'chave' => $departed['referencia'].':3']);
        self::assertNotNull(DB::table('evento')->where('referencia', $departed['referencia'])->value('saida_em'));
    }

    public function test_coordinates_outside_portugal_are_excluded(): void
    {
        $item = [...$this->fixture('detail-active')['item'], 'coordenadasLAT' => '48.85', 'coordenadasLON' => '2.35'];
        $event = app(Ingest::class)->detail($item, CarbonImmutable::now('UTC'), schedule: false);
        self::assertNull($event->geom);
        $this->assertDatabaseHas('alerta', ['tipo' => 'coordenadas', 'chave' => $item['referencia']]);
    }

    public function test_removing_a_photo_preserves_a_hidden_reference_with_the_same_content(): void
    {
        $event = app(Ingest::class)->detail($this->fixture('detail-active')['item'], CarbonImmutable::now('UTC'), schedule: false);
        $photos = DB::table('media')->where('evento_id', $event->id)->orderBy('id')->limit(2)->get();
        ob_start();
        imagepng(imagecreatetruecolor(1, 1));
        $binary = ob_get_clean();
        Http::fake(fn () => Http::response($binary, 200, ['Content-Type' => 'image/png']));
        config(['collector.media_rps' => 1000]);
        $collector = app(Media::class);
        foreach ($photos as $photo) {
            $collector->collect($photo->id);
        }
        $uri = DB::table('media')->where('id', $photos[0]->id)->value('ficheiro_uri');
        self::assertNotNull($uri);
        self::assertSame($uri, DB::table('media')->where('id', $photos[1]->id)->value('ficheiro_uri'));
        DB::table('media')->where('id', $photos[1]->id)->update(['removido_em' => now()]);
        $collector->remove($photos[0]->id);
        Storage::disk('local')->assertExists($uri);
        $collector->remove($photos[1]->id);
        Storage::disk('local')->assertMissing($uri);
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("spec/fixtures/$name.json")), true, flags: JSON_THROW_ON_ERROR);
    }
}
