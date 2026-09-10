<?php

namespace Infokub\Rest\Routing;

use Infokub\Http\Request;
use Infokub\Http\Response;
use Infokub\Rest\Attribute\Body;
use Infokub\Rest\Attribute\Headers;
use Infokub\Rest\Attribute\Params;
use Infokub\Rest\Attribute\Query;
use Infokub\Rest\Validation\SchemaValidator;
use Infokub\Rest\Validation\ValidationError;
use ReflectionMethod;
use Throwable;

final class Dispatcher
{
    /**
     * @param array<string, array<ReflectionMethod>> $routes
     */
    public function __construct(
        private readonly array $routes,
    ) {
    }

    public function dispatch(Request $request): Response
    {
        try {
            $resolved = $this->resolve($request);

            if ($resolved === null) {
                return Response::asJson([
                    'error' => 'Route not found.',
                ], 404);
            }

            [$endpoint, $params] = $resolved;

            $request->setParams($params);

            $route = $endpoint
                ->getDeclaringClass()
                ->newInstance();

            $validationResponse = $this->validate(
                $endpoint,
                $route,
                $request,
            );

            if ($validationResponse !== null) {
                return $validationResponse;
            }

            $response = $endpoint->invoke(
                $route,
                $request,
            );

            if (!$response instanceof Response) {
                return Response::asJson([
                    'error' => sprintf(
                        '%s::%s must return a Response.',
                        $endpoint->getDeclaringClass()->getName(),
                        $endpoint->getName(),
                    ),
                ], 500);
            }

            return $response;
        } catch (Throwable $exception) {
            return Response::error($exception);
        }
    }

    /**
     * @return array{
     *     0: ReflectionMethod,
     *     1: array<string, string>
     * }|null
     */
    private function resolve(
        Request $request,
    ): ?array {
        foreach ($this->routes[$request->method()] ?? [] as $endpoint) {
            $routePath = $this->getRoutePath($endpoint);

            $params = $this->matchPath(
                $routePath,
                $request->path(),
            );

            if ($params !== null) {
                return [
                    $endpoint,
                    $params,
                ];
            }
        }

        return null;
    }

    /**
     * @return array<string, string>|null
     */
    private function matchPath(
        string $routePath,
        string $requestPath,
    ): ?array {
        $routeSegments = $this->splitPath($routePath);
        $requestSegments = $this->splitPath($requestPath);

        if (count($routeSegments) !== count($requestSegments)) {
            return null;
        }

        $params = [];

        foreach ($routeSegments as $index => $routeSegment) {
            $requestSegment = $requestSegments[$index];

            if (
                preg_match(
                    '/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/',
                    $routeSegment,
                    $matches,
                )
            ) {
                $params[$matches[1]] = urldecode(
                    $requestSegment,
                );

                continue;
            }

            if ($routeSegment !== $requestSegment) {
                return null;
            }
        }

        return $params;
    }

    private function getRoutePath(
        ReflectionMethod $endpoint,
    ): string {
        foreach ($endpoint->getAttributes() as $attribute) {
            $instance = $attribute->newInstance();

            if (
                property_exists($instance, 'path') &&
                is_string($instance->path)
            ) {
                return $instance->path;
            }
        }

        throw new \RuntimeException(
            sprintf(
                'Route %s::%s has no HTTP attribute.',
                $endpoint->getDeclaringClass()->getName(),
                $endpoint->getName(),
            ),
        );
    }

    private function validate(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
    ): ?Response {
        foreach ($endpoint->getAttributes() as $attribute) {
            $definition = $attribute->newInstance();

            if ($definition instanceof Body) {
                $response = $this->validateBody(
                    $definition,
                    $route,
                    $request,
                );

                if ($response !== null) {
                    return $response;
                }

                continue;
            }

            if ($definition instanceof Query) {
                $response = $this->validateSchema(
                    $definition->schema,
                    $request->query(),
                    $definition->onError,
                    $route,
                    $request,
                );

                if ($response !== null) {
                    return $response;
                }

                continue;
            }

            if ($definition instanceof Params) {
                $response = $this->validateSchema(
                    $definition->schema,
                    $request->params(),
                    $definition->onError,
                    $route,
                    $request,
                );

                if ($response !== null) {
                    return $response;
                }

                continue;
            }

            if ($definition instanceof Headers) {
                $response = $this->validateSchema(
                    $definition->schema,
                    $request->headers(),
                    $definition->onError,
                    $route,
                    $request,
                );

                if ($response !== null) {
                    return $response;
                }
            }
        }

        return null;
    }

    private function validateBody(
        Body $definition,
        object $route,
        Request $request,
    ): ?Response {
        $data = $request->post();

        if ($data === []) {
            $rawBody = $request->body();

            if ($rawBody !== null) {
                $data = json_decode(
                    $rawBody,
                    true,
                );

                if (
                    json_last_error() !== JSON_ERROR_NONE ||
                    !is_array($data)
                ) {
                    return $this->validationError(
                        new ValidationError(
                            'body',
                            'The request body must contain valid JSON.',
                        ),
                        $definition->onError,
                        $route,
                        $request,
                    );
                }
            }
        }

        return $this->validateSchema(
            $definition->schema,
            $data,
            $definition->onError,
            $route,
            $request,
        );
    }

    private function validateSchema(
        array $schema,
        array $data,
        ?string $onError,
        object $route,
        Request $request,
    ): ?Response {
        try {
            (new SchemaValidator())->validate(
                $schema,
                $data,
            );
        } catch (ValidationError $exception) {
            return $this->validationError(
                $exception,
                $onError,
                $route,
                $request,
            );
        }

        return null;
    }

    private function validationError(
        ValidationError $exception,
        ?string $onError,
        object $route,
        Request $request,
    ): Response {
        if ($onError !== null) {
            $handler = $this->resolveHandler(
                $onError,
                $route,
            );

            $response = $handler(
                $exception,
                $request,
            );

            if (!$response instanceof Response) {
                throw new \RuntimeException(
                    sprintf(
                        'Validation error handler "%s" must return a Response.',
                        $onError,
                    ),
                );
            }

            return $response;
        }

        return Response::asJson([
            'error' => $exception->reason,
            'field' => $exception->field,
        ], 400);
    }

    private function resolveHandler(
        string $handler,
        object $route,
    ): callable {
        if (is_callable($handler)) {
            return $handler;
        }

        if (is_callable([$route, $handler])) {
            return [$route, $handler];
        }

        throw new \RuntimeException(
            sprintf(
                'Validation error handler "%s" is not callable.',
                $handler,
            ),
        );
    }

    /**
     * @return array<string>
     */
    private function splitPath(
        string $path,
    ): array {
        $path = trim($path, '/');

        if ($path === '') {
            return [];
        }

        return explode('/', $path);
    }
}