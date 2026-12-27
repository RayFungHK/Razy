# RZ-THREAD-JOBS: a timeout ends the job itself, and no waiting job gets lost

## Behaviour change: check before you upgrade if you call `await()` or `joinAll()` with a timeout
- **A job no longer goes on after its timeout.** Where `/bin/sh` is dash or BusyBox, as on Debian, Ubuntu and Alpine, only
  the shell around the job got the signal. The thread failed with `Thread timeout.`, but the job went on until its end. Now
  the job gets the signal itself (`SIGTERM`), and is killed if it is still there a second later. If you used a short timeout
  to start a job and leave it alone, call `status()` instead: it never stops a job.
- **The manager keeps each finished thread until `await()` or `joinAll()` fetches its result.** Until now each `await()` threw
  away all finished threads. A program that runs for a long time with one `ThreadManager` has to await every thread. That
  includes worker mode, where the manager of a module lives as long as the worker.

## Fixed
- A job in the queue did not start after a timeout, after `setMaxConcurrency()` had raised the limit, or when only that job
  was asked for: `status()` stayed `pending`, and `await()` came back at once with `null`. Now each call of `status()`,
  `await()`, `joinAll()` or `setMaxConcurrency()` and each new process gives the free places to the jobs that have waited
  longest, also while `await()` waits for another job. `await()` waits for the place and for the job. The time in the queue
  counts for the timeout, and a job whose time is over in the queue fails and never starts.
- Results got lost: after an `await()`, asking for another finished thread ended in `Thread not found`. `joinAll()` with two
  callables always did. It now takes the threads in any order.
- An application that turns PHP's warnings into exceptions got the one about a waiting job where it asked for another job.
  Now the thread of that job fails.
- A mail of `Mailer::sendAsync()` that was stopped or could not start left its small script in the temporary folder, and a
  job of `spawnPHPFile()` that could not start left its file there until the program ended. The manager now removes them.
  `Thread::setTempFile()` takes several paths, and removes the files at once when the thread has finished already.

## Unchanged
- `getCommand()` and the result show the command as it was given. A command line that needs the shell still gets it: several
  commands, a pipe, a comment, `$(…)`, a variable in front of the program, or a command of the shell itself such as `echo`.
- After an end by a signal the exit code is 128 plus the number of the signal, as the shell around the job told it.

## Not covered
- For a command line that needs the shell, only the shell gets the signal. Write `exec` in front of its last program:
  `cd /data && exec php job.php`. Programs that the job itself has started get no signal either.
- On Windows PHP waits for the output of a process. So a new process looks at no other there, and a call only at the job it
  is about, or at a running one when its own waits for a place. `status()` can last until that job ends, a timeout is
  noticed late, and only the shell is stopped.
- Nothing starts between the calls of the manager. A job that still waits when the program ends never runs. In worker mode
  it waits until a later request uses the same manager.
