<?php

declare(strict_types=1);

namespace Infokub\Rest\Routing;

use Infokub\Http\Request;
use Infokub\Http\Response;
use Infokub\Rest\Attribute\Bearer;
use Infokub\Rest\Attribute\Body;
use Infokub\Rest\Attribute\Headers;
use Infokub\Rest\Attribute\Params;
use Infokub\Rest\Attribute\Query;
use Infokub\Rest\Validation\Field;
use Infokub\Rest\Validation\SchemaValidator;
use Infokub\Rest\Validation\ValidationError;
use ReflectionMethod;
use RuntimeException;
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

            /*
             * Authentication is optional.
             *
             * No #[Bearer] means public endpoint.
             */
            $response = $this->authenticate(
                $endpoint,
                $route,
                $request,
            );

            if ($response !== null) {
                return $response;
            }

            /*
             * Data validation happens only after authentication.
             */
            $response = $this->validate(
                $endpoint,
                $route,
                $request,
            );

            if ($response !== null) {
                return $response;
            }

            /*
             * Execute endpoint.
             */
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
     * Resolve the endpoint matching the request.
     *
     * @return array{
     *     0: ReflectionMethod,
     *     1: array<string, string>
     * }|null
     */
    private function resolve(Request $request): ?array
    {
        foreach (
            $this->routes[$request->method()] ?? []
            as $endpoint
        ) {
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
     * Authenticate the request when the endpoint declares #[Bearer].
     *
     * No Bearer attribute means no authentication is required.
     */
    private function authenticate(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
    ): ?Response {
        $attributes = $endpoint->getAttributes(Bearer::class);

        if ($attributes === []) {
            return null;
        }

        if (count($attributes) > 1) {
            throw new RuntimeException(
                sprintf(
                    '%s::%s cannot declare multiple Bearer attributes.',
                    $endpoint->getDeclaringClass()->getName(),
                    $endpoint->getName(),
                ),
            );
        }

        /** @var Bearer $definition */
        $definition = $attributes[0]->newInstance();

        $handler = $this->resolveHandler(
            $definition->handler,
            $route,
        );

        $authenticated = $handler($request);

        if (!is_bool($authenticated)) {
            throw new RuntimeException(
                sprintf(
                    'Bearer handler "%s" must return bool.',
                    $definition->handler,
                ),
            );
        }

        if ($authenticated) {
            return null;
        }

        return $this->authenticationError(
            $definition,
            $route,
            $request,
        );
    }

    /**
     * Handle a failed Bearer authentication.
     */
    private function authenticationError(
        Bearer $definition,
        object $route,
        Request $request,
    ): Response {
        if ($definition->onError === null) {
            return Response::asJson([
                'error' => 'Unauthorized.',
            ], 401);
        }

        $handler = $this->resolveHandler(
            $definition->onError,
            $route,
        );

        $response = $handler($request);

        if (!$response instanceof Response) {
            throw new RuntimeException(
                sprintf(
                    'Bearer onError handler "%s" must return a Response.',
                    $definition->onError,
                ),
            );
        }

        return $response;
    }

    /**
     * Validate endpoint input attributes.
     *
     * Bearer authentication is deliberately not handled here.
     */
    private function validate(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
    ): ?Response {
        $response = $this->validateBodies(
            $endpoint,
            $route,
            $request,
        );

        if ($response !== null) {
            return $response;
        }

        $response = $this->validateQueries(
            $endpoint,
            $route,
            $request,
        );

        if ($response !== null) {
            return $response;
        }

        $response = $this->validateParams(
            $endpoint,
            $route,
            $request,
        );

        if ($response !== null) {
            return $response;
        }

        return $this->validateHeaders(
            $endpoint,
            $route,
            $request,
        );
    }

    private function validateBodies(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
    ): ?Response {
        foreach ($endpoint->getAttributes(Body::class) as $attribute) {
            /** @var Body $definition */
            $definition = $attribute->newInstance();

            try {
                $this->validateBody(
                    $definition,
                    $request,
                );
            } catch (ValidationError $exception) {
                return $this->validationError(
                    $definition->onError,
                    $route,
                    $request,
                    $exception,
                );
            }
        }

        return null;
    }

    private function validateQueries(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
    ): ?Response {
        foreach ($endpoint->getAttributes(Query::class) as $attribute) {
            /** @var Query $definition */
            $definition = $attribute->newInstance();

            try {
                $this->validateSchema(
                    $definition->schema,
                    $request->query(),
                );
            } catch (ValidationError $exception) {
                return $this->validationError(
                    $definition->onError,
                    $route,
                    $request,
                    $exception,
                );
            }
        }

        return null;
    }

    private function validateParams(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
    ): ?Response {
        foreach ($endpoint->getAttributes(Params::class) as $attribute) {
            /** @var Params $definition */
            $definition = $attribute->newInstance();

            try {
                $this->validateSchema(
                    $definition->schema,
                    $request->params(),
                );
            } catch (ValidationError $exception) {
                return $this->validationError(
                    $definition->onError,
                    $route,
                    $request,
                    $exception,
                );
            }
        }

        return null;
    }

    private function validateHeaders(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
    ): ?Response {
        foreach ($endpoint->getAttributes(Headers::class) as $attribute) {
            /** @var Headers $definition */
            $definition = $attribute->newInstance();

            try {
                $this->validateSchema(
                    $definition->schema,
                    $request->headers(),
                );
            } catch (ValidationError $exception) {
                return $this->validationError(
                    $definition->onError,
                    $route,
                    $request,
                    $exception,
                );
            }
        }

        return null;
    }

    private function validateBody(
        Body $definition,
        Request $request,
    ): void {
        $body = $request->body();

        if (is_string($body)) {
            $decoded = json_decode(
                $body,
                true,
            );

            if (
                json_last_error() === JSON_ERROR_NONE
                && is_array($decoded)
            ) {
                $body = $decoded;
            }
        }

        if (!is_array($body)) {
            $body = $request->post();
        }

        $this->validateSchema(
            $definition->schema,
            $body,
        );
    }

    /**
     * @param array<string, Field> $schema
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function validateSchema(
        array $schema,
        array $data,
    ): array {
        return (new SchemaValidator())->validate(
            $schema,
            $data,
        );
    }

    private function validationError(
        ?string $handler,
        object $route,
        Request $request,
        ValidationError $exception,
    ): Response {
        if ($handler === null) {
            return $this->defaultValidationError(
                $exception,
            );
        }

        $callable = $this->resolveHandler(
            $handler,
            $route,
        );

        $response = $callable(
            $exception,
            $request,
        );

        if (!$response instanceof Response) {
            throw new RuntimeException(
                sprintf(
                    'Validation onError handler "%s" must return a Response.',
                    $handler,
                ),
            );
        }

        return $response;
    }

    private function resolveHandler(
        string $handler,
        object $route,
    ): callable {
        /*
         * Static callable:
         *
         * App::class . '::authUser'
         */
        if (is_callable($handler)) {
            return $handler;
        }

        /*
         * Method on the Route instance:
         *
         * onError: 'handleValidationError'
         */
        if (is_callable([$route, $handler])) {
            return [$route, $handler];
        }

        throw new RuntimeException(
            sprintf(
                'Handler "%s" is not callable.',
                $handler,
            ),
        );
    }

    private function defaultValidationError(
        ValidationError $exception,
    ): Response {
        return Response::asJson([
            'error' => 'Validation failed.',
            'field' => $exception->field,
            'reason' => $exception->reason,
        ], 400);
    }

    private function getRoutePath(
        ReflectionMethod $endpoint,
    ): string {
        foreach ($endpoint->getAttributes() as $attribute) {
            $instance = $attribute->newInstance();

            if (
                property_exists($instance, 'path')
                && is_string($instance->path)
            ) {
                return $instance->path;
            }
        }

        throw new RuntimeException(
            sprintf(
                'Route %s::%s has no HTTP attribute.',
                $endpoint->getDeclaringClass()->getName(),
                $endpoint->getName(),
            ),
        );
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

    /**
     * @return array<int, string>
     */
    private function splitPath(string $path): array
    {
        $path = trim($path, '/');

        if ($path === '') {
            return [];
        }

        return explode('/', $path);
    }
}