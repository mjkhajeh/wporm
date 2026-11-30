<?php

use MJ\WPORM\Events\ModelEvent;
use MJ\WPORM\Events\Saved;
use MJ\WPORM\Model;
use MJ\WPORM\WordPress\Post;

require_once dirname(__DIR__) . '/autoload.php';

if (!is_subclass_of(Post::class, Model::class)) {
    throw new RuntimeException('Could not autoload the WordPress Post model.');
}

if (!is_subclass_of(Saved::class, ModelEvent::class)) {
    throw new RuntimeException('Could not autoload the Saved lifecycle event.');
}

echo 'WPORM autoload OK' . PHP_EOL;
