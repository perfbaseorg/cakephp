<?php

namespace Perfbase\CakePHP\Support;

use Psr\Http\Message\ServerRequestInterface;

class SpanNaming
{
    public static function generate(string $type, string $identifier): string
    {
        return self::normalizeSpanName($type . '_' . $identifier);
    }

    public static function forHttp(ServerRequestInterface $request): string
    {
        return 'http';
    }

    public static function httpAction(ServerRequestInterface $request): string
    {
        return $request->getMethod() . ' ' . self::httpIdentifier($request);
    }

    /**
     * @param object|string $command
     */
    public static function forConsole($command): string
    {
        return 'artisan';
    }

    /**
     * @param object|string $command
     */
    public static function consoleAction($command): string
    {
        return self::consoleIdentifier($command);
    }

    public static function httpIdentifier(ServerRequestInterface $request): string
    {
        $matchedRoute = self::readRequestValue($request, '_matchedRoute');
        if (is_string($matchedRoute) && $matchedRoute !== '') {
            return self::normalizePath($matchedRoute);
        }

        $controllerPath = self::controllerIdentifier($request);
        if ($controllerPath !== null) {
            return $controllerPath;
        }

        return self::normalizePath($request->getUri()->getPath());
    }

    public static function controllerIdentifier(ServerRequestInterface $request): ?string
    {
        $segments = [];
        $keys = ['prefix', 'plugin', 'controller', 'action'];

        foreach ($keys as $key) {
            $value = self::readRequestValue($request, $key);
            if (is_string($value) && $value !== '') {
                $segments[] = strtolower(str_replace('\\', '/', $value));
            }
        }

        if (!$segments) {
            return null;
        }

        return '/' . implode('/', $segments);
    }

    /**
     * @param object|string $command
     */
    public static function consoleIdentifier($command): string
    {
        if (is_string($command) && $command !== '') {
            return $command;
        }

        if (is_object($command) && method_exists($command, 'getName')) {
            $name = $command->getName();
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        if (is_object($command)) {
            return self::classBasename(get_class($command));
        }

        return 'unknown';
    }

    private static function normalizePath(?string $path): string
    {
        $path = trim((string)$path);
        if ($path === '') {
            return '/';
        }

        if (substr($path, 0, 1) !== '/') {
            return '/' . $path;
        }

        return $path;
    }

    /**
     * @return mixed
     */
    private static function readRequestValue(ServerRequestInterface $request, string $key)
    {
        if (method_exists($request, 'getParam')) {
            $value = $request->getParam($key);
            if ($value !== null) {
                return $value;
            }
        }

        $attribute = $request->getAttribute($key);
        if ($attribute !== null) {
            return $attribute;
        }

        $params = $request->getAttribute('params');
        if (is_array($params) && array_key_exists($key, $params)) {
            return $params[$key];
        }

        return null;
    }

    private static function classBasename(string $className): string
    {
        $position = strrpos($className, '\\');

        return $position === false ? $className : substr($className, $position + 1);
    }

    private static function normalizeSpanName(string $spanName): string
    {
        $spanName = strtolower($spanName);
        $spanName = preg_replace('/[^a-z0-9_-]+/', '_', $spanName) ?? 'unknown';
        $spanName = preg_replace('/_+/', '_', $spanName) ?? 'unknown';
        $spanName = trim($spanName, '_');

        return substr($spanName !== '' ? $spanName : 'unknown', 0, 64);
    }
}
