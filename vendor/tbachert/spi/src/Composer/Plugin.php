<?php declare(strict_types=1);
namespace Nevay\SPI\Composer;

use Closure;
use Composer\Command\BaseCommand;
use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\IO\IOInterface;
use Composer\Package\Package;
use Composer\Package\PackageInterface;
use Composer\Plugin\Capability\CommandProvider;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginInterface;
use Composer\Script\Event;
use Composer\Script\ScriptEvents;
use Composer\Util\Filesystem;
use Composer\Util\Platform;
use Nevay\SPI\ServiceLoader;
use Nevay\SPI\ServiceProviderRequirementRuntimeValidated;
use ReflectionAttribute;
use ReflectionClass;
use RuntimeException;
use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_unique;
use function array_values;
use function assert;
use function class_exists;
use function getcwd;
use function implode;
use function in_array;
use function is_string;
use function json_encode;
use function method_exists;
use function preg_match;
use function realpath;
use function sprintf;
use function var_export;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class Plugin implements PluginInterface, EventSubscriberInterface, Capable {

    private const FQCN_REGEX = '/^\\\\?[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*$/';

    public static function getSubscribedEvents(): array {
        return [
            ScriptEvents::PRE_AUTOLOAD_DUMP => 'preAutoloadDump',
        ];
    }

    public function getCapabilities(): array {
        if (!method_exists(BaseCommand::class, 'requireComposer')) {
            return [];
        }

        return [
            CommandProvider::class => PluginCommandProvider::class,
        ];
    }

    public function activate(Composer $composer, IOInterface $io): void {
        // no-op
    }

    public function deactivate(Composer $composer, IOInterface $io): void {
        // no-op
    }

    public function uninstall(Composer $composer, IOInterface $io): void {
        $filesystem = new Filesystem();
        $vendorDir = $this->vendorDir($composer, $filesystem);
        $filesystem->remove($vendorDir . '/composer/GeneratedServiceProviderData.php');
    }

    public function preAutoloadDump(Event $event): void {
        self::runWithAutoloader($event->getComposer(), $event->isDevMode(), $this->dumpGeneratedServiceProviderData(...), $event);
    }

    /**
     * @internal
     */
    public static function runWithAutoloader(Composer $composer, bool $devMode, Closure $closure, mixed ...$args): mixed {
        // ClassLoader creation based on EventDispatcher::getScriptListeners()
        $package = $composer->getPackage();
        $packages = self::packages($composer, $devMode);
        $packageMap = $composer->getAutoloadGenerator()->buildPackageMap($composer->getInstallationManager(), $package, $packages);
        $map = $composer->getAutoloadGenerator()->parseAutoloads($packageMap, $package);
        $loader = $composer->getAutoloadGenerator()->createLoader($map);

        $loader->register();
        try {
            return ($closure)(...$args);
        } finally {
            $loader->unregister();
        }
    }

    private function dumpGeneratedServiceProviderData(Event $event): void {
        $match = '';
        foreach (self::serviceProviders($event->getComposer(), $event->getIO(), devMode: $event->isDevMode()) as $service => $providers) {
            if (!preg_match(self::FQCN_REGEX, $service)) {
                $event->getIO()->warning(sprintf('Invalid extra.spi configuration, expected class name, got "%s" (%s)', $service, implode(', ', array_unique($providers))));
                continue;
            }
            if (!ServiceLoader::serviceAvailable($service)) {
                $event->getIO()->info(sprintf('Skipping extra.spi service "%s", service not available (%s)', $service, implode(', ', array_unique($providers))));
                continue;
            }

            if ($service[0] !== '\\') {
                $service = '\\' . $service;
            }

            $match .= "\n            $service::class => [";
            foreach ($providers as $provider => $package) {
                if (!preg_match(self::FQCN_REGEX, $provider)) {
                    $event->getIO()->warning(sprintf('Invalid extra.spi configuration, expected class name, got "%s" for "%s" (%s)', $provider, $service, $package));
                    continue;
                }
                if (!class_exists($provider)) {
                    $event->getIO()->info(sprintf('Skipping extra.spi configuration, provider class "%s" for "%s" does not exist (%s)', $provider, $service, $package));
                    continue;
                }
                if (!ServiceLoader::providerAvailable($provider, skipRuntimeValidatedRequirements: true)) {
                    $event->getIO()->info(sprintf('Skipping extra.spi provider "%s" for "%s", provider not available (%s)', $provider, $service, $package));
                    continue;
                }

                $condition = self::providerRuntimeValidatedRequirements($provider);

                if ($provider[0] !== '\\') {
                    $provider = '\\' . $provider;
                }

                if ($condition !== null) {
                    $match .= "\n                ...(($condition) ? [";
                    $match .= "\n                $provider::class, // $package";
                    $match .= "\n                ] : []),";
                } else {
                    $match .= "\n                $provider::class, // $package";
                }
            }
            $match .= "\n            ],";
        }
        $code = <<<PHP
            <?php declare(strict_types=1);
            namespace Nevay\SPI;
            
            /**
             * @internal 
             */
            final class GeneratedServiceProviderData {
            
                public const VERSION = 1;
            
                /**
                 * @param class-string \$service
                 * @return list<class-string>
                 */
                public static function providers(string \$service): array {
                    return match (\$service) {
                        default => [],$match
                    };
                }
            }
            PHP;

        $filesystem = new Filesystem();
        $vendorDir = $this->vendorDir($event->getComposer(), $filesystem);
        $filesystem->ensureDirectoryExists($vendorDir . '/composer');
        $filesystem->filePutContentsIfModified($vendorDir . '/composer/GeneratedServiceProviderData.php', $code);

        $package = $event->getComposer()->getPackage();
        $autoload = $package->getAutoload();
        $autoload['classmap'][] = $vendorDir . '/composer/GeneratedServiceProviderData.php';
        $package->setAutoload($autoload);
    }

    /**
     * @param class-string $provider
     */
    private static function providerRuntimeValidatedRequirements(string $provider): ?string {
        // The current implementation is suboptimal if multiple runtime validated requirements are specified
        // - should check all hashes of not satisfied requirements before calling ::isSatisfied()
        // - should deduplicate requirements

        $condition = var_export(true, true);
        /** @var ReflectionAttribute<ServiceProviderRequirementRuntimeValidated> $attribute */
        foreach ((new ReflectionClass($provider))->getAttributes(ServiceProviderRequirementRuntimeValidated::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $requirement = $attribute->newInstance();
            $class = '\\' . $requirement::class;
            $args = '';
            foreach ($attribute->getArguments() as $key => $value) {
                $args and $args .= ', ';
                if (is_string($key)) {
                    $args .= $key;
                    $args .= ': ';
                }
                $args .= var_export($value, true);
            }

            $hash = var_export($requirement->hash(), true);
            $condition .= $requirement->isSatisfied()
                ? /** @lang PHP */ " && ((\$r = new $class($args))->hash() === $hash || \$r->isSatisfied())"
                : /** @lang PHP */ " && ((\$r = new $class($args))->hash() !== $hash && \$r->isSatisfied())";
        }

        if (!isset($requirement)) {
            return null;
        }

        return $condition;
    }

    private function vendorDir(Composer $composer, Filesystem $filesystem): string {
        return $filesystem->normalizePath($composer->getConfig()->get('vendor-dir'));
    }

    /**
     * @return array<class-string, array<class-string, string>>
     *
     * @internal
     */
    public static function serviceProviders(Composer $composer, IOInterface $io, bool $includeDependencies = true, bool $devMode = true): array {
        $mappings = [];
        self::serviceProvidersFromExtraSpi($composer->getPackage(), $mappings);
        self::serviceProvidersFromAutoloadFiles($composer->getPackage(), $mappings, self::getCwd(), $io);

        if ($includeDependencies) {
            foreach (self::packages($composer, $devMode) as $package) {
                self::serviceProvidersFromExtraSpi($package, $mappings);

                if (($installPath = $composer->getInstallationManager()->getInstallPath($package)) !== null) {
                    self::serviceProvidersFromAutoloadFiles($package, $mappings, $installPath, $io);
                }
            }
        }

        return $mappings;
    }

    /**
     * @return array<PackageInterface>
     */
    private static function packages(Composer $composer, bool $devMode): array {
        $repository = $composer->getRepositoryManager()->getLocalRepository();
        $packages = $repository->getCanonicalPackages();
        if ($devMode) {
            return $packages;
        }

        $devPackageNames = $repository->getDevPackageNames();

        return array_filter($packages, static fn(PackageInterface $package): bool => !in_array($package->getName(), $devPackageNames, true));
    }

    private static function serviceProvidersFromExtraSpi(PackageInterface $package, array &$mappings): void {
        foreach ($package->getExtra()['spi'] ?? [] as $service => $providers) {
            $providers = (array) $providers;
            $mappings[$service] ??= [];
            $mappings[$service] += array_fill_keys($providers, $package->getPrettyString() . ' (extra.spi)');
        }
    }

    private static function serviceProvidersFromAutoloadFiles(PackageInterface $package, array &$mappings, string $installPath, IOInterface $io): void {
        $autoloadFiles = $package->getAutoload()['files'] ?? [];
        $spiAutoloadFiles = $package->getExtra()['spi-config']['autoload-files'] ?? false ?: [];
        $spiPruneAutoloadFiles = $package->getExtra()['spi-config']['prune-autoload-files'] ?? null;

        if ($spiAutoloadFiles === true) {
            $spiAutoloadFiles = $autoloadFiles;
        }
        if ($spiPruneAutoloadFiles === true) {
            $spiPruneAutoloadFiles = $spiAutoloadFiles;
        }

        /** @psalm-suppress UnresolvableInclude */
        $includeFile = (static fn(string $file): mixed => require $file)->bindTo(null, null);
        assert($includeFile !== null);
        foreach ($spiAutoloadFiles as $index => $file) {
            $io->debug(sprintf('Loading service providers from "%s" (%s)', $file, $package->getPrettyString()));

            if (!$includedProviders = ServiceLoader::collectProviders($includeFile, $installPath . '/' . $file)) {
                unset($spiAutoloadFiles[$index]);
                continue;
            }

            foreach ($includedProviders as $service => $providers) {
                $mappings[$service] ??= [];
                $mappings[$service] += array_fill_keys($providers, $package->getPrettyString() . ' (' . json_encode($file, flags: JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . ')');
            }
        }

        $spiPruneAutoloadFiles ??= $spiAutoloadFiles;
        if ($spiPruneAutoloadFiles && $autoloadFiles && $package instanceof Package) {
            $io->debug(sprintf('Pruning autoload.files (%s): %s', $package->getPrettyString(), implode(', ', $spiPruneAutoloadFiles)));

            $autoload = $package->getAutoload();
            $autoload['files'] = array_values(array_diff($autoloadFiles, $spiPruneAutoloadFiles));
            $package->setAutoload($autoload);
        }
    }

    /**
     * @see Platform::getCwd()
     */
    private static function getCwd(): string {
        $cwd = getcwd();

        if ($cwd === false) {
            $cwd = realpath('');
        }

        if ($cwd === false) {
            throw new RuntimeException('Could not determine the current working directory');
        }

        return $cwd;
    }
}
