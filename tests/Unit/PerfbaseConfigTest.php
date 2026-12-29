<?php

namespace Perfbase\CakePHP\Tests\Unit;

use Cake\Core\Configure;
use Perfbase\CakePHP\Support\PerfbaseConfig;
use PHPUnit\Framework\TestCase;
use Perfbase\SDK\Config;
use Perfbase\SDK\FeatureFlags;

class PerfbaseConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Configure::clear();
        PerfbaseConfig::clearCache();
    }

    public function testDefaultsAreReturnedWhenNoConfigExists(): void
    {
        $config = PerfbaseConfig::get();

        $this->assertFalse($config['enabled']);
        $this->assertSame('https://ingress.perfbase.cloud', $config['api_url']);
        $this->assertSame(FeatureFlags::DefaultFlags, $config['flags']);
        $this->assertSame(['*'], $config['include']['http']);
        $this->assertSame([...range(200, 299), ...range(500, 599)], $config['profile_http_status_codes']);
    }

    public function testTheDefaultFlagsLeaveTheListOfRunningProgramsOutAndDescribeTheServer(): void
    {
        $flags = PerfbaseConfig::get()['flags'];

        $this->assertSame(33028193, $flags);
        $this->assertSame(0, $flags & FeatureFlags::TrackProcessList);
    }

    public function testMergeAndWriteOverridesDefaults(): void
    {
        PerfbaseConfig::mergeAndWrite([
            'enabled' => true,
            'api_key' => 'test-key',
            'include' => [
                'console' => ['migrations*'],
            ],
        ]);

        $config = PerfbaseConfig::get();

        $this->assertTrue($config['enabled']);
        $this->assertSame('test-key', $config['api_key']);
        $this->assertSame(['migrations*'], $config['include']['console']);
        $this->assertSame(['*'], $config['include']['http']);
    }

    public function testSdkConfigContainsOnlySdkFields(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'api_url' => 'https://receiver.example.com',
            'timeout' => 15,
            'proxy' => 'http://proxy.example.com',
            'flags' => 123,
        ]);
        PerfbaseConfig::clearCache();

        $sdkConfig = PerfbaseConfig::sdkConfig();

        $this->assertSame('test-key', $sdkConfig['api_key']);
        $this->assertSame('https://receiver.example.com', $sdkConfig['api_url']);
        $this->assertSame(15, $sdkConfig['timeout']);
        $this->assertSame('http://proxy.example.com', $sdkConfig['proxy']);
        $this->assertSame(123, $sdkConfig['flags']);
    }

    public function testSdkConfigNormalisesStringValuesFromEnv(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => ' test-key ',
            'api_url' => '',
            'timeout' => '12',
            'proxy' => '',
            'flags' => '',
        ]);
        PerfbaseConfig::clearCache();

        $sdkConfig = PerfbaseConfig::sdkConfig();

        $this->assertSame('test-key', $sdkConfig['api_key']);
        $this->assertSame('https://ingress.perfbase.cloud', $sdkConfig['api_url']);
        $this->assertSame(12, $sdkConfig['timeout']);
        $this->assertNull($sdkConfig['proxy']);
        $this->assertSame(FeatureFlags::DefaultFlags, $sdkConfig['flags']);

        $config = Config::fromArray($sdkConfig);
        $this->assertSame(12, $config->getTimeout());
    }

    public function testSdkConfigFallsBackWhenNumericStringsAreEmpty(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
            'timeout' => '',
            'flags' => '24',
        ]);
        PerfbaseConfig::clearCache();

        $config = Config::fromArray(PerfbaseConfig::sdkConfig());

        $this->assertSame(10, $config->getTimeout());
        $this->assertSame(24, $config->getFlags());
    }

    public function testLongRunningCommandsAreExcludedByDefault(): void
    {
        $config = PerfbaseConfig::get();

        $this->assertSame(['queue worker', 'worker', 'queue run', 'server', 'console'], $config['exclude']['console']);
    }

    public function testListOverridesReplaceDefaultsInsteadOfMergingByIndex(): void
    {
        PerfbaseConfig::mergeAndWrite(['exclude' => ['console' => ['my daemon']]]);
        $this->assertSame(['my daemon'], PerfbaseConfig::excludePatterns('console'));

        PerfbaseConfig::mergeAndWrite(['exclude' => ['console' => []]]);
        $this->assertSame([], PerfbaseConfig::excludePatterns('console'));
        $this->assertSame(['*'], PerfbaseConfig::includePatterns('http'));
    }

    public function testEnabledReflectsBooleanAndApiKeyPresence(): void
    {
        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => 'test-key',
        ]);
        PerfbaseConfig::clearCache();

        $this->assertTrue(PerfbaseConfig::enabled());

        Configure::write('Perfbase', [
            'enabled' => true,
            'api_key' => '',
            'include' => ['http' => 'invalid'],
        ]);
        PerfbaseConfig::clearCache();

        $this->assertFalse(PerfbaseConfig::enabled());
        $this->assertSame([], PerfbaseConfig::includePatterns('http'));
    }

    public function testProfileHttpStatusCodesAreNormalized(): void
    {
        Configure::write('Perfbase', [
            'profile_http_status_codes' => [200, '201', 404, 'invalid'],
        ]);
        PerfbaseConfig::clearCache();

        $this->assertSame([200, 201, 404], PerfbaseConfig::profileHttpStatusCodes());
    }

    public function testProfileHttpStatusCodesFallBackToDefaultWhenInvalid(): void
    {
        Configure::write('Perfbase', [
            'profile_http_status_codes' => 'invalid',
        ]);
        PerfbaseConfig::clearCache();

        $this->assertSame([...range(200, 299), ...range(500, 599)], PerfbaseConfig::profileHttpStatusCodes());
    }
}
