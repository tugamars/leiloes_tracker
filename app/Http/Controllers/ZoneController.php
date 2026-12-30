<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ZoneController extends Controller
{
    public function store(Request $request, ?int $id = null): JsonResponse
    {
        $owner = $request->user()->id;
        $zones = DB::table('zona_pesquisa')->where('user_id', $owner);
        if ($id !== null) {
            abort_unless($zones->where('id', $id)->exists(), 404);
        }
        $data = $request->validate([
            'nome' => ['required', 'string', 'max:80', Rule::unique('zona_pesquisa')->where('user_id', $owner)->ignore($id)],
            'points' => 'required|array|list|min:3|max:500',
            'points.*' => 'required|array|list|size:2',
            'points.*.0' => 'required|numeric|between:-180,180',
            'points.*.1' => 'required|numeric|between:-90,90',
        ]);
        $ring = array_map(fn ($p) => [(float) $p[0], (float) $p[1]], $data['points']);
        $ring[] = $ring[0];
        $geo = json_encode(['type' => 'Polygon', 'coordinates' => [$ring]], JSON_THROW_ON_ERROR);
        $polygon = DB::selectOne('SELECT ST_IsValid(g) AND ST_Area(g)>0 AS valid, encode(ST_AsEWKB(g), \'hex\') AS geom
            FROM (SELECT ST_SetSRID(ST_GeomFromGeoJSON(?),4326) AS g) AS shape', [$geo]);
        if (! $polygon->valid) {
            throw ValidationException::withMessages(['points' => 'Desenhe uma zona com área, sem cruzar linhas.']);
        }
        $values = ['nome' => $data['nome'], 'geom' => $polygon->geom];
        if ($id === null) {
            $id = $zones->insertGetId($values + ['user_id' => $owner]);
        } else {
            $zones->update($values);
        }

        return response()->json(['id' => $id]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        abort_unless(DB::table('zona_pesquisa')->where('user_id', $request->user()->id)->where('id', $id)->delete(), 404);

        return response()->json(['id' => $id]);
    }
}
