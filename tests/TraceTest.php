<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Laradar\Beacon\FaultLog;
use Laradar\Beacon\Recorder;
use Laradar\Beacon\Redactor;
use Laradar\Beacon\TraceContext;

beforeEach(function (): void {
    useDatabaseQueue();
    $this->enableBeacon();
});

it('gives the trace id to a job that is queued before anything was recorded', function (): void {
    $this->restartBeacon(['ignore' => 'query,cache_event,log,exception']);
    useDatabaseQueue();
    $live = null;
    Route::get('/order', function () use (&$live): string {
        Queue::push('SendReceipt');
        $live = [Context::all(), Context::allHidden()];

        return 'ordered';
    });

    $this->get('/order')->assertOk();
    $this->get('/order')->assertOk();

    $sent = DB::table('jobs')->pluck('payload')->map(tracedId(...))->all();

    expect($sent)->toHaveCount(2)
        ->and($sent[0])->toBeUuid()->not->toBe($sent[1])
        ->and($sent)->toEqualCanonicalizing(array_column(recordsOf($this->directory, 'request'), 'trace_id'))
        // Only the copy that travels has it.
        ->and($live)->toBe([[], []]);
});

it('leaves a job alone that nothing recorded has queued', function (): void {
    Queue::push('SendReceipt');

    expect(json_decode(DB::table('jobs')->value('payload'), true))->not->toHaveKey('illuminate:log:context');
});

it('keeps the trace id out of the log of the application', function (): void {
    Context::add('order', 7);
    Route::get('/order', function (): string {
        Queue::push('SendReceipt');
        Log::info('Ordered');

        return 'ordered';
    });

    $this->get('/order')->assertOk();

    expect($this->logLines())->toHaveCount(1)
        ->and($this->logLines()[0])->toContain('Ordered', '{"order":7}')
        ->not->toContain(recordsOf($this->directory, 'request')[0]['trace_id']);
});

it('does not pass on which background task this process announces', function (): void {
    Context::addHidden('laradar_task', '01981d3a-5b2c-7e10-8f6a-3c9d2e4b7a51');
    Route::get('/order', fn () => Queue::push('SendReceipt') ? 'ordered' : 'not ordered');

    $this->get('/order')->assertOk();

    $payload = json_decode(DB::table('jobs')->value('payload'), true);

    expect($payload['illuminate:log:context']['hidden'])->toHaveKey('laradar_trace_id')->not->toHaveKey('laradar_task');
});

it('takes over nothing but an id', function (mixed $received, bool $isTaken): void {
    $faults = new FaultLog("{$this->directory}/spool");
    $trace = new TraceContext(new Recorder(spoolWriter("{$this->directory}/spool"), $faults, new Redactor), $faults);

    Context::addHidden('laradar_trace_id', $received);

    expect($trace->received())->toBe($isTaken ? $received : null);
})->with([
    'an id' => ['01a2c150-1c40-7a52-8f03-6b1e94d7c2a8', true],
    'an id of another version' => ['0b6f2c1e-3d4a-4f5b-9c6d-7e8f9a0b1c2d', false],
    'an id of another variant' => ['01a2c150-1c40-7a52-cf03-6b1e94d7c2a8', false],
    'an id in capitals' => ['01A2C150-1C40-7A52-8F03-6B1E94D7C2A8', false],
    'the end of a text' => ['"}', false],
    'an id and more' => ["01a2c150-1c40-7a52-8f03-6b1e94d7c2a8\n", false],
    'a list' => [['01a2c150-1c40-7a52-8f03-6b1e94d7c2a8'], false],
    'nothing' => [null, false],
]);
