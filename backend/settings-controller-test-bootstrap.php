<?php
require '/var/www/html/vendor/autoload.php';

spl_autoload_register(
    static function (string $class): void {
        if ($class === 'App\Controller\Api\Admin\SettingsController') {
            require '/tmp/SettingsController.php';
        }
    },
    true,
    true
);
