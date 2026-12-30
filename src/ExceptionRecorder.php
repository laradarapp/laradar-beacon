<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Queue\Worker;
use Illuminate\Routing\Pipeline;
use Throwable;

/**
 * Records each exception that the application reports.
 */
final readonly class ExceptionRecorder
{
    public const int MAX_MESSAGE_BYTES = 8192;

    private const int MAX_CLASS_BYTES = 512;

    /**
     * What reports an exception that nothing in the application caught.
     */
    private const array FRAMEWORK_REPORTERS = [
        Kernel::class, Pipeline::class, ConsoleKernel::class, Worker::class,
        ScheduleRunCommand::class, HandleExceptions::class,
    ];

    public function __construct(
        private Recorder $recorder,
        private FaultLog $faults,
        private UserRecorder $user,
    ) {}

    /**
     * Called by the exception handler. Returns nothing, so that reporting continues.
     */
    public function exceptionReported(Throwable $exception): void
    {
        try {
            if (! $this->recorder->isRecording()) {
                return;
            }

            $location = Location::of($exception);
            $user = $this->user->id();

            $this->recorder->add('exception', Recorder::now(), [
                // Unlike the class name, this has no path in it for an anonymous class.
                'class' => Text::identifier(get_debug_type($exception), self::MAX_CLASS_BYTES),
                'message' => Text::message($exception, self::MAX_MESSAGE_BYTES),
                'file' => $location->file,
                'line' => $location->line,
                'handled' => $this->isHandled(),
                ...($user === '' ? [] : ['user' => $user]),
            ]);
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
