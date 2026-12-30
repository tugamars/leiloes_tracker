<?php

namespace App\Http\Controllers;

use App\Read\EventArchive;
use App\Read\EventSearch;
use App\Read\Market;
use App\Read\Statistics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ArchiveController extends Controller
{
    public function dashboard(Request $request, EventSearch $search): View
    {
        $filters = $request->validate($search->facetRules());
        $facets = $search->facetOptions();
        $now = now()->toImmutable();
        $active = $search->query($filters)->select('evento.*')->whereIn('estado', Market::ACTIVE)
            ->where(fn ($q) => $q->whereNull('data_fim')->orWhere('data_fim', '>', $now));
        $recent = fn ($q) => $q->whereBetween(DB::raw('coalesce(data_publicacao, primeira_observacao)'), [$now->subDays(7), $now]);
        $ending = fn ($q) => $q->where('data_fim', '<=', $now->addHours(48));

        $missing = (clone $active)->whereRaw(EventSearch::area().' is null')
            ->where(fn ($q) => $q->where($recent)->orWhere($ending));
        Market::urban($missing);
        Market::join($active);
        Market::comparable($active);
        $ranked = $active->selectRaw('mercado.zona, mercado.classe, '.Market::estimate().' as estimativa, '.Market::discount().' as desconto')
            ->whereRaw(Market::PRICE.' > 0 and '.Market::PRICE.' < '.Market::estimate())
            ->orderByDesc('desconto')->orderBy('data_fim')->orderBy('evento.id');

        return view('archive.dashboard', [
            'filters' => $filters,
            'facets' => $facets,
            'weekly' => (clone $ranked)->where($recent)->simplePaginate(10, ['*'], 'semana')->withQueryString(),
            'closing' => $ranked->where($ending)->where('lance_atual', '>', 0)->simplePaginate(10, ['*'], 'fim')->withQueryString(),
            'missing' => $missing->orderBy('data_fim')->orderBy('id')->simplePaginate(10, ['*'], 'area')->withQueryString(),
        ]);
    }

    public function index(Request $request, EventSearch $search): View
    {
        $filters = $search->validate($request->query());
        $events = $search->page($filters)->appends($filters);
        $points = $events->getCollection()
            ->filter(fn ($event) => $event->latitude !== null && $event->longitude !== null)
            ->map(fn ($event) => [
                'ref' => $event->referencia,
                'title' => $event->titulo ?? $event->referencia,
                'lat' => (float) $event->latitude,
                'lon' => (float) $event->longitude,
                'url' => route('events.show', $event->referencia),
            ])->values();

        $codes = DB::table('codigo')->whereNotNull('texto')->orderBy('texto')->get()->groupBy('dominio');
        $facets = $search->facetOptions();
        $courts = DB::table('tribunal')->orderBy('nome')->get(['id', 'nome']);

        $zones = DB::table('zona_pesquisa')->where('user_id', $request->user()->id)
            ->selectRaw('id, nome, ST_AsGeoJSON(geom, 15) as shape')->orderBy('nome')->get();

        return view('archive.index', compact('events', 'filters', 'points', 'codes', 'courts', 'zones', 'facets'));
    }

    public function event(string $referencia, EventArchive $archive, Statistics $statistics): View
    {
        $event = $archive->event($referencia);
        $lances = $archive->lances($event->id);
        $versions = $archive->versions($event->id);
        $media = DB::table('media')->where('evento_id', $event->id)->orderBy('ordem')->get();
        $photos = $media->whereNull('removido_em')->whereNotNull('ficheiro_uri');
        $registry = DB::table('registo_predial')->where('evento_id', $event->id)->orderBy('id')->get();
        $articles = DB::table('artigo_matricial')->whereIn('registo_predial_id', $registry->pluck('id'))->orderBy('id')->get()->groupBy('registo_predial_id');
        $attributes = DB::table('atributo')->where('evento_id', $event->id)->orderBy('chave')->get();
        $source = EventArchive::sourceUrl($event->referencia);
        $benchmark = $statistics->eventBenchmark($event);
        $area = $event->area_privativa > 0 ? $event->area_privativa : $event->area_total;
        $estimate = $benchmark && $area > 0 && $attributes->pluck('chave')->intersect(['quota_parte', 'lote'])->isEmpty()
            ? round($area * $benchmark->valor_m2, 2) : null;

        return view('archive.event', compact('event', 'lances', 'versions', 'media', 'photos', 'registry', 'articles', 'attributes', 'source', 'benchmark', 'area', 'estimate'));
    }

    public function property(int $id, EventArchive $archive): View
    {
        $property = $archive->property($id);
        $events = $archive->propertyEvents($id);
        $attributes = DB::table('atributo')->whereIn('evento_id', $events->pluck('id'))
            ->whereIn('chave', ['quota_parte', 'lote'])->orderBy('extrator_versao')->get()->groupBy('evento_id')
            ->map(fn ($attributes) => $attributes->pluck('valor', 'chave'));
        $previous = null;
        foreach ($events as $event) {
            $event->quota = $attributes->get($event->id)?->get('quota_parte');
            $event->lote = $attributes->get($event->id)?->has('lote') ?? false;
            $event->variacao_base = $previous && $previous->valor_base > 0 && $event->valor_base !== null
                && ! $previous->lote && ! $event->lote && $previous->quota === $event->quota
                ? 100 * ($event->valor_base / $previous->valor_base - 1)
                : null;
            $previous = $event;
        }

        return view('archive.property', compact('property', 'events'));
    }

    public function analytics(Request $request, Statistics $statistics): View
    {
        $filters = $statistics->validate($request->query() + [
            'metrica' => 'racio_base', 'agrupar' => 'distrito', 'modalidade' => 'LO',
        ]);
        $results = $statistics->calculate($filters);
        $period = $statistics->period();

        return view('archive.analytics', compact('filters', 'results', 'period'));
    }

    public function photo(int $id): StreamedResponse
    {
        $photo = DB::table('media')->join('evento', 'evento.id', '=', 'media.evento_id')
            ->where('evento.tipo_id', 1)->where('media.id', $id)->whereNull('removido_em')
            ->first(['ficheiro_uri']);
        abort_unless($photo?->ficheiro_uri, 404);

        $disk = Storage::disk(config('leiloes.storage_disk'));
        abort_unless($disk->exists($photo->ficheiro_uri), 404);

        return $disk->response($photo->ficheiro_uri, null, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
