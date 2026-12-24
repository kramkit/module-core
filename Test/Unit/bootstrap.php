<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $modules = dirname(__DIR__, 3);
    foreach (['KramKit\\Core\\' => 'KramKit_Core', 'KramKit\\AiAssistant\\' => 'KramKit_AiAssistant'] as $prefix => $module) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $file = $modules . '/' . $module . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, true, true);
