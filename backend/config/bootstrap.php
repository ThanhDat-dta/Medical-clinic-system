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

if (env('APP_ENV', 'development') === 'production') {
    $storageProvider = strtolower(trim((string)env('STORAGE_PROVIDER', 's3')));

    if ($storageProvider !== 's3') {
        throw new RuntimeException(
            'Production requires STORAGE_PROVIDER=s3.'
        );
    }
    $required = [
        'APP_FULL_BASE_URL',
        'APP_FRONTEND_URL',
        'DB_HOST',
        'DB_DATABASE',
        'DB_USERNAME',
        'DB_PASSWORD',
        'REDIS_HOST',
        'REDIS_PASSWORD',
        'SECURITY_SALT',
        'JWT_SECRET',
        'STORAGE_BUCKET',
        'STORAGE_ACCESS_KEY',
        'STORAGE_SECRET_KEY',
    ];
    $missing = array_values(array_filter(
        $required,
        static fn(string $key): bool => trim((string)env($key, '')) === ''
    ));
    if ($missing !== []) {
        throw new RuntimeException('Missing required production configuration: ' . implode(', ', $missing));
    }

    if (filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN)) {
        throw new RuntimeException('APP_DEBUG must be false in production.');
    }

    foreach (['SECURITY_SALT', 'JWT_SECRET'] as $key) {
        $value = (string)env($key, '');
        if (strlen($value) < 32 || preg_match('/(change.?me|replace.?me|example|development-only|please-change)/i', $value)) {
            throw new RuntimeException($key . ' must be a unique, randomly generated production secret of at least 32 characters.');
        }
    }

    foreach (['APP_FULL_BASE_URL', 'APP_FRONTEND_URL'] as $key) {
        $url = filter_var(env($key, ''), FILTER_VALIDATE_URL);
        if (!$url || parse_url((string)env($key), PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException($key . ' must be a valid HTTPS URL in production.');
        }
    }

    $provider = strtolower(trim((string)env('AI_PROVIDER', 'openai')));

    if ($provider === 'openai' && trim((string)env('OPENAI_API_KEY', '')) === '') {
        throw new RuntimeException('OPENAI_API_KEY is required when AI_PROVIDER=openai.');
    }

    if ($provider === 'ollama' && trim((string)env('OLLAMA_BASE_URL', '')) === '') {
        throw new RuntimeException('OLLAMA_BASE_URL is required when AI_PROVIDER=ollama.');
    }

    if ($provider === 'gemini') {
        if (trim((string)env('GEMINI_API_KEY', '')) === '') {
            throw new RuntimeException('GEMINI_API_KEY is required when AI_PROVIDER=gemini.');
        }

        if (trim((string)env('GEMINI_MODEL', 'gemini-2.5-flash')) === '') {
            throw new RuntimeException('GEMINI_MODEL must not be empty when AI_PROVIDER=gemini.');
        }
    }

    if (!in_array($provider, ['openai', 'ollama', 'gemini'], true)) {
        throw new RuntimeException('AI_PROVIDER must be one of: openai, ollama, gemini.');
    }
    if ((string)env('MAIL_PROVIDER', '') === 'smtp' && trim((string)env('SMTP_HOST', '')) === '') {
        throw new RuntimeException('SMTP_HOST is required when MAIL_PROVIDER=smtp.');
    }
    if (trim((string)env('SMTP_USERNAME', '')) !== '' && trim((string)env('SMTP_PASSWORD', '')) === '') {
        throw new RuntimeException('SMTP_PASSWORD is required when SMTP_USERNAME is configured.');
    }
    if ((string)env('SMS_PROVIDER', '') === 'demo') {
        throw new RuntimeException('SMS_PROVIDER=demo is not allowed in production.');
    }
}

Configure::config('default', new PhpConfig(CONFIG));
Configure::load('app', 'default', false);

\App\Integration\Email\MailConfigurationValidator::validate(
    Configure::read('Mail', []),
    Configure::read('EmailTransport.default', [])
);

\Cake\Datasource\ConnectionManager::setConfig(Configure::consume('Datasources'));
\Cake\Cache\Cache::setConfig(Configure::consume('Cache'));
\Cake\Log\Log::setConfig(Configure::consume('Log'));
\Cake\Mailer\Mailer::setConfig(Configure::read('Email', []));
\Cake\Mailer\TransportFactory::setConfig(Configure::read('EmailTransport', []));

date_default_timezone_set(Configure::read('App.defaultTimezone'));
mb_internal_encoding(Configure::read('App.encoding'));
ini_set('intl.default_locale', Configure::read('App.defaultLocale'));
\Cake\Routing\Router::reload();