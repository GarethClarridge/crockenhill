<?php

declare(strict_types=1);

/*
 * Boots the app for a replay that cannot change anything: a read-only database session that never reconnects, every
 * disk refusing writes, and nothing sent, queued, run or paid for. Local only. Required by a script, which then finds
 * $app, and $reads, the files read so far, which it may replace for each run.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenAI\Laravel\Facades\OpenAI;
use Tests\Support\FrozenEdgeReads;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel's own handler prints to standard output, among the results, and leaves with 0.
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error."\n");
    exit(1);
});
if (! $app->environment('local')) {
    throw new RuntimeException('Local replay only');
}

config(['cache.default' => 'array']);
Http::preventStrayRequests();
OpenAI::fake([]);
Process::preventStrayProcesses();
Bus::fake();
Queue::fake();
Notification::fake();
Mail::fake();
require __DIR__.'/ReadOnlyDisks.php';
config(['filesystems.disks' => array_filter(config('filesystems.disks'), static fn (array $disk): bool => $disk['driver'] === 'local')]);
$reads = new FrozenEdgeReads;

/** Again after a staging context opens, which resolves its disk afresh. */
$guardDisks = static function () use (&$reads): void {
    $disks = array_keys(config('filesystems.disks'));
    Storage::forgetDisk($disks);
    if (array_diff($disks, guardEveryDisk(static function (string $disk, string $path, Closure $load) use (&$reads): string {
        return $reads->read($disk, $path, $load);
    }))) {
        throw new RuntimeException('Unguarded disk');
    }
};
$guardDisks();

$connection = DB::connection();
$connection->setReconnector(static function (): never {
    throw new RuntimeException('Replay requires the same read-only session');
});
if ($connection->getPdo() !== $connection->getReadPdo()) {
    throw new RuntimeException('Split database reads');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
