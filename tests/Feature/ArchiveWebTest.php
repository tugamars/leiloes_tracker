<?php

namespace Tests\Feature;

use App\Collector\Signals;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ArchiveWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_compares_one_bid_with_the_applicable_ine_quarter(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 10));
        $this->actingAs(User::factory()->create());
        DB::table('codigo')->insert(['dominio' => 'subtipo', 'id' => 2, 'texto' => 'Apartamento']);
        $id = DB::table('evento')->insertGetId([
            'referencia' => 'LO2222026', 'tipo_id' => 1, 'modalidade' => 1, 'subtipo_id' => 2,
            'estado' => 'em_curso', 'dicofre' => '121404', 'concelho' => 'Portalegre',
            'tem_ficha_completa' => true, 'area_privativa' => 100, 'area_total' => 180,
            'data_fim' => '2026-03-10', 'lance_atual' => 185000,
        ]);
        $url = '/eventos/LO2222026';
        $this->get($url)->assertOk()->assertSee('Sem referência residencial');
        foreach (['2026-T1' => 1500, '2026-T2' => 2450, '2027-T1' => 3000] as $quarter => $price) {
            DB::table('referencia_mercado')->insert([
                'dicofre' => '1214', 'periodo' => $quarter, 'valor_m2' => $price, 'fonte' => 'INE teste',
            ]);
        }
        $this->get($url)->assertOk()->assertSee('2026-T2')->assertSee('Concelho de Portalegre')
            ->assertSee('245 000,00 €')->assertSee('24,49% abaixo')->assertSee('60 000,00 €');
        DB::table('evento')->where('id', $id)->update(['estado' => 'encerrado']);
        $this->get($url)->assertOk()->assertSee('2026-T1')->assertSee('23,33% acima');
        DB::table('atributo')->insert(['evento_id' => $id, 'chave' => 'quota_parte', 'valor' => '1/2', 'extrator_versao' => '1']);
        $this->get($url)->assertOk()->assertSee('1 500,00 €/m²')->assertDontSee('150 000,00 €');
    }

    public function test_alert_type_filter_applies_before_the_display_limit(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'admin']);
        app(Signals::class)->raise('tipo_antigo', 'alerta-antigo', 'Detalhe antigo');
        DB::table('alerta')->where('chave', 'alerta-antigo')->update(['ultima_ocorrencia' => now()->subDay()]);
        for ($i = 0; $i < 31; $i++) {
            app(Signals::class)->raise('tipo_recente', "alerta-$i", 'Detalhe recente');
        }

        $this->actingAs($admin)->get(route('admin.index', ['tipo_alerta' => 'tipo_antigo']))
            ->assertOk()->assertSee('alerta-antigo')->assertDontSee('Detalhe recente');
    }

    public function test_admin_can_resolve_selected_open_alerts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $reader = User::factory()->create();
        foreach (['one', 'two', 'three'] as $key) {
            app(Signals::class)->raise('teste', $key, 'Teste');
        }
        $ids = DB::table('alerta')->where('tipo', 'teste')->pluck('id', 'chave');

        $this->actingAs($reader)->post(route('admin.resolve-selected'), ['alertas' => [$ids['one']]])->assertForbidden();
        $this->actingAs($admin)->post(route('admin.resolve-selected'), ['alertas' => []])->assertSessionHasErrors('alertas');
        $this->post(route('admin.resolve-selected'), ['alertas' => [$ids['one'], $ids['two']]])->assertRedirect();

        $this->assertNotNull(DB::table('alerta')->where('id', $ids['one'])->value('resolvido_em'));
        $this->assertNotNull(DB::table('alerta')->where('id', $ids['two'])->value('resolvido_em'));
        $this->assertNull(DB::table('alerta')->where('id', $ids['three'])->value('resolvido_em'));
    }

    public function test_private_web_pages_and_admin_permissions(): void
    {
        $this->withoutVite();
        $reader = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $id = DB::table('evento')->insertGetId([
            'referencia' => 'LO2222026', 'tipo_id' => 1, 'modalidade' => 1,
            'estado' => 'em_curso', 'titulo' => 'Moradia de demonstração', 'lance_atual' => 120000,
            'latitude' => 38.7, 'longitude' => -9.14,
        ]);
        DB::table('lance')->insert([
            'evento_id' => $id, 'valor' => 120000, 'origem' => 'detalhe', 'visto_em' => now(),
        ]);

        $this->get('/')->assertRedirect(route('login'));
        $this->get('/entrar')->assertOk()->assertSee('Iniciar sessão');
        $this->actingAs($reader)->get('/pesquisa')->assertOk()->assertSee('Moradia de demonstração');
        $this->get('/eventos/LO2222026')->assertOk()->assertSee('120 000,00');
        $this->get('/analise')->assertOk()->assertSee('Sem grupos com dados suficientes');
        $this->get('/admin')->assertForbidden();
        app(Signals::class)->raise('campo_desconhecido', 'links', 'Campo da fonte pendente de revisão.', 'LO2222026', 12345);
        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('Fila de recolha')
            ->assertSee('LO2222026')->assertSee('ID 12345')->assertSee('https://www.e-leiloes.pt/evento/LO2222026');
    }
}
