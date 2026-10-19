<?php
/**
 * Cấu hình chính của CakePHP 5. Toàn bộ giá trị nhạy cảm lấy từ biến môi trường (.env)
 * KHÔNG hard-code secrets ở đây.
 */
use Cake\Cache\Engine\FileEngine;
use Cake\Log\Engine\FileLog;
use Cake\Mailer\Transport\SmtpTransport;

return [
    'debug' => filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN),
    'App' => [
        'namespace' => 'App',
        'encoding' => env('APP_ENCODING', 'UTF-8'),
        'defaultLocale' => env('APP_DEFAULT_LOCALE', 'vi_VN'),
        'defaultTimezone' => env('APP_DEFAULT_TIMEZONE', 'Asia/Ho_Chi_Minh'),
        'base' => false,
        'dir' => 'src',
        'webroot' => 'webroot',
        'wwwRoot' => WWW_ROOT,
        'fullBaseUrl' => env('APP_FULL_BASE_URL', 'http://localhost:8080'),
        'imageBaseUrl' => 'img/',
        'cssBaseUrl' => 'css/',
        'jsBaseUrl' => 'js/',
        'paths' => [
            'plugins' => [ROOT . DS . 'plugins' . DS],
            'templates' => [ROOT . DS . 'templates' . DS],
            'locales' => [APP . 'Locale' . DS],
        ],
    ],

    'Security' => [
        'salt' => env('SECURITY_SALT', ''),
    ],

    'Jwt' => [
        'secret' => env('JWT_SECRET', ''),
        'ttlMinutes' => (int)env('JWT_TTL_MINUTES', 120),
        'algo' => 'HS256',
    ],

    'Datasources' => [
        'default' => [
            'className' => Cake\Database\Connection::class,
            'driver' => Cake\Database\Driver\Postgres::class,
            'persistent' => false,
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '5432'),
            'username' => env('DB_USERNAME', 'clinic_user'),
            'password' => env('DB_PASSWORD', ''),
            'database' => env('DB_DATABASE', 'clinic_booking'),
            'encoding' => 'utf8',
            'timezone' => 'UTC',
            'cacheMetadata' => true,
            'quoteIdentifiers' => false,
            'log' => false,
        ],
    ],

    'Redis' => [
        'host' => env('REDIS_HOST', 'localhost'),
        'port' => (int)env('REDIS_PORT', 6379),
        'password' => env('REDIS_PASSWORD', null),
    ],

    'OpenAI' => [
        // Không hard-code API key/model. Cấu hình qua .env, để trống nếu chưa có key.
        'apiKey' => env('OPENAI_API_KEY', ''),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'maxTokensPerMessage' => (int)env('OPENAI_MAX_TOKENS_PER_MESSAGE', 800),
        'monthlyTokenLimitPerUser' => (int)env('AI_MONTHLY_TOKEN_LIMIT_PER_USER', 50000),
    ],

    'AI' => [
        'provider' => env('AI_PROVIDER', 'openai'),
        'monthlyTokenLimitPerUser' => (int)env('AI_MONTHLY_TOKEN_LIMIT_PER_USER', 50000),
        'requestTimeoutSeconds' => (int)env('AI_REQUEST_TIMEOUT_SECONDS', 120),
        'ollamaBaseUrl' => env('OLLAMA_BASE_URL', 'http://ollama:11434'),
        'ollamaModel' => env('OLLAMA_MODEL', 'qwen3:4b'),
    ],

    'Sms' => [
        'provider' => env('SMS_PROVIDER', 'null'), // 'null' = log only, chưa cắm gateway thật
        'apiKey' => env('SMS_API_KEY', ''),
        'apiSecret' => env('SMS_API_SECRET', ''),
        'brandname' => env('SMS_BRANDNAME', 'CLINIC'),
    ],

    'Mail' => [
        'provider' => env('MAIL_PROVIDER', 'smtp_local'),
        'fromAddress' => env('MAIL_FROM_ADDRESS', 'no-reply@clinic.local'),
        'fromName' => env('MAIL_FROM_NAME', 'Phong Kham'),
        'smtp' => [
            'host' => env('SMTP_HOST', 'localhost'),
            'port' => (int)env('SMTP_PORT', 1025),
            'username' => env('SMTP_USERNAME') ?: null,
            'password' => env('SMTP_PASSWORD') ?: null,
        ],
    ],

    'EmailTransport' => [
        'default' => [
            'className' => SmtpTransport::class,
            'host' => env('SMTP_HOST', 'localhost'),
            'port' => (int)env('SMTP_PORT', 1025),
            'username' => env('SMTP_USERNAME') ?: null,
            'password' => env('SMTP_PASSWORD') ?: null,
            'tls' => filter_var(env('SMTP_TLS', false), FILTER_VALIDATE_BOOLEAN),
        ],
    ],

    'Email' => [
        'default' => [
            'transport' => 'default',
            'from' => [
                env('MAIL_FROM_ADDRESS', 'no-reply@clinic.local') =>
                    env('MAIL_FROM_NAME', 'Phong Kham Master'),
            ],
        ],
    ],

    'Storage' => [
        'provider' => env('STORAGE_PROVIDER', 's3'),
        'endpoint' => env('STORAGE_ENDPOINT', ''),
        'region' => env('STORAGE_REGION', 'ap-southeast-1'),
        'bucket' => env('STORAGE_BUCKET', 'clinic-medical-files'),
        'accessKey' => env('STORAGE_ACCESS_KEY', ''),
        'secretKey' => env('STORAGE_SECRET_KEY', ''),
        'signedUrlTtlMinutes' => (int)env('STORAGE_SIGNED_URL_TTL_MINUTES', 15),
        'maxFileSizeMb' => (int)env('STORAGE_MAX_FILE_SIZE_MB', 30),
        'maxUploadPerUserMb' => (int)env('STORAGE_MAX_UPLOAD_PER_USER_MB', 500),
    ],

    'Queue' => [
        'defaultTimeoutSeconds' => (int)env('QUEUE_DEFAULT_TIMEOUT_SECONDS', 60),
        'jobRetry' => (int)env('QUEUE_JOB_RETRY', 3),
        'waitlistTimeoutMinutes' => (int)env('WAITLIST_TIMEOUT_MINUTES', 5),
    ],

    'Cache' => [
        'default' => [
            'className' => FileEngine::class,
            'path' => CACHE,
        ],
        '_cake_model_' => [
            'className' => FileEngine::class,
            'path' => CACHE . 'models' . DS,
            'prefix' => 'clinic_cake_model_',
        ],
        '_cake_core_' => [
            'className' => FileEngine::class,
            'path' => CACHE . 'persistent' . DS,
            'prefix' => 'clinic_cake_core_',
        ],
    ],

    'Log' => [
        'debug' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'debug',
            'levels' => ['notice', 'info', 'debug'],
        ],
        'error' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'error',
            'levels' => ['warning', 'error', 'critical', 'alert', 'emergency'],
        ],
    ],
];
