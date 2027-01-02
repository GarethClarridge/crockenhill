<?php

declare(strict_types=1);

namespace Tests\Support;

use ReflectionMethod;

/** Shared by the two base test cases: the ordinary one and the browser one. */
trait RunsJobs
{
    /**
     * Run a job as the queue does: the container supplies every service handle() states, except the
     * ones given here, which fill its first parameters in order.
     */
    protected function handleJob(object $job, mixed ...$services): void
    {
        $parameters = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new ReflectionMethod($job, 'handle'))->getParameters(),
        );
        $given = array_combine(array_slice($parameters, 0, count($services)), array_values($services));

        $this->app->call([$job, 'handle'], $given);
    }
}
