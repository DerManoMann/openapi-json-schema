<?php declare(strict_types=1);

namespace Radebatz\OpenApi\JsonSchema\Tests;

use Composer\InstalledVersions;

/**
 * Skips a test that needs a generic class's templates bound to its type arguments, which symfony/type-info does from 8.2.
 */
trait SkipsWithoutTemplateBinding
{
    protected function skipWithoutTemplateBinding(): void
    {
        $version = InstalledVersions::getVersion('symfony/type-info');
        if ($version !== null && version_compare($version, '8.2.0.0-dev', '<')) {
            $this->markTestSkipped("symfony/type-info {$version} does not bind templates to type arguments");
        }
    }
}
