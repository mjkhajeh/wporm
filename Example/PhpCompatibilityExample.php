<?php
// Run after loading WordPress and the Composer autoloader, with E_ALL enabled.

use MJ\WPORM\Collection;
use MJ\WPORM\DB;
use MJ\WPORM\SchemaBuilder;

global $wpdb;

// The schema builder accepts either WordPress's global connection or an explicit one.
foreach ([new SchemaBuilder(), new SchemaBuilder($wpdb)] as $schema) {
    if (!$schema->hasTable($wpdb->posts)) {
        throw new RuntimeException('Could not find the WordPress posts table.');
    }
}

// Read-only fixture with a nullable index, a zero index, and a repeated index.
$rows = DB::table('samples')->from(
    "SELECT 1 AS id, 'first' AS label, NULL AS code
     UNION ALL SELECT 2, 'second', '0'
     UNION ALL SELECT 3, 'third', NULL",
    'samples'
)->orderBy('id');
$expected = ['' => 'third', 0 => 'second'];

if ($rows->pluck('label', 'code') !== $expected) {
    throw new RuntimeException('Query pluck did not preserve nullable keys.');
}

$records = $rows->get()->toArray();
$collection = new Collection($records);
if ($collection->toArray() !== $records
    || $collection->keyBy('code')->pluck('label') !== $expected
    || $collection->lazy()->pluck('label', 'code')->all() !== $expected) {
    throw new RuntimeException('Collection keys or serialized rows changed.');
}

if ((new Collection([null, '', 0, null]))->unique()->all() !== [null, 0]) {
    throw new RuntimeException('Unexpected unique values for a nullable collection.');
}
