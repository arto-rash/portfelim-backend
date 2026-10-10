<?php

namespace App\Services;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs a short Python snippet from an exam question and says what it printed.
 *
 * The snippet is untrusted, so it never runs here: resources/python/run_snippet.py
 * does, in its own `python3 -I -S` process (no site, no user paths, no
 * PYTHON* variables), after an AST check that refuses imports, files, eval
 * and the dunder/frame attributes a restricted exec is escaped through, under
 * CPU, memory, file-size and open-file limits, with a whitelist of builtins.
 * This side adds the wall clock: two seconds, then the process is killed.
 */
class PythonRunner
{
    public const TIMEOUT = 2.0;

    /**
     * What the snippet did: status "ok" with stdout, error (the exception's
     * class name) and value (the named variable's repr), or "rejected",
     * "unsupported", "limit" or "timeout". Null when Python cannot be started.
     *
     * @return array<string, mixed>|null
     */
    public function run(string $code, ?string $var = null): ?array
    {
        $process = new Process(
            [(string) config('services.answer_check.python', 'python3'), '-I', '-S', resource_path('python/run_snippet.py')],
            sys_get_temp_dir(),
            null,
            json_encode(['code' => $code, 'var' => $var], JSON_UNESCAPED_UNICODE),
            self::TIMEOUT,
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['status' => 'timeout'];
        } catch (Throwable) {
            return null;
        }

        $result = json_decode($process->getOutput(), true);
        if (! is_array($result) || ! is_string($result['status'] ?? null)) {
            // Killed by its own CPU limit, or no python3 here.
            return $process->getExitCode() === 127 ? null : ['status' => 'limit'];
        }

        return $result;
    }
}
