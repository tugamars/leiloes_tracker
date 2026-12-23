<?php

namespace App\Collector;

use Illuminate\Support\Facades\DB;

final class Attributes
{
    private const RULES = [
        'ocupacao' => ['desocupado' => '/\bdesocupad[oa]s?\b/ui', 'arrendado' => '/\b(?:arrendad[oa]s?|contrato de arrendamento)\b/ui', 'ocupado' => '/\bocupad[oa]s?\b/ui'],
        'aceita_abaixo' => ['nao' => '/\bs[óo] ser[ãa]o aceites propostas de valor igual ou superior\b/ui'],
        'estado_fisico' => ['ruina' => '/\bem ru[ií]nas?\b/ui', 'obras' => '/\b(?:necessita|carece) de obras\b/ui', 'bom' => '/\bbom estado(?: de conservaç[ãa]o)?\b/ui'],
        'piscina' => ['sim' => '/\bpiscina\b/ui'],
        'anexos' => ['sim' => '/\b(?:com anexos|possui anexos)\b/ui'],
        'licenciamento' => ['sem_licenca' => '/\bsem licen[çc]a de utilizaç[ãa]o\b/ui'],
    ];

    public function extract(int $event, array $data, int $records, int $articles): void
    {
        $title = $data['titulo'] ?? '';
        $text = implode("\n", [$title, $data['descricao'] ?? '', $data['observacoes'] ?? '']);
        $attributes = [];
        if (preg_match('~(?:^|quota(?:-parte)?\s+|\()(\d{1,15}/\d{1,15})(?=\s*[-–)]|\s|$)~iu', trim($title.' '.$text), $matches)) {
            $attributes['quota_parte'] = [$matches[1], $matches[0], 0.90];
        }
        if ($records > 1 || $articles > 1 || preg_match('/\blote composto por\b/iu', $text, $matches)) {
            $attributes['lote'] = ['sim', $records > 1 || $articles > 1 ? 'Vários registos ou artigos' : $matches[0], 0.90];
        }
        foreach (self::RULES as $field => $rules) {
            foreach ($rules as $value => $pattern) {
                if (! preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                [$evidence, $offset] = $match[0];
                $prefix = substr($text, 0, $offset);
                if (! preg_match('/\b(?:não|nunca|sem)\b(?:\s+\p{L}+){0,3}\s*$/iu', $prefix)) {
                    $attributes[$field] = [$value, $evidence, 0.75];
                    break;
                }
            }
        }
        DB::table('atributo')->where('evento_id', $event)->where('extrator_versao', '1')->delete();
        foreach ($attributes as $field => [$value, $evidence, $confidence]) {
            DB::table('atributo')->insert(['evento_id' => $event, 'chave' => $field, 'valor' => $value,
                'evidencia' => $evidence, 'extrator_versao' => '1', 'confianca' => $confidence]);
        }
    }
}
