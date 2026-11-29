<?php

// The Artisan command forwards shutdown signals. Isolate its child from terminal signals.
if (posix_setsid() === -1) {
    fwrite(STDERR, 'Unable to create a process session for Propane.'.PHP_EOL);
    exit(1);
}

pcntl_exec($argv[1], array_slice($argv, 2));
fwrite(STDERR, 'Unable to launch the Propane runtime.'.PHP_EOL);
exit(1);
