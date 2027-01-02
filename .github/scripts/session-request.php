<?php

// One CLI request in either replica. No public test endpoint or timer-dependent HTTP handler.
use Poweradmin\Application\Bootstrap;
use Poweradmin\Domain\Service\Auth\SessionKeys;
use TestHelpers\FakeConfiguration;

require '/app/vendor/autoload.php';
require '/test-config.php';

$config = require '/app/config/settings.php';
$mode = getenv('MODE');
switch ($mode) {
    case 'isolated':
        $config['session']['redis_prefix'] = 'test:other:';
        break;
    case 'untrusted':
        $config['session']['redis_ca'] = '';
        break;
    case 'wrong-name':
        $config['session']['redis_host'] = 'alias';
        break;
    case 'unauthorized':
        $config['session']['redis_password'] = 'invalid';
        break;
}

session_id((string) getenv('SID'));
try {
    $session = Bootstrap::initializeSession(new FakeConfiguration($config));
    if ($mode === 'idle' || $mode === 'absolute') {
        $session->set($mode === 'idle' ? SessionKeys::LASTMOD : SessionKeys::SIGNED_IN_AT, time() - ($mode === 'idle' ? 600 : 1000));
        $session->writeClose();
        exit;
    }
    if ($mode === 'crash') {
        file_put_contents('/tmp/worker-pid', (string) getmypid());
        sleep(8);
    }
    $value = $session->get('count', 0);
    $session->set('count', ++$value);
    if ($mode === 'hold') {
        touch('/tmp/holding');
        usleep(650000);
    }
    if ($mode === 'lose-lock') {
        touch('/tmp/writing');
        for ($i = 0; $i < 100 && !is_file('/tmp/release'); $i++) {
            usleep(50000);
        }
    }
    $id = $session->id();
    $session->writeClose();
    echo "$id $value\n";
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
