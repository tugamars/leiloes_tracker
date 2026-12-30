<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_multiple_location_and_property_filters_apply_to_dashboard_and_search(): void
    {
        $this->withoutVite()->actingAs(User::factory()->create());
        foreach (['Apartamento', 'Moradia'] as $i => $name) {
            DB::table('codigo')->insert(['dominio' => 'subtipo', 'id' => $i + 1, 'texto' => $name]);
        }
        foreach ([2, 3] as $id) {
            DB::table('codigo')->insert(['dominio' => 'tipologia', 'id' => $id, 'texto' => "T$id"]);
        }
        DB::table('referencia_mercado')->insert(['dicofre' => '121404', 'periodo' => now()->isoFormat('YYYY-[T]Q'), 'valor_m2' => 2000, 'fonte' => 'INE teste']);
        foreach ([
            ['Lisboa', 'Sintra', 1, 2], ['Porto', 'Porto', 2, 3], ['Lisboa', 'Oeiras', 1, 2],
        ] as $i => [$district, $town, $subtype, $type]) {
            DB::table('evento')->insert(['referencia' => 'LO'.($i + 200), 'tipo_id' => 1,
                'modalidade' => 1, 'estado' => 'em_curso', 'dicofre' => '121404',
                'distrito' => $district, 'concelho' => $town, 'subtipo_id' => $subtype, 'tipologia_id' => $type,
                'area_total' => 100, 'valor_base' => 10000, 'data_publicacao' => now()->subDay()]);
        }
        $query = http_build_query(['distritos' => ['Lisboa', 'Porto'], 'concelhos' => ['Sintra', 'Porto'],
            'subtipos' => [1, 2], 'tipologias' => [2, 3]]);
        foreach (['/', '/pesquisa'] as $path) {
            $this->get($path.'?'.$query)->assertOk()->assertSee('LO200')->assertSee('LO201')->assertDontSee('LO202');
            $this->getJson($path.'?subtipos[]=invalid')->assertUnprocessable();
        }
    }

    public function test_excluded_subtypes_never_receive_market_estimates(): void
    {
        $this->withoutVite()->actingAs(User::factory()->create());
        DB::table('referencia_mercado')->insert(['dicofre' => '121404', 'periodo' => now()->isoFormat('YYYY-[T]Q'),
            'valor_m2' => 2000, 'fonte' => 'INE teste']);
        foreach (['Loja', 'Garagem / Arrumos', 'Armazém / Indústria', 'Terreno Construção', 'Escritório', 'Rústico', 'Apartamento'] as $i => $type) {
            DB::table('codigo')->insert(['dominio' => 'subtipo', 'id' => $i + 1, 'texto' => $type]);
            $id = DB::table('evento')->insertGetId([
                'referencia' => 'LO'.($i + 100), 'tipo_id' => 1, 'subtipo_id' => $i + 1,
                'modalidade' => 1, 'estado' => 'em_curso', 'dicofre' => '121404',
                'area_total' => 100, 'valor_base' => 10000, 'data_fim' => now()->addHour(), 'data_publicacao' => now()->subDay(),
            ]);
            $registry = DB::table('registo_predial')->insertGetId(['evento_id' => $id]);
            DB::table('artigo_matricial')->insert(['registo_predial_id' => $registry, 'numero' => '1', 'tipo' => 'urbana']);
            $event = DB::table('evento')->find($id);
            $benchmark = app(\App\Read\Statistics::class)->eventBenchmark($event);
            $this->assertSame($type === 'Apartamento', $benchmark !== null);
        }
        $this->get('/')->assertOk()->assertViewHas('weekly', fn ($p) => $p->pluck('referencia')->all() === ['LO106']);
        $this->get('/pesquisa?desconto_min=10')->assertOk()->assertSee('LO106')->assertDontSee('LO100');
    }

    public function test_rankings_and_price_filters(): void
    {
        $this->withoutVite()->actingAs(User::factory()->create());
        $this->travelTo(now()->startOfSecond());
        DB::table('codigo')->insert(['dominio' => 'subtipo', 'id' => 1, 'texto' => 'Apartamento']);
        foreach (['121404' => 2000, '1214' => 3000] as $zone => $value) {
            DB::table('referencia_mercado')->insert(['dicofre' => $zone, 'periodo' => now()->isoFormat('YYYY-[T]Q'), 'valor_m2' => $value, 'fonte' => 'INE teste']);
        }
        foreach ([
            1 => ['lance_atual' => 100000, 'data_fim' => now()->addHours(48)],
            2 => ['data_publicacao' => now()->subDays(7)],
            3 => ['data_publicacao' => now()->subDays(8), 'lance_atual' => 90000],
            4 => ['area_total' => null],
            5 => ['estado' => 'cancelado'],
            6 => ['subtipo_id' => null],
            7 => ['data_fim' => now()->addHours(49), 'lance_atual' => 130000, 'primeira_observacao' => now()->subDays(8)],
        ] as $id => $overrides) {
            DB::table('evento')->insert($overrides + [
                'referencia' => "LO$id", 'tipo_id' => 1, 'subtipo_id' => 1, 'modalidade' => 1,
                'estado' => 'em_curso', 'dicofre' => '121404', 'area_total' => 100,
                'valor_base' => 80000, 'primeira_observacao' => now(), 'data_fim' => now()->addDay(),
            ]);
        }
        $this->get('/')->assertOk()->assertViewHas('weekly', fn ($p) => $p->pluck('referencia')->all() === ['LO2', 'LO1'])
            ->assertViewHas('closing', fn ($p) => $p->pluck('referencia')->all() === ['LO3', 'LO1'])
            ->assertViewHas('missing', fn ($p) => $p->pluck('referencia')->all() === ['LO4'])
            ->assertSee('60,0% abaixo');
        $this->get('/pesquisa?lance_min=100000&lance_max=100000&preco_m2_max=1000&desconto_min=50')
            ->assertOk()->assertSee('LO1')->assertDontSee('LO2')->assertDontSee('LO3');
        $this->get('/pesquisa?preco_m2_min=800&desconto_min=60')->assertSee('LO2')->assertDontSee('LO1');
    }

    public function test_urban_registry_and_territorial_priority(): void
    {
        $this->withoutVite()->actingAs(User::factory()->create());
        DB::table('codigo')->insert(['dominio' => 'tipologia', 'id' => 3, 'texto' => 'T3']);
        $id = DB::table('evento')->insertGetId([
            'referencia' => 'LO15', 'tipo_id' => 1, 'tipologia_id' => 3, 'modalidade' => 1,
            'estado' => 'em_curso', 'dicofre' => '121404', 'area_privativa' => 100, 'valor_base' => 10000,
            'primeira_observacao' => now()->subDay(),
        ]);
        $registry = DB::table('registo_predial')->insertGetId(['evento_id' => $id]);
        DB::table('artigo_matricial')->insert(['registo_predial_id' => $registry, 'numero' => '12', 'tipo' => 'urbana']);
        foreach ([['1214', 'T3', 1500], ['121404', 'total', 1600], ['121404', 'T3', 1700]] as [$zone, $type, $price]) {
            DB::table('referencia_mercado')->insert(['dicofre' => $zone, 'periodo' => now()->isoFormat('YYYY-[T]Q'),
                'tipologia' => $type, 'valor_m2' => $price, 'fonte' => 'INE teste']);
            $this->get('/')->assertOk()->assertViewHas('weekly', fn ($p) => $p->first()->estimativa == $price * 100);
        }
        DB::table('artigo_matricial')->update(['tipo' => 'rústica']);
        $this->get('/')->assertOk()->assertDontSee('LO15');
        $this->getJson('/pesquisa?zonas[]=invalida')->assertUnprocessable();
    }

    public function test_zone_union_boundaries_and_ownership(): void
    {
        $this->withoutVite()->actingAs(User::factory()->create());
        $shape = ['nome' => 'Centro', 'points' => [[0, 0], [2, 0], [2, 2], [0, 2]]];
        $id = $this->postJson('/zonas', $shape)->assertOk()->json('id');
        $other = $this->postJson('/zonas', ['nome' => 'Sul', 'points' => [[1, 0], [4, 0], [4, 2], [1, 2]]])->assertOk()->json('id');
        $this->putJson("/zonas/$id", ['nome' => 'Nova'] + $shape)->assertOk();
        $this->postJson('/zonas', ['nome' => 'X', 'points' => [[0, 0], [1, 1], [0, 1], [1, 0]]])->assertUnprocessable();
        foreach ([0, 1, 3, 5] as $x) {
            DB::table('evento')->insert(['referencia' => "LO$x", 'tipo_id' => 1, 'modalidade' => 1, 'latitude' => 1, 'longitude' => $x]);
        }
        $this->get("/pesquisa?zonas[]=$id&zonas[]=$other")->assertOk()->assertViewHas('events', fn ($p) => $p->count() === 3)
            ->assertSee('LO0')->assertSee('LO1')->assertSee('LO3')->assertDontSee('LO5');
        $this->actingAs(User::factory()->create());
        $this->getJson("/pesquisa?zonas[]=$id")->assertUnprocessable();
        $this->deleteJson("/zonas/$id")->assertNotFound();
        $this->putJson("/zonas/$id", $shape)->assertNotFound();
    }
}
