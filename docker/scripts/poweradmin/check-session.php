<?php

use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use Poweradmin\Infrastructure\Session\RedisSessionStorage;
use Poweradmin\Infrastructure\Session\SessionStorageException;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require '/app/vendor/autoload.php';

$generate = ($argv[1] ?? '') === '--environment';
if ($generate) {
    $settings = require '/usr/local/share/settings.defaults.php';
    $timeout = getenv('PA_SESSION_TIMEOUT');
    if ($timeout !== false && $timeout !== '') {
        $settings['interface']['session_timeout'] = preg_match('/^[1-9][0-9]*$/D', $timeout) ? (int) $timeout : 0;
    }
    $webEnabled = getenv('PA_WEB_ENABLED');
    if ($webEnabled !== false && $webEnabled !== '') {
        $settings['interface']['web_enabled'] = filter_var($webEnabled, FILTER_VALIDATE_BOOL);
    }
    foreach ($settings['session'] as $name => $default) {
        $value = getenv('PA_SESSION_' . strtoupper($name));
        if ($value !== false) {
            $settings['session'][$name] = $value;
        }
    }
} else {
    $settings = ConfigurationManager::getInstance()->getAll();
}

try {
    $storage = RedisSessionStorage::configure($settings, true);
} catch (SessionStorageException $error) {
    fwrite(STDERR, 'Invalid session configuration: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

// A transient outage must not keep the public API and liveness probe offline.
if ($storage !== null && ($settings['interface']['web_enabled'] ?? true) && !$storage->probe()) {
    fwrite(STDERR, "Redis session store unavailable. Web sessions will fail until it recovers.\n");
}

if ($generate) {
    echo "    'session' => " . var_export($settings['session'], true) . ",\n";
}
