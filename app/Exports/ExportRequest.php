<?php

namespace App\Exports;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class ExportRequest extends Model
{
    use HasUuids;

    protected $table = 'exportacoes';

    protected $fillable = ['owner', 'formato', 'estado', 'filtros', 'manifesto', 'ficheiro'];

    protected $attributes = ['estado' => 'pendente'];

    protected function casts(): array
    {
        return ['formato' => ExportFormat::class, 'filtros' => 'array', 'manifesto' => 'array'];
    }

    public static function owner(Request $request): string
    {
        if ($request->routeIs('api.exports.*')) {
            return 'api:'.hash('sha256', (string) $request->header('X-API-Key'));
        }

        return 'web:'.$request->user()->getAuthIdentifier();
    }
}
