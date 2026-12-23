<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

class ImportTerritories extends Command
{
    protected $signature = 'archive:caop {ficheiro : FeatureCollection GeoJSON WGS84 normalizada}';

    protected $description = 'Importar freguesias e polígonos CAOP';

    public function handle(): int
    {
        $path = $this->argument('ficheiro');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error('O ficheiro indicado não está disponível.');

            return self::FAILURE;
        }
        try {
            $collection = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            if (($collection['type'] ?? null) !== 'FeatureCollection' || ! is_array($collection['features'] ?? null)) {
                throw new InvalidArgumentException('É necessário um GeoJSON FeatureCollection.');
            }

            DB::transaction(function () use ($collection): void {
                foreach ($collection['features'] as $i => $feature) {
                    $data = Validator::make($feature['properties'] ?? [], [
                        'dicofre' => 'required|regex:/^[0-9]{6}$/D',
                        'distrito' => 'required|string|max:255',
                        'concelho' => 'required|string|max:255',
                        'freguesia' => 'required|string|max:255',
                    ])->validate();
                    $geometry = $feature['geometry'] ?? [];
                    if (! in_array($geometry['type'] ?? null, ['Polygon', 'MultiPolygon'], true)) {
                        throw new InvalidArgumentException('Geometria inválida no elemento '.($i + 1).'.');
                    }
                    DB::statement(
                        'INSERT INTO territorio (dicofre, distrito, concelho, freguesia, geom)
                         VALUES (?, ?, ?, ?, ST_Multi(ST_Force2D(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))))
                         ON CONFLICT (dicofre) DO UPDATE SET distrito = EXCLUDED.distrito, concelho = EXCLUDED.concelho,
                         freguesia = EXCLUDED.freguesia, geom = EXCLUDED.geom',
                        [$data['dicofre'], $data['distrito'], $data['concelho'], $data['freguesia'], json_encode($geometry, JSON_THROW_ON_ERROR)],
                    );
                }
            });
        } catch (Throwable $exception) {
            $this->error('Importação CAOP interrompida. Verifique as propriedades e geometrias do GeoJSON.');

            return self::FAILURE;
        }

        $this->info(count($collection['features']).' freguesias processadas.');

        return self::SUCCESS;
    }
}
