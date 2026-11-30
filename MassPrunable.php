<?php

namespace MJ\WPORM;

/**
 * Trait for mass-pruning old model records using chunked deletion.
 *
 * Similar to Prunable, but processes records in chunks for better memory
 * efficiency on very large datasets. Uses direct SQL DELETE queries instead
 * of individual model deletions (model events are NOT fired).
 *
 * Usage:
 *   class AuditLog extends Model {
 *       use MassPrunable;
 *
 *       public function prunable() {
 *           return static::query()->where('created_at', '<', now()->subDays(90));
 *       }
 *   }
 *
 *   // Run the mass pruning
 *   AuditLog::prune();
 *
 * @see \MJ\WPORM\Prunable for per-record pruning with model events
 */
trait MassPrunable
{
    /**
     * Get the query builder that defines which records to prune.
     *
     * Must return a QueryBuilder instance. The trait will delete matching
     * records in chunks using direct SQL.
     *
     * @return \MJ\WPORM\QueryBuilder
     */
    abstract public function prunable();

    /** @return string The primary key column used to select each batch. */
    abstract public function getPrimaryKey();

    /** @return string The full table name for the model. */
    abstract public function getTable();

    /**
     * Mass-prune old records matching the prunable() query.
     *
     * Processes records in chunks for memory efficiency. Uses direct SQL
     * DELETE queries (model events are NOT fired).
     *
     * @param int $chunkSize  Number of records to delete per chunk (default: 1000)
     * @return int  Total number of records pruned
     */
    public static function prune(int $chunkSize = 1000): int
    {
        $instance = new static;
        $query = $instance->prunable();

        if (!($query instanceof \MJ\WPORM\QueryBuilder)) {
            return 0;
        }

        $total = 0;
        $pk = $instance->getPrimaryKey();

        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The prune chunk size must be positive.');
        }
        do {
            $deleted = DB::transaction(function () use ($query, $pk, $chunkSize, $instance) {
                $ids = $query->clone()->limit($chunkSize)->lockForUpdate()->pluck($pk);
                if (!$ids) {
                    return 0;
                }
                $count = DB::table($instance->getTable())->whereIn($pk, $ids)->delete();
                if ($count === false) {
                    throw new \RuntimeException('Failed to delete a batch of prunable records.');
                }
                return $count;
            });
            $total += $deleted;
        } while ($deleted >= $chunkSize);

        return $total;
    }
}
