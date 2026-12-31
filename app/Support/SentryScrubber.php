<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Stacktrace;
use Throwable;

/**
 * Takes personal data and sign-in secrets out of everything that goes to Sentry (#7439):
 * the tokens of password reset, invite and Discord webhook links, query strings, request bodies, cookies, function
 * arguments and the values in a failed SQL query. Set as `before_send` and
 * `before_send_transaction` in config/sentry.php.
 */
class SentryScrubber
{
    private const HEADERS = ['accept', 'content-type', 'host', 'user-agent', 'x-inertia', 'x-inertia-partial-component', 'x-inertia-partial-data', 'x-requested-with'];

    public static function scrub(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();
        if ($request !== []) {
            unset($request['data'], $request['cookies'], $request['query_string']);
            if (isset($request['url'])) {
                $request['url'] = self::url($request['url']);
            }
            if (isset($request['headers'])) {
                $request['headers'] = array_filter(
                    $request['headers'],
                    fn (string|int $name): bool => in_array(strtolower((string) $name), self::HEADERS, true),
                    ARRAY_FILTER_USE_KEY,
                );
            }
            $event->setRequest($request);
        }

        if ($event->getTransaction() !== null) {
            $event->setTransaction(self::url($event->getTransaction()));
        }

        $trace = $event->getContexts()['trace'] ?? null;
        if (isset($trace['data'])) {
            $trace['data'] = self::data($trace['data']);
            $event->setContext('trace', $trace);
        }

        foreach ($event->getSpans() as $span) {
            $span->setData(self::data($span->getData()));
            if ($span->getDescription() !== null) {
                $span->setDescription(self::mask($span->getDescription()));
            }
        }

        $event->setBreadcrumb(array_map(self::breadcrumb(...), $event->getBreadcrumbs()));

        $messages = self::queryMessages($hint?->exception);
        foreach ($event->getExceptions() as $exception) {
            $value = $exception->getValue();
            $exception->setValue(self::mask($messages[$value] ?? $value));
            self::dropArguments($exception->getStacktrace());
        }
        self::dropArguments($event->getStacktrace());

        return $event;
    }

    /** Without the query string, and without the secret part of the path. */
    private static function url(string $url): string
    {
        return self::mask(explode('?', $url, 2)[0]);
    }

    /** Without the secret part of the addresses that work for anyone who has them. */
    private static function mask(string $text): string
    {
        return preg_replace(
            ['#/reset-password/[^/?\#\s"\']+#', '#/invite/[A-Za-z0-9]{40}#', '#/api/webhooks/\d+/[\w-]+#'],
            ['/reset-password/{token}', '/invite/{token}', '/api/webhooks/{webhook}'],
            $text,
        ) ?? '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function data(array $data): array
    {
        // Emptied, not removed: Span::setData() merges, so a missing key would keep its old value.
        if (isset($data['http.query'])) {
            $data['http.query'] = '';
        }
        foreach (['url', 'url.full'] as $key) {
            if (is_string($data[$key] ?? null)) {
                $data[$key] = self::url($data[$key]);
            }
        }

        return $data;
    }

    private static function breadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        foreach (self::data($breadcrumb->getMetadata()) as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata((string) $name, $value);
        }

        // Every logged error is a breadcrumb too, with the exception object in its context.
        $breadcrumb = $breadcrumb->withoutMetadata('exception');
        if ($breadcrumb->getMessage() === null) {
            return $breadcrumb;
        }

        // It may be from an earlier error than this event's, so cut a failed query's message here.
        $message = preg_replace('/(SQLSTATE\[\w*\]).*/s', '$1', $breadcrumb->getMessage()) ?? '';

        return $breadcrumb->withMessage(self::mask($message));
    }

    /**
     * A failed query's message holds the values that went into it, an email address for
     * example. Maps each such message to one with the `?` placeholders.
     *
     * @return array<string, string>
     */
    private static function queryMessages(?Throwable $exception): array
    {
        $messages = [];
        for (; $exception !== null; $exception = $exception->getPrevious()) {
            if ($exception instanceof QueryException) {
                $code = $exception->errorInfo[0] ?? $exception->getCode();
                $driverCode = $exception->errorInfo[1] ?? '-';
                $safe = "SQLSTATE[{$code}] ({$driverCode})";
                $messages[$exception->getMessage()] = "{$safe}, SQL: {$exception->getSql()}";
                // The database's own error, which quotes the value too ("Duplicate entry 'x' for key").
                if ($exception->getPrevious() !== null) {
                    $messages[$exception->getPrevious()->getMessage()] = $safe;
                }
            }
        }

        return $messages;
    }

    /** Passwords and tokens are function arguments too. */
    private static function dropArguments(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
        }
    }
}
