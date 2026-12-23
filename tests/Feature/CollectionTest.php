<?php

namespace Tests\Feature;

use App\Collector\Archive;
use App\Collector\EventTime;
use App\Collector\Ingest;
use App\Collector\Media;
use App\Collector\Privacy;
use App\Collector\Sweep;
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

    public function test_active_file_is_filtered_versioned_and_kept_after_closing(): void
    {
        $at = CarbonImmutable::parse('2026-12-22T20:21:42Z');
        $item = $this->fixture('detail-active')['item'];
        $item['descricao'] = 'Pessôa Exêmplo ou Gestor Exemplo. Contacto: exemplo@example.com, 210 000 000. NIF 123456789.';
        $ingest = app(Ingest::class);
        $active = $ingest->detail($item, $at, schedule: false);

        self::assertTrue($active->tem_ficha_completa);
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

    public function test_a_sweep_deduplicates_before_confirming_withdrawals(): void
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
        $this->assertDatabaseHas('varrimento', ['id' => $sweep, 'vistos' => 1]);
        self::assertNotNull(DB::table('evento')->where('referencia', $missing['referencia'])->value('saida_em'));
        $this->assertDatabaseHas('tarefa', ['tipo' => 'final', 'chave' => $missing['referencia'].':0']);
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

    public function test_dates_use_the_portuguese_time_zone(): void
    {
        self::assertSame('2026-03-29T01:30:00+00:00', EventTime::parse('2026-03-29T02:30:00')->toIso8601String());
        self::assertSame('2026-03-29T00:30:00+00:00', EventTime::parse('2026-03-29T00:30:00')->toIso8601String());
        self::assertNull(EventTime::parse('2026-03-29T01:30:00'));
        self::assertNull(EventTime::parse('2026-02-31T12:30:00'));
    }

    public function test_unknown_fields_do_not_bypass_the_privacy_allowlist(): void
    {
        $privacy = app(Privacy::class);
        $safe = $privacy->sanitize(['observacoes' => 'Valor de € 269.000,00.', 'contactoAlternativo' => ['João da Silva'],
            'gestorNome' => 'Pessoa Exemplo', 'visitas' => [['descricao' => 'Pessoa Exemplo', 'telefone' => '210000000']]], quarantine: true);
        self::assertSame(['observacoes' => 'Valor de € 269.000,00.', 'visitas' => [['descricao' => '[nome]']]], $safe);
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("spec/fixtures/$name.json")), true, flags: JSON_THROW_ON_ERROR);
    }
}
