<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use Symfony\Component\Process\Process;

/** RoadRunner with the configuration of the service, on a port of its own. */
final readonly class RunningServer
{
    private const int PORT = 8099;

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

    /** @return array{int, string} the status and the body */
    public function answer(string $method, string $uri, ?string $body = null, string $caller = 'somebody'): array
    {
        $answer = file_get_contents(\sprintf('http://127.0.0.1:%d%s', self::PORT, $uri), context: stream_context_create(['http' => [
            'method' => $method,
            'header' => ['Content-Type: application/json', 'Caller-Identity: ' . $caller],
            'content' => $body ?? '',
            'ignore_errors' => true,
        ]]));
        $status = http_get_last_response_headers()[0] ?? '';

        if ($answer === false || preg_match('~^HTTP/\S+ (\d{3})~', $status, $matches) !== 1) {
            throw new \LogicException(\sprintf('No answer to %s %s.', $method, $uri));
        }

        return [(int) $matches[1], $answer];
    }

    /** @return list<int> the process ids */
    public function workers(): array
    {
        $workers = [];

        // A child is listed under the thread that started it.
        foreach (new \GlobIterator(\sprintf('/proc/%d/task/*/children', $this->process->getPid() ?? 0), \FilesystemIterator::CURRENT_AS_PATHNAME) as $children) {
            preg_match_all('/\d+/', (string) file_get_contents((string) $children), $ids);
            array_push($workers, ...array_map(intval(...), $ids[0]));
        }

        sort($workers);

        return $workers;
    }
}
