<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Laradar\Beacon\Redactor;

it('replaces the whole value of a secret key', function (array $context, array $expected): void {
    expect((new Redactor(['iban', 'contraseña']))->redact($context))->toBe($expected);
})->with([
    'depth one' => [['password' => 'marker', 'user' => 7], ['password' => '[redacted]', 'user' => 7]],
    'part of the name in any case' => [
        ['X-Csrf-TOKEN' => 'marker', 'Card_Number' => 'marker', 'discard' => 'marker'],
        ['X-Csrf-TOKEN' => '[redacted]', 'Card_Number' => '[redacted]', 'discard' => '[redacted]'],
    ],
    'depth five' => [
        ['a' => ['b' => ['c' => ['d' => ['password' => 'marker']]]]],
        ['a' => ['b' => ['c' => ['d' => ['password' => '[redacted]']]]]],
    ],
    'in a list' => [[['password' => 'marker'], ['password' => null]], [['password' => '[redacted]'], ['password' => '[redacted]']]],
    'a dotted key' => [['user.password' => 'marker'], ['user.password' => '[redacted]']],
    'an array under a configured name' => [
        ['payment' => ['IBAN' => ['number' => 'marker', 'bank' => ['marker']]]],
        ['payment' => ['IBAN' => '[redacted]']],
    ],
    'a configured name with other letters' => [['CONTRASEÑA' => 'marker'], ['CONTRASEÑA' => '[redacted]']],
    'a url as the name' => [['https://example.com/?token' => 'marker'], ['https://example.com/[redacted]' => '[redacted]']],
    'invalid bytes in the name' => [["password\xB1" => 'marker'], ['password?' => '[redacted]']],
]);

it('knows the default names', function (string $name): void {
    expect((new Redactor)->redact([$name => 'marker', 'iban' => 'kept']))->toBe([$name => '[redacted]', 'iban' => 'kept']);
})->with([
    'password', 'passwd', 'secret', 'token', 'authorization', 'cookie', 'signature', 'api_key', 'api-key', 'apikey', 'card', 'cvv', 'cvc', 'ssn',
    'pwd', 'db_pwd', 'passphrase', 'private_key', 'private-key', 'privateKey', 'AWS_ACCESS_KEY_ID', 'access-key', 'accessKey',
    'credential', 'credentials', 'bearer', 'bearer_value', '_csrf', 'csrfValue',
    'pass', 'PASS', 'db_pass', 'smtp-pass', 'dbPass', 'user.pass',
    'otp', 'OTP', 'otp_code', 'user_otp', 'otpCode', 'userOtp',
    'pass1', 'dbPass2', 'pass_hash', 'passHash', 'DBPass', 'DBPASS', 'dbpass',
    'OTPCode', 'SMSOtp', 'totp', 'totp_secret_id', 'totpCode', 'userTotp', 'TOTP',
    'session', 'Session', 'shop_session', 'session_id', 'session-id', 'sessionId', 'userSession',
    'session_key', 'sessionKey', 'PHPSESSID', 'sessid',
    'user_ssn', 'userSsn', 'userSSN', 'SSN', 'ssn_last4', 'ssnNumber', 'userssn', 'ssnlast4',
    'cardNumber', 'credit_card', 'creditcardnumber',
]);

it('keeps ordinary names that only look like secret ones', function (string $name): void {
    expect((new Redactor)->redact([$name => 'kept']))->toBe([$name => 'kept']);
})->with([
    'passed', 'passenger', 'passport', 'bypass', 'compass', 'pass_rate', 'passCount', 'tests_passed',
    'footprint', 'spotPrice', 'hotplug', 'options',
    'sessions', 'session_count', 'session_duration', 'possession', 'sessionType',
    'BYPASS', 'COMPASS', 'pass_count', 'pass1_rate', 'passable', 'session_keys',
    'laptop', 'autotopup', 'desktopCode',
    'classname', 'className', 'ClassName', 'class_name', 'businessName', 'processNumber', 'accessNotes', 'CLASSNAME',
    'accessed_at', 'private', 'key', 'cwd',
]);

it('turns every value into a plain one', function (mixed $value, mixed $expected): void {
    $value = $value instanceof Closure ? $value() : $value;

    expect((new Redactor)->redact(['value' => $value])['value'])->toBe($expected);
})->with([
    'text' => ['Zoë', 'Zoë'],
    'whole number' => [7, 7],
    'fraction' => [129.5, 129.5],
    'boolean' => [false, false],
    'null' => [null, null],
    'not a number' => [NAN, 'NAN'],
    'infinite' => [INF, 'INF'],
    'negative infinite' => [-INF, '-INF'],
    'url' => ['https://example.com/marker', 'https://example.com/[redacted]'],
    'date' => [fn () => new DateTimeImmutable('2026-12-30 12:00:00.5', new DateTimeZone('UTC')), '2026-12-30T12:00:00.500000+00:00'],
    'date class that throws' => [fn () => new class('2026-12-30', 'UTC') extends Carbon
    {
        public function format(string $format): string
        {
            throw new LogicException;
        }
    }, '2026-12-30T00:00:00.000000+00:00'],
    'enum with a value' => [fn () => BackedSample::First, 'first value'],
    'enum with a number' => [fn () => NumberSample::First, 1],
    'enum' => [fn () => PlainSample::First, 'First'],
    'object that throws' => [fn () => new class implements JsonSerializable, Stringable
    {
        public string $data = 'marker';

        public function __toString(): string
        {
            throw new LogicException;
        }

        public function jsonSerialize(): never
        {
            throw new LogicException;
        }
    }, 'JsonSerializable@anonymous'],
    'plain object' => [fn () => (object) ['password' => 'marker'], 'stdClass'],
    'closure' => [fn () => fn () => 'marker', 'Closure'],
    'resource' => [fn () => STDIN, 'resource (stream)'],
]);

it('writes an exception as its class, message and location', function (): void {
    $this->useApplicationFiles([]);
    $exception = new RuntimeException('Failed at https://example.com/marker', previous: new LogicException('marker'));
    $line = __LINE__ - 1;

    expect((new Redactor)->redact(['exception' => $exception]))->toBe(['exception' => [
        'class' => 'RuntimeException',
        'message' => 'Failed at https://example.com/[redacted]',
        'file' => 'RedactorTest.php',
        'line' => $line,
    ]]);
});

it('writes a query error without its values', function (): void {
    $error = new QueryException('pgsql', 'select ?', ['marker'], new PDOException('marker'));

    expect((new Redactor)->redact([$error, new RuntimeException('marker', previous: $error)]))
        ->sequence(
            fn ($exception) => $exception->message->toBe('SQLSTATE[0] select ?'),
            fn ($exception) => $exception->message->toBe('SQLSTATE[0] select ?'),
        );
});

it('stops at eight levels', function (): void {
    $context = ['level' => 1];
    $context['self'] = &$context;

    $redacted = (new Redactor)->redact($context);

    foreach (range(1, 8) as $level) {
        expect($redacted['level'])->toBe(1);
        $redacted = $redacted['self'];
    }

    expect($redacted)->toBe('[too deep]');
});

enum BackedSample: string
{
    case First = 'first value';
}

enum NumberSample: int
{
    case First = 1;
}

enum PlainSample
{
    case First;
}

it('gives the same answer for a name it remembers', function (): void {
    $redactor = new Redactor(['iban']);
    $context = ['Token' => 'marker', 'IBAN' => 'marker', 'user' => ['token' => 'marker', 'user' => 7], 'a/b' => 1];
    $expected = ['Token' => '[redacted]', 'IBAN' => '[redacted]', 'user' => ['token' => '[redacted]', 'user' => 7], 'a/b' => 1];

    expect($redactor->redact($context))->toBe($expected)
        ->and($redactor->redact($context))->toBe($expected)
        ->and(rememberedNames($redactor))->toBe(['Token' => true, 'IBAN' => true, 'user' => false, 'token' => true]);

    $redactor->forget();

    expect(rememberedNames($redactor))->toBe([])
        ->and($redactor->redact($context))->toBe($expected);
});

it('remembers few names, and no long ones', function (): void {
    $redactor = new Redactor;
    $redactor->redact([str_repeat('x', 65) => 1]);

    expect(rememberedNames($redactor))->toBe([]);

    $redactor->redact(array_fill_keys(array_map(fn (int $number): string => "key {$number}", range(1, 600)), 1));

    expect(rememberedNames($redactor))->toHaveCount(500)
        ->and($redactor->redact(['key 600' => 1, 'last token' => 'marker']))->toBe(['key 600' => 1, 'last token' => '[redacted]']);
});

it('counts each context by itself', function (): void {
    $redactor = new Redactor;
    $redactor->redact(['text' => str_repeat('x', 100_000)]);

    expect($redactor->bytes())->toBeGreaterThan(100_000)
        ->and($redactor->redact(['token' => 'marker', 'a' => ['b']]))->toBe(['token' => '[redacted]', 'a' => ['b']])
        ->and($redactor->bytes())->toBeLessThanOrEqual(strlen('{"token":"[redacted]","a":["b"]}'))
        ->and($redactor->redact(['text' => 'x']))->toBe(['text' => 'x'])
        ->and($redactor->bytes())->toBe(strlen('{"text":"x"}'));
});
