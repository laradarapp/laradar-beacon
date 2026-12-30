<?php

declare(strict_types=1);

namespace Laradar\Beacon;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

use function in_array;

/**
 * What a `request` record says about the request itself. Nothing in it is a value sent by the client.
 */
final readonly class RequestRecord
{
    private const array STANDARD_METHODS = [
        'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE',
    ];

    private const int MAX_DOMAIN_BYTES = 255;

    private const int MAX_PATH_BYTES = 2048;

    /**
     * @param  string  $domain  The route's own domain pattern, or empty
     * @param  string  $path  The route pattern, or empty when no route matched
     */
    private function __construct(
        private string $method,
        private string $domain,
        private string $path,
    ) {}

    public static function of(Request $request, Router $router): self
    {
        $route = self::route($request, $router);

        return new self(
            method: self::method($request),
            domain: $route?->getDomain() ?? '',
            path: $route instanceof Route ? '/'.ltrim($route->uri(), '/') : '',
        );
    }

    /**
     * Such as `GET /products/{product}`. Empty when no route matched.
     */
    public function name(): string
    {
        return $this->path === '' ? '' : "{$this->method} {$this->path}";
    }

    /**
     * The type's own fields, in the order of the format specification.
     *
     * @param  int  $duration  Microseconds from the start until the response was ready
     * @param  string  $user  Id of the signed-in user, or empty for a guest
     * @return array<string, int|string>
     */
    public function fields(int $duration, int $status, string $user): array
    {
        return [
            'duration' => $duration,
            'method' => $this->method,
            'domain' => Text::clean($this->domain, self::MAX_DOMAIN_BYTES),
            'path' => Text::clean($this->path, self::MAX_PATH_BYTES),
            'status' => $status,
            ...($user === '' ? [] : ['user' => $user]),
        ];
    }

    /**
     * The route the application registered for the request, if there is one.
     *
     * When a URL only answers to other methods, Laravel replies to OPTIONS through a route it makes up
     * on the spot, with the raw path as its pattern. Such a route responds to OPTIONS alone and is not
     * in the collection. Patterns are compared, because cached routes are not always the same objects.
     */
    private static function route(Request $request, Router $router): ?Route
    {
        $route = $request->route();

        if (! $route instanceof Route || $route->methods() !== ['OPTIONS']) {
            return $route instanceof Route ? $route : null;
        }

        foreach ($router->getRoutes()->get('OPTIONS') as $registered) {
            if ($registered->uri() === $route->uri() && $registered->getDomain() === $route->getDomain()) {
                return $route;
            }
        }

        return null;
    }

    /**
     * `_method` and `X-HTTP-Method-Override` let a body or header value into the request's method,
     * so only a well-known one is taken from there.
     */
    private static function method(Request $request): string
    {
        $method = $request->getMethod();

        return in_array($method, self::STANDARD_METHODS, true) ? $method : $request->getRealMethod();
    }
}
