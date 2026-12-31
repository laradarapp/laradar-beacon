<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Closure;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Queue\Worker;
use Illuminate\Routing\Pipeline;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;
use WeakReference;

use function substr;

/**
 * Records each exception that the application reports.
 */
final class ExceptionRecorder
{
    public const int MAX_MESSAGE_BYTES = 8192;

    public const int MAX_CLASS_BYTES = 512;

    /**
     * What reports an exception that nothing in the application caught.
     */
    private const array FRAMEWORK_REPORTERS = [
        Kernel::class, Pipeline::class, ConsoleKernel::class, Worker::class,
        ScheduleRunCommand::class, HandleExceptions::class,
    ];

    /** @var WeakReference<Throwable>|null The last exception that was reported */
    private ?WeakReference $reported = null;

    /** Who got it first. */
    private ?stdClass $listener = null;

    public function __construct(
        private readonly Recorder $recorder,
        private readonly FaultLog $faults,
        private readonly UserRecorder $user,
    ) {}

    /**
     * Whether the caller is part of what an exception handler does to report an exception.
     */
    public static function isReporting(): bool
    {
        return array_any(
            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
            fn (array $frame): bool => $frame['function'] === 'report' && is_a($frame['class'] ?? '', ExceptionHandler::class, true),
        );
    }

    /**
     * Whether the log line that is being written is the one that ends the report of an exception. The application's own
     * callbacks come before it, and may write lines and report other exceptions themselves.
     */
    public static function isLastLine(): bool
    {
        $isLogger = false;
        $lines = 0;
        $reports = 0;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';

            if ($frame['function'] === 'reportThrowable' && is_a($class, ExceptionHandler::class, true)) {
                $reports++;
                $lines += (int) $isLogger;
            }

            $isLogger = is_a($class, LoggerInterface::class, true);
        }

        return $reports === 1 && $lines === 1;
    }

    /**
     * What an exception handler calls for each exception that it reports. It returns nothing, so that reporting continues.
     *
     * One handler may have several of these, and an application may report an exception more than once. When another
     * listener than the last one gets the same exception, it is still the same report.
     *
     * @return Closure(Throwable): void
     */
    public function listener(): Closure
    {
        $listener = new stdClass;

        return function (Throwable $exception) use ($listener): void {
            if ($this->reported?->get() === $exception && $this->listener !== $listener) {
                return;
            }

            $this->reported = WeakReference::create($exception);
            $this->listener = $listener;
            $this->exceptionReported($exception);
        };
    }

    private function exceptionReported(Throwable $exception): void
    {
        try {
            if (! $this->recorder->isRecording()) {
                return;
            }

            $location = Location::of($exception);
            $user = $this->user->id();

            $fields = Recorder::encode([
                // Unlike the class name, this has no path in it for an anonymous class.
                'class' => Text::identifier(get_debug_type($exception), self::MAX_CLASS_BYTES),
                'message' => Text::message($exception, self::MAX_MESSAGE_BYTES),
                'file' => $location->file,
                'line' => $location->line,
                'handled' => $this->isHandled(),
                ...($user === '' ? [] : ['user' => $user]),
            ]);
            // A fault in it is no reason to lose the exception.
            $this->recorder->attempt(function () use ($exception, &$fields): void {
                $fields = substr($fields, 0, -1).',"frames":'.StackFrames::of($exception).'}';
            });

            $this->recorder->add('exception', Recorder::now(), $fields);
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    /**
     * Whether something other than the framework itself called the report() method of the exception handler.
     */
    private function isHandled(): bool
    {
        $reported = false;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';

            // An application's own handler may call that of the framework, so there can be several in a row.
            if ($frame['function'] === 'report' && is_a($class, ExceptionHandler::class, true)) {
                $reported = true;
            } elseif ($reported) {
                return ! array_any(self::FRAMEWORK_REPORTERS, fn (string $reporter): bool => is_a($class, $reporter, true));
            }
        }

        return true;
    }
}
