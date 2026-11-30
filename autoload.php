<?php

spl_autoload_register(static function (string $class): void {
    $prefix = 'MJ\\WPORM\\';
    if (strpos($class, $prefix) !== 0 || strpbrk($class, "./\0") !== false) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relativeClass) . '.php';
    if (is_file($file)) {
        require_once $file;
    } elseif (strpos($relativeClass, 'Events\\') === 0) {
        // The event base and its bundled subclasses live at the repository root.
        $eventFile = $relativeClass === 'Events\\ModelEvent' ? 'ModelEvent.php' : 'Events.php';
        require_once __DIR__ . '/' . $eventFile;
    }
});
