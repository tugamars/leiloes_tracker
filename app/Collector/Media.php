<?php

namespace App\Collector;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class Media
{
    public function __construct(
        private readonly Source $source,
        private readonly Archive $archive,
    ) {}

    public function collect(int $id): void
    {
        $media = DB::table('media')->where('id', $id)->whereNull('removido_em')->whereNull('ficheiro_uri')->first();
        if ($media === null) {
            return;
        }
        $data = $this->source->media($media->caminho);
        $image = @getimagesizefromstring($data);
        if (! $image || $image[0] * $image[1] > 20_000_000 ||
            ! in_array($image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) ||
            ($pixels = @imagecreatefromstring($data)) === false) {
            throw new SourceFailure('media_invalido', 200);
        }
        unset($data);
        ob_start();
        try {
            if (! imagewebp($pixels, null, 90)) {
                throw new SourceFailure('media_invalido', 200);
            }
            unset($pixels);
            $data = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! is_string($data) || ! str_starts_with($data, 'RIFF') || substr($data, 8, 4) !== 'WEBP') {
            throw new SourceFailure('media_invalido', 200);
        }
        $hash = hash('sha256', $data);
        $uri = 'media/'.substr($hash, 0, 2)."/$hash.webp";

        DB::transaction(function () use ($id, $data, $hash, $uri): void {
            $current = DB::table('media')->where('id', $id)->lockForUpdate()->first();
            if ($current === null || $current->removido_em !== null || $current->ficheiro_uri !== null) {
                return;
            }
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["media:$hash"]);
            $this->archive->store($uri, $data);
            DB::table('media')->where('id', $id)->update([
                'sha256' => DB::raw("decode('$hash','hex')"), 'ficheiro_uri' => $uri, 'descarregado_em' => now(),
            ]);
            $this->archiveState($current, 'media', ['sha256' => $hash, 'ficheiro_uri' => $uri]);
        });
    }

    public function remove(int $id): void
    {
        $removed = DB::transaction(function () use ($id): ?object {
            $media = DB::table('media')->select('*')->selectRaw("encode(sha256, 'hex') AS content_hash")
                ->where('id', $id)->lockForUpdate()->first();
            if ($media === null || ($media->removido_em !== null && $media->ficheiro_uri === null)) {
                return null;
            }
            DB::table('media')->where('id', $id)->update(['removido_em' => now(), 'ficheiro_uri' => null]);
            $this->archiveState($media, 'media_removida');

            return $media;
        });
        if ($removed?->ficheiro_uri === null) {
            return;
        }
        DB::transaction(function () use ($removed): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["media:{$removed->content_hash}"]);
            if (! DB::table('media')->where('ficheiro_uri', $removed->ficheiro_uri)->exists()) {
                Storage::disk(config('leiloes.storage_disk', 'local'))->delete($removed->ficheiro_uri);
            }
        });
    }

    public function restore(string $origin, string $ref, string $at, string $archiveUri, array $data): void
    {
        DB::transaction(function () use ($origin, $ref, $at, $archiveUri, $data): void {
            $query = DB::table('media')->where('evento_id', DB::table('evento')->select('id')->where('referencia', $ref))
                ->where('caminho', $data['caminho']);
            if ($origin === 'media_removida') {
                $query->update(['removido_em' => $at, 'ficheiro_uri' => null]);
            } elseif ($origin === 'media_ocultada') {
                $query->update(['removido_em' => $at]);
            } elseif ($origin === 'media_reposta') {
                $query->whereNotNull('ficheiro_uri')->update(['removido_em' => null]);
            } elseif (preg_match('/^[a-f0-9]{64}$/D', $data['sha256'])) {
                $hash = $data['sha256'];
                $query->whereNull('removido_em')->update([
                    'sha256' => DB::raw("decode('$hash','hex')"), 'ficheiro_uri' => $data['ficheiro_uri'], 'descarregado_em' => $at,
                ]);
            }
            DB::table('arquivo')->insert(['origem' => $origin, 'referencia' => $ref, 'observado_em' => $at, 'uri' => $archiveUri]);
        });
    }

    public function setHidden(int $id, bool $hidden): bool
    {
        return DB::transaction(function () use ($id, $hidden): bool {
            $query = DB::table('media')->where('id', $id);
            $media = $query->lockForUpdate()->first();
            if ($media === null || (! $hidden && $media->ficheiro_uri === null)) {
                return false;
            }
            if ($hidden === ($media->removido_em !== null)) {
                return true;
            }
            $query->update(['removido_em' => $hidden ? now() : null]);
            $this->archiveState($media, $hidden ? 'media_ocultada' : 'media_reposta');

            return true;
        });
    }

    private function archiveState(object $media, string $origin, array $extra = []): void
    {
        $ref = DB::table('evento')->where('id', $media->evento_id)->value('referencia');
        DB::table('arquivo')->insert(['origem' => $origin, 'referencia' => $ref, 'observado_em' => now(),
            'uri' => $this->archive->write(['caminho' => $media->caminho, ...$extra])]);
    }
}
