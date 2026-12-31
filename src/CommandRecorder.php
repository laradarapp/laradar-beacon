<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Symfony\Component\Console\Input\InputInterface;
use Throwable;
use WeakReference;

use function in_array;
use function intdiv;

/**
 * Records each artisan command, by its name alone.
 */
final class CommandRecorder
{
    /**
     * These only run other work, which is recorded by itself. Much of it is never over. The last one becomes the program
     * laradar-watcher, whose end the package never sees.
     */
    private const array RUNNERS = [
        'queue:work', 'queue:listen',
        'schedule:run', 'schedule:work', 'schedule:finish',
        'horizon', 'horizon:work', 'horizon:supervisor',
        'laradar:watch',
    ];

    /** @var WeakReference<InputInterface>|null What tells the current command from those it calls */
    private ?WeakReference $input = null;

    private string $name = '';

    /** On the clock that is never set. */
    private int $startedAt = 0;

    public function __construct(
        private readonly Recorder $recorder,
        private readonly FaultLog $faults,
        private readonly UserRecorder $user,
        private readonly TraceContext $trace,
        private readonly bool $isIgnored = false,
    ) {}

    public function commandStarting(CommandStarting $event): void
    {
        try {
            // A command that other work calls belongs to that work, and so does one that is called to report its failure.
            if (in_array($event->command, self::RUNNERS, true)
                || $this->recorder->isRunning()
                || $this->recorder->isEnding() && ExceptionRecorder::isReporting()) {
                return;
            }

            $this->name = CommandName::of($event->command);
            $this->startedAt = hrtime(true);
            $this->input = WeakReference::create($event->input);
            $this->recorder->start('command', $this->name, $this->trace->received(), fn () => $this->end('failed', afterFatalError: true));
        } catch (Throwable $fault) {
            $this->faults->report($fault);
        }
    }

    public function commandFinished(CommandFinished $event): void
    {
        if ($this->input?->get() !== $event->input) {
            return;
        }

        $this->input = null;
        $isSuccessful = $event->exitCode === 0;

        $this->recorder->attempt(fn () => $this->end($isSuccessful ? 'successful' : 'failed'));

        // The console kernel reports what the command threw only after this.
        $this->recorder->finish(mayReport: ! $isSuccessful);
    }

    private function end(string $outcome, bool $afterFatalError = false): void
    {
        $duration = intdiv(hrtime(true) - $this->startedAt, 1000);
        $endedAt = Recorder::now();

        if (! $this->isIgnored) {
            $this->recorder->add('command', $endedAt - $duration, [
                'duration' => $duration,
                'name' => $this->name,
                'outcome' => $outcome,
                ...$this->recorder->server(),
            ]);
        }

        $this->user->add($endedAt, $afterFatalError);
    }
}
