<?php

namespace Infokub\Rest\Routing;

use Infokub\Rest\Attribute\DELETE;
use Infokub\Rest\Attribute\GET;
use Infokub\Rest\Attribute\HEAD;
use Infokub\Rest\Attribute\OPTIONS;
use Infokub\Rest\Attribute\PATCH;
use Infokub\Rest\Attribute\POST;
use Infokub\Rest\Attribute\PUT;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

final class RouteDiscovery
{
    /**
     * @var array<class-string, string>
     */
    private const HTTP_ATTRIBUTES = [
        GET::class => 'GET',
        POST::class => 'POST',
        PUT::class => 'PUT',
        PATCH::class => 'PATCH',
        DELETE::class => 'DELETE',
        HEAD::class => 'HEAD',
        OPTIONS::class => 'OPTIONS',
    ];

    private static ?string $sourceDirectory = null;

    public static function setSourceDirectory(
        string $directory
    ): void {
        self::$sourceDirectory = $directory;
    }

    public static function getSourceDirectory(): string
    {
        if (self::$sourceDirectory === null) {
            throw new RuntimeException(
                'Route source directory has not been configured.'
            );
        }

        return self::$sourceDirectory;
    }

    /**
     * @return array<string, array<ReflectionMethod>>
     */
    public static function discover(
        ?string $sessionKey = null
    ): array {
        if ($sessionKey !== null) {
            $cached = $_SESSION[$sessionKey] ?? null;

            if (is_array($cached)) {
                return self::restore($cached);
            }
        }

        $directory = self::getSourceDirectory();

        if (!is_dir($directory)) {
            throw new RuntimeException(
                sprintf(
                    'Route source directory does not exist: %s',
                    $directory
                )
            );
        }

        $routes = [];

        foreach (self::getPhpFiles($directory) as $file) {
            $classesBefore = get_declared_classes();

            require_once $file;

            $classesAfter = get_declared_classes();

            foreach (
                array_diff(
                    $classesAfter,
                    $classesBefore
                ) as $class
            ) {
                $reflection = new ReflectionClass($class);

                if ($reflection->isAbstract()) {
                    continue;
                }

                foreach ($reflection->getMethods() as $method) {
                    if (
                        $method->isAbstract() ||
                        !$method->isPublic()
                    ) {
                        continue;
                    }

                    self::addRoute(
                        $routes,
                        $method
                    );
                }
            }
        }

        self::sortRoutes($routes);

        if ($sessionKey !== null) {
            $_SESSION[$sessionKey] = self::serialize(
                $routes
            );
        }

        return $routes;
    }

    /**
     * @param array<string, array<ReflectionMethod>> $routes
     */
    private static function addRoute(
        array &$routes,
        ReflectionMethod $method
    ): void {
        foreach (
            self::HTTP_ATTRIBUTES as $attributeClass => $httpMethod
        ) {
            if (
                $method->getAttributes(
                    $attributeClass
                ) === []
            ) {
                continue;
            }

            $routes[$httpMethod] ??= [];

            $routes[$httpMethod][] = $method;
        }
    }

    /**
     * Sort each HTTP method bucket by route specificity.
     *
     * Static segments have priority over parameters.
     *
     * Example:
     *
     * /channels/liked/{id}
     * /channels/{id}
     *
     * The first route is always tested first.
     *
     * @param array<string, array<ReflectionMethod>> $routes
     */
    private static function sortRoutes(
        array &$routes
    ): void {
        foreach ($routes as $method => &$methodRoutes) {
            usort(
                $methodRoutes,
                static function (
                    ReflectionMethod $a,
                    ReflectionMethod $b
                ): int {
                    $aSpecificity = self::getSpecificity($a);
                    $bSpecificity = self::getSpecificity($b);

                    if (
                        $aSpecificity['staticSegments'] !==
                        $bSpecificity['staticSegments']
                    ) {
                        return $bSpecificity['staticSegments']
                            <=> $aSpecificity['staticSegments'];
                    }

                    if (
                        $aSpecificity['segments'] !==
                        $bSpecificity['segments']
                    ) {
                        return $bSpecificity['segments']
                            <=> $aSpecificity['segments'];
                    }

                    return 0;
                }
            );
        }

        unset($methodRoutes);
    }

    /**
     * @return array{
     *     staticSegments: int,
     *     segments: int
     * }
     */
    private static function getSpecificity(
        ReflectionMethod $method
    ): array {
        foreach (
            self::HTTP_ATTRIBUTES as $attributeClass => $httpMethod
        ) {
            $attributes = $method->getAttributes(
                $attributeClass
            );

            if ($attributes === []) {
                continue;
            }

            $attribute = $attributes[0]->newInstance();

            $segments = self::splitPath(
                $attribute->path
            );

            $staticSegments = 0;

            foreach ($segments as $segment) {
                if (
                    !preg_match(
                        '/^\{[a-zA-Z_][a-zA-Z0-9_]*\}$/',
                        $segment
                    )
                ) {
                    $staticSegments++;
                }
            }

            return [
                'staticSegments' => $staticSegments,
                'segments' => count($segments),
            ];
        }

        return [
            'staticSegments' => 0,
            'segments' => 0,
        ];
    }

    /**
     * @param array<string, array<ReflectionMethod>> $routes
     *
     * @return array<string, array<array{
     *     class: class-string,
     *     method: string
     * }>>
     */
    private static function serialize(
        array $routes
    ): array {
        $serialized = [];

        foreach ($routes as $httpMethod => $methods) {
            foreach ($methods as $method) {
                $serialized[$httpMethod][] = [
                    'class' => $method
                        ->getDeclaringClass()
                        ->getName(),
                    'method' => $method->getName(),
                ];
            }
        }

        return $serialized;
    }

    /**
     * @param array<string, array<array{
     *     class: class-string,
     *     method: string
     * }>> $serialized
     *
     * @return array<string, array<ReflectionMethod>>
     */
    private static function restore(
        array $serialized
    ): array {
        $routes = [];

        foreach ($serialized as $httpMethod => $methods) {
            $routes[$httpMethod] = [];

            foreach ($methods as $route) {
                if (
                    !isset(
                        $route['class'],
                        $route['method']
                    )
                ) {
                    throw new RuntimeException(
                        'Invalid route cache entry.'
                    );
                }

                $reflection = new ReflectionClass(
                    $route['class']
                );

                $routes[$httpMethod][] =
                    $reflection->getMethod(
                        $route['method']
                    );
            }
        }

        return $routes;
    }

    /**
     * @return array<string>
     */
    private static function getPhpFiles(
        string $directory
    ): array {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $directory,
                \FilesystemIterator::SKIP_DOTS
            )
        );

        foreach ($iterator as $file) {
            if (
                $file->isFile() &&
                $file->getExtension() === 'php'
            ) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return array<string>
     */
    private static function splitPath(
        string $path
    ): array {
        $path = trim($path, '/');

        if ($path === '') {
            return [];
        }

        return explode('/', $path);
    }
}