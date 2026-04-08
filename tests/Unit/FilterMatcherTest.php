<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Perfbase\CakePHP\Support\FilterMatcher;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use PHPUnit\Framework\TestCase;

class FilterMatcherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Configure::clear();
        PerfbaseConfig::clearCache();
    }

    public function testMatchesWildcardRegexAndGlobPatterns(): void
    {
        $this->assertTrue(FilterMatcher::matches(['GET /users'], ['*']));
        $this->assertTrue(FilterMatcher::matches(['GET /users'], ['/GET \\/users/']));
        $this->assertTrue(FilterMatcher::matches(['console migrations'], ['console*']));
        $this->assertFalse(FilterMatcher::matches(['GET /users'], ['POST*']));
    }

    public function testPassesConfigFiltersHonoursIncludeAndExcludeLists(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'include' => ['http' => ['GET *']],
            'exclude' => ['http' => ['GET /admin*']],
        ]);
        PerfbaseConfig::clearCache();

        $this->assertTrue(FilterMatcher::passesConfigFilters(['GET /users'], 'http'));
        $this->assertFalse(FilterMatcher::passesConfigFilters(['GET /admin/users'], 'http'));
    }

    public function testPassesConfigFiltersFailsWhenIncludeListIsNotConfigured(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'include' => ['http' => 'invalid'],
            'exclude' => ['http' => []],
        ]);
        PerfbaseConfig::clearCache();

        $this->assertFalse(FilterMatcher::passesConfigFilters(['GET /users'], 'http'));
    }
}
