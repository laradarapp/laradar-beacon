<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Process\Exception\ProcessFailedException as SymfonyProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

use function intdiv;
use function mb_check_encoding;
use function preg_match;
use function str_contains;
use function strlen;
use function strtolower;
use function substr;

/**
 * Makes text safe to record. Every text that the application supplies goes through here.
 */
final class Text
{
    private const string REDACTED = '[redacted]';

    private const string CONSOLE_MESSAGE = 'The command could not be run as it was called.';

    /** What follows the display name of a job in Laravel's messages. */
    private const string TIMED_OUT = ' has timed out.';

    private const string ATTEMPTED_TOO_OFTEN = ' has been attempted too many times.';

    private const array ATTEMPT_ENDINGS = [self::TIMED_OUT, self::ATTEMPTED_TOO_OFTEN];

    private const int MIN_WINDOW_BYTES = 65_536;

    private const int MAX_LAST_WORD_BYTES = 16_384;

    /** What a text without a slash has when a rule applies to it. identifier() relies on the capital letters and the backtick. */
    private const string SIGNS = '/SQLSTATE\[|\(Connection: |DETAIL:|Duplicate entry \'|HTTP request returned status code |resulted in a `'
        .'|The |Scheduled command \[|No arguments expected|Too many arguments/';

    /** The base path that the pattern is for. It is the same for every request of a process. */
    private static ?string $basePath = null;

    private static ?string $basePathPattern = null;

    /** @var array<int, array{list<string>, string}> The names that open jobs must not be called by, and those they are recorded under */
    private static array $jobNames = [];

    /**
     * From now on, call a job by the name it is recorded under where free text has Laravel's message about it. That quotes
     * its display name, which may be the application's own text or a whole command line, and applications copy it.
     *
     * Only there, because such a name may be an ordinary word.
     *
     * @param  int  $job  What tells the job from others
     */
    public static function renameJob(int $job, string $displayName, string $name): void
    {
        $displayName = mb_scrub($displayName, 'UTF-8');

        // A part of the recorded name gives nothing away.
        if (str_contains($name, $displayName)) {
            return;
        }

        $displayNames = [$displayName];

        foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
            $displayNames[] = substr((string) json_encode($displayName, $flags), 1, -1);
        }

        self::$jobNames[$job] = [array_values(array_unique($displayNames)), $name];
        // The longest first, because one may end with another.
        uasort(self::$jobNames, fn (array $a, array $b): int => strlen($b[0][0]) <=> strlen($a[0][0]));
    }

    /**
     * The job is over, and nothing speaks of it any more.
     *
     * @param  int|null  $job  All of them unless given
     */
    public static function forgetJob(?int $job = null): void
    {
        if ($job === null) {
            self::$jobNames = [];
        } else {
            unset(self::$jobNames[$job]);
        }
    }

    /**
     * Whether free text would now have the names of jobs replaced.
     */
    public static function renamesJobs(): bool
    {
        return self::$jobNames !== [];
    }

    /**
     * Free text, such as a message or a trace: safe as below, and without the application's base path.
     */
    public static function clean(string $text, int $maxBytes = PHP_INT_MAX): string
    {
        // Before anything else, which could leave only a part of such a name.
        if (self::$jobNames !== []) {
            $text = self::withoutDisplayNames($text);
        }

        if (strlen($text) > self::MIN_WINDOW_BYTES) {
            $text = self::window($text, $maxBytes);
        }

        return str_contains($text, '/')
            ? self::cut(self::withoutBasePath(self::identifier($text)), $maxBytes)
            : self::identifier($text, $maxBytes);
    }

    /**
     * The name of a class. That of an anonymous one goes on with its file, which is left out.
     *
     * @param  mixed  $class  Anything but text gives an empty name
     */
    public static function className(mixed $class, int $maxBytes): string
    {
        return is_string($class) ? self::identifier(substr($class, 0, strcspn($class, "\0")), $maxBytes) : '';
    }

    /**
     * Valid UTF-8 without database values, URLs, the path of a request, the body of a response or the source code
     * of a cached route, of at most this many bytes.
     *
     * For what names or groups something, such as a cache key, SQL or the pattern of a route. These keep what looks
     * like the base path: `/app` is where many containers keep the application, and as well the start of a route.
     */
    public static function identifier(string $text, int $maxBytes = PHP_INT_MAX): string
    {
        if (strlen($text) > self::MIN_WINDOW_BYTES) {
            $text = self::window($text, $maxBytes);
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        // Nearly every text ends here, and there are many in a request. Every rule needs a slash, a capital letter
        // or a backtick.
        if (strlen($text) <= $maxBytes && ! str_contains($text, '/')
            && (strtolower($text) === $text && ! str_contains($text, '`') || ! self::needsRules($text))) {
            return $text;
        }

        return self::cut(self::withoutUrls(self::withoutDatabaseValues(self::withoutSourceCode(self::withoutResponseBody(self::withoutRequestPath(self::withoutArguments(self::withoutProcess(self::withoutCommandLine($text)))))))), $maxBytes);
    }

    /**
     * The message of an exception. Some are rebuilt, because they always hold what must not be recorded.
     */
    public static function message(Throwable $exception, int $maxBytes): string
    {
        $cause = self::causeToRebuild($exception);

        return match (true) {
            $cause instanceof QueryException => self::queryMessage($cause, $maxBytes),
            $cause instanceof ConsoleException => self::CONSOLE_MESSAGE,
            $cause instanceof MaxAttemptsExceededException => self::attemptsMessage($cause, $maxBytes),
            $cause instanceof Throwable => self::processMessage($cause, $maxBytes),
            default => self::clean(self::ownMessage($exception), $maxBytes),
        };
    }

    /**
     * What an exception is, or was caused by, whose message is rebuilt: a query error quotes the bound values, one of
     * Symfony's console what was typed, one of the queue the job's display name, which may be a whole command line, and
     * one of a process its command line and everything it printed.
     */
    public static function causeToRebuild(Throwable $exception): ?Throwable
    {
        do {
            if ($exception instanceof QueryException
                || $exception instanceof ConsoleException
                || $exception instanceof MaxAttemptsExceededException
                || $exception instanceof ProcessFailedException
                || $exception instanceof ProcessTimedOutException
                || $exception instanceof SymfonyProcessFailedException
                || $exception instanceof SymfonyProcessTimedOutException) {
                return $exception;
            }
        } while (($exception = $exception->getPrevious()) instanceof Throwable);

        return null;
    }

    /**
     * The whole text is searched, because a display name may be longer than what window() leaves.
     */
    private static function withoutDisplayNames(string $text): string
    {
        foreach (self::ATTEMPT_ENDINGS as $ending) {
            if (! str_contains($text, $ending)) {
                continue;
            }

            foreach (self::$jobNames as [$displayNames, $name]) {
                $text = str_replace(array_map(fn (string $displayName): string => $displayName.$ending, $displayNames), $name.$ending, $text);
            }
        }

        return $text;
    }

    /**
     * The start of a text of more than 64 KB, which is all that can end up in the record. The rules take a while for megabytes.
     *
     * They make text shorter, so this leaves them four times as much as is recorded, and at least 64 KB. A sign cut
     * off at the end takes with it what follows it. A path there might no longer be recognised, so the end is moved
     * back to before the last word.
     */
    private static function window(string $text, int $maxBytes): string
    {
        if (intdiv(strlen($text), 4) <= $maxBytes) {
            return $text;
        }

        $text = self::cut($text, max(self::MIN_WINDOW_BYTES, 4 * $maxBytes));
        $end = max(strrpos($text, ' '), strrpos($text, "\n"), strrpos($text, '"'));

        // One word of so many bytes is no path that a server would accept.
        return $end !== false && strlen($text) - $end <= self::MAX_LAST_WORD_BYTES ? substr($text, 0, $end) : $text;
    }

    /**
     * That of a failed request to another server goes on with the headers and body of the response.
     */
    private static function ownMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();

        return $exception instanceof RequestException ? substr($message, 0, strcspn($message, "\r\n")) : $message;
    }

    /**
     * The same where the message was copied, and for the messages of Guzzle. A body may hold anything, so there is no telling where it ends.
     */
    private static function withoutResponseBody(string $text): string
    {
        // The other server chooses the words after its status. Unless they look as usual, they go as well.
        return (string) preg_replace(
            '/(HTTP request returned status code \d++:|resulted in a `(?:[^`\r\n]{0,100}+` response:?|\d*+)).*/s',
            '$1',
            $text,
            1,
        );
    }

    /**
     * Once routes are cached, the file of a closure is named after its whole source code. PHP quotes that name in
     * messages and traces, and there is no telling where it ends.
     *
     * This has no sign of its own: the name has slashes, and all text with a slash gets here.
     */
    private static function withoutSourceCode(string $text): string
    {
        return (string) preg_replace('/(laravel-serializable-closure:).*/s', '$1', $text, 1);
    }

    /**
     * Whether a rule applies to a text without a slash.
     */
    private static function needsRules(string $text): bool
    {
        // One search for all of them. A text that cannot be searched gets the rules.
        return preg_match(self::SIGNS, $text) !== 0;
    }

    /**
     * Laravel's message for a scheduled command that failed quotes the whole line for the shell. That goes on up to the
     * last such ending, because it may hold anything, or up to the end of the text, where window() cut it.
     *
     * This goes first, because the line can hold what the other rules look for, and they would take the ending with it.
     */
    private static function withoutCommandLine(string $text): string
    {
        return (string) preg_replace_callback(
            '/(Scheduled command \[)(?:(.*)(?=\] failed with exit code \[)|(.*))/s',
            fn (array $line): string => $line[1].CommandName::inShell($line[3] ?? $line[2]),
            $text,
            1,
        );
    }

    /**
     * The messages of a failed process and of one that ran out of time, where they were copied. What it printed follows
     * the first of them, and a trace that quotes the command line may follow both, so all of that goes. Without an
     * ending it is a command line that window() cut, or another sentence that starts the same.
     *
     * Only the first such start is tried: where that has no ending, no later one has. Nor is an ending looked for within
     * a run of backslashes. Otherwise a text that repeats either would take a time that grows with its square.
     */
    private static function withoutProcess(string $text): string
    {
        return (string) preg_replace_callback(
            [
                '/\A((?>.*?The command \\\\*+"))(?:(.*)(?<!\\\\)(\\\\*+" failed\.).*|(.{32768,}))/s',
                '/\A((?>.*?The process \\\\*+"))(?:(.*)(?<!\\\\)(\\\\*+" exceeded the timeout of [\d.]*+ seconds\.).*|(.{32768,}))/s',
            ],
            fn (array $line): string => $line[1].CommandName::inShell($line[4] ?? $line[2]).($line[3] ?? ''),
            $text,
            1,
        );
    }

    /**
     * Symfony's messages for too many arguments, where they were copied. The first ends with what was typed.
     */
    private static function withoutArguments(string $text): string
    {
        return (string) preg_replace(
            '/((?:No arguments expected|Too many arguments)(?: (?:for|to) \\\\*+"[^"]*+" command)?+, (?:got|expected arguments) \\\\*+").*/s',
            '$1',
            $text,
            1,
        );
    }

    /**
     * Laravel's messages for an unknown path and for a wrong method quote the path that was asked for. It is raw,
     * so there is no white space in it. The text may end within the first message, where window() cut it.
     */
    private static function withoutRequestPath(string $text): string
    {
        return (string) preg_replace(
            ['/(The route )\S*+(?= could not be found| could not be\z| could not\z| could\z|\z)/', '/(method is not supported for route )\S*+/'],
            ['$1'.self::REDACTED, '$1'.self::REDACTED.'.'],
            $text,
        );
    }

    private static function queryMessage(QueryException $error, int $maxBytes): string
    {
        // Without a connection there is a driver code as well, but the SQLSTATE is always the first of these.
        $code = ($error->errorInfo[0] ?? null) ?: $error->getCode();

        return self::cut("SQLSTATE[{$code}] ".self::identifier($error->getSql(), $maxBytes), $maxBytes);
    }

    /**
     * As Laravel words them, but with the name under which the job is recorded.
     */
    private static function attemptsMessage(MaxAttemptsExceededException $error, int $maxBytes): string
    {
        $class = $error->job instanceof Job ? JobName::of($error->job->payload()) : 'A job';

        return self::cut($class.($error instanceof TimeoutExceededException
            ? self::TIMED_OUT
            : self::ATTEMPTED_TOO_OFTEN), $maxBytes);
    }

    /**
     * As Laravel and Symfony word them, but with the name of the program alone, and without its output.
     */
    private static function processMessage(Throwable $error, int $maxBytes): string
    {
        $process = match (true) {
            $error instanceof ProcessFailedException, $error instanceof ProcessTimedOutException => $error->result,
            $error instanceof SymfonyProcessFailedException, $error instanceof SymfonyProcessTimedOutException => $error->getProcess(),
            default => null,
        };
        $program = CommandName::inShell(match (true) {
            $process instanceof ProcessResult => $process->command(),
            $process instanceof Process => $process->getCommandLine(),
            default => '',
        });

        if ($error instanceof ProcessTimedOutException || $error instanceof SymfonyProcessTimedOutException) {
            $timeout = $error instanceof ProcessTimedOutException ? $error->exceededTimeout() : $error->getExceededTimeout();

            return self::cut("The process \"{$program}\" exceeded the timeout of {$timeout} seconds.", $maxBytes);
        }

        $exitCode = $process instanceof ProcessResult ? $process->exitCode() : $process?->getExitCode();

        return self::cut("The command \"{$program}\" failed. Exit Code: {$exitCode}", $maxBytes);
    }

    /**
     * Drop what follows an error code of the database, and what Laravel adds to it. Both can quote values,
     * and a value may hold anything, so there is no telling where it ends. PostgreSQL and MySQL also quote values
     * without such a code, when the application takes the text from the driver.
     */
    private static function withoutDatabaseValues(string $text): string
    {
        $text = (string) preg_replace('/(SQLSTATE\[(?:\w{1,10}\])?|DETAIL:|Duplicate entry(?= \')).*/s', '$1', $text, 1);
        $end = strpos($text, ' (Connection: ');

        return $end === false ? $text : substr($text, 0, $end);
    }

    /**
     * Keep only the scheme and host of absolute URLs, also of those with slashes escaped for JSON.
     */
    private static function withoutUrls(string $text): string
    {
        // Possessive and only from the start of a word, so that a long text takes one pass.
        return (string) preg_replace_callback(
            '~(?<![a-z0-9+.\-])([a-z0-9+.\-]*+):(\\\\*+/\\\\*+/)([^\x00-\x20"<>]*+)~i',
            fn (array $url): string => "{$url[1]}:{$url[2]}".self::host($url[3]).'/'.self::REDACTED,
            $text,
        );
    }

    /**
     * Make paths within the application relative to it, as in an exception's location.
     */
    private static function withoutBasePath(string $text): string
    {
        $base = rtrim(base_path(), '/');

        if ($base !== self::$basePath) {
            self::$basePath = $base;
            self::$basePathPattern = self::basePathPattern($base);
        }

        return self::$basePathPattern === null ? $text : (string) preg_replace(self::$basePathPattern, '', $text);
    }

    /**
     * Matches the base path as given and as resolved, because deployments often reach a release through a link,
     * and each of them also with slashes escaped for JSON.
     */
    private static function basePathPattern(string $base): ?string
    {
        // The longest first, because one may end with the other.
        $paths = array_filter([$base, rtrim((string) @realpath($base), '/')], fn (string $path): bool => $path !== '');
        usort($paths, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        if ($paths === []) {
            return null;
        }

        $paths = array_map(
            fn (string $path): string => str_replace('/', '\\\\*+/', preg_quote(mb_scrub($path, 'UTF-8'), '~')),
            array_unique($paths),
        );

        // Only from the start of a run of backslashes, so that a long one takes one pass. A longer name that
        // starts the same is another directory. What comes before is not looked at: it may be a colour code or an
        // escaped newline.
        return '~(?<!\\\\)(?:'.implode('|', $paths).')(?:\\\\*+/|(?!\.?[\p{L}\p{M}\p{N}_+@%\~\-]))~u';
    }

    /**
     * The host at the start of an address without its scheme. Empty when it is not clearly one, such as
     * after an address was cut within the password.
     */
    private static function host(string $address): string
    {
        return preg_match('~^(?:[^/?#\\\\]*@)?([^/?#\\\\@:\[\]]+|\[[0-9a-f:.]+\])(?::\d*)?(?=[/?#\\\\]|$)~i', $address, $host) === 1
            ? $host[1]
            : '';
    }

    private static function cut(string $text, int $maxBytes): string
    {
        return mb_strcut($text, 0, $maxBytes, 'UTF-8');
    }
}
