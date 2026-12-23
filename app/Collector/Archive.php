<?php

namespace App\Collector;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class Archive
{
    public function write(array $data, string $prefix = 'arquivo'): string
    {
        $json = json_encode($this->canonical($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = hash('sha256', $json);
        $path = "$prefix/".substr($hash, 0, 2)."/$hash.json.gz";
        $this->store($path, gzencode($json, 6));

        return $path;
    }

    public function read(string $path): array
    {
        $compressed = Storage::disk(config('leiloes.storage_disk', 'local'))->get($path);
        if ($compressed === null || ($json = gzdecode($compressed)) === false) {
            throw new RuntimeException('Objeto de arquivo indisponível.');
        }

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    public function store(string $path, string $data): void
    {
        $disk = Storage::disk(config('leiloes.storage_disk', 'local'));
        if (! $disk->exists($path) && ! $disk->put($path, $data)) {
            throw new RuntimeException('Não foi possível escrever no arquivo.');
        }
    }

    public function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        return array_map(fn ($value) => is_array($value) ? $this->canonical($value) : $value, $data);
    }
}
