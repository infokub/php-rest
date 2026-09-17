<?php

declare(strict_types=1);

namespace Infokub\Rest\Routing;

use Infokub\Http\Request;
use Infokub\Http\Response;
use Infokub\Rest\Attribute\Bearer;
use Infokub\Rest\Attribute\Body;
use Infokub\Rest\Attribute\DELETE;
use Infokub\Rest\Attribute\GET;
use Infokub\Rest\Attribute\Headers;
use Infokub\Rest\Attribute\Params;
use Infokub\Rest\Attribute\PATCH;
use Infokub\Rest\Attribute\POST;
use Infokub\Rest\Attribute\Query;
use Infokub\Rest\Attribute\PUT;
use Infokub\Rest\Validation\Field;
use Infokub\Rest\Validation\SchemaValidator;
use Infokub\Rest\Validation\ValidationError;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Throwable;

final class Dispatcher
{
    /**
     * @param array<string, array<int, ReflectionMethod>> $routes
     */
    public function __construct(
        private readonly array $routes,
        private readonly SchemaValidator $schemaValidator = new SchemaValidator(),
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

            $route = $endpoint->getDeclaringClass()->newInstance();

            $authenticationResponse = $this->authenticate(
                $endpoint,
                $route,
                $request,
            );

            if ($authenticationResponse !== null) {
                return $authenticationResponse;
            }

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
                throw new RuntimeException(
                    sprintf(
                        '%s::%s must return an instance of %s.',
                        $endpoint->getDeclaringClass()->getName(),
                        $endpoint->getName(),
                        Response::class,
                    ),
                );
            }

            return $response;
        } catch (Throwable $exception) {
            return Response::error($exception);
        }
    }

    /**
     * Resolve the first route whose path matches and whose
     * path parameters also pass validation.
     *
     * Query, Body and Headers are deliberately not involved
     * in route resolution.
     *
     * @return array{ReflectionMethod, array<string, string>}|null
     */
    private function resolve(
        Request $request,
    ): ?array {
        $method = strtoupper($request->method());

        foreach ($this->routes[$method] ?? [] as $endpoint) {
            $routePath = $this->getRoutePath($endpoint);

            $matches = $this->matchPath(
                $routePath,
                $request->path(),
            );

            if ($matches === null) {
                continue;
            }

            $route = $endpoint->getDeclaringClass()->newInstance();

            foreach ($matches as $params) {
                if (!$this->matchParams(
                    $endpoint,
                    $route,
                    $request,
                    $params,
                )) {
                    continue;
                }

                return [
                    $endpoint,
                    $params,
                ];
            }
        }

        return null;
    }

    private function getRoutePath(
        ReflectionMethod $endpoint,
    ): string {
        $attributes = [
            ...$endpoint->getAttributes(GET::class),
            ...$endpoint->getAttributes(POST::class),
            ...$endpoint->getAttributes(PUT::class),
            ...$endpoint->getAttributes(PATCH::class),
            ...$endpoint->getAttributes(DELETE::class),
        ];

        if ($attributes === []) {
            throw new RuntimeException(
                sprintf(
                    '%s::%s does not declare an HTTP route attribute.',
                    $endpoint->getDeclaringClass()->getName(),
                    $endpoint->getName(),
                ),
            );
        }

        if (count($attributes) > 1) {
            throw new RuntimeException(
                sprintf(
                    '%s::%s declares multiple HTTP route attributes.',
                    $endpoint->getDeclaringClass()->getName(),
                    $endpoint->getName(),
                ),
            );
        }

        $attribute = $attributes[0]->newInstance();

        return $attribute->path;
    }

    /**
     * Test the route parameters without producing a validation response.
     *
     * A structurally matching route whose parameters are invalid must not
     * prevent a later, more specific route from being tested.
     *
     * @param array<string, string> $params
     */
    private function matchParams(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
        array $params,
    ): bool {
        $attributes = $endpoint->getAttributes(
            Params::class,
        );

        if ($attributes === []) {
            return true;
        }

        $request->setParams($params);

        foreach ($attributes as $attribute) {
            /** @var Params $definition */
            $definition = $attribute->newInstance();

            try {
                $schema = $this->resolveSchema(
                    $definition->schema,
                    $route,
                    $request,
                );

                $this->schemaValidator->validate(
                    $schema,
                    $params,
                );
            } catch (ValidationError) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return every structurally possible parameter mapping for the route.
     *
     * A route parameter may consume one request segment or zero request
     * segments. Whether omission is actually allowed is determined later
     * by the Params schema.
     *
     * @return array<int, array<string, string>>|null
     */
    private function matchPath(
        string $routePath,
        string $requestPath,
    ): ?array {
        $routeSegments = $this->splitPath($routePath);

        /*
         * Request::path() contains only the path in normal operation, but
         * route resolution must not accidentally treat a query string as
         * part of the final path segment.
         */
        $requestPath = parse_url(
            $requestPath,
            PHP_URL_PATH,
        );

        if (!is_string($requestPath)) {
            return null;
        }

        $requestSegments = $this->splitPath($requestPath);

        $matches = [];

        $this->matchPathSegments(
            $routeSegments,
            $requestSegments,
            0,
            0,
            [],
            $matches,
        );

        return $matches === []
            ? null
            : $matches;
    }

    /**
     * @param array<int, string> $routeSegments
     * @param array<int, string> $requestSegments
     * @param array<string, string> $params
     * @param array<int, array<string, string>> $matches
     */
    private function matchPathSegments(
        array $routeSegments,
        array $requestSegments,
        int $routeIndex,
        int $requestIndex,
        array $params,
        array &$matches,
    ): void {
        if ($routeIndex === count($routeSegments)) {
            if ($requestIndex === count($requestSegments)) {
                $matches[] = $params;
            }

            return;
        }

        $routeSegment = $routeSegments[$routeIndex];

        $isParameter = (
            str_starts_with($routeSegment, '{') &&
            str_ends_with($routeSegment, '}')
        );

        if ($isParameter) {
            $name = substr(
                $routeSegment,
                1,
                -1,
            );

            if ($name === '') {
                return;
            }

            /*
             * First try consuming a request segment. This preserves the
             * normal interpretation of a parameter whenever possible.
             */
            if ($requestIndex < count($requestSegments)) {
                $nextParams = $params;

                $nextParams[$name] = urldecode(
                    $requestSegments[$requestIndex],
                );

                $this->matchPathSegments(
                    $routeSegments,
                    $requestSegments,
                    $routeIndex + 1,
                    $requestIndex + 1,
                    $nextParams,
                    $matches,
                );
            }

            /*
             * A parameter may also be omitted regardless of its position.
             * Params validation decides whether omission is valid for the
             * endpoint's schema.
             */
            $this->matchPathSegments(
                $routeSegments,
                $requestSegments,
                $routeIndex + 1,
                $requestIndex,
                $params,
                $matches,
            );

            return;
        }

        if ($requestIndex >= count($requestSegments)) {
            return;
        }

        if ($routeSegment !== $requestSegments[$requestIndex]) {
            return;
        }

        $this->matchPathSegments(
            $routeSegments,
            $requestSegments,
            $routeIndex + 1,
            $requestIndex + 1,
            $params,
            $matches,
        );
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

    private function authenticate(
        ReflectionMethod $endpoint,
        object $route,
        Request $request,
    ): ?Response {
        $attributes = $endpoint->getAttributes(
            Bearer::class,
        );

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
        $attributes = $endpoint->getAttributes(
            Body::class,
        );

        foreach ($attributes as $attribute) {
            /** @var Body $definition */
            $definition = $attribute->newInstance();

            $body = $request->body();

            if (is_string($body)) {
                $decoded = json_decode(
                    $body,
                    true,
                );

                if (json_last_error() === JSON_ERROR_NONE) {
                    $body = $decoded;
                }
            }

            if (!is_array($body)) {
                $body = $request->post();
            }

            try {
                $schema = $this->resolveSchema(
                    $definition->schema,
                    $route,
                    $request,
                );

                $this->schemaValidator->validate(
                    $schema,
                    $body,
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
        $attributes = $endpoint->getAttributes(
            Query::class,
        );

        foreach ($attributes as $attribute) {
            /** @var Query $definition */
            $definition = $attribute->newInstance();

            try {
                $schema = $this->resolveSchema(
                    $definition->schema,
                    $route,
                    $request,
                );

                $this->schemaValidator->validate(
                    $schema,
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
        $attributes = $endpoint->getAttributes(
            Params::class,
        );

        foreach ($attributes as $attribute) {
            /** @var Params $definition */
            $definition = $attribute->newInstance();

            try {
                $schema = $this->resolveSchema(
                    $definition->schema,
                    $route,
                    $request,
                );

                $this->schemaValidator->validate(
                    $schema,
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
        $attributes = $endpoint->getAttributes(
            Headers::class,
        );

        foreach ($attributes as $attribute) {
            /** @var Headers $definition */
            $definition = $attribute->newInstance();

            try {
                $schema = $this->resolveSchema(
                    $definition->schema,
                    $route,
                    $request,
                );

                $this->schemaValidator->validate(
                    $schema,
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

    private function resolveSchema(
        string $schema,
        object $route,
        Request $request,
    ): array {
        $handler = $this->resolveHandler(
            $schema,
            $route,
        );

        $result = $this->invokeSchemaHandler(
            $handler,
            $request,
        );

        if (!is_array($result)) {
            throw new RuntimeException(
                sprintf(
                    'Schema handler "%s" must return an array.',
                    $schema,
                ),
            );
        }

        foreach ($result as $field => $validator) {
            if (!$validator instanceof Field) {
                throw new RuntimeException(
                    sprintf(
                        'Schema "%s" field "%s" must be an instance of %s.',
                        $schema,
                        $field,
                        Field::class,
                    ),
                );
            }
        }

        return $result;
    }

    private function invokeSchemaHandler(
        callable $handler,
        Request $request,
    ): mixed {
        $reflection = $this->getCallableReflection(
            $handler,
        );

        $parameters = $reflection->getParameters();

        if (
            $parameters !== []
            && $this->acceptsRequest($parameters[0]->getType())
        ) {
            return $handler($request);
        }

        return $handler();
    }

    private function getCallableReflection(
        callable $handler,
    ): ReflectionMethod|ReflectionFunction {
        if (is_array($handler)) {
            return new ReflectionMethod(
                $handler[0],
                $handler[1],
            );
        }

        if (is_string($handler) && str_contains($handler, '::')) {
            [$class, $method] = explode(
                '::',
                $handler,
                2,
            );

            return new ReflectionMethod(
                $class,
                $method,
            );
        }

        return new ReflectionFunction($handler);
    }

    private function acceptsRequest(
        ?\ReflectionType $type,
    ): bool {
        if (!$type instanceof ReflectionNamedType) {
            return false;
        }

        return $type->getName() === Request::class;
    }

    private function validationError(
        ?string $onError,
        object $route,
        Request $request,
        ValidationError $exception,
    ): Response {
        if ($onError === null) {
            return Response::asJson([
                'error' => 'Validation failed.',
                'field' => $exception->field,
                'reason' => $exception->reason,
            ], 400);
        }

        $handler = $this->resolveHandler(
            $onError,
            $route,
        );

        $response = $handler(
            $exception,
            $request,
        );

        if (!$response instanceof Response) {
            throw new RuntimeException(
                sprintf(
                    'Validation onError handler "%s" must return a Response.',
                    $onError,
                ),
            );
        }

        return $response;
    }

    private function resolveHandler(
        string $handler,
        object $route,
    ): callable {
        if (str_contains($handler, '::')) {
            if (is_callable($handler)) {
                return $handler;
            }

            throw new RuntimeException(
                sprintf(
                    'Handler "%s" is not callable.',
                    $handler,
                ),
            );
        }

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
}