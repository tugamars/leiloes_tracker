<?php

namespace Tests\Unit;

use App\Collector\EventTime;
use App\Collector\Privacy;
use PHPUnit\Framework\TestCase;

final class CollectorNormalizationTest extends TestCase
{
    public function test_dates_use_the_portuguese_time_zone(): void
    {
        self::assertSame('2026-03-29T01:30:00+00:00', EventTime::parse('2026-03-29T02:30:00')->toIso8601String());
        self::assertSame('2026-03-29T00:30:00+00:00', EventTime::parse('2026-03-29T00:30:00')->toIso8601String());
        self::assertNull(EventTime::parse('2026-03-29T01:30:00'));
        self::assertNull(EventTime::parse('2026-02-31T12:30:00'));
    }

    public function test_unknown_fields_do_not_bypass_the_privacy_allowlist(): void
    {
        $safe = (new Privacy)->sanitize([
            'observacoes' => 'Valor de € 269.000,00.',
            'contactoAlternativo' => ['João da Silva'],
            'gestorNome' => 'Pessoa Exemplo',
            'visitas' => [['descricao' => 'Pessoa Exemplo', 'telefone' => '210000000']],
            'novoIndicador' => true,
            'novoCodigo' => 123456789,
        ], quarantine: true);

        self::assertSame([
            'observacoes' => 'Valor de € 269.000,00.',
            'visitas' => [['descricao' => '[nome]']],
            'campos_extra' => ['novoIndicador' => true],
        ], $safe);
    }

    public function test_ceremony_date_is_a_known_timestamp(): void
    {
        $privacy = new Privacy;
        $item = ['cerimoniaData' => '2027-02-10T14:30:00'];

        self::assertSame($item, $privacy->sanitize($item, quarantine: true));
        self::assertSame([], $privacy->unknown($item));
        self::assertNull($privacy->sanitize(['cerimoniaData' => 'invalid'], quarantine: true)['cerimoniaData']);
    }
}
