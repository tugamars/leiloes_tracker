<?php

namespace App\Http\Controllers;

use App\Exports\ExportFormat;
use App\Exports\ExportRequest;
use App\Exports\GenerateExport;
use App\Read\EventSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ExportController
{
    public function __construct(private readonly EventSearch $search) {}

    public function index(Request $request): View
    {
        return view('exports.index', [
            'exports' => ExportRequest::where('owner', ExportRequest::owner($request))
                ->latest()->orderByDesc('id')->simplePaginate(15)->withQueryString(),
            'formats' => ExportFormat::cases(),
            'filters' => $this->filters($request->query()),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $input = $request->validate([
            'formato' => ['required', Rule::enum(ExportFormat::class)],
            'filtros' => ['sometimes', 'array'],
        ]);

        $export = ExportRequest::create([
            'owner' => ExportRequest::owner($request),
            'formato' => ExportFormat::from($input['formato']),
            'filtros' => $this->filters($input['filtros'] ?? []),
        ]);

        try {
            Bus::dispatch(new GenerateExport($export->id));
        } catch (Throwable $exception) {
            ExportRequest::whereKey($export->id)->where('estado', 'pendente')->update(['estado' => 'falhou']);
            throw $exception;
        }

        if ($request->routeIs('api.exports.*')) {
            return response()->json(['id' => $export->id], 202)
                ->header('Location', route('api.exports.show', $export->id));
        }

        return redirect()->route('exports.index')->with('status', 'A exportação entrou na fila.');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $export = $this->owned($request, $id);
        $ready = $export->estado === 'pronta';

        return response()->json([
            'estado' => $export->estado,
            'url' => $ready ? route('api.exports.download', $export->id) : null,
            'url_dicionario' => $ready ? route('api.exports.manifest', $export->id) : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $id): StreamedResponse
    {
        $export = $this->owned($request, $id);
        abort_unless($export->estado === 'pronta', 404);
        $disk = Storage::disk(config('leiloes.storage_disk', 'local'));
        abort_unless($disk->exists($export->ficheiro), 404);

        return $disk->download($export->ficheiro, "leiloes-{$export->id}.{$export->formato->value}", [
            'Content-Type' => $export->formato->contentType(),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function manifest(Request $request, string $id): JsonResponse
    {
        $export = $this->owned($request, $id);
        abort_unless($export->estado === 'pronta', 404);

        return response()->json($export->manifesto, headers: [
            'Content-Disposition' => "attachment; filename=leiloes-{$export->id}-dicionario.json",
            'Cache-Control' => 'private, no-store',
        ], options: JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    private function owned(Request $request, string $id): ExportRequest
    {
        return ExportRequest::where('owner', ExportRequest::owner($request))->findOrFail($id);
    }

    private function filters(array $input): array
    {
        return $this->search->validate(array_diff_key($input, array_flip(['cursor', 'limite', 'ordem'])));
    }
}
