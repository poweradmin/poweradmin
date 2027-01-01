<?php declare(strict_types=1);
namespace Nevay\SPI\ServiceProviderDependency;

use Attribute;
use Composer\Semver\VersionParser;
use Nevay\SPI\ServiceProviderRequirementRuntimeValidated;
use UnexpectedValueException;
use function phpversion;
use function preg_match;

/**
 * Specifies extensions required by a service provider.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class ExtensionDependency implements ServiceProviderRequirementRuntimeValidated {

    public function __construct(
        private readonly string $extension,
        private readonly string $version,
    ) {}

    public function isSatisfied(): bool {
        if (($version = phpversion($this->extension)) === false) {
            return false;
        }

        $parser = new VersionParser();
        $constraint = $parser->parseConstraints($this->version);
        try {
            $provided = $parser->parseConstraints($version);
        } catch (UnexpectedValueException) {
            $provided = $parser->parseConstraints(preg_match('/^\d+\.\d+\.\d+(?:\.\d+)?/', $version, $matches) ? $matches[0] : '0');
        }

        return $provided->matches($constraint);
    }

    public function hash(): string|false {
        return phpversion($this->extension);
    }
}
