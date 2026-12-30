<?php

/**
 * This file is part of Razy.
 *
 * Thread pool manager for async task execution. Supports inline (synchronous
 * callable) and process (asynchronous shell command via proc_open) modes
 * with configurable concurrency limits.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 *
 * @license MIT
 */

namespace Razy;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * ThreadManager - Manages thread pool for async task execution.
 *
 * Supports two execution modes:
 * - **Inline Mode**: PHP callable executed synchronously (blocking)
 * - **Process Mode**: Shell command executed asynchronously (non-blocking)
 *
 * @note **Windows Shell Escaping Limitation**: When using process mode with PHP `-r`
 *       arguments containing nested quotes, Windows cmd.exe may strip or mangle quotes.
 *       Use `spawnPHPFile()` for complex PHP scripts (0600 temp file, no eval) —
 *       NOT the deprecated `spawnPHPCode()` (eval sink, RZ-011). For repeated or
 *       boot-heavy work, prefer {@see WorkerPool} (persistent workers).
 *
 * @example Inline mode (synchronous)
 * ```php
 * $tm = new ThreadManager();
 * $thread = $tm->spawn(function() { return 42; });
 * $result = $thread->getResult(); // 42
 * ```
 * @example Process mode - simple command (works on all platforms)
 * ```php
 * $thread = $tm->spawn(fn() => null, [
 *     'command' => 'php',
 *     'args' => ['-r', 'echo getmypid();']  // Simple, no nested quotes
 * ]);
 * ```
 * @example Process mode - complex PHP code (safe path: temp file, not eval)
 * ```php
 * $thread = $tm->spawnPHPFile('echo json_encode(["key" => "value"]);');
 * $result = $tm->await($thread->getId());
 * ```
 */
class ThreadManager
{
    /**
     * Environment variable names that must not be overridden via $options['env'].
     * These can alter process/runtime behavior in security-sensitive ways.
     */
    private const BLOCKED_ENV_VARS = [
        'LD_PRELOAD',
        'LD_LIBRARY_PATH',
        'DYLD_INSERT_LIBRARIES',
        'DYLD_LIBRARY_PATH',
        'PHPRC',
        'PHP_INI_SCAN_DIR',
        'PHP_INI_DIR',
    ];

    /**
     * One program: its name or path, which may be quoted, then arguments and redirections such as "2>&1".
     * What separates commands (; & | parentheses, a line break) may only stand in quotes. A line with a comment, or with
     * another expansion than $NAME and ${NAME}, is left to the shell, because a quote may have no meaning in there.
     */
    private const ONE_PROGRAM = <<<'REGEX'
        %^[ \t]*(?|((?:~[\w.-]*/)?[\w./][\w./+~@:,-]*)|'([\w./+~][^']*)'|"([\w./+~][^"$`\\]*)")(?!\S)
        (?:[<>]&|[^;&|()\n'"\\`$#]|(?<![\s<>&])\#|(?<name>\$(?:\w|\{\w+}))|'[^']*'|"(?:[^"\\`$]|(?&name)|\\.)*+"|\\.)*+$%Dsx
        REGEX;

    /** What a shell does itself. Some of these exist as programs too, but behave differently there */
    private const SHELL_WORDS = '. alias bg bind break builtin caller case cd chdir command compgen complete compopt continue coproc declare dirs disown do done echo '
        . 'elif else enable esac eval exec exit export false fc fg fi for function getopts hash help history if in jobs kill let local logout mapfile popd print printf '
        . 'pushd pwd read readarray readonly return select set shift shopt source suspend test then time times trap true type typeset ulimit umask unalias unset until '
        . 'wait whence while';

    /** @var array<string, Thread> All threads by ID whose result nobody has fetched yet */
    private array $threads = [];

    /** @var array<string, Thread> Those of them whose process has not ended yet, as far as somebody has looked */
    private array $running = [];

    /** @var array<string, array{command: string, program: bool, cwd: ?string, env: ?array}> Processes by thread ID that wait for a place, the oldest first */
    private array $queue = [];

    /** @var int Maximum number of concurrent process-mode threads */
    private int $maxConcurrency = 4;

    /**
     * Spawn a new thread to execute a task.
     *
     * If options contain a 'command' key, spawns in process mode;
     * otherwise executes the callable inline (synchronously).
     *
     * @param callable $task The callable to execute (inline mode)
     * @param array $options Options: 'command' (string), 'args' (array), 'cwd', 'env'
     *
     * @return Thread The spawned thread
     *
     * @throws InvalidArgumentException If 'command' option is provided but invalid
     */
    public function spawn(callable $task, array $options = []): Thread
    {
        // If a command is specified, delegate to process mode
        if (isset($options['command'])) {
            $command = $options['command'];
            if (!\is_string($command) || $command === '') {
                throw new InvalidArgumentException('Invalid thread command.');
            }

            return $this->spawnProcessCommand($command, $options['args'] ?? [], $options);
        }

        // Inline mode: generate unique ID and execute callable synchronously
        $id = \bin2hex(\random_bytes(8));
        $thread = new Thread($id);
        $this->threads[$id] = $thread;

        $thread->markRunning();
        try {
            $result = $task();
            $thread->resolve($result);
        } catch (Throwable $error) {
            $thread->fail($error);
        }

        return $thread;
    }

    /**
     * Spawn a PHP code execution thread using base64 encoding.
     *
     * This method avoids Windows shell escaping issues by encoding the PHP code
     * as base64, which eliminates problems with nested quotes and special characters.
     *
     * @deprecated since v1.0.3-beta. The child runs `eval(base64_decode(...))` —
     *             a standing eval sink (RZ-011) whose only edge over the safe
     *             alternatives is fewer shell-escaping headaches. Migrate to:
     *             one-shot tasks → {@see self::spawnPHPFile()} (0600 temp file,
     *             atomic, no eval); repeated/boot-heavy tasks →
     *             {@see WorkerPool::submitCode()} (file-based jobs, same
     *             string ergonomics, persistent workers). This method stays
     *             functional during the deprecation window; never feed it
     *             input-derived code.
     *
     * @param string $phpCode The PHP code to execute (without <?php tag)
     * @param string|null $phpPath Path to PHP executable (auto-detected if null)
     * @param array $options Additional options: cwd, env
     *
     * @return Thread The spawned thread
     *
     * @example
     * ```php
     * // DEPRECATED path — prefer spawnPHPFile / WorkerPool::submitCode:
     * $thread = $tm->spawnPHPFile('echo json_encode(["key" => "value"]);');
     * $result = $tm->await($thread->getId());
     * echo $result['stdout']; // {"key":"value"}
     * ```
     */
    public function spawnPHPCode(string $phpCode, ?string $phpPath = null, array $options = []): Thread
    {
        // Auto-detect PHP path
        if ($phpPath === null) {
            $phpPath = $this->findPHPExecutable();
        }

        // Encode PHP code as base64 to avoid shell escaping issues
        $encoded = \base64_encode($phpCode);

        // Build command that decodes and evaluates the code
        // Using eval(base64_decode('...')) avoids all quoting issues
        $evalCode = 'eval(base64_decode(\'' . $encoded . '\'));';

        return $this->spawnProcessCommand($phpPath, ['-r', $evalCode], $options);
    }

    /**
     * Spawn PHP code from a temporary file.
     *
     * Alternative to spawnPHPCode() that writes code to a temp file and executes it.
     * Useful for very long scripts or when base64 overhead is a concern.
     *
     * Security: The temp file is created in a private directory with restrictive
     * permissions (0600) and cleaned up deterministically when the thread finishes.
     * A shutdown-function fallback ensures cleanup even on unexpected termination.
     *
     * @param string $phpCode The PHP code to execute (without <?php tag)
     * @param string|null $phpPath Path to PHP executable (auto-detected if null)
     * @param array $options Additional options: cwd, env
     *
     * @return Thread The spawned thread
     */
    public function spawnPHPFile(string $phpCode, ?string $phpPath = null, array $options = []): Thread
    {
        // Use the provided PHP path or fall back to current binary
        if ($phpPath === null) {
            $phpPath = $this->findPHPExecutable();
        }

        // Create a private temp directory to isolate temp files from other users
        $privateTmpDir = $this->getPrivateTempDir();

        // Generate a cryptographically random filename to prevent prediction
        $phpFile = $privateTmpDir . DIRECTORY_SEPARATOR . 'razy_' . \bin2hex(\random_bytes(12)) . '.php';

        // Write to a staging file first, set permissions, then rename atomically
        $stagingFile = $phpFile . '.staging';
        if (@\file_put_contents($stagingFile, '<?php ' . $phpCode, LOCK_EX) === false) {
            @\unlink($stagingFile);
            throw new RuntimeException('Failed to write temporary PHP file for thread execution.');
        }
        \chmod($stagingFile, 0o600);

        // Atomic move to final path — prevents TOCTOU between write and execution
        if (!@\rename($stagingFile, $phpFile)) {
            @\unlink($stagingFile);
            throw new RuntimeException('Failed to finalize temporary PHP file for thread execution.');
        }

        $thread = $this->spawnProcessCommand($phpPath, [$phpFile], $options);

        // Register temp file on the Thread for deterministic cleanup on finish
        $thread->setTempFile($phpFile);

        // Fallback: shutdown function cleans up if process is killed unexpectedly
        \register_shutdown_function(static function () use ($phpFile) {
            if (\is_file($phpFile)) {
                @\unlink($phpFile);
            }
        });

        return $thread;
    }

    /**
     * Spawn a process-mode thread with a shell command and arguments.
     *
     * If the concurrency limit is reached, the thread is queued. It starts when this manager is called again after
     * a running process has ended: with a new thread, or with status(), await(), joinAll() or setMaxConcurrency().
     *
     * @param string $command The shell command to execute
     * @param array $args Command-line arguments
     * @param array $options Additional options: 'cwd', 'env'
     *
     * @return Thread The spawned (or queued) thread
     */
    public function spawnProcessCommand(string $command, array $args = [], array $options = []): Thread
    {
        $id = \bin2hex(\random_bytes(8));
        $this->queue[$id] = [
            'command' => $this->buildCommand($command, $args),
            'program' => $this->isProgram($command),
            'cwd' => $options['cwd'] ?? null,
            'env' => $this->filterEnv($options['env'] ?? null),
        ];
        $this->threads[$id] = $thread = new Thread($id);
        $this->advance();

        return $thread;
    }

    /**
     * Wait for a thread to complete and return its result.
     *
     * Polls the process (if process mode) until it finishes. When the timeout expires, it stops the process. The time in
     * the queue counts, and a thread that still waits there when the timeout expires never starts.
     *
     * The result can be fetched once, then the manager forgets the thread. It keeps the others until theirs are fetched.
     *
     * @param string $id Thread identifier
     * @param int|null $timeoutMs Timeout in milliseconds, or null for no timeout
     *
     * @return mixed The thread result, or null if the thread failed
     *
     * @throws InvalidArgumentException If no thread exists with the given ID
     */
    public function await(string $id, ?int $timeoutMs = null): mixed
    {
        $thread = $this->getThread($id);
        if (!$thread) {
            throw new InvalidArgumentException('Thread not found: ' . $id);
        }

        $end = $timeoutMs === null ? INF : \microtime(true) + $timeoutMs / 1000;
        $this->advance($thread, $end);
        while (isset($this->running[$id]) || isset($this->queue[$id])) {
            \usleep(10000);
            $this->advance($thread, $end);
        }
        unset($this->threads[$id]);

        return $thread->getStatus() === Thread::STATUS_FAILED ? null : $thread->getResult();
    }

    /**
     * Wait for multiple threads and return all results keyed by thread ID.
     *
     * @param array $threads Array of Thread objects or thread ID strings
     * @param int|null $timeoutMs Per-thread timeout in milliseconds
     *
     * @return array<string, mixed> Results indexed by thread ID
     */
    public function joinAll(array $threads, ?int $timeoutMs = null): array
    {
        $results = [];
        foreach ($threads as $thread) {
            $id = $thread instanceof Thread ? $thread->getId() : (string) $thread;
            $results[$id] = $this->await($id, $timeoutMs);
        }

        return $results;
    }

    /**
     * Get the current status of a thread. This looks at the processes once, and neither waits for them nor stops them.
     *
     * @param string $id Thread identifier
     *
     * @return string Thread status constant
     *
     * @throws InvalidArgumentException If no thread exists with the given ID
     */
    public function status(string $id): string
    {
        $thread = $this->getThread($id);
        if (!$thread) {
            throw new InvalidArgumentException('Thread not found: ' . $id);
        }

        $this->advance($thread);

        return $thread->getStatus();
    }

    /**
     * Set the maximum number of concurrent process-mode threads. When it is raised, waiting threads start at once.
     *
     * @param int $maxConcurrency Must be >= 1
     */
    public function setMaxConcurrency(int $maxConcurrency): void
    {
        $this->maxConcurrency = \max(1, $maxConcurrency);
        $this->advance();
    }

    /**
     * Retrieve a thread by its identifier.
     *
     * @param string $id Thread identifier
     *
     * @return Thread|null The thread, or null if not found
     */
    public function getThread(string $id): ?Thread
    {
        return $this->threads[$id] ?? null;
    }

    /**
     * Get or create a private temporary directory for this process.
     *
     * Creates a subdirectory under sys_get_temp_dir() with 0700 permissions,
     * readable only by the current process owner. This prevents other local
     * users from reading/replacing temporary PHP files (symlink attack defense).
     *
     * @return string Absolute path to the private temp directory
     *
     * @throws RuntimeException If the directory cannot be created
     */
    private function getPrivateTempDir(): string
    {
        $dir = \sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'razy_threads_' . \getmypid();
        if (!\is_dir($dir)) {
            if (!@\mkdir($dir, 0o700, true) && !\is_dir($dir)) {
                throw new RuntimeException('Failed to create private temp directory: ' . $dir);
            }
            \chmod($dir, 0o700);
        }

        return $dir;
    }

    /**
     * Look at the running processes once: read their output, finish the threads whose process has ended, and start waiting threads
     * in the free places, the oldest first.
     *
     * @param Thread|null $thread The thread somebody asks for
     * @param float $end The time from which on this thread is stopped if it still runs or waits after the look
     */
    private function advance(?Thread $thread = null, float $end = INF): void
    {
        $waits = $thread?->getStatus() === Thread::STATUS_PENDING && \microtime(true) < $end;
        foreach ($this->running as $running) {
            // On Windows PHP waits for the output of a process, so there look no further than needed: at the thread itself, or for one free place
            if (PHP_OS_FAMILY !== 'Windows' || $running === $thread || ($waits && \count($this->running) >= $this->maxConcurrency)) {
                $this->checkProcess($running);
            }
        }

        // Before the free places are given away, because a thread must not start any more when its time is over
        if ($thread && \microtime(true) >= $end && (isset($this->running[$thread->getId()]) || isset($this->queue[$thread->getId()]))) {
            $this->terminateProcess($thread);
        }

        while ($this->queue && \count($this->running) < $this->maxConcurrency) {
            $id = (string) \array_key_first($this->queue); // PHP makes a number of an ID that has digits only
            $spec = $this->queue[$id];
            unset($this->queue[$id]);
            if ($thread?->getId() === $id && \microtime(true) >= $end) {
                // The start of older ones has used up its time
                $this->terminateProcess($thread);
            } else {
                $this->startProcess($this->threads[$id], $spec);
            }
        }
    }

    /**
     * Start a process for the given thread using proc_open.
     *
     * Sets up stdin/stdout/stderr pipes with non-blocking I/O.
     *
     * @param Thread $thread The thread to start
     * @param array $spec Process specification with 'command', 'program', 'cwd', 'env'
     */
    private function startProcess(Thread $thread, array $spec): void
    {
        if (!\function_exists('proc_open')) {
            $thread->fail(new Error('Process backend is not available.'));
            return;
        }

        // Define pipe descriptors: 0=stdin(r), 1=stdout(w), 2=stderr(w)
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        try {
            // PHP starts a shell for the command, and only that would get the signal of a timeout. "exec" puts the program in its place
            $process = \proc_open(($spec['program'] ? 'exec ' : '') . $spec['command'], $descriptors, $pipes, $spec['cwd'], $spec['env']);
        } catch (Throwable $error) {
            // PHP complained and the application makes exceptions of that. Somebody may be asking for another thread now, so only this one fails
            $thread->fail($error);
            return;
        }
        if (!\is_resource($process)) {
            $thread->fail(new Error('Failed to start thread process.'));
            return;
        }

        // Set pipes to non-blocking mode for polling reads
        foreach ($pipes as $pipe) {
            \stream_set_blocking($pipe, false);
        }

        $thread->markProcess($process, $pipes, $spec['command']);
        $this->running[$thread->getId()] = $thread;
    }

    /**
     * Look at a running process once: read its output, and finish the thread when the process has ended.
     *
     * @param Thread $thread The process-mode thread to check
     */
    private function checkProcess(Thread $thread): void
    {
        $this->collectProcessOutput($thread);
        $status = $this->getProcessStatus($thread);
        if ($status !== null && !$status['running']) {
            // A shell around the program would tell the end by a signal as 128 and its number
            $exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
            $this->finalizeProcess($thread, $exitCode, $exitCode === 0 ? null : 'Thread process failed with exit code ' . $exitCode . '.');
        }
    }

    /**
     * Get the process status from proc_get_status.
     *
     * @param Thread $thread The thread whose process status to check
     *
     * @return array|null Process status array, or null if invalid
     */
    private function getProcessStatus(Thread $thread): ?array
    {
        $process = $thread->getProcess();
        if (!$process || !\is_resource($process)) {
            return null;
        }

        return \proc_get_status($process);
    }

    /**
     * Read available output from process pipes into the thread's buffers.
     *
     * @param Thread $thread The thread to collect output from
     */
    private function collectProcessOutput(Thread $thread): void
    {
        // Read from stdout (pipe index 1) and stderr (pipe index 2). PHP complains when stdin (0) is read
        foreach ($thread->getPipes() as $index => $pipe) {
            if ($index === 0 || !\is_resource($pipe)) {
                continue;
            }

            $chunk = (string) \stream_get_contents($pipe);
            if ($index === 1) {
                $thread->appendStdout($chunk);
            } elseif ($index === 2) {
                $thread->appendStderr($chunk);
            }
        }
    }

    /**
     * Finalize a process that has ended or is stopped: collect remaining output, close pipes,
     * clean up temp files, and resolve/fail.
     *
     * @param Thread $thread The thread of the process
     * @param int|null $exitCode Its exit code, or null after a timeout
     * @param string|null $error Why it failed, or null if it did not
     */
    private function finalizeProcess(Thread $thread, ?int $exitCode, ?string $error): void
    {
        $this->collectProcessOutput($thread);
        $this->closePipes($thread);
        $thread->cleanupTempFile();
        $thread->setExitCode($exitCode);

        $result = [
            'stdout' => $thread->getStdout(),
            'stderr' => $thread->getStderr(),
            'exit_code' => $exitCode,
            'command' => $thread->getCommand(),
        ];

        if ($error !== null) {
            $thread->fail(new Error($error));
            $thread->setResult($result);
            return;
        }

        $thread->resolve($result);
    }

    /**
     * Stop a thread because of a timeout: take it out of the queue or end its process, and mark it as failed.
     *
     * @param Thread $thread The thread to stop
     */
    private function terminateProcess(Thread $thread): void
    {
        unset($this->queue[$thread->getId()]);
        $process = $thread->getProcess();
        if ($process && \is_resource($process)) {
            \proc_terminate($process);
            // The job may ignore this signal, and closing the process waits for its end. After a second it gets the signal that ends it in any case.
            // Until then somebody has to read, or a job with much to tell would never get to its cleaning up
            for ($wait = 100; $wait > 0 && \proc_get_status($process)['running']; --$wait) {
                $this->collectProcessOutput($thread);
                \usleep(10000);
            }
            if ($wait === 0) {
                \proc_terminate($process, 9);
            }
        }

        $this->finalizeProcess($thread, null, 'Thread timeout.');
    }

    /**
     * Close all pipe resources and the process handle, then clear references.
     *
     * @param Thread $thread The thread whose pipes/process to close
     */
    private function closePipes(Thread $thread): void
    {
        foreach ($thread->getPipes() as $pipe) {
            if (\is_resource($pipe)) {
                \fclose($pipe);
            }
        }

        $process = $thread->getProcess();
        if ($process && \is_resource($process)) {
            \proc_close($process);
        }

        $thread->clearProcess();
        unset($this->running[$thread->getId()]);
    }

    /**
     * Build command string with escaped arguments.
     *
     * @note **Windows Limitation**: On Windows, `escapeshellarg()` uses double quotes,
     *       which can cause issues with arguments containing nested quotes (e.g., PHP `-r`
     *       code with string literals). For complex PHP code, use `spawnPHPFile()` —
     *       it sidesteps shell escaping entirely via a 0600 temp file.
     *
     * @param string $command The command to execute
     * @param array $args Arguments to pass to the command
     *
     * @return string The complete command string
     *
     * @example Safe arguments (work on all platforms):
     * ```php
     * // Simple values without nested quotes
     * buildCommand('php', ['-r', 'echo 123;']);            // OK
     * buildCommand('php', ['-r', 'echo getmypid();']);     // OK
     * buildCommand('php', ['-v']);                         // OK
     * ```
     * @example Problematic arguments (use spawnPHPFile instead):
     * ```php
     * // Nested quotes fail on Windows
     * buildCommand('php', ['-r', 'echo "hello";']);        // May fail on Windows
     * buildCommand('php', ['-r', 'echo json_encode([]);']); // May fail on Windows
     * ```
     */
    private function buildCommand(string $command, array $args): string
    {
        if (!$args) {
            return $command;
        }

        $escaped = \array_map(function (string $arg): string {
            return \escapeshellarg($arg);
        }, $args);

        return $command . ' ' . \implode(' ', $escaped);
    }

    /**
     * Tell whether a command is one program, which can take the place of the shell that PHP starts for it. For several commands,
     * a variable in front of the program or a command of the shell itself, the shell has to stay.
     *
     * @param string $command The command without the arguments that buildCommand() escapes
     *
     * @return bool
     */
    private function isProgram(string $command): bool
    {
        return PHP_OS_FAMILY !== 'Windows'
            && \preg_match(self::ONE_PROGRAM, $command, $match) === 1
            && !\in_array($match[1], \explode(' ', self::SHELL_WORDS), true);
    }

    /**
     * Filter environment variables, removing security-sensitive overrides.
     *
     * Blocks env vars that could alter the PHP runtime (PHPRC, PHP_INI_SCAN_DIR)
     * or inject shared libraries (LD_PRELOAD, DYLD_INSERT_LIBRARIES).
     *
     * @param array|null $env User-supplied environment variables
     *
     * @return array|null Filtered env, or null if nothing was provided
     */
    private function filterEnv(?array $env): ?array
    {
        if ($env === null) {
            return null;
        }

        foreach (self::BLOCKED_ENV_VARS as $blocked) {
            unset($env[$blocked]);
        }

        return $env;
    }

    /**
     * Auto-detect the PHP executable path.
     *
     * Uses PHP_BINARY (the running PHP binary) as the canonical source.
     *
     * @return string Path to the PHP executable
     *
     * @throws RuntimeException If the PHP binary cannot be determined
     */
    private function findPHPExecutable(): string
    {
        $binary = PHP_BINARY;
        if (!\is_file($binary)) {
            throw new RuntimeException('Unable to determine PHP executable path.');
        }

        return $binary;
    }
}
