<?php

namespace Tests\Support;

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

trait RunsConcurrentRequests
{
    /** @var array<int, array{process: Process, input: InputStream}> */
    private array $requests = [];

    private function startRequestProcess(string $script, array $arguments): Process
    {
        $input = new InputStream;
        $process = new Process([PHP_BINARY, '-r', $script, base_path(), ...$arguments]);
        $process->setInput($input);
        $process->setTimeout(20);
        $process->start();
        $this->requests[spl_object_id($process)] = ['process' => $process, 'input' => $input];

        return $process;
    }

    private function stopRequestProcesses(): void
    {
        foreach ($this->requests as $request) {
            if ($request['process']->isRunning()) {
                $request['process']->stop();
            }

            $request['input']->close();
        }
    }

    private function continueRequest(Process $process): void
    {
        $this->requests[spl_object_id($process)]['input']->write("CONTINUE\n");
    }

    private function waitForMarker(Process $process, string $marker): void
    {
        // waitUntil only examines new output and can miss markers already buffered by Process.
        do {
            $process->checkTimeout();
            $running = $process->isRunning();
            $output = $process->getOutput();
            if (str_contains($output, $marker)
                || str_contains($output, 'RESULT:')
                || str_contains($output, 'UNPROTECTED_WRITE')
                || $process->getErrorOutput() !== ''
                || ! $running) {
                break;
            }

            usleep(1000);
        } while (true);

        $this->assertStringContainsString($marker, $process->getOutput(), "Request did not reach {$marker}. Output: ".$process->getOutput().$process->getErrorOutput());
        $this->assertTrue($process->isRunning(), 'The HTTP request must still be running at the synchronization point.');
    }

    private function response(Process $process): array
    {
        $this->requests[spl_object_id($process)]['input']->close();
        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame(1, preg_match('/^RESULT:(.+)$/m', $process->getOutput(), $matches), $process->getOutput());

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private static function requestGateScript(): string
    {
        return <<<'PHP'
$gate = static function (): void {
    $read = [STDIN];
    $write = $except = [];
    if (stream_select($read, $write, $except, 10) !== 1 || trim((string) fgets(STDIN)) !== 'CONTINUE') {
        throw new \RuntimeException('Test synchronization gate was not released.');
    }
};

PHP;
    }
}
