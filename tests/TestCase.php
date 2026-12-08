<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // A throwaway key pair keeps Passport signing tests off the real keys.
        if (class_exists(\Laravel\Passport\Passport::class)) {
            \Laravel\Passport\Passport::loadKeysFrom(base_path('tests/fixtures/passport'));
        }
    }

    /**
     * Read a protected server property (laravel/mcp made $tools/$version protected).
     *
     * @return array<int, class-string>|string
     */
    protected function mcpServerProperty(string $server, string $property): mixed
    {
        $instance = (new \ReflectionClass($server))->newInstanceWithoutConstructor();
        $ref = new \ReflectionProperty($server, $property);
        $ref->setAccessible(true);

        return $ref->getValue($instance);
    }

    /**
     * @return array<int, class-string>
     */
    protected function mcpServerToolClasses(string $server): array
    {
        return $this->mcpServerProperty($server, 'tools');
    }
}
