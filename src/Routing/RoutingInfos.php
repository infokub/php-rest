<?php

declare(strict_types=1);

namespace Infokub\Rest\Routing;

use Infokub\Rest\Attribute\Bearer;
use Infokub\Rest\Attribute\Body;
use Infokub\Rest\Attribute\DELETE;
use Infokub\Rest\Attribute\GET;
use Infokub\Rest\Attribute\Headers;
use Infokub\Rest\Attribute\Params;
use Infokub\Rest\Attribute\PATCH;
use Infokub\Rest\Attribute\POST;
use Infokub\Rest\Attribute\PUT;
use Infokub\Rest\Attribute\Query;
use Infokub\Rest\Validation\ArrayField;
use Infokub\Rest\Validation\Field;
use Infokub\Rest\Validation\ObjectField;
use ReflectionAttribute;
use ReflectionMethod;
use RuntimeException;

final class RoutingInfos
{
    private function __construct()
    {
    }

    public static function show(): void
    {
        $routes = RouteDiscovery::discover();

        $entries = [];

        foreach ($routes as $method => $methods) {
            foreach ($methods as $reflection) {
                $entries[] = self::buildRouteInfo(
                    $reflection,
                    $method,
                );
            }
        }

        echo self::render($entries);
    }

    private static function buildRouteInfo(
        ReflectionMethod $reflection,
        string $method,
    ): array {
        $route = self::getRouteAttribute($reflection);

        if ($route === null) {
            throw new RuntimeException(
                sprintf(
                    'No route attribute found on %s::%s().',
                    $reflection->getDeclaringClass()->getName(),
                    $reflection->getName(),
                ),
            );
        }

        $routeObject = $reflection
            ->getDeclaringClass()
            ->newInstance();

        $attributes = [
            ...$reflection->getAttributes(Params::class),
            ...$reflection->getAttributes(Query::class),
            ...$reflection->getAttributes(Headers::class),
            ...$reflection->getAttributes(Body::class),
        ];

        $inputs = [];

        foreach ($attributes as $attribute) {
            $instance = $attribute->newInstance();

            $inputs[] = [
                'type' => self::inputName($instance),
                'schema' => self::resolveSchema(
                    $instance->schema,
                    $routeObject,
                ),
            ];
        }

        $bearer = $reflection->getAttributes(Bearer::class);

        return [
            'method' => strtoupper($method),
            'path' => ltrim($route->path, '/'),
            'inputs' => $inputs,
            'bearer' => count($bearer) > 0,
        ];
    }

    private static function getRouteAttribute(
        ReflectionMethod $reflection,
    ): ?object {
        $routeAttributes = [
            GET::class,
            POST::class,
            PUT::class,
            PATCH::class,
            DELETE::class,
        ];

        foreach ($routeAttributes as $attributeClass) {
            $attributes = $reflection->getAttributes(
                $attributeClass,
            );

            if ($attributes === []) {
                continue;
            }

            return $attributes[0]->newInstance();
        }

        return null;
    }

    private static function inputName(object $attribute): string
    {
        return match (true) {
            $attribute instanceof Params => 'Params',
            $attribute instanceof Query => 'Query',
            $attribute instanceof Headers => 'Headers',
            $attribute instanceof Body => 'Body',
            default => throw new RuntimeException(
                sprintf(
                    'Unsupported routing input attribute "%s".',
                    $attribute::class,
                ),
            ),
        };
    }

    private static function resolveSchema(
        string $schema,
        object $route,
    ): array {
        if (is_callable($schema)) {
            $result = $schema();
        } elseif (is_callable([$route, $schema])) {
            $result = $route->{$schema}();
        } else {
            throw new RuntimeException(
                sprintf(
                    'Schema handler "%s" is not callable.',
                    $schema,
                ),
            );
        }

        if (!is_array($result)) {
            throw new RuntimeException(
                sprintf(
                    'Schema handler "%s" must return an array.',
                    $schema,
                ),
            );
        }

        return $result;
    }

    private static function render(array $routes): string
    {
        $navigation = '';
        $content = '';

        foreach ($routes as $index => $route) {
            $id = 'route-' . ($index + 1);

            $navigation .= sprintf(
                '<a class="nav-route" href="#%s">
                    <span class="nav-method method-%s">%s</span>
                    <span>%s</span>
                </a>',
                $id,
                strtolower($route['method']),
                htmlspecialchars($route['method']),
                htmlspecialchars($route['path']),
            );

            $content .= self::renderRoute(
                $route,
                $id,
            );
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>REST API Reference</title>

<style>
    :root {
        --blue: #0078d4;
        --blue-dark: #005a9e;
        --blue-light: #e5f1fb;

        --text: #242424;
        --text-secondary: #616161;

        --border: #e1e1e1;
        --border-light: #eeeeee;

        --background: #ffffff;
        --background-soft: #f8f8f8;
        --background-code: #f5f5f5;

        --sidebar-width: 300px;
    }

    * {
        box-sizing: border-box;
    }

    html {
        scroll-behavior: smooth;
    }

    body {
        margin: 0;
        background: var(--background);
        color: var(--text);

        font-family:
            "Segoe UI",
            system-ui,
            -apple-system,
            BlinkMacSystemFont,
            sans-serif;

        font-size: 14px;
        line-height: 1.5;
    }

    .layout {
        display: flex;
        min-height: 100vh;
    }

    /* =========================================================
       SIDEBAR
       ========================================================= */

    .sidebar {
        position: fixed;
        inset: 0 auto 0 0;

        width: var(--sidebar-width);

        overflow-y: auto;

        background: #fafafa;
        border-right: 1px solid var(--border);

        padding: 28px 16px;
    }

    .brand {
        padding: 0 12px 24px;
        border-bottom: 1px solid var(--border);
        margin-bottom: 18px;
    }

    .brand-title {
        font-size: 18px;
        font-weight: 600;
        color: #1f1f1f;
    }

    .brand-subtitle {
        margin-top: 4px;
        color: var(--text-secondary);
        font-size: 12px;
    }

    .nav-title {
        padding: 0 12px 8px;

        color: var(--text-secondary);

        font-size: 11px;
        font-weight: 600;
        letter-spacing: .06em;
        text-transform: uppercase;
    }

    .nav-route {
        display: flex;
        align-items: center;
        gap: 9px;

        min-height: 36px;
        padding: 6px 10px;

        border-radius: 4px;

        color: var(--text);
        text-decoration: none;

        font-family: Consolas, "Courier New", monospace;
        font-size: 12px;
    }

    .nav-route:hover {
        background: #eeeeee;
    }

    .nav-method {
        flex: 0 0 auto;

        min-width: 48px;
        padding: 2px 5px;

        border-radius: 3px;

        text-align: center;

        font-family:
            "Segoe UI",
            system-ui,
            sans-serif;

        font-size: 10px;
        font-weight: 700;
    }

    .method-get {
        background: #e7f6ec;
        color: #107c41;
    }

    .method-post {
        background: #fff4ce;
        color: #8a5a00;
    }

    .method-put,
    .method-patch {
        background: #e5f1fb;
        color: #005a9e;
    }

    .method-delete {
        background: #fde7e9;
        color: #a4262c;
    }

    /* =========================================================
       CONTENT
       ========================================================= */

    .content {
        width: calc(100% - var(--sidebar-width));
        margin-left: var(--sidebar-width);

        padding: 48px 64px 96px;
    }

    .content-inner {
        max-width: 1050px;
    }

    .page-header {
        margin-bottom: 48px;
    }

    .page-header h1 {
        margin: 0;

        font-size: 30px;
        font-weight: 600;
        letter-spacing: -.02em;
    }

    .page-header p {
        margin: 8px 0 0;

        color: var(--text-secondary);
    }

    /* =========================================================
       ROUTE
       ========================================================= */

    .route {
        scroll-margin-top: 32px;

        margin-bottom: 64px;
        padding-bottom: 48px;

        border-bottom: 1px solid var(--border);
    }

    .route:last-child {
        border-bottom: 0;
    }

    .route-header {
        display: flex;
        align-items: center;
        gap: 12px;

        margin-bottom: 28px;
    }

    .route-method {
        display: inline-flex;
        align-items: center;
        justify-content: center;

        min-width: 66px;
        height: 28px;

        border-radius: 4px;

        font-size: 12px;
        font-weight: 700;
    }

    .route-path {
        font-family: Consolas, "Courier New", monospace;
        font-size: 21px;
        font-weight: 500;
        color: #1f1f1f;
    }

    .section {
        margin-top: 30px;
    }

    .section-title {
        margin: 0 0 12px;

        font-size: 16px;
        font-weight: 600;
    }

    /* =========================================================
       AUTH
       ========================================================= */

    .auth {
        display: inline-flex;
        align-items: center;
        gap: 8px;

        padding: 8px 12px;

        border: 1px solid #d8e8f5;
        border-radius: 4px;

        background: var(--blue-light);
        color: #004578;

        font-size: 13px;
    }

    .auth-icon {
        font-weight: 700;
    }

    /* =========================================================
       INPUT
       ========================================================= */

    .input {
        margin-top: 28px;
    }

    .input:first-child {
        margin-top: 0;
    }

    .input-header {
        display: flex;
        align-items: center;
        gap: 10px;

        margin-bottom: 10px;
    }

    .input-name {
        font-size: 17px;
        font-weight: 600;
    }

    .input-badge {
        padding: 2px 7px;

        border-radius: 3px;

        background: #eeeeee;

        color: #616161;

        font-size: 10px;
        font-weight: 600;
        text-transform: uppercase;
    }

    /* =========================================================
       FIELDS
       ========================================================= */

    .fields {
        border: 1px solid var(--border);
        border-radius: 5px;
        overflow: hidden;
    }

    .field {
        display: grid;
        grid-template-columns: minmax(180px, 0.8fr) 130px 1fr;

        min-height: 54px;

        border-bottom: 1px solid var(--border-light);
    }

    .field:last-child {
        border-bottom: 0;
    }

    .field-cell {
        padding: 12px 14px;
    }

    .field-name {
        font-family: Consolas, "Courier New", monospace;
        font-weight: 600;
    }

    .field-type {
        color: #616161;
        font-family: Consolas, "Courier New", monospace;
        font-size: 12px;
    }

    .required {
        color: #a4262c;
        font-size: 11px;
        font-weight: 600;
    }

    .optional {
        color: #797775;
        font-size: 11px;
    }

    .field-description {
        color: #424242;
    }

    .nested {
        grid-column: 1 / -1;

        padding: 0 14px 14px 28px;

        background: #fafafa;
    }

    .nested .fields {
        margin-top: 4px;
        background: white;
    }

    /* =========================================================
       RESPONSIVE
       ========================================================= */

    @media (max-width: 900px) {
        :root {
            --sidebar-width: 240px;
        }

        .content {
            padding: 36px 32px 64px;
        }

        .field {
            grid-template-columns: 1fr;
        }

        .field-cell {
            padding: 8px 12px;
        }

        .field-cell + .field-cell {
            padding-top: 0;
        }

        .nested {
            padding-left: 20px;
        }
    }

    @media (max-width: 650px) {
        .sidebar {
            display: none;
        }

        .content {
            width: 100%;
            margin-left: 0;
            padding: 28px 20px 60px;
        }
    }
</style>
</head>

<body>

<div class="layout">

    <aside class="sidebar">
        <div class="brand">
            <div class="brand-title">REST API Reference</div>
            <div class="brand-subtitle">Routing documentation</div>
        </div>

        <div class="nav-title">Routes</div>

        $navigation
    </aside>

    <main class="content">
        <div class="content-inner">

            <header class="page-header">
                <h1>REST API Reference</h1>
                <p>Available routes and their expected inputs.</p>
            </header>

            $content

        </div>
    </main>

</div>

</body>
</html>
HTML;
    }

    private static function renderRoute(
        array $route,
        string $id,
    ): string {
        $method = strtolower($route['method']);

        $html = sprintf(
            '<article class="route" id="%s">',
            htmlspecialchars($id),
        );

        $html .= sprintf(
            '<div class="route-header">
                <span class="route-method method-%s">%s</span>
                <span class="route-path">%s</span>
            </div>',
            $method,
            htmlspecialchars($route['method']),
            htmlspecialchars($route['path']),
        );

        if ($route['bearer']) {
            $html .= '
                <div class="auth">
                    <span class="auth-icon">🔒</span>
                    <span>Authentication required — Bearer token</span>
                </div>
            ';
        }

        foreach ($route['inputs'] as $input) {
            $html .= self::renderInput($input);
        }

        $html .= '</article>';

        return $html;
    }

    private static function renderInput(array $input): string
    {
        $fields = self::renderFields($input['schema']);

        return sprintf(
            '
            <section class="section">
                <h2 class="section-title">%s</h2>

                <div class="input">
                    <div class="fields">
                        %s
                    </div>
                </div>
            </section>
            ',
            htmlspecialchars($input['type']),
            $fields,
        );
    }

    private static function renderFields(
        array $fields,
        int $depth = 0,
    ): string {
        $html = '';

        foreach ($fields as $name => $field) {
            if (!$field instanceof Field) {
                continue;
            }

            $type = self::fieldType($field);

            $description = $field->getDescription();

            $descriptionHtml = $description !== null
                ? htmlspecialchars($description)
                : '';

            $requiredHtml = $field->isRequired()
                ? '<span class="required">required</span>'
                : '<span class="optional">optional</span>';

            $html .= sprintf(
                '
                <div class="field">
                    <div class="field-cell">
                        <div class="field-name">%s</div>
                    </div>

                    <div class="field-cell">
                        <div class="field-type">%s</div>
                        <div>%s</div>
                    </div>

                    <div class="field-cell">
                        <div class="field-description">%s</div>
                    </div>
                ',
                htmlspecialchars((string) $name),
                htmlspecialchars($type),
                $requiredHtml,
                $descriptionHtml,
            );

            if ($field instanceof ObjectField) {
                $nested = self::objectFields($field);

                if ($nested !== []) {
                    $html .= sprintf(
                        '
                        <div class="nested">
                            <div class="fields">
                                %s
                            </div>
                        </div>
                        ',
                        self::renderFields(
                            $nested,
                            $depth + 1,
                        ),
                    );
                }
            }

            if ($field instanceof ArrayField) {
                $nested = self::arrayItemFields($field);

                if ($nested !== []) {
                    $html .= sprintf(
                        '
                        <div class="nested">
                            <div class="fields">
                                %s
                            </div>
                        </div>
                        ',
                        self::renderFields(
                            $nested,
                            $depth + 1,
                        ),
                    );
                }
            }

            $html .= '</div>';
        }

        return $html;
    }

    private static function fieldType(Field $field): string
    {
        return match (true) {
            $field instanceof ArrayField => 'array',
            $field instanceof ObjectField => 'object',
            default => self::shortClassName($field),
        };
    }

    private static function shortClassName(Field $field): string
    {
        $name = $field::class;

        $position = strrpos($name, '\\');

        return $position === false
            ? $name
            : substr($name, $position + 1);
    }

    private static function objectFields(
		ObjectField $field,
	): array {
		return $field->schema();
	}

	private static function arrayItemFields(
		ArrayField $field,
	): array {
		$item = $field->itemField();

		if ($item instanceof ObjectField) {
			return $item->schema();
		}

		return [];
	}
}