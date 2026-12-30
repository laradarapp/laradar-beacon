<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Laradar\Beacon\Location;

/**
 * The exception that this file of the application throws.
 */
function thrownBy(string $file): Throwable
{
    try {
        (require $file)();
    } catch (Throwable $exception) {
        return $exception;
    }
}

it('finds the line of the application that made a query', function (): void {
    useDatabase();
    $base = $this->useApplicationFiles(['app/Orders.php' => <<<'PHP'
        use Illuminate\Support\Facades\DB;

        return fn () => DB::select('select * from missing');
        PHP]);

    $exception = thrownBy("{$base}/app/Orders.php");

    expect($exception)->toBeInstanceOf(QueryException::class)
        ->and((array) Location::of($exception))->toBe(['file' => 'app/Orders.php', 'line' => 4]);
});

it('gives the same path for an application behind a link', function (): void {
    $base = $this->useApplicationFiles(['app/Orders.php' => "return fn () => throw new Exception;\n"]);
    symlink($base, "{$this->directory}/current");
    $exceptions = [thrownBy("{$base}/app/Orders.php"), thrownBy("{$this->directory}/current/app/Orders.php")];
    $locations = [];

    foreach ([$base, realpath($base), "{$this->directory}/current"] as $path) {
        $this->app->setBasePath($path);
        array_push($locations, ...array_map(fn (Throwable $exception): array => (array) Location::of($exception), $exceptions));
    }

    expect(array_unique($locations, SORT_REGULAR))->toBe([['file' => 'app/Orders.php', 'line' => 2]]);
});

it('records only the name of a file outside the application', function (): void {
    $this->useApplicationFiles([]);

    expect((array) Location::of(new Exception))->toBe(['file' => 'LocationTest.php', 'line' => __LINE__]);
});

it('keeps the throw site when the application has no frame', function (string $entry): void {
    $base = "{$this->directory}/release";
    $autoload = var_export(dirname(__DIR__).'/vendor/autoload.php', true);

    foreach (['', '/vendor', '/public'] as $directory) {
        mkdir("{$base}{$directory}");
    }

    file_put_contents("{$base}/vendor/Library.php", "<?php\n\nreturn fn () => throw new Exception;\n");
    file_put_contents("{$base}/{$entry}", <<<PHP
        <?php

        require {$autoload};

        new Illuminate\Foundation\Application(dirname(__FILE__, substr_count('{$entry}', '/') + 1));

        try {
            (require base_path('vendor/Library.php'))();
        } catch (Exception \$exception) {
            echo json_encode([
                Laradar\Beacon\Location::of(\$exception),
                array_map('basename', array_column(\$exception->getTrace(), 'file')),
            ]);
        }
        PHP);

    expect(json_decode(shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg("{$base}/{$entry}")), true))
        ->toBe([['file' => 'vendor/Library.php', 'line' => 3], [basename($entry)]]);
})->with(['public/index.php', 'public/admin.php', 'artisan']);

it('keeps a directory that is named like the path of the application', function (): void {
    $this->app->setBasePath('/app');
    $exception = new RuntimeException;
    (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, '/app/src/app/Orders.php');

    expect(Location::of($exception)->file)->toBe('src/app/Orders.php');
});

it('has a fixed name for code without a file', function (): void {
    $exception = new RuntimeException;
    (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, "laravel-serializable-closure://function () {\n    'marker';\n}");
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, [['file' => base_path('vendor/Library.php'), 'line' => 7]]);

    expect(Location::of($exception)->file)->toBe('closure');
});
