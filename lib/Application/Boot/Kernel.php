<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2027 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Poweradmin\Application\Boot;

use PDO;
use Poweradmin\Application\Bootstrap;
use Poweradmin\Application\Http\Request as HttpRequest;
use Poweradmin\Application\Http\RequestContext;
use Poweradmin\Application\Http\ResponseHeaders;
use Poweradmin\Application\Module\ModuleRegistry;
use Poweradmin\Application\Service\Auth\SessionAuthenticator;
use Poweradmin\Application\Service\ControllerEnvironment;
use Poweradmin\Application\Service\Backend\DatabaseService;
use Poweradmin\Application\Service\Web\LocaleResolver;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Service\Auth\UserContextService;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Configuration\ConfigValidator;
use Poweradmin\Infrastructure\Database\PDODatabaseConnection;
use Poweradmin\Infrastructure\Logger\Logger;
use Poweradmin\Infrastructure\Metrics\SharedCounters;
use Poweradmin\Domain\Port\SessionInterface;
use Poweradmin\Infrastructure\Service\MessageService;
use Poweradmin\Infrastructure\Session\ArraySession;
use Poweradmin\Infrastructure\Session\PhpSession;
use Poweradmin\Infrastructure\Utility\DependencyCheck;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The one place a process is booted: index.php, dynamic_update.php,
 * install/index.php and bin/poweradmin all call boot() and work from the
 * BootContext it returns. Nothing below the entry points reaches for the
 * configuration singleton.
 */
final class Kernel
{
    private const DEFAULT_CONFIGURATION_FILE = 'config/settings.php';

    /**
     * Loads the configuration once, applies the timezone and session policy,
     * builds the logger and the module registry, and opens the database when the
     * entry point wants it up front.
     *
     * @param BootOptions|bool $web true boots as BootOptions::Web, false as BootOptions::Script
     */
    public static function boot(BootOptions|bool $web): BootContext
    {
        $started = hrtime(true);
        $options = is_bool($web) ? ($web ? BootOptions::Web : BootOptions::Script) : $web;

        $config = ConfigurationManager::getInstance();
        $config->initialize();
        Bootstrap::initializeTimezone($config);

        $sessionStarted = $options->startsSession() && !self::sessionIsPointless($options, $config);
        if ($sessionStarted) {
            Bootstrap::initializeSession($config);
        } elseif ($options->startsSession() && RequestContext::isPublicApiRequest() && session_status() === PHP_SESSION_ACTIVE) {
            // session.auto_start opened the caller's cookie session; drop it unsaved
            session_unset();
            session_abort();
        }

        $logger = Logger::fromConfig($config);
        // Once per PHP process, and not for monitoring probes, which would repeat them on every scrape
        static $configMessagesFlushed = false;
        $isProbe = RequestContext::isHealthProbeRequest((string) $config->get('interface', 'base_url_prefix', ''));
        $config->setLogger($logger, !$configMessagesFlushed && !$isProbe);
        $configMessagesFlushed = $configMessagesFlushed || !$isProbe;
        ResponseHeaders::send($config, $logger);

        if ($options->guardsConfiguration()) {
            self::assertConfigurationUsable($config);
            // Once per PHP process, so a long-lived worker does not repeat it on every request
            static $warned = false;
            if (!$warned && !RequestContext::isHealthProbeRequest((string) $config->get('interface', 'base_url_prefix', ''))) {
                $warned = self::warnOnPlaceholderSessionKey($config, $logger);
            }
        }

        if (!$options->guardsConfiguration() && $options->connectsDatabase()) {
            self::reportInvalidConfiguration($config, $logger);
        }

        $registry = new ModuleRegistry($config);
        $registry->loadModules();

        // Without a session (the public API, probes), a cookie session someone opened anyway is never touched
        $context = new BootContext($config, $logger, $registry, $sessionStarted || !$options->startsSession() ? new PhpSession() : new ArraySession());
        if ($options->connectsDatabase()) {
            $context->database();
        }

        if ($options === BootOptions::Web && !$isProbe && SharedCounters::enabled($config)) {
            $surface = RequestContext::isInternalApiRoute() ? 'internal' : (RequestContext::isPublicApiRequest() ? 'api' : 'web');
            register_shutdown_function(static function () use ($context, $surface, $started): void {
                try {
                    $duration = (int)((hrtime(true) - $started) / 1000);
                    $counters = new SharedCounters($context->database(), $context->config);
                    $counters->request($surface, http_response_code() ?: 200, $duration);
                } catch (\Throwable) {
                    // The response must survive an unavailable database.
                    error_log('Poweradmin could not record request metrics.');
                }
            });
        }

        return $context;
    }

    /**
     * What a web controller needs beyond the booted context: the PHP extensions
     * and the configuration file present, the gettext locale set, the database
     * open and, unless the controller serves anonymous requests, the session
     * authenticated. Runs once per controller; the checks are idempotent.
     */
    public static function controllerEnvironment(BootContext $context, bool $authenticate): ControllerEnvironment
    {
        DependencyCheck::verifyExtensions();
        self::assertConfigurationFileExists();
        self::loadLocale($context->config, $context->session);

        $db = $context->database();
        self::refuseUnusableBackend($context);
        if ($authenticate) {
            (new SessionAuthenticator($db, $context->config, new HttpRequest(), $context->session))->authenticate();
        }

        return new ControllerEnvironment(
            $context->config,
            $db,
            $context->logger,
            $context->moduleRegistry,
            session: $context->session
        );
    }

    /**
     * Opens a PDO connection from mapped credentials (DatabaseCredentialMapper
     * or the installer's form), wrapping failures in a readable message.
     *
     * @param array<string, mixed> $credentials
     */
    public static function connect(array $credentials): PDO
    {
        return (new DatabaseService(new PDODatabaseConnection()))->connect($credentials);
    }

    /**
     * The settings file the process reads: PA_CONFIG_PATH when set, otherwise
     * config/settings.php relative to the working directory.
     */
    public static function configurationFile(): string
    {
        $customConfigPath = getenv('PA_CONFIG_PATH');

        return $customConfigPath !== false && $customConfigPath !== ''
            ? $customConfigPath
            : self::DEFAULT_CONFIGURATION_FILE;
    }

    private static function sessionIsPointless(BootOptions $options, ConfigurationInterface $config): bool
    {
        if (!$options->skipsSessionWhenHeadless()) {
            return false;
        }

        return !$config->get('interface', 'web_enabled', true)
            || RequestContext::isPublicApiRequest()
            || RequestContext::isHealthProbeRequest((string) $config->get('interface', 'base_url_prefix', ''));
    }

    /**
     * Logs a warning when security.session_key is empty or still a shipped placeholder; boot continues.
     *
     * @return bool whether a warning was logged
     */
    public static function warnOnPlaceholderSessionKey(ConfigurationInterface $config, LoggerInterface $logger): bool
    {
        $key = $config->get('security', 'session_key', '');
        if (is_string($key) && $key !== '' && !in_array($key, ['p0w3r4dm1n', 'change_this_key'], true)) {
            return false;
        }

        $message = 'security.session_key is empty or still the default placeholder. Set a unique random value in the configuration.';
        // The default logging type discards everything, so this one message goes to the PHP error log instead
        if ($logger instanceof NullLogger) {
            error_log('Poweradmin: ' . $message);
        } else {
            $logger->warning($message);
        }
        return true;
    }

    /**
     * The scripts do not refuse to start on a broken configuration, so say what is wrong
     * and carry on. A NullLogger sends it to the PHP error log, as for the session key.
     *
     * @return int the number of validation errors reported
     */
    public static function reportInvalidConfiguration(ConfigurationInterface $config, LoggerInterface $logger): int
    {
        $validator = new ConfigValidator($config->getAll());
        if ($validator->validate()) {
            return 0;
        }

        $errors = $validator->getErrors();
        foreach ($errors as $key => $error) {
            $message = sprintf('Invalid configuration [%s]: %s', $key, $error);
            if ($logger instanceof NullLogger) {
                error_log('Poweradmin: ' . $message);
            } else {
                $logger->error($message);
            }
        }

        return count($errors);
    }

    /**
     * Fails fast on a broken configuration, before any page or API handler runs.
     */
    private static function assertConfigurationUsable(ConfigurationManager $configuration): void
    {
        if (!$configuration->isDefaultsFileLoaded()) {
            (new MessageService(new UserContextService(new PhpSession())))->displayDirectSystemError(sprintf(
                'Default settings file is missing or unreadable: %s. Please restore it from the Poweradmin distribution before continuing.',
                $configuration->getDefaultsFilePath()
            ));
        }

        $validator = new ConfigValidator($configuration->getAll());
        if ($validator->validate()) {
            return;
        }

        // MessageService escapes the message itself, so pass plain text only
        (new MessageService(new UserContextService(new PhpSession())))->displayDirectSystemError(
            'Invalid configuration: ' . implode('; ', $validator->getErrors())
        );
    }

    /**
     * Stop before any page or API call reads a database the configured backend may not use
     * (BootContext::backendRefusal()), answering in the format the caller expects.
     */
    private static function refuseUnusableBackend(BootContext $context): void
    {
        $refusal = $context->backendRefusal();
        if ($refusal === null) {
            return;
        }

        $context->logger->error($refusal);
        if (RequestContext::expectsJsonOnError()) {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: application/json');
            }
            echo json_encode(RequestContext::isV2ApiRequest()
                ? ['success' => false, 'data' => null, 'message' => $refusal]
                : ['error' => true, 'message' => $refusal]);
            exit;
        }
        (new MessageService(new UserContextService($context->session)))->displayDirectSystemError($refusal);
    }

    private static function assertConfigurationFileExists(): void
    {
        $configFile = self::configurationFile();
        if (file_exists($configFile)) {
            return;
        }

        (new MessageService(new UserContextService(new PhpSession())))->displayDirectSystemError(
            sprintf(
                _('No configuration file found at %s. Please run the installer at install/ to create one, or create the configuration file manually.'),
                $configFile
            )
        );
    }

    /**
     * Sets the gettext locale from the configuration, the session or the request.
     */
    private static function loadLocale(ConfigurationInterface $config, SessionInterface $session): void
    {
        $resolver = new LocaleResolver($config, new UserContextService($session), new HttpRequest());
        $localeManager = new LocaleManager($resolver->getSupportedLocales(), './locale');
        $localeManager->setLocale($resolver->resolve());
    }
}
