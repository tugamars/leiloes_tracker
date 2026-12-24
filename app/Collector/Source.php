<?php

namespace App\Collector;

use Composer\CaBundle\CaBundle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;

final class Source
{
    private ?string $caBundle = null;

    public function __construct(
        private readonly Privacy $privacy,
        private readonly Archive $archive,
        private readonly Signals $signals,
    ) {}

    public function __destruct()
    {
        if ($this->caBundle !== null) {
            @unlink($this->caBundle);
        }
    }

    private function tlsVerification(): string|bool
    {
        $url = parse_url(config('collector.base_url'));
        if (($url['scheme'] ?? null) !== 'https' || strtolower($url['host'] ?? '') !== 'www.e-leiloes.pt' ||
            (isset($url['port']) && $url['port'] !== 443)) {
            return true;
        }

        if ($this->caBundle !== null) {
            return $this->caBundle;
        }

        $system = CaBundle::getSystemCaRootBundlePath();
        $roots = file_get_contents(is_file($system) ? $system : CaBundle::getBundledCaBundlePath());
        $intermediate = file_get_contents(resource_path('certificates/sectigo-dv-r36.pem'));
        if ($roots === false || $intermediate === false ||
            openssl_x509_fingerprint($intermediate, 'sha256') !== '8c54c334b66ba4e426772af4a3f9136c19a1aec729fdb28c535c07a5a4ef22e0') {
            throw new RuntimeException('Não foi possível carregar o certificado da fonte.');
        }

        $path = tempnam(sys_get_temp_dir(), 'leiloes-ca-');
        if ($path === false) {
            throw new RuntimeException('Não foi possível criar o conjunto de certificados.');
        }
        $bundle = $roots."\n".$intermediate;
        if (file_put_contents($path, $bundle) !== strlen($bundle)) {
            @unlink($path);
            throw new RuntimeException('Não foi possível guardar o conjunto de certificados.');
        }

        return $this->caBundle = $path;
    }

    public function listing(int $offset): array
    {
        $rows = (int) config('collector.page_size');
        $params = ['first' => $offset, 'rows' => $rows, 'sortField' => 'dataInicio', 'sortOrder' => -1,
            'filters' => ['tipo' => ['value' => 1, 'matchMode' => 'equals']]];

        return $this->json('/Eventos/', ['tableParams' => json_encode($params, JSON_THROW_ON_ERROR)], false, function (array $body) use ($rows, $offset): bool {
            $pagination = $body['pagination'] ?? null;
            $list = $body['list'] ?? null;
            if (! is_array($list) || ! array_is_list($list) || count($list) > $rows ||
                ! is_array($pagination) || ($pagination['first'] ?? null) !== $offset ||
                ($pagination['rows'] ?? null) !== $rows || ! is_int($pagination['total'] ?? null) ||
                $pagination['total'] < 0 || ($list === [] && $offset < $pagination['total'])) {
                return false;
            }

            foreach ($list as $item) {
                if (! $this->validItem($item)) {
                    return false;
                }
            }

            return true;
        });
    }

    public function detail(string $reference, bool $closing): array
    {
        if (! preg_match('/^(LO|NP)[0-9]{1,30}$/D', $reference)) {
            throw new SourceFailure('referencia_invalida');
        }

        return $this->json("/Eventos/$reference/", [], $closing, function (array $body) use ($reference): bool {
            $item = $body['item'] ?? null;
            if (! $this->validItem($item) || $item['referencia'] !== $reference) {
                return false;
            }
            if (($item['informacaoMinima'] ?? false) === true) {
                return true;
            }

            return is_int($item['tipoId'] ?? null) && is_string($item['titulo'] ?? null) && trim($item['titulo']) !== '';
        })['item'];
    }

    public function media(string $path): string
    {
        if (! $this->privacy->path($path)) {
            throw new SourceFailure('media_invalido');
        }

        return $this->request('/'.$path, [], 'media', (int) config('collector.max_media_bytes'), fn (string $body) => $body);
    }

    private function json(string $path, array $query, bool $closing, callable $validate): array
    {
        return $this->request($path, $query, $closing ? 'closing' : 'normal', 2 * 1024 * 1024, function (string $data) use ($validate, $path): array {
            try {
                $body = json_decode($data, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->quarantine($path, []);
                throw new SourceFailure('json_invalido', 200);
            }
            if (! is_array($body) || ! is_bool($body['errors'] ?? null) || ! is_bool($body['exception'] ?? null)) {
                $this->quarantine($path, is_array($body) ? $body : []);
                throw new SourceFailure('esquema_invalido', 200);
            }
            if ($body['errors'] || $body['exception']) {
                throw new SourceFailure('envelope', 200);
            }
            if (! $validate($body)) {
                $this->quarantine($path, $body);
                throw new SourceFailure('esquema_invalido', 200);
            }

            return $body;
        });
    }

    private function quarantine(string $path, array $body): void
    {
        $items = is_array($body['list'] ?? null) ? $body['list'] : [$body['item'] ?? []];
        $filtered = [];
        foreach (array_slice($items, 0, 12) as $item) {
            if (is_array($item)) {
                $filtered[] = $this->privacy->sanitize($item, quarantine: true);
            }
        }
        $uri = $this->archive->write($filtered, 'quarentena');
        $this->signals->raise('esquema', $path, $uri);
    }

    private function validItem(mixed $item): bool
    {
        if (! is_array($item) || ! is_string($item['referencia'] ?? null) ||
            ! preg_match('/^(LO|NP)[0-9]{1,30}$/D', $item['referencia']) ||
            ($item['modalidadeId'] ?? null) !== (str_starts_with($item['referencia'], 'LO') ? 1 : 2)) {
            return false;
        }

        foreach (['valorBase', 'valorMinimo', 'lanceAtual', 'valorAbertura'] as $name) {
            $value = $item[$name] ?? null;
            if ($name === 'valorAbertura' && $value === null) {
                continue;
            }
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) ||
                $value < 0 || $value >= 1e12 || ($value > 0 && $value < 0.01)) {
                return false;
            }
        }
        if (isset($item['lanceAtualId']) && ! is_int($item['lanceAtualId'])) {
            return false;
        }
        foreach (['dataInicio', 'dataFim', 'dataFimInicial', 'dataServidor'] as $name) {
            if (in_array($name, ['dataFimInicial', 'dataServidor'], true) && ! isset($item[$name])) {
                continue;
            }
            if (EventTime::parse($item[$name] ?? null) === null) {
                return false;
            }
        }
        foreach (['cancelado', 'terminado', 'iniciado', 'informacaoMinima'] as $name) {
            if ($name === 'informacaoMinima' && ! array_key_exists($name, $item)) {
                continue;
            }
            if (! is_bool($item[$name] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function request(string $path, array $query, string $rate, int $maxBytes, callable $decode): mixed
    {
        $this->waitForSlot($rate);
        $started = microtime(true);
        $at = now();
        $status = $error = $bytes = null;
        try {
            $response = Http::timeout((int) config('collector.timeout'))
                ->connectTimeout(5)->withoutRedirecting()
                ->withOptions(['stream' => true, 'read_timeout' => (int) config('collector.timeout'), 'verify' => $this->tlsVerification()])
                ->withHeaders(['Accept' => $rate === 'media' ? 'image/*' : 'application/json',
                    'Content-Type' => 'application/json', 'lang' => 'pt',
                    'Referer' => 'https://www.e-leiloes.pt/eventos?tipo=1'])
                ->get(rtrim(config('collector.base_url'), '/').$path, $query);
            $status = $response->status();
            if ($status === 403 || $status === 429) {
                $seconds = $this->retryAfter($response->header('Retry-After'));
                Cache::lock('collector:pause-lock', 10)->block(3, function () use ($seconds): void {
                    $pause = max(time() + $seconds, (int) Cache::get('collector:paused', 0));
                    Cache::put('collector:paused', $pause, now()->addSeconds($pause - time() + 1));
                });
                $this->signals->raise('bloqueio_fonte', (string) $status, "Recolha suspensa durante $seconds segundos.");
                throw new SourceFailure('bloqueio', $status, $seconds);
            }
            if ($status !== 200) {
                throw new SourceFailure('http', $status);
            }
            $body = $this->readBody($response, $maxBytes);
            $bytes = strlen($body);

            return $decode($body);
        } catch (ConnectionException) {
            $error = 'ligacao';
            throw new SourceFailure($error);
        } catch (SourceFailure $failure) {
            $error = $failure->reason;
            throw $failure;
        } finally {
            DB::table('pedido')->insert(['url' => $rate === 'media' ? '/files/' : $path, 'iniciado_em' => $at,
                'duracao_ms' => (int) round((microtime(true) - $started) * 1000), 'http' => $status,
                'erro' => $error, 'bytes' => $bytes]);
        }
    }

    private function waitForSlot(string $rate): void
    {
        $bucket = $rate === 'media' ? 'media' : 'api';
        $interval = 1 / max(0.1, (float) config("collector.{$rate}_rps"));
        do {
            $pause = (int) Cache::get('collector:paused', 0) - time();
            if ($pause > 0) {
                throw new SourceFailure('pausado', retryAfter: $pause);
            }
            $wait = Cache::lock("collector:$bucket:lock", 5)->block(3, function () use ($bucket, $interval): float {
                $current = microtime(true);
                $delay = max(0, (float) Cache::get("collector:$bucket:next", 0) - $current);
                if ($delay === 0.0 || $delay === 0) {
                    Cache::put("collector:$bucket:next", $current + $interval, 30);
                }

                return $delay;
            });
            if ($wait > 0) {
                usleep((int) ceil($wait * 1_000_000));
            }
        } while ($wait > 0);
    }

    private function retryAfter(string $header): int
    {
        if ($header === '') {
            return 900;
        }

        return max(30, ctype_digit($header) ? (int) $header : (strtotime($header) ?: time()) - time());
    }

    private function readBody(Response $response, int $maxBytes): string
    {
        $stream = $response->toPsrResponse()->getBody();
        $body = '';
        $deadline = microtime(true) + (int) config('collector.timeout');
        try {
            while (! $stream->eof()) {
                try {
                    $chunk = $stream->read(65536);
                } catch (\RuntimeException) {
                    throw new SourceFailure('ligacao', 200);
                }
                if (microtime(true) > $deadline) {
                    throw new SourceFailure('ligacao', 200);
                }
                if ($chunk === '' && ! $stream->eof()) {
                    throw new SourceFailure('ligacao', 200);
                }
                $body .= $chunk;
                if (strlen($body) > $maxBytes) {
                    throw new SourceFailure('resposta_demasiado_grande', 200);
                }
            }
        } finally {
            $stream->close();
        }

        return $body;
    }
}
