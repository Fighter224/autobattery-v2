<?php

namespace App\Console\Commands;

use App\Link\Link;
use Illuminate\Console\Command;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/** Everything a laptop needs, in one terminal: the pages, the answers to the other systems, and the every-minute sync. */
class Serve extends Command
{
    protected $signature = 'autobattery:serve {--host=0.0.0.0 : Who can open it; 127.0.0.1 for this computer only} {--port=8000 : The port of the pages}';

    protected $description = 'Run this computer\'s systems: pages, answers to the other systems, and the sync';

    public function handle(): int
    {
        $php = (new PhpExecutableFinder)->find(false);
        [$host, $port] = [(string) $this->option('host'), (int) $this->option('port')];
        $server = fn (int $port) => new Process([$php, '-S', "$host:$port", base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], public_path());
        $parts = ['The page server' => $server($port), 'The server for the other systems' => $server($port + Link::DOOR), 'The sync' => new Process([$php, base_path('artisan'), 'schedule:work'], base_path())];
        foreach ($parts as $part) {
            $part->setTimeout(null)->start();
        }
        usleep(700_000);
        if ($this->allRun($parts)) {
            $this->components->info("Open http://127.0.0.1:$port. The other systems use port ".($port + Link::DOOR).'. Press Ctrl+C to stop.');
        }
        $this->trap([2, 15], function () use (&$stopping) {
            $stopping = true;
        });
        while (! $stopping && $this->allRun($parts)) {
            foreach ($parts as $part) {
                $part->clearOutput()->clearErrorOutput(); // one line per request; problems are in storage/logs
            }
            usleep(300_000);
        }
        foreach ($parts as $part) {
            if ($part->isRunning() && defined('SIGINT')) {
                $part->signal(SIGINT); // lets PHP's server end its workers as well
            }
            $part->stop(2);
        }

        return $stopping ? self::SUCCESS : self::FAILURE;
    }

    /** @param  array<string, Process>  $parts */
    private function allRun(array $parts): bool
    {
        foreach ($parts as $name => $part) {
            if (! $part->isRunning()) {
                $this->components->error("$name stopped: ".(trim($part->getErrorOutput()) ?: trim($part->getOutput()) ?: 'no reason given').' If the port is in use, close the other program or add --port=8001.');

                return false;
            }
        }

        return true;
    }
}
