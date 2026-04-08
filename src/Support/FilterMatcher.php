<?php

namespace Perfbase\CakePHP\Support;

class FilterMatcher
{
    /**
     * @param array<string> $components
     * @param array<string> $filters
     */
    public static function matches(array $components, array $filters): bool
    {
        foreach ($filters as $filter) {
            if ($filter === '*' || $filter === '.*') {
                return true;
            }

            foreach ($components as $component) {
                if (self::matchesComponent($component, $filter)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string> $components
     */
    public static function passesConfigFilters(array $components, string $context): bool
    {
        $includes = PerfbaseConfig::includePatterns($context);
        if (!$includes || !self::matches($components, $includes)) {
            return false;
        }

        $excludes = PerfbaseConfig::excludePatterns($context);
        if ($excludes && self::matches($components, $excludes)) {
            return false;
        }

        return true;
    }

    private static function matchesComponent(string $component, string $filter): bool
    {
        if (preg_match('/^\/.*\/$/', $filter) === 1) {
            return preg_match($filter, $component) === 1;
        }

        return fnmatch($filter, $component);
    }
}
