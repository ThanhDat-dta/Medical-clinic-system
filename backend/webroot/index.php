<?php
use Cake\Core\ContainerApplicationInterface;
use Cake\Http\Server;

require dirname(__DIR__) . "/vendor/autoload.php";

$root = dirname(__DIR__);
require $root . "/config/bootstrap.php";

$server = new Server(new App\Application(dirname(__DIR__) . "/config"));
$server->emit($server->run());
