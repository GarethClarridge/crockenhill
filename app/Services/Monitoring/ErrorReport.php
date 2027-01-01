<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\ExceptionMechanism;
use Sentry\Frame;
use Sentry\Stacktrace;
use Throwable;
use WeakMap;

/**
 * Decides what an error alert tells Sentry. It builds a new event from the few things that cannot name
 * a person, rather than removing what might, so anything Sentry gathers in a later version stays here.
 *
 * An alert says which error, where in the code, on which page or command, and in which release. An
 * exception's message is free text: it can hold an email address, a preacher's name in a file name, or
 * a query with its values. Only wording that PHP or the database writes about the code itself is sent.
 * The site's own log has the full message.
 */
final class ErrorReport
{
    public const WITHHELD = 'The full message is in the site\'s log.';

    /** Only the part of a message that matches is sent, never what comes before or after it. */
    private const SAFE_WORDING = [
        '/^Undefined variable \$\w+/',
        '/^Undefined property: [\w\\\\]+::\$\w+/',
        '/^Attempt to read property "\w+" on [a-z]+/',
        '/^Call to a member function \w+\(\) on [a-z]+/',
        '/^Call to (?:undefined|private|protected) (?:method|function) [\w\\\\]+(?:::\w+)?\(\)/',
        '/^(?:Class|Interface|Trait|Enum) "[\w\\\\]+" not found/',
        '/^[\w\\\\]+(?:::\w+)?\(\): Argument #\d+ \(\$\w+\) must be of type [\w\\\\|?]+, [\w\\\\]+ given/',
        '/^[\w\\\\]+(?:::\w+)?\(\): Return value must be of type [\w\\\\|?]+, [\w\\\\]+ returned/',
        '/^Too few arguments to function [\w\\\\]+(?:::\w+)?\(\), \d+ passed/',
        '/^Allowed memory size of \d+ bytes exhausted/',
        '/^Maximum execution time of \d+ seconds? exceeded/',
        '/^SQLSTATE\[\w{5}\]/',
        // How Mailgun and then SMTP word a refused email.
        '/\bcode \d{3}\b/',
        '/\bbut got code "\d{3}"/',
    ];

    /** @var WeakMap<Throwable, true>|null */
    private static ?WeakMap $sent = null;

    public static function keepOnlyWhatIsAllowed(Event $event, ?EventHint $hint = null): ?Event
    {
        if ($event->getExceptions() === [] || self::alreadySent($hint?->exception)) {
            return null;
        }

        $report = Event::createEvent($event->getId())
            ->setSdkIdentifier($event->getSdkIdentifier())
            ->setSdkVersion($event->getSdkVersion())
            ->setLevel($event->getLevel())
            ->setRelease($event->getRelease())
            ->setEnvironment($event->getEnvironment())
            ->setServerName($event->getServerName())
            ->setTransaction(self::page());

        $report->setExceptions(array_map(self::exception(...), $event->getExceptions()));

        if (($command = self::command()) !== null) {
            $report->setTag('command', $command);
        }

        return $report;
    }

    public static function sendNothing(): null
    {
        return null;
    }

    /** An error that is reported and then thrown again is one error. */
    private static function alreadySent(?Throwable $exception): bool
    {
        if ($exception === null) {
            return false;
        }

        self::$sent ??= new WeakMap;

        if (isset(self::$sent[$exception])) {
            return true;
        }

        self::$sent[$exception] = true;

        return false;
    }

    /** The route's pattern, such as `GET /christ/sermons/{sermon}`, never the address that was visited. */
    private static function page(): ?string
    {
        $route = request()->route();

        return $route === null ? null : request()->getRealMethod().' /'.ltrim($route->uri(), '/');
    }

    /** The command's name, such as `health:check`, never its arguments. Sentry forgets it before the error arrives. */
    private static function command(): ?string
    {
        $name = app()->runningInConsole() ? ($_SERVER['argv'][1] ?? null) : null;

        return is_string($name) && preg_match('/^[a-z][a-z0-9:-]*$/D', $name) === 1 ? $name : null;
    }

    private static function exception(ExceptionDataBag $exception): ExceptionDataBag
    {
        $stacktrace = $exception->getStacktrace();
        $allowed = clone $exception;

        $allowed->setValue(self::message($exception->getValue()));
        $allowed->setMechanism(new ExceptionMechanism(
            ExceptionMechanism::TYPE_GENERIC,
            $exception->getMechanism()?->isHandled() ?? true,
        ));

        if ($stacktrace !== null) {
            $allowed->setStacktrace(new Stacktrace(array_map(self::frame(...), $stacktrace->getFrames())));
        }

        return $allowed;
    }

    private static function message(string $message): string
    {
        foreach (self::SAFE_WORDING as $pattern) {
            if (preg_match($pattern, $message, $match) === 1) {
                return $match[0].'. '.self::WITHHELD;
            }
        }

        return self::WITHHELD;
    }

    /** Where in the code, without the arguments or the source around it. */
    private static function frame(Frame $frame): Frame
    {
        return new Frame($frame->getFunctionName(), $frame->getFile(), $frame->getLine(), inApp: $frame->isInApp());
    }
}
