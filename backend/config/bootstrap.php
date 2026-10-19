<?php

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

use Cake\Core\Configure;
use Cake\Core\Configure\Engine\PhpConfig;
use Dotenv\Dotenv;

if (!defined('DS')) {
    define('DS', DIRECTORY_SEPARATOR);
}

if (!function_exists('env')) {

    function env(string $key, $default = null)
    {
        $value = getenv($key);
        if ($value === false) {
            $value = $_SERVER[$key] ?? $_ENV[$key] ?? null;
        }

        return ($value !== null && $value !== false) ? $value : $default;
    }
}

define('ROOT', dirname(__DIR__));
define('APP', ROOT . DS . 'src' . DS);
define('CONFIG', ROOT . DS . 'config' . DS);
define('WWW_ROOT', ROOT . DS . 'webroot' . DS);
define('CACHE', ROOT . DS . 'tmp' . DS . 'cache' . DS);
define('LOGS', ROOT . DS . 'logs' . DS);
define('TMP', ROOT . DS . 'tmp' . DS);
define('CORE_PATH', ROOT . DS . 'vendor' . DS . 'cakephp' . DS . 'cakephp' . DS);

if (file_exists(ROOT . '/.env')) {
    Dotenv::createImmutable(ROOT)->load();
}

Configure::config('default', new PhpConfig(CONFIG));
Configure::load('app', 'default', false);

\Cake\Datasource\ConnectionManager::setConfig(Configure::consume('Datasources'));
\Cake\Cache\Cache::setConfig(Configure::consume('Cache'));
\Cake\Log\Log::setConfig(Configure::consume('Log'));
\Cake\Mailer\Mailer::setConfig(Configure::read('Email', []));
\Cake\Mailer\TransportFactory::setConfig(Configure::read('EmailTransport', []));

date_default_timezone_set(Configure::read('App.defaultTimezone'));
mb_internal_encoding(Configure::read('App.encoding'));
ini_set('intl.default_locale', Configure::read('App.defaultLocale'));
\Cake\Routing\Router::reload();