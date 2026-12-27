# RZ-THREAD-STATUS: asking for the status of a process no longer stops it

## Fixed
- `ThreadManager::status()` took every process that was still running for timed out: it sent the signal to stop, and the
  thread failed with `Thread timeout.` A job in the background, for example a mail of `Mailer::sendAsync()`, was lost as
  soon as somebody asked how it was doing. The call handed a timeout of 0 to the code that waits, which took it for a
  timeout that was over. Now it looks at the process once: `running`, `completed` or `failed`, with the output so far in
  `getStdout()` and `getStderr()`.
- A look at a process no longer causes a PHP notice (`Read of 8192 bytes failed with errno=9 Bad file descriptor`).
  The input of the process was read together with its output. The same notice came with each round of `await()`.
- An output of just `0` got lost: `echo count($rows);` gave an empty `getStdout()` for no rows.

## Unchanged
- `await()` with a timeout stops a process that still runs when the timeout is over, also with a timeout of 0.

## Not covered
- On Windows PHP waits for the output of a process, so there `status()` can last until the process ends.
- A timeout only stops the process that was started. On Debian and Ubuntu that is the shell in between, and the job goes
  on without it. Write `exec` in front of the command of `spawnProcessCommand()`, then the job itself gets the signal.
- A thread that waits in the queue starts when `status()`, `await()` or `joinAll()` sees that a running one has ended,
  but not after a timeout. Asking for the waiting thread alone does not help while no place is free: `status()` stays
  `pending`, and `await()` comes back at once with `null`. Ask for all threads, or use `joinAll()` in the order in which
  they were started.
