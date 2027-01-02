<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use Symfony\Component\Process\Process;

/** RoadRunner with the configuration of the service, on a port of its own. */
final readonly class RunningServer
{
    private const int PORT = 8099;

    private const int METRICS = 9180;

    private const int HEALTH = 2114;

    private Process $process;

    public function __construct(string ...$settings)
    {
        $options = [];

        foreach (['http.address=127.0.0.1:' . self::PORT, ...$settings] as $setting) {
            array_push($options, '-o', $setting);
        }

        $this->process = new Process(['rr', 'serve', ...$options], \dirname(__DIR__, 2), timeout: null);
        $this->process->start();
        $deadline = microtime(true) + 30;

        // It says that it has started before it listens.
        while (@fsockopen('127.0.0.1', self::PORT) === false) {
            if (!$this->process->isRunning() || microtime(true) > $deadline) {
                throw new \LogicException('RoadRunner did not start: ' . $this->process->getOutput() . $this->process->getErrorOutput());
            }

            usleep(20_000);
        }
    }

    public function stop(): void
    {
        $this->process->stop();
    }

    /** Answers what it has, and takes nothing new. */
    public function beginToStop(): void
    {
        $this->process->signal(\SIGTERM);
    }

    /** Everything it and its workers wrote until now. */
    public function log(): string
    {
        return $this->process->getOutput() . $this->process->getErrorOutput();
    }

    /**
     * @param non-empty-string $method
     *
     * @return array{int, string} the status and the body
     */
    public function answer(string $method, string $uri, ?string $body = null, string $caller = 'somebody', ?string $token = null): array
    {
        // Unlike a stream, it does not copy a large body.
        $request = curl_init(\sprintf('http://127.0.0.1:%d%s', self::PORT, $uri));
        curl_setopt_array($request, [
            \CURLOPT_CUSTOMREQUEST => $method,
            \CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Caller-Identity: ' . $caller, ...($token === null ? [] : ['Authorization: Bearer ' . $token])],
            \CURLOPT_RETURNTRANSFER => true,
        ] + ($body === null ? [] : [\CURLOPT_POSTFIELDS => $body]));
        $answer = curl_exec($request);

        return \is_string($answer)
            ? [curl_getinfo($request, \CURLINFO_RESPONSE_CODE), $answer]
            : throw new \LogicException(\sprintf('No answer to %s %s.', $method, $uri));
    }

    /**
     * Reads at the same time.
     *
     * @param list<array{string, string}> $asked an address and a token
     *
     * @return list<array{int, string}> the status and the body
     */
    public function readAtOnce(array $asked): array
    {
        $all = curl_multi_init();
        $requests = [];

        foreach ($asked as [$uri, $token]) {
            $request = curl_init(\sprintf('http://127.0.0.1:%d%s', self::PORT, $uri));
            curl_setopt_array($request, [\CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token], \CURLOPT_RETURNTRANSFER => true]);
            curl_multi_add_handle($all, $request);
            $requests[] = $request;
        }

        do {
            curl_multi_exec($all, $running);
            curl_multi_select($all, 0.005);
        } while ($running > 0);

        return array_map(static fn(\CurlHandle $request): array => [curl_getinfo($request, \CURLINFO_RESPONSE_CODE), (string) curl_multi_getcontent($request)], $requests);
    }

    /** @return int the status */
    public function upload(string $uri, string $path, string $name, string $mediaType): int
    {
        $request = curl_init(\sprintf('http://127.0.0.1:%d%s', self::PORT, $uri));
        curl_setopt_array($request, [
            \CURLOPT_CUSTOMREQUEST => 'PUT',
            \CURLOPT_HTTPHEADER => ['Caller-Identity: somebody'],
            \CURLOPT_POSTFIELDS => ['file' => new \CURLFile($path, $mediaType, $name)],
            \CURLOPT_RETURNTRANSFER => true,
        ]);
        curl_exec($request);

        return curl_getinfo($request, \CURLINFO_RESPONSE_CODE);
    }

    /** @return array{int, int, string} the status, the length the server announced, and the SHA-256 of the bytes */
    public function download(string $uri, string $token): array
    {
        $request = curl_init(\sprintf('http://127.0.0.1:%d%s', self::PORT, $uri));
        $hash = hash_init('sha256');
        curl_setopt($request, \CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $token]);
        curl_setopt($request, \CURLOPT_WRITEFUNCTION, static function (\CurlHandle $request, string $bytes) use ($hash): int {
            hash_update($hash, $bytes);

            return \strlen($bytes);
        });
        curl_exec($request);

        return [curl_getinfo($request, \CURLINFO_RESPONSE_CODE), curl_getinfo($request, \CURLINFO_CONTENT_LENGTH_DOWNLOAD_T), hash_final($hash)];
    }

    /**
     * Sends all of them at the same time.
     *
     * @param list<array{0: string, 1: string, 2?: non-empty-string, 3?: string}> $writes an address, a body, a method, PUT without one, and a header
     * @param callable(): void $meanwhile called again and again until all are answered
     *
     * @return list<int> the statuses
     */
    public function writeAtOnce(array $writes, callable $meanwhile): array
    {
        $all = curl_multi_init();
        $requests = [];

        foreach ($writes as $write) {
            [$uri, $body] = $write;
            $request = curl_init(\sprintf('http://127.0.0.1:%d%s', self::PORT, $uri));
            curl_setopt_array($request, [
                \CURLOPT_CUSTOMREQUEST => $write[2] ?? 'PUT',
                \CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Caller-Identity: somebody', ...\array_slice($write, 3)],
                \CURLOPT_POSTFIELDS => $body,
                \CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_multi_add_handle($all, $request);
            $requests[] = $request;
        }

        do {
            curl_multi_exec($all, $running);
            $meanwhile();
            curl_multi_select($all, 0.005);
        } while ($running > 0);

        return array_map(static fn(\CurlHandle $request): int => curl_getinfo($request, \CURLINFO_RESPONSE_CODE), $requests);
    }

    /**
     * What RoadRunner says itself, without a worker.
     *
     * @param 'health'|'ready' $of
     */
    public function status(string $of): int
    {
        $request = curl_init(\sprintf('http://127.0.0.1:%d/%s?plugin=http', self::HEALTH, $of));
        curl_setopt_array($request, [\CURLOPT_RETURNTRANSFER => true, \CURLOPT_TIMEOUT => 2]);
        curl_exec($request);

        return curl_getinfo($request, \CURLINFO_RESPONSE_CODE);
    }

    /** What the port for metrics shows, without the explanations. */
    public function metrics(): string
    {
        $text = file_get_contents(\sprintf('http://127.0.0.1:%d/metrics', self::METRICS));

        return \is_string($text) ? (string) preg_replace('/^#.*\n/m', '', $text) : throw new \LogicException('There are no metrics.');
    }

    /** @return list<int> the process ids of those that answer requests */
    public function workers(): array
    {
        return $this->processes('public/index.php');
    }

    /** @return list<int> the process ids of those it started whose command has this text in it */
    public function processes(string $command): array
    {
        $processes = [];

        // A child is listed under the thread that started it.
        foreach (new \GlobIterator(\sprintf('/proc/%d/task/*/children', $this->process->getPid() ?? 0), \FilesystemIterator::CURRENT_AS_PATHNAME) as $children) {
            preg_match_all('/\d+/', self::ofProcess((string) $children), $ids);
            array_push($processes, ...array_map(intval(...), $ids[0]));
        }

        $processes = array_values(array_filter($processes, static fn(int $id): bool => str_contains(self::ofProcess(\sprintf('/proc/%d/cmdline', $id)), $command)));
        sort($processes);

        return $processes;
    }

    /** @return string nothing for a process or a thread that is gone since it was listed */
    private static function ofProcess(string $path): string
    {
        $text = @file_get_contents($path);

        return match (true) {
            \is_string($text) => $text,
            file_exists($path) => throw new \LogicException(\sprintf('%s cannot be read.', $path)),
            default => '',
        };
    }
}
