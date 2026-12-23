<?php

namespace App\Http\Controllers;

use App\Read\EventArchive;
use App\Read\EventSearch;
use App\Read\Statistics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiController
{
    public function __construct(private EventArchive $archive) {}

    public function search(Request $request, EventSearch $search): JsonResponse
    {
        $page = $search->page($search->validate($request->query()));

        return response()->json([
            'items' => $page->getCollection()->map($this->archive->present(...))->all(),
            'proximo_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function event(string $referencia): JsonResponse
    {
        return response()->json($this->archive->present($this->archive->event($referencia)));
    }

    public function lances(string $referencia): JsonResponse
    {
        $event = $this->archive->event($referencia);

        return response()->json([
            'cobertura' => $event->cobertura_lances,
            'lances' => $this->archive->lances($event->id)->map(fn (object $bid) => [
                'valor' => (float) $bid->valor,
                'visto_antes_em' => EventArchive::date($bid->visto_antes_em),
                'visto_em' => EventArchive::date($bid->visto_em),
                'submetido_em_inferido' => EventArchive::date($bid->submetido_em_inferido),
            ]),
        ]);
    }

    public function versions(string $referencia): JsonResponse
    {
        $event = $this->archive->event($referencia);

        return response()->json($this->archive->versions($event->id)->map(fn (object $version) => [
            'observado_em' => EventArchive::date($version->observado_em),
            'diff' => (object) $version->diff,
        ]));
    }

    public function property(string $id): JsonResponse
    {
        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);
        $property = $this->archive->property($id);

        return response()->json([
            'id' => $id,
            'confianca' => $property->confianca === null ? null : (float) $property->confianca,
            'metodo_ligacao' => $property->metodo_ligacao,
            'eventos' => $this->archive->propertyEvents($id)->map($this->archive->present(...)),
        ]);
    }

    public function statistics(Request $request, Statistics $statistics): JsonResponse
    {
        return response()->json($statistics->calculate($statistics->validate($request->query())));
    }
}
