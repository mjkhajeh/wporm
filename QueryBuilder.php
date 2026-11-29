<?php

namespace MJ\WPORM;

use wpdb;

class QueryBuilder {
    protected $table;
    protected $model;
    protected $wpdb;
    protected $selects = ['*'];
    protected $wheres = [];
    protected $bindings = [];
    protected $orders = [];
    protected $limit;
    protected $offset;
    protected $joins = [];
    protected $groups = [];
    protected $havings = [];
    protected $unions = [];
    protected $with = [];
    protected $withCount = [];
    protected $withAggregate = [];
    protected $casts = [];
    protected $lock = null;

    /**
     * Additional pivot table columns to select on belongsToMany relationships.
     *
     * @var array<string>
     */
    protected $withPivot = [];

    /**
     * Whether to include pivot table timestamps (created_at, updated_at).
     *
     * @var bool
     */
    protected $pivotTimestamps = false;

    /**
     * Custom pivot class to use for this relationship.
     *
     * @var class-string<Pivot>|null
     */
    protected $pivotClass = null;

    protected $applyGlobalScopes = true;
    protected $relationContext = [];

    /**
     * Cached quoted SELECT columns, keyed by the raw selects array.
     * Avoids re-quoting identifiers on every buildSelectQuery() call
     * (e.g. when pluck() / count() / aggregate() all invoke it on
     * the same builder instance).
     *
     * @var array{selects: array, quoted: array}|null
     */
    protected $quotedSelectsCache = null;

    /**
     * Cache of relation context arrays keyed by "ModelClass::relation".
     * The context (type, keys, related class) is static metadata determined
     * by the model class and relation name — it does not change between queries.
     *
     * @var array<string, array>
     */
    protected static $relationContextCache = [];

    /**
     * Cache of scope instances keyed by class name.
     * Scopes are stateless — they modify the query builder via apply(),
     * so a single instance can be reused across all calls.
     *
     * @var array<string, \MJ\WPORM\Scopes\ScopeInterface>
     */
    protected static $scopeInstances = [];

    /**
     * Parsed dynamic where plans, keyed by method name.
     *
     * Each plan contains ordered [column, boolean] pairs so repeated calls
     * avoid running the regular expression and snake-case conversion again.
     *
     * @var array<string, array<int, array{0: string, 1: string}>>
     */
    protected static $dynamicWhereCache = [];

    /**
     * Keep the static dynamic where cache bounded for long-running processes.
     *
     * @var int
     */
    protected const DYNAMIC_WHERE_CACHE_LIMIT = 256;

    /**
     * When set, the FROM clause is a derived table (subquery) instead of a
     * plain table name.  Shape: ['sql' => string, 'alias' => string, 'bindings' => array]
     */
    protected $fromSub = null;

    /**
     * Subquery bindings that appear in the SELECT list (from selectSub() calls),
     * stored separately so getSelectBindings() can include them in the correct
     * position before the WHERE bindings.
     */
    protected $selectSubBindings = [];

    /**
     * If true, SQL and bindings will be logged before execution.
     * Set via QueryBuilder::setDebug(true) or $query->debug = true
     */
    public $debug = false;

    /**
     * Maximum allowed page number for paginate()/simplePaginate().
     * Prevents performance issues from deep OFFSET queries.
     *
     * @var int
     */
    protected $maxPage = 10000;

    /**
     * Set debug mode for this query instance.
     */
    public function setDebug($debug = true) {
        $this->debug = (bool)$debug;
        return $this;
    }

    /**
     * Set the maximum allowed page number for pagination.
     *
     * @param int $maxPage
     * @return $this
     */
    public function setMaxPage(int $maxPage) {
        $this->maxPage = max(1, $maxPage);
        return $this;
    }

    public function setRelationContext($type, array $metadata = []) {
        $this->relationContext = array_merge(['type' => $type], $metadata);
        return $this;
    }

    public function getRelationContext() {
        return $this->relationContext;
    }

    public function getWhereCount() {
        return count($this->wheres);
    }

    /**
     * Create a clone of this query builder for independent modifications.
     *
     * Useful when you need to run a variation of the same query without
     * affecting the original builder's state (e.g., in MassPrunable).
     *
     * @return static
     */
    public function clone() {
        return clone $this;
    }

    public function __construct($model, $applyGlobalScopes = true) {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->model = $model;
        $this->table = $model->getTable();
        $this->casts = $model->getCasts();
        $this->applyGlobalScopes = $applyGlobalScopes;
        // Apply global scopes if enabled
        if ($this->applyGlobalScopes && method_exists($model, 'applyGlobalScopes')) {
            $model::applyGlobalScopes($this);
        }
    }

    // Helper to quote identifiers (table/column names) with backticks

    /**
     * Set the SELECT columns for the query.
     *
     * Replaces all plain column entries but preserves any previously added
     * selectRaw() entries, so both can be combined:
     *   ->selectRaw('COUNT(*) as total')->select(['name'])
     *   // SELECT COUNT(*) as total, `name` FROM ...
     *
     * @param array|string $columns
     * @return $this
     */
    public function select($columns = ['*']) {
        $newColumns = is_array($columns) ? $columns : func_get_args();
        // Keep existing raw entries, replace plain column entries
        $this->selects = array_merge(
            array_filter($this->selects, fn($s) => is_array($s) && isset($s['raw'])),
            $newColumns
        );
        return $this;
    }

    /**
     * Add a raw SQL expression to the SELECT clause, with optional bindings.
     * Can be combined with select()/multiple selectRaw() calls — all are
     * concatenated together in the final SELECT list.
     *
     * Usage:
     *   ->selectRaw('COUNT(*) as total')
     *   ->selectRaw('price * %s as adjusted_price', [1.1])
     *   ->select('name')->selectRaw('price * %s as adjusted_price', [1.1])
     *
     * @param string $sql
     * @param array $bindings
     * @return $this
     */
    public function selectRaw($sql, array $bindings = []) {
        $this->selects[] = ['raw' => $sql, 'bindings' => $bindings];
        return $this;
    }

    /**
     * Set the table for the query, or use a subquery as the FROM source
     * (Eloquent-style overloaded from()).
     *
     * Plain string form — change the target table on an existing builder:
     *   ->from('orders')
     *   ->from($wpdb->prefix . 'custom_table')
     *
     * Subquery (derived table) form — identical to fromSub(), provided for
     * Eloquent API parity. Requires a string $alias as second argument:
     *   ->from(function($q) {
     *       $q->from('orders')->select(['user_id', 'SUM(total) as revenue'])->groupBy('user_id');
     *   }, 'order_totals')
     *   ->from(Order::query()->select(['user_id', 'SUM(total) as revenue'])->groupBy('user_id'), 'order_totals')
     *   ->from('SELECT user_id, SUM(total) as revenue FROM orders GROUP BY user_id', 'order_totals')
     *
     * When $alias is given alongside a plain string $table, $table is treated
     * as a raw SQL subquery expression (consistent with Eloquent's behaviour).
     *
     * @param string|\Closure|\MJ\WPORM\QueryBuilder $table
     * @param string|null $alias  Required when $table is a subquery
     * @return $this
     */
    public function from($table, ?string $alias = null): self {
        // Subquery / derived-table form
        if ($table instanceof \Closure || $table instanceof self) {
            if ($alias === null) {
                throw new \InvalidArgumentException(
                    'from() requires a string $alias as second argument when a Closure or QueryBuilder is passed.'
                );
            }
            return $this->fromSub($table, $alias);
        }

        // Plain string with alias → treat as raw SQL subquery expression
        if (is_string($table) && $alias !== null) {
            return $this->fromSub($table, $alias);
        }

        // Plain string without alias → simple table change (original behaviour)
        $this->table = $table;
        // Clear any previously set derived-table so the builder reverts to
        // the plain FROM clause with the new table name.
        $this->fromSub = null;
        return $this;
    }

    // -------------------------------------------------------------------------
    // Subquery support
    // -------------------------------------------------------------------------

    /**
     * Compile a QueryBuilder instance or Closure into a [sql, bindings] pair.
     * The sql string does NOT include surrounding parentheses — callers wrap it.
     *
     * Accepts:
     *   - QueryBuilder instance  → compiled directly
     *   - Closure                → invoked with a fresh QueryBuilder for this model,
     *                              then compiled
     *   - string (raw SQL)       → passed through as-is with empty bindings
     *
     * @param QueryBuilder|\Closure|string $query
     * @return array{0: string, 1: array}  [$sql, $bindings]
     */
    public function createSub($query): array {
        if ($query instanceof \Closure) {
            $sub = new self($this->model, false);
            $query($sub);
            $query = $sub;
        }

        if ($query instanceof self) {
            return [$query->buildSelectQuery(), $query->getBindings()];
        }

        if (is_string($query)) {
            return [$query, []];
        }

        throw new \InvalidArgumentException(
            'createSub() expects a QueryBuilder, Closure, or raw SQL string, got ' . gettype($query)
        );
    }

    /**
     * Use a subquery as the FROM table (Eloquent-style fromSub / from derived table).
     *
     * The subquery result set is aliased as $alias and can be treated exactly
     * like a real table by all subsequent query builder calls on this instance.
     *
     * Usage:
     *   // Closure form
     *   DB::table(function($q) {
     *       $q->from('orders')->select(['user_id', 'SUM(total) as total'])->groupBy('user_id');
     *   }, 'order_totals')->where('total', '>', 100)->get();
     *
     *   // QueryBuilder form
     *   $sub = Order::query()->select(['user_id', 'SUM(total) as total'])->groupBy('user_id');
     *   User::query()->fromSub($sub, 'order_totals')->where('total', '>', 100)->get();
     *
     * @param QueryBuilder|\Closure|string $query
     * @param string $alias  Alias for the derived table
     * @return $this
     */
    public function fromSub($query, string $alias): self {
        [$sql, $bindings] = $this->createSub($query);
        $this->fromSub = ['sql' => $sql, 'alias' => $alias, 'bindings' => $bindings];
        // Keep $this->table in sync so count/delete/update still work when possible.
        $this->table = $alias;
        return $this;
    }

    /**
     * Add a subquery to the SELECT clause (Eloquent-style selectSub).
     *
     * Usage:
     *   User::query()
     *       ->select('id', 'name')
     *       ->selectSub(function($q) {
     *           $q->from('posts')->selectRaw('COUNT(*)')->whereColumn('user_id', 'users.id');
     *       }, 'post_count')
     *       ->get();
     *
     * @param QueryBuilder|\Closure|string $query
     * @param string $alias  Column alias for the subquery result
     * @return $this
     */
    public function selectSub($query, string $alias): self {
        [$sql, $bindings] = $this->createSub($query);
        // Store as a raw select entry so buildSelectQuery() renders it unquoted.
        $this->selects[] = ['raw' => "($sql) AS " . Helpers::quoteIdentifier($alias), 'bindings' => $bindings];
        return $this;
    }

    /**
     * Add a WHERE column OP (subquery) clause (Eloquent-style whereSub).
     *
     * Usage:
     *   User::query()->whereSub('id', 'IN', function($q) {
     *       $q->from('role_user')->select('user_id')->where('role_id', 1);
     *   })->get();
     *
     *   // Or with a comparison operator:
     *   Order::query()->whereSub('total', '>', function($q) {
     *       $q->from('orders')->selectRaw('AVG(total)');
     *   })->get();
     *
     * @param string $column
     * @param string $operator
     * @param QueryBuilder|\Closure|string $query
     * @return $this
     */
    public function whereSub(string $column, string $operator, $query): self {
        Helpers::validateOperator($operator);
        [$sql, $bindings] = $this->createSub($query);
        $this->wheres[] = Helpers::quoteIdentifier($column) . " $operator ($sql)";
        foreach ($bindings as $b) {
            $this->bindings[] = $b;
        }
        return $this;
    }

    /**
     * OR version of whereSub.
     *
     * @param string $column
     * @param string $operator
     * @param QueryBuilder|\Closure|string $query
     * @return $this
     */
    public function orWhereSub(string $column, string $operator, $query): self {
        Helpers::validateOperator($operator);
        [$sql, $bindings] = $this->createSub($query);
        $this->wheres[] = 'OR ' . Helpers::quoteIdentifier($column) . " $operator ($sql)";
        foreach ($bindings as $b) {
            $this->bindings[] = $b;
        }
        return $this;
    }

    /**
     * Add a WHERE column IN (subquery) clause (Eloquent-style whereInSub).
     *
     * Usage:
     *   User::query()->whereInSub('id', function($q) {
     *       $q->from('role_user')->select('user_id')->where('role_id', 1);
     *   })->get();
     *
     * @param string $column
     * @param QueryBuilder|\Closure|string $query
     * @return $this
     */
    public function whereInSub(string $column, $query): self {
        return $this->whereSub($column, 'IN', $query);
    }

    /**
     * Add a WHERE column NOT IN (subquery) clause.
     *
     * @param string $column
     * @param QueryBuilder|\Closure|string $query
     * @return $this
     */
    public function whereNotInSub(string $column, $query): self {
        return $this->whereSub($column, 'NOT IN', $query);
    }

    /**
     * Add an OR WHERE column IN (subquery) clause.
     *
     * @param string $column
     * @param QueryBuilder|\Closure|string $query
     * @return $this
     */
    public function orWhereInSub(string $column, $query): self {
        return $this->orWhereSub($column, 'IN', $query);
    }

    /**
     * Add an OR WHERE column NOT IN (subquery) clause.
     *
     * @param string $column
     * @param QueryBuilder|\Closure|string $query
     * @return $this
     */
    public function orWhereNotInSub(string $column, $query): self {
        return $this->orWhereSub($column, 'NOT IN', $query);
    }

    public function where($column, $operator = null, $value = null) {
        // Support associative array: ['col' => 'val', ...]
        if (is_array($column)) {
            $isAssoc = array_keys($column) !== range(0, count($column) - 1);
            if ($isAssoc) {
                foreach ($column as $key => $val) {
                    $this->where($key, '=', $val);
                }
            } else {
                // Array of arrays: [['col', 'op', 'val']] or [['col', 'val']]
                foreach ($column as $cond) {
                    if (is_array($cond)) {
                        if (count($cond) === 3) {
                            $this->where($cond[0], $cond[1], $cond[2]);
                        } elseif (count($cond) === 2) {
                            $this->where($cond[0], '=', $cond[1]);
                        }
                    }
                }
            }
            return $this;
        }
        // Eloquent-style scalar subquery: where('column', function ($query) {})
        if (is_string($column) && $operator instanceof \Closure && $value === null) {
            return $this->whereSub($column, '=', $operator);
        }
        if ($column instanceof \Closure) {
            // Nested group: build SQL preserving explicit OR prefixes
            $nested = new self($this->model, false);
            $column($nested);
            $group = $nested->wheres;
            $bindings = $nested->bindings;
            if (!empty($group)) {
                $groupSql = '';
                foreach ($group as $i => $g) {
                    if ($i === 0) {
                        // If the first element begins with an OR, strip it
                        $groupSql .= preg_replace('/^\s*OR\s+/i', '', $g);
                    } else {
                        if (preg_match('/^\s*OR\s+/i', $g)) {
                            // Preserve OR by appending as-is (with a space)
                            $groupSql .= ' ' . preg_replace('/^\s*/', '', $g);
                        } else {
                            $groupSql .= ' AND ' . $g;
                        }
                    }
                }
                $this->wheres[] = '(' . $groupSql . ')';
                $this->bindings = array_merge($this->bindings, $bindings);
            }
            return $this;
        }
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        // Cast DateTime for casted columns (handle nulls too)
        if (isset($this->casts[$column])) {
            $cast = $this->casts[$column];
            if (($cast === 'datetime' || $cast === 'timestamp') && $value instanceof \DateTime) {
                if ($cast === 'datetime') {
                    $value = $value->format('Y-m-d H:i:s');
                } else {
                    $value = $value->getTimestamp();
                }
            } elseif ($cast === 'datetime' && is_string($value) && strtotime($value) !== false) {
                // If a string is passed, normalize to Y-m-d H:i:s
                $value = date('Y-m-d H:i:s', strtotime($value));
            }
        }
        // Always convert DateTime to string for SQL
        if ($value instanceof \DateTime) {
            $value = $value->format('Y-m-d H:i:s');
        }
        $this->wheres[] = Helpers::quoteIdentifier($column) . " $operator %s";
        $this->bindings[] = $value;
        return $this;
    }

    public function orWhere($column, $operator = null, $value = null) {
        if ($column instanceof \Closure) {
            $nested = new self($this->model, false);
            $column($nested);
            $group = $nested->wheres;
            $bindings = $nested->bindings;
            if (!empty($group)) {
                $groupSql = '';
                foreach ($group as $i => $g) {
                    if ($i === 0) {
                        $groupSql .= preg_replace('/^\s*OR\s+/i', '', $g);
                    } else {
                        if (preg_match('/^\s*OR\s+/i', $g)) {
                            $groupSql .= ' ' . preg_replace('/^\s*/', '', $g);
                        } else {
                            $groupSql .= ' AND ' . $g;
                        }
                    }
                }
                $this->wheres[] = 'OR (' . $groupSql . ')';
                $this->bindings = array_merge($this->bindings, $bindings);
            }
            return $this;
        }
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        $this->wheres[] = 'OR ' . Helpers::quoteIdentifier($column) . " $operator %s";
        $this->bindings[] = $value;
        return $this;
    }

    /**
     * Add a raw SQL WHERE clause, with optional bindings (%s-style placeholders,
     * matching the rest of WPORM — they're passed straight to $wpdb->prepare).
     * Usage: ->whereRaw('price > %s', [100])
     *        ->whereRaw('YEAR(created_at) = %s AND MONTH(created_at) = %s', [2025, 6])
     *
     * @param string $sql
     * @param array $bindings
     * @return $this
     */
    public function whereRaw($sql, array $bindings = []) {
        $this->wheres[] = $sql;
        foreach ($bindings as $b) {
            $this->bindings[] = $b;
        }
        return $this;
    }

    /**
     * Add a raw SQL OR WHERE clause, with optional bindings.
     * Usage: ->orWhereRaw('price > %s', [100])
     *
     * @param string $sql
     * @param array $bindings
     * @return $this
     */
    public function orWhereRaw($sql, array $bindings = []) {
        $this->wheres[] = 'OR ' . $sql;
        foreach ($bindings as $b) {
            $this->bindings[] = $b;
        }
        return $this;
    }

    public function whereIn($column, array $values) {
        if (is_array($column)) {
            return $this->whereCompositeIn($column, $values);
        }
        if (empty($values)) {
            // Always false
            $this->wheres[] = '0=1';
            return $this;
        }

        $placeholders = implode(', ', array_fill(0, count($values), '%s'));
        $this->wheres[] = Helpers::quoteIdentifier($column) . " IN ($placeholders)";
        foreach ($values as $v) {
            $this->bindings[] = $v;
        }
        return $this;
    }

    /**
     * Add a WHERE clause matching any of the supplied composite-key tuples.
     *
     * @param array<int, string> $columns
     * @param array<int, array<int, mixed>> $tuples
     * @return $this
     */
    public function whereCompositeIn(array $columns, array $tuples, $boolean = 'AND') {
        if (empty($columns) || empty($tuples)) {
            $this->wheres[] = strtoupper($boolean) === 'OR' ? 'OR 0=1' : '0=1';
            return $this;
        }

        $groups = [];
        foreach ($tuples as $tuple) {
            if (count($tuple) !== count($columns)) {
                throw new \InvalidArgumentException('Composite key tuple size must match the column count.');
            }
            $conditions = [];
            foreach (array_values($columns) as $index => $column) {
                $conditions[] = Helpers::quoteIdentifier($column) . ' = %s';
                $this->bindings[] = $tuple[$index];
            }
            $groups[] = '(' . implode(' AND ', $conditions) . ')';
        }
        $prefix = strtoupper($boolean) === 'OR' ? 'OR ' : '';
        $this->wheres[] = $prefix . '(' . implode(' OR ', $groups) . ')';
        return $this;
    }

    public function whereNotIn($column, array $values) {
        if (is_array($column)) {
            return $this->whereCompositeNotIn($column, $values);
        }
        if (empty($values)) {
            // Always true
            return $this;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '%s'));
        $this->wheres[] = Helpers::quoteIdentifier($column) . " NOT IN ($placeholders)";
        foreach ($values as $v) {
            $this->bindings[] = $v;
        }
        return $this;
    }

    public function orWhereIn($column, array $values) {
        if (is_array($column)) {
            return $this->whereCompositeIn($column, $values, 'OR');
        }
        if (empty($values)) {
            $this->wheres[] = 'OR 0=1';
            return $this;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '%s'));
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " IN ($placeholders)";
        foreach ($values as $v) {
            $this->bindings[] = $v;
        }
        return $this;
    }

    public function orWhereNotIn($column, array $values) {
        if (is_array($column)) {
            return $this->whereCompositeNotIn($column, $values, 'OR');
        }
        if (empty($values)) {
            return $this;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '%s'));
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " NOT IN ($placeholders)";
        foreach ($values as $v) {
            $this->bindings[] = $v;
        }
        return $this;
    }

    /**
     * Add a WHERE clause excluding all supplied composite-key tuples.
     *
     * @param array<int, string> $columns
     * @param array<int, array<int, mixed>> $tuples
     * @return $this
     */
    public function whereCompositeNotIn(array $columns, array $tuples, $boolean = 'AND') {
        if (empty($columns) || empty($tuples)) {
            return $this;
        }

        $groups = [];
        foreach ($tuples as $tuple) {
            if (count($tuple) !== count($columns)) {
                throw new \InvalidArgumentException('Composite key tuple size must match the column count.');
            }
            $conditions = [];
            foreach (array_values($columns) as $index => $column) {
                $conditions[] = Helpers::quoteIdentifier($column) . ' = %s';
                $this->bindings[] = $tuple[$index];
            }
            $groups[] = '(' . implode(' AND ', $conditions) . ')';
        }

        $prefix = strtoupper($boolean) === 'OR' ? 'OR ' : '';
        $this->wheres[] = $prefix . 'NOT (' . implode(' OR ', $groups) . ')';
        return $this;
    }

    public function whereLike($column, $value) {
        $this->wheres[] = Helpers::quoteIdentifier($column) . " LIKE %s";
        $this->bindings[] = $value;
        return $this;
    }

    public function orWhereLike($column, $value) {
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " LIKE %s";
        $this->bindings[] = $value;
        return $this;
    }

    public function whereNotLike($column, $value) {
        $this->wheres[] = Helpers::quoteIdentifier($column) . " NOT LIKE %s";
        $this->bindings[] = $value;
        return $this;
    }

    public function orWhereNotLike($column, $value) {
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " NOT LIKE %s";
        $this->bindings[] = $value;
        return $this;
    }

    public function whereNot($column, $operator = null, $value = null) {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        // Use '!=' instead of 'NOT =' for equality
        if ($operator === '=') {
            $this->wheres[] = Helpers::quoteIdentifier($column) . " != %s";
        } else {
            $this->wheres[] = Helpers::quoteIdentifier($column) . " NOT $operator %s";
        }
        $this->bindings[] = $value;
        return $this;
    }

    public function orWhereNot($column, $operator = null, $value = null) {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        // Use '!=' instead of 'NOT =' for equality
        if ($operator === '=') {
            $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " != %s";
        } else {
            $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " NOT $operator %s";
        }
        $this->bindings[] = $value;
        return $this;
    }

    public function whereAny(array $conditions) {
        $orGroup = [];
        $bindings = [];
        foreach ($conditions as $cond) {
            if (is_array($cond)) {
                if (count($cond) === 3) {
                    Helpers::validateOperator($cond[1]);
                    $orGroup[] = Helpers::quoteIdentifier($cond[0]) . " $cond[1] %s";
                    $bindings[] = $cond[2];
                } elseif (count($cond) === 2) {
                    $orGroup[] = Helpers::quoteIdentifier($cond[0]) . " = %s";
                    $bindings[] = $cond[1];
                }
            } elseif (is_string($cond)) {
                $orGroup[] = $cond;
            }
        }
        if ($orGroup) {
            $this->wheres[] = '(' . implode(' OR ', $orGroup) . ')';
            foreach ($bindings as $b) {
                $this->bindings[] = $b;
            }
        }
        return $this;
    }

    public function orWhereAny(array $conditions) {
        $orGroup = [];
        $bindings = [];
        foreach ($conditions as $cond) {
            if (is_array($cond)) {
                if (count($cond) === 3) {
                    Helpers::validateOperator($cond[1]);
                    $orGroup[] = Helpers::quoteIdentifier($cond[0]) . " $cond[1] %s";
                    $bindings[] = $cond[2];
                } elseif (count($cond) === 2) {
                    $orGroup[] = Helpers::quoteIdentifier($cond[0]) . " = %s";
                    $bindings[] = $cond[1];
                }
            } elseif (is_string($cond)) {
                $orGroup[] = $cond;
            }
        }
        if ($orGroup) {
            $this->wheres[] = 'OR (' . implode(' OR ', $orGroup) . ')';
            foreach ($bindings as $b) {
                $this->bindings[] = $b;
            }
        }
        return $this;
    }

    public function whereAll(array $conditions) {
        $andGroup = [];
        $bindings = [];
        foreach ($conditions as $cond) {
            if (is_array($cond)) {
                if (count($cond) === 3) {
                    Helpers::validateOperator($cond[1]);
                    $andGroup[] = Helpers::quoteIdentifier($cond[0]) . " $cond[1] %s";
                    $bindings[] = $cond[2];
                } elseif (count($cond) === 2) {
                    $andGroup[] = Helpers::quoteIdentifier($cond[0]) . " = %s";
                    $bindings[] = $cond[1];
                }
            } elseif (is_string($cond)) {
                $andGroup[] = $cond;
            }
        }
        if ($andGroup) {
            $this->wheres[] = '(' . implode(' AND ', $andGroup) . ')';
            foreach ($bindings as $b) {
                $this->bindings[] = $b;
            }
        }
        return $this;
    }

    public function orWhereAll(array $conditions) {
        $andGroup = [];
        $bindings = [];
        foreach ($conditions as $cond) {
            if (is_array($cond)) {
                if (count($cond) === 3) {
                    Helpers::validateOperator($cond[1]);
                    $andGroup[] = Helpers::quoteIdentifier($cond[0]) . " $cond[1] %s";
                    $bindings[] = $cond[2];
                } elseif (count($cond) === 2) {
                    $andGroup[] = Helpers::quoteIdentifier($cond[0]) . " = %s";
                    $bindings[] = $cond[1];
                }
            } elseif (is_string($cond)) {
                $andGroup[] = $cond;
            }
        }
        if ($andGroup) {
            $this->wheres[] = 'OR (' . implode(' AND ', $andGroup) . ')';
            foreach ($bindings as $b) {
                $this->bindings[] = $b;
            }
        }
        return $this;
    }

    public function whereNone(array $conditions) {
        $notGroup = [];
        $bindings = [];
        foreach ($conditions as $cond) {
            if (is_array($cond)) {
                if (count($cond) === 3) {
                    Helpers::validateOperator($cond[1]);
                    $notGroup[] = Helpers::quoteIdentifier($cond[0]) . " $cond[1] %s";
                    $bindings[] = $cond[2];
                } elseif (count($cond) === 2) {
                    $notGroup[] = Helpers::quoteIdentifier($cond[0]) . " = %s";
                    $bindings[] = $cond[1];
                }
            } elseif (is_string($cond)) {
                $notGroup[] = $cond;
            }
        }
        if ($notGroup) {
            $this->wheres[] = 'NOT (' . implode(' OR ', $notGroup) . ')';
            foreach ($bindings as $b) {
                $this->bindings[] = $b;
            }
        }
        return $this;
    }

    public function orWhereNone(array $conditions) {
        $notGroup = [];
        $bindings = [];
        foreach ($conditions as $cond) {
            if (is_array($cond)) {
                if (count($cond) === 3) {
                    Helpers::validateOperator($cond[1]);
                    $notGroup[] = Helpers::quoteIdentifier($cond[0]) . " $cond[1] %s";
                    $bindings[] = $cond[2];
                } elseif (count($cond) === 2) {
                    $notGroup[] = Helpers::quoteIdentifier($cond[0]) . " = %s";
                    $bindings[] = $cond[1];
                }
            } elseif (is_string($cond)) {
                $notGroup[] = $cond;
            }
        }
        if ($notGroup) {
            $this->wheres[] = 'OR NOT (' . implode(' OR ', $notGroup) . ')';
            foreach ($bindings as $b) {
                $this->bindings[] = $b;
            }
        }
        return $this;
    }

    public function whereBetween($column, array $values) {
        if (count($values) !== 2) {
            throw new \InvalidArgumentException('whereBetween expects exactly 2 values.');
        }
        $this->wheres[] = Helpers::quoteIdentifier($column) . " BETWEEN %s AND %s";
        $this->bindings[] = $values[0];
        $this->bindings[] = $values[1];
        return $this;
    }

    public function orWhereBetween($column, array $values) {
        if (count($values) !== 2) {
            throw new \InvalidArgumentException('orWhereBetween expects exactly 2 values.');
        }
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " BETWEEN %s AND %s";
        $this->bindings[] = $values[0];
        $this->bindings[] = $values[1];
        return $this;
    }

    public function whereNotBetween($column, array $values) {
        if (count($values) !== 2) {
            throw new \InvalidArgumentException('whereNotBetween expects exactly 2 values.');
        }
        $this->wheres[] = Helpers::quoteIdentifier($column) . " NOT BETWEEN %s AND %s";
        $this->bindings[] = $values[0];
        $this->bindings[] = $values[1];
        return $this;
    }

    public function orWhereNotBetween($column, array $values) {
        if (count($values) !== 2) {
            throw new \InvalidArgumentException('orWhereNotBetween expects exactly 2 values.');
        }
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " NOT BETWEEN %s AND %s";
        $this->bindings[] = $values[0];
        $this->bindings[] = $values[1];
        return $this;
    }

    // WHERE BETWEEN COLUMNS
    public function whereBetweenColumns($column, array $columns) {
        if (count($columns) !== 2) {
            throw new \InvalidArgumentException('whereBetweenColumns expects exactly 2 columns.');
        }
        $this->wheres[] = Helpers::quoteIdentifier($column) . " BETWEEN " . Helpers::quoteIdentifier($columns[0]) . " AND " . Helpers::quoteIdentifier($columns[1]);
        return $this;
    }

    public function orWhereBetweenColumns($column, array $columns) {
        if (count($columns) !== 2) {
            throw new \InvalidArgumentException('orWhereBetweenColumns expects exactly 2 columns.');
        }
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " BETWEEN " . Helpers::quoteIdentifier($columns[0]) . " AND " . Helpers::quoteIdentifier($columns[1]);
        return $this;
    }

    public function whereNotBetweenColumns($column, array $columns) {
        if (count($columns) !== 2) {
            throw new \InvalidArgumentException('whereNotBetweenColumns expects exactly 2 columns.');
        }
        $this->wheres[] = Helpers::quoteIdentifier($column) . " NOT BETWEEN " . Helpers::quoteIdentifier($columns[0]) . " AND " . Helpers::quoteIdentifier($columns[1]);
        return $this;
    }

    public function orWhereNotBetweenColumns($column, array $columns) {
        if (count($columns) !== 2) {
            throw new \InvalidArgumentException('orWhereNotBetweenColumns expects exactly 2 columns.');
        }
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " NOT BETWEEN " . Helpers::quoteIdentifier($columns[0]) . " AND " . Helpers::quoteIdentifier($columns[1]);
        return $this;
    }

    // WHERE NULL / NOT NULL
    public function whereNull($column) {
        $this->wheres[] = Helpers::quoteIdentifier($column) . " IS NULL";
        return $this;
    }

    public function orWhereNull($column) {
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " IS NULL";
        return $this;
    }

    public function whereNotNull($column) {
        $this->wheres[] = Helpers::quoteIdentifier($column) . " IS NOT NULL";
        return $this;
    }

    public function orWhereNotNull($column) {
        $this->wheres[] = "OR " . Helpers::quoteIdentifier($column) . " IS NOT NULL";
        return $this;
    }

    // WHERE DATE/TIME PARTS
    public function whereDate($column, $value) {
        $this->wheres[] = "DATE(" . Helpers::quoteIdentifier($column) . ") = %s";
        $this->bindings[] = $value;
        return $this;
    }
    public function whereMonth($column, $value) {
        $this->wheres[] = "MONTH(" . Helpers::quoteIdentifier($column) . ") = %s";
        $this->bindings[] = $value;
        return $this;
    }
    public function whereDay($column, $value) {
        $this->wheres[] = "DAY(" . Helpers::quoteIdentifier($column) . ") = %s";
        $this->bindings[] = $value;
        return $this;
    }
    public function whereYear($column, $value) {
        $this->wheres[] = "YEAR(" . Helpers::quoteIdentifier($column) . ") = %s";
        $this->bindings[] = $value;
        return $this;
    }
    public function whereTime($column, $value) {
        $this->wheres[] = "TIME(" . Helpers::quoteIdentifier($column) . ") = %s";
        $this->bindings[] = $value;
        return $this;
    }

    // WHERE PAST/FUTURE/TODAY
    public function wherePast($column) {
        $this->wheres[] = Helpers::quoteIdentifier($column) . " < CURDATE()";
        return $this;
    }
    public function whereFuture($column) {
        $this->wheres[] = Helpers::quoteIdentifier($column) . " > CURDATE()";
        return $this;
    }
    public function whereToday($column) {
        $this->wheres[] = "DATE(" . Helpers::quoteIdentifier($column) . ") = CURDATE()";
        return $this;
    }
    public function whereBeforeToday($column) {
        $this->wheres[] = "DATE(" . Helpers::quoteIdentifier($column) . ") < CURDATE()";
        return $this;
    }
    public function whereAfterToday($column) {
        $this->wheres[] = "DATE(" . Helpers::quoteIdentifier($column) . ") > CURDATE()";
        return $this;
    }

    // WHERE COLUMN COMPARISON
    public function whereColumn($first, $operator, $second = null) {
        if ($second === null) {
            $second = $operator;
            $operator = '=';
        }
        if (is_array($first) || is_array($second)) {
            $first = array_values((array) $first);
            $second = array_values((array) $second);
            if (count($first) !== count($second)) {
                throw new \InvalidArgumentException('Composite column counts must match.');
            }
            if ($second === []) {
                return $this;
            }
            Helpers::validateOperator($operator);
            foreach ($first as $index => $column) {
                $this->whereColumn($column, $operator, $second[$index]);
            }
            return $this;
        }
        Helpers::validateOperator($operator);
    $this->wheres[] = Helpers::quoteIdentifier($first) . " $operator " . Helpers::quoteIdentifier($second);
        return $this;
    }
    public function orWhereColumn($first, $operator, $second = null) {
        if ($second === null) {
            $second = $operator;
            $operator = '=';
        }
        if (is_array($first) || is_array($second)) {
            $first = array_values((array) $first);
            $second = array_values((array) $second);
            if (count($first) !== count($second)) {
                throw new \InvalidArgumentException('Composite column counts must match.');
            }
            if ($second === []) {
                return $this;
            }
            Helpers::validateOperator($operator);
            foreach ($first as $index => $column) {
                $this->orWhereColumn($column, $operator, $second[$index]);
            }
            return $this;
        }
        Helpers::validateOperator($operator);
    $this->wheres[] = "OR " . Helpers::quoteIdentifier($first) . " $operator " . Helpers::quoteIdentifier($second);
        return $this;
    }

    public function orderBy($column, $direction = 'asc') {
        $direction = strtolower(trim($direction));
        if ($direction !== 'asc' && $direction !== 'desc') {
            throw new \InvalidArgumentException(
                "Invalid ORDER BY direction: '{$direction}'. Must be 'asc' or 'desc'."
            );
        }
        $this->orders[] = Helpers::quoteIdentifier($column) . ' ' . $direction;
        return $this;
    }

    /**
     * Add a raw ORDER BY clause. Bindings (if any) will be appended to the query bindings
     * and the raw SQL will be used as-is in the ORDER BY clause.
     * Usage: ->orderByRaw('FIELD(status, ?, ?)', ['active','pending'])
     */
    public function orderByRaw($sql, array $bindings = []) {
        $this->orders[] = ['raw' => $sql, 'bindings' => $bindings];
        return $this;
    }

    /**
     * Order by latest (descending, default column 'created_at')
     */
    public function latest($column = 'created_at') {
        return $this->orderBy($column, 'desc');
    }

    /**
     * Order by oldest (ascending, default column 'created_at')
     */
    public function oldest($column = 'created_at') {
        return $this->orderBy($column, 'asc');
    }

    /**
     * Order randomly
     */
    public function inRandomOrder() {
        $this->orders[] = 'RAND()';
        return $this;
    }

    /**
     * Remove all order by clauses and optionally apply a new order.
     *
     * @param string|null $column
     * @param string $direction
     * @return $this
     */
    public function reorder($column = null, $direction = 'asc') {
        $this->orders = [];
        if ($column !== null) {
            $this->orderBy($column, $direction);
        }
        return $this;
    }

    /**
     * Lock the selected rows for update (Eloquent-style).
     *
     * @return $this
     */
    public function lockForUpdate() {
        $this->lock = 'FOR UPDATE';
        return $this;
    }

    /**
     * Lock the selected rows in shared mode (Eloquent-style equivalent for MySQL).
     *
     * @return $this
     */
    public function sharedLock() {
        $this->lock = 'LOCK IN SHARE MODE';
        return $this;
    }

    public function limit($limit) {
        $this->limit = abs((int)$limit);
        return $this;
    }

    public function offset($offset) {
        $this->offset = abs((int)$offset);
        return $this;
    }

    /**
     * Order by the latest (most recent) record for hasOneOfMany relationships.
     *
     * Usage:
     *   public function latestPost() {
     *       return $this->hasOne(Post::class)->latestOfMany();
     *   }
     *
     * @param string $column  Column to order by (default: 'created_at')
     * @return $this
     */
    public function latestOfMany(string $column = 'created_at'): self {
        $this->orderBy($column, 'desc');
        return $this;
    }

    /**
     * Order by the oldest (least recent) record for hasOneOfMany relationships.
     *
     * Usage:
     *   public function oldestPost() {
     *       return $this->hasOne(Post::class)->oldestOfMany();
     *   }
     *
     * @param string $column  Column to order by (default: 'created_at')
     * @return $this
     */
    public function oldestOfMany(string $column = 'created_at'): self {
        $this->orderBy($column, 'asc');
        return $this;
    }

    /**
     * Order by the largest value for hasOneOfMany relationships.
     *
     * Usage:
     *   public function largestOrder() {
     *       return $this->hasOne(Order::class)->largestOfMany('total');
     *   }
     *
     * @param string $column  Column to order by (required)
     * @return $this
     */
    public function largestOfMany(string $column): self {
        $this->orderBy($column, 'desc');
        return $this;
    }

    /**
     * Order by the smallest value for hasOneOfMany relationships.
     *
     * Usage:
     *   public function smallestOrder() {
     *       return $this->hasOne(Order::class)->smallestOfMany('total');
     *   }
     *
     * @param string $column  Column to order by (required)
     * @return $this
     */
    public function smallestOfMany(string $column): self {
        $this->orderBy($column, 'asc');
        return $this;
    }

    /**
     * Eager load relation with constraints (closure).
     * Usage: ->with(['history' => function($query) { $query->where(...); }])
     */
    public function with($relations) {
        if (!is_array($relations)) {
            $relations = func_get_args();
        }
        foreach ($relations as $key => $value) {
            if (is_int($key)) {
                $this->with[] = $value;
            } else {
                $this->with[$key] = $value;
            }
        }
        return $this;
    }

    /**
     * Exclude the given relation(s) from eager loading (Eloquent-style without()).
     *
     * Handy for dropping one relation from an existing with() chain, e.g. when
     * building queries conditionally:
     *
     * Usage:
     *   User::with(['posts', 'comments'])->without('comments')->get();
     *   $query = Post::with(['author', 'tags', 'comments']);
     *   if ($skipComments) { $query->without('comments'); }
     *
     * @param array|string $relations Relation name(s) to exclude.
     * @return $this
     */
    public function without($relations) {
        foreach ((array) $relations as $name) {
            // String-keyed form: ->with(['posts' => constraint])
            unset($this->with[$name]);
            // Numeric form: ->with('posts') / ->with(['posts', ...])
            $key = array_search($name, $this->with, true);
            if ($key !== false && is_int($key)) {
                unset($this->with[$key]);
            }
        }
        return $this;
    }

    /**
     * Eager load a relation limited to specific columns (Eloquent-style
     * "select specific columns on relation").
     *
     * Shorthand for with([$relation => ['columns' => $columns]]). The columns
     * required for mapping results back onto parents (foreign keys, owner
     * keys, pivot grouping aliases) are always included automatically, so you
     * only list what you actually need:
     *
     * Usage:
     *   Post::withOnly('author', ['name', 'email'])->get();
     *
     * Combine with constraints via the options-array form of with():
     *   Post::with(['author' => [
     *       'columns'    => ['name'],
     *       'constraint' => fn($q) => $q->where('active', 1),
     *   ]])->get();
     *
     * @param string $relation Relation name.
     * @param array  $columns  Columns to select on the related table.
     * @return $this
     */
    public function withOnly(string $relation, array $columns) {
        return $this->with([$relation => ['columns' => array_values($columns)]]);
    }

    /**
     * Select additional pivot table columns for belongsToMany relationships.
     *
     * The pivot columns will be accessible on the related model via $model->pivot->column.
     *
     * Usage:
     *   // Single column
     *   $post->tags()->withPivot('order')->get();
     *
     *   // Multiple columns
     *   $post->tags()->withPivot('order', 'active')->get();
     *
     *   // With timestamps
     *   $post->tags()->withPivot('order')->withTimestamps()->get();
     *
     * @param string ...$columns  Pivot column names to select
     * @return $this
     */
    public function withPivot(string ...$columns): self {
        $this->withPivot = array_unique(array_merge($this->withPivot, $columns));
        return $this;
    }

    /**
     * Include pivot table timestamps (created_at, updated_at) in the query.
     *
     * The timestamps will be accessible on the related model via $model->pivot->created_at.
     *
     * Usage:
     *   $post->tags()->withTimestamps()->get();
     *
     * @return $this
     */
    public function withTimestamps(): self {
        $this->pivotTimestamps = true;
        return $this;
    }

    /**
     * Specify a custom pivot class to use for this relationship.
     *
     * The custom class must extend MJ\WPORM\Pivot and will be instantiated
     * for each pivot record instead of the default Pivot class.
     *
     * Usage:
     *   $post->tags()->using(TagPost::class)->get();
     *
     * @param class-string<Pivot> $class  The pivot class to use
     * @return $this
     */
    public function using(string $class): self {
        $this->pivotClass = $class;
        return $this;
    }

    /**
     * Get the pivot columns configured for this query.
     *
     * @return array<string>
     */
    public function getPivotColumns(): array {
        return $this->withPivot;
    }

    /**
     * Check if pivot timestamps are enabled.
     *
     * @return bool
     */
    public function getPivotTimestamps(): bool {
        return $this->pivotTimestamps;
    }

    /**
     * Get the custom pivot class, if any.
     *
     * @return class-string<Pivot>|null
     */
    public function getPivotClass(): ?string {
        return $this->pivotClass;
    }

    /**
     * Eager load a relationship COUNT onto each result model, without
     * loading the relation's actual records (Eloquent-style withCount()).
     *
     * Adds a `{relation}_count` integer attribute to every returned model
     * (e.g. `posts_count` for `withCount('posts')`), computed via a single
     * batched/grouped query per relation — never one query per row.
     *
     * Accepts the same shapes as with():
     *   ->withCount('posts')
     *   ->withCount(['posts', 'comments'])
     *   ->withCount(['posts' => function($q) { $q->where('published', 1); }])
     *
     * A custom output column name is supported via "relation as alias",
     * matching Eloquent:
     *   ->withCount('posts as published_posts_count')
     *   // combined with a constraint:
     *   ->withCount(['posts as published_posts_count' => function($q) {
     *       $q->where('published', 1);
     *   }])
     *
     * Supported relation types: hasOne, hasMany, belongsTo, belongsToMany,
     * hasManyThrough, morphOne, morphMany. (morphTo is not supported for
     * counting — same as Eloquent — since the related type varies per row.)
     *
     * @param array|string $relations
     * @return $this
     */
    public function withCount($relations) {
        if (!is_array($relations)) {
            $relations = func_get_args();
        }
        foreach ($relations as $key => $value) {
            if (is_int($key)) {
                // No constraint — $value is the relation name (optionally "rel as alias").
                [$relation, $alias] = $this->parseWithCountName($value);
                $this->withCount[$relation] = ['alias' => $alias, 'constraint' => null];
            } else {
                // $key is the relation name (optionally "rel as alias"), $value is the constraint.
                [$relation, $alias] = $this->parseWithCountName($key);
                $this->withCount[$relation] = ['alias' => $alias, 'constraint' => $value];
            }
        }
        return $this;
    }

    /**
     * Split a withCount() relation spec into [relationName, outputAlias].
     * Supports "relation as alias" syntax; defaults the alias to
     * "{relation}_count" when no explicit alias is given.
     *
     * @param string $name
     * @return array{0: string, 1: string}
     */
    protected function parseWithCountName($name) {
        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $name, $m)) {
            return [trim($m[1]), trim($m[2])];
        }
        return [$name, $name . '_count'];
    }

    /**
     * Parse an aggregate relation spec into [relationName, outputAlias].
     * Supports "relation as alias" syntax; defaults the alias to
     * "{relation}_{function}" when no explicit alias is given.
     *
     * @param string $name  e.g. "orders" or "orders as total_revenue"
     * @param string $function  One of sum, avg, min, max
     * @return array{0: string, 1: string}
     */
    protected function parseWithAggregateName($name, string $function): array {
        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $name, $m)) {
            return [trim($m[1]), trim($m[2])];
        }
        return [$name, $name . '_' . $function];
    }

    /**
     * Register aggregate sub-selects for sum/avg/min/max on relations.
     *
     * Usage:
     *   ->withSum('orders', 'total')
     *   ->withAvg('reviews', 'rating')
     *   ->withMin('orders', 'total')
     *   ->withMax('orders', 'total')
     *   ->withSum(['orders', 'payments as total_paid'], 'amount')
     *   ->withSum(['orders' => function($q) { $q->where('status', 'completed'); }], 'total')
     *
     * @param string|array $relations
     * @param string $column  The column to aggregate on the related table
     * @return $this
     */
    public function withSum($relations, string $column) {
        return $this->registerAggregate($relations, $column, 'sum');
    }

    public function withAvg($relations, string $column) {
        return $this->registerAggregate($relations, $column, 'avg');
    }

    public function withMin($relations, string $column) {
        return $this->registerAggregate($relations, $column, 'min');
    }

    public function withMax($relations, string $column) {
        return $this->registerAggregate($relations, $column, 'max');
    }

    protected function registerAggregate($relations, string $column, string $function): self {
        // Normalize to array
        if (!is_array($relations)) {
            $relations = [$relations];
        }
        foreach ($relations as $key => $value) {
            if (is_int($key)) {
                [$relation, $alias] = $this->parseWithAggregateName($value, $function);
                $this->withAggregate[$relation] = [
                    'column'     => $column,
                    'function'   => $function,
                    'alias'      => $alias,
                    'constraint' => null,
                ];
            } else {
                [$relation, $alias] = $this->parseWithAggregateName($key, $function);
                $this->withAggregate[$relation] = [
                    'column'     => $column,
                    'function'   => $function,
                    'alias'      => $alias,
                    'constraint' => $value,
                ];
            }
        }
        return $this;
    }

    /**
     * Include soft-deleted records in results.
     */
    public $withTrashed = false;

    /**
     * Only return soft-deleted records.
     */
    public $onlyTrashed = false;

    /**
     * Tracks whether the automatic soft-delete constraint has already been applied.
     */
    protected $softDeleteScopeApplied = false;

    /**
     * Apply the model's soft-delete constraint once for read/count queries.
     */
    protected function applySoftDeleteScope() {
        if ($this->softDeleteScopeApplied) {
            return;
        }

        if (!$this->model->getSoftDeletes()) {
            $this->softDeleteScopeApplied = true;
            return;
        }

        $deletedAt = $this->model->getDeletedAtColumn();
        $softDeleteType = $this->model->getSoftDeleteType();

        if ($softDeleteType === 'boolean') {
            if ($this->onlyTrashed) {
                $this->where($deletedAt, 1);
            } elseif (!$this->withTrashed) {
                $this->where($deletedAt, 0);
            }
        } else {
            if ($this->onlyTrashed) {
                $this->whereNotNull($deletedAt);
            } elseif (!$this->withTrashed) {
                $this->whereNull($deletedAt);
            }
        }

        $this->softDeleteScopeApplied = true;
    }

    /**
     * Restore soft-deleted records matching the query.
     * Supports both timestamp and boolean-flag soft deletes via SoftDeletes trait.
     */
    public function restore() {
        // Support both timestamp and boolean-flag soft deletes
        if ($this->model->getSoftDeletes()) {
            $deletedAt = $this->model->getDeletedAtColumn();
            // If using boolean flag (e.g., deleted = 1/0)
            if ($this->model->getSoftDeleteType() === 'boolean') {
                return $this->update([$deletedAt => 0]);
            }
            // Default: timestamp (e.g., deleted_at)
            return $this->update([$deletedAt => null]);
        }
        return false;
    }

    public function get() {
        $this->applySoftDeleteScope();
        $sql = $this->buildSelectQuery();
        $bindings = $this->getBindings();
        if (!empty($bindings)) {
            $sql = $this->wpdb->prepare($sql, ...$bindings);
        }
        // If bindings are empty, do not call prepare
        $results = $this->executeWithLogging(
            fn() => $this->wpdb->get_results($sql, ARRAY_A),
            $sql,
            $bindings
        );
        if (!$results) return new \MJ\WPORM\Collection([], get_class($this->model));
        $modelClass = get_class($this->model);
        if (!$this->model instanceof Model) {
            // Raw table query (DB::table()): hydrate as plain stdClass rows
            $models = array_map(fn($row) => (object) $row, $results);
        } else {
            $models = array_map(function ($row) use ($modelClass) {
                $instance = (new $modelClass)->newFromBuilder($row);
                $instance->fireModelEvent('retrieved');
                return $instance;
            }, $results);
        }
        // Eager load relations if requested
        if (!empty($this->with) && !empty($models)) {
            foreach ($this->with as $relation => $constraint) {
                if (is_int($relation)) {
                    $relation = $constraint;
                    $constraint = null;
                }
                $this->eagerLoadRelation($models, $relation, $constraint);
            }
        }
        // Load relationship counts if requested (withCount())
        if (!empty($this->withCount) && !empty($models)) {
            foreach ($this->withCount as $relation => $spec) {
                $this->loadRelationCount($models, $relation, $spec['alias'], $spec['constraint']);
            }
        }
        // Load aggregate sub-selects (withSum/withAvg/withMin/withMax)
        if (!empty($this->withAggregate) && !empty($models)) {
            foreach ($this->withAggregate as $relation => $spec) {
                $this->loadRelationAggregate($models, $relation, $spec['column'], $spec['function'], $spec['alias'], $spec['constraint']);
            }
        }
        return new \MJ\WPORM\Collection($models, $modelClass);
    }

    /**
     * Execute one query lazily and return models as a LazyCollection.
     *
     * Unlike lazy(), cursor() runs one SELECT and cannot eager load relations.
     *
     * @return LazyCollection
     */
    public function cursor(): LazyCollection {
        $modelClass = $this->model instanceof Model ? get_class($this->model) : null;
        return new LazyCollection(function () {
            return $this->cursorGenerator();
        }, $modelClass);
    }

    /**
     * @return \Generator<int, Model|object>
     */
    protected function cursorGenerator(): \Generator {
        $query = clone $this;
        $query->applySoftDeleteScope();
        $sql = $query->buildSelectQuery();
        $bindings = $query->getBindings();
        if (!empty($bindings)) {
            $sql = $query->wpdb->prepare($sql, ...$bindings);
        }
        $results = $query->executeWithLogging(
            fn() => $query->wpdb->get_results($sql, ARRAY_A),
            $sql,
            $bindings
        );
        if (!$results) {
            return;
        }
        if (!$this->model instanceof Model) {
            // Raw table query (DB::table()): yield plain stdClass rows
            foreach ($results as $row) {
                yield (object) $row;
            }
            return;
        }
        $modelClass = get_class($query->model);
        foreach ($results as $row) {
            $instance = (new $modelClass)->newFromBuilder($row);
            $instance->fireModelEvent('retrieved');
            yield $instance;
        }
    }

    public function first() {
        $previousLimit = $this->limit;
        $this->limit = 1;
        try {
            $results = $this->get();
            return $results[0] ?? null;
        } finally {
            $this->limit = $previousLimit;
        }
    }

    public function count() {
        $this->applySoftDeleteScope();
        $sql = $this->buildCountQuery();
        // When unions are present, buildCountQuery() wraps the combined
        // SELECT (minus its outer SELECT-list, which is blanked to '*' for
        // counting) as a derived table, so it needs the matching binding
        // set from getUnionWrappedBindings() — not the plain $this->bindings,
        // and not the full getBindings() (which would include orphaned
        // selectRaw() bindings for a SELECT list that isn't actually used).
        $bindings = !empty($this->unions)
            ? $this->getUnionWrappedBindings()
            : array_merge($this->getFromSubBindings(), $this->bindings);
        if (!empty($bindings)) {
            return (int) $this->executeWithLogging(
                fn() => $this->wpdb->get_var($this->wpdb->prepare($sql, ...$bindings)),
                $sql,
                $bindings
            );
        } else {
            return (int) $this->executeWithLogging(
                fn() => $this->wpdb->get_var($sql),
                $sql
            );
        }
    }

    public function delete() {
        $this->applySoftDeleteScope();
        $sql = $this->buildDeleteQuery();
        if (!empty($this->bindings)) {
            return $this->executeWithLogging(
                fn() => $this->wpdb->query($this->wpdb->prepare($sql, ...$this->bindings)),
                $sql,
                $this->bindings
            );
        } else {
            return $this->executeWithLogging(
                fn() => $this->wpdb->query($sql),
                $sql
            );
        }
    }

    /**
     * Truncate the model's table.
     * Usage: Model::query()->truncate();
     * This executes a TRUNCATE TABLE statement for the current model table.
     */
    public function truncate() {
        $sql = "TRUNCATE TABLE %s";
        $sql = $this->wpdb->prepare( $sql, Helpers::quoteIdentifier($this->table) );
        return $this->executeWithLogging(
            fn() => $this->wpdb->query($sql),
            $sql
        );
    }

    // -------------------------------------------------------------------------
    // Transactions
    // -------------------------------------------------------------------------

    /**
     * Execute a Closure within a database transaction (Eloquent-style).
     *
     * Automatically commits when the callback returns without throwing, and
     * rolls back + re-throws on any exception. The optional $attempts
     * parameter retries the whole callback up to that many times when a
     * deadlock or lock-wait-timeout is detected (MySQL error codes 1213 and
     * 1205), mirroring Laravel's DB::transaction() retry behaviour.
     *
     * The return value of the callback is forwarded to the caller so the
     * method is useful both for side-effect-only work and for transactional
     * reads that need to return data:
     *
     *   $user = User::query()->transaction(function() {
     *       $u = User::create(['name' => 'Alice']);
     *       Profile::create(['user_id' => $u->id]);
     *       return $u;
     *   });
     *
     * Nested calls are safe: the method tracks an internal depth counter and
     * only issues START TRANSACTION / COMMIT / ROLLBACK at the outermost
     * level, so inner calls participate in the outer transaction transparently
     * (analogous to Eloquent's transaction nesting via savepoints, but
     * without requiring SAVEPOINT support).
     *
     * @param \Closure $callback Receives no arguments.
     * @param int $attempts Max number of tries before propagating the exception.
     * @return mixed Whatever the callback returns.
     * @throws \Throwable Re-throws the last exception after all attempts fail.
     */
    public function transaction(\Closure $callback, int $attempts = 1) {
        return static::runTransaction($this->wpdb, $callback, $attempts);
    }

    /**
     * Manually begin a database transaction.
     *
     * Prefer transaction() for most use cases — it commits and rolls back
     * automatically. Use these lower-level methods only when you need
     * explicit control over the transaction boundary across multiple
     * statements that cannot be wrapped in a single closure.
     *
     * @return void
     */
    public function beginTransaction() {
        $this->wpdb->query('START TRANSACTION');
    }

    /**
     * Commit the current database transaction.
     * @return void
     */
    public function commit() {
        $this->wpdb->query('COMMIT');
    }

    /**
     * Roll back the current database transaction.
     * @return void
     */
    public function rollBack() {
        $this->wpdb->query('ROLLBACK');
    }

    /**
     * Shared implementation used by both QueryBuilder::transaction() and
     * DB::transaction(). Isolated here so DB can reuse the exact same logic
     * without duplicating it or having to instantiate a QueryBuilder.
     *
     * @param \wpdb $wpdb
     * @param \Closure $callback
     * @param int $attempts
     * @return mixed
     * @throws \Throwable
     */
    protected function executeWithLogging(callable $executor, string $sql, array $bindings = []) {
        $needsLogging = QueryLogger::isQueryLogging() || !empty(QueryLogger::getListeners());
        $needsDebug   = !empty($this->debug);
        $needsTiming  = $needsLogging || $needsDebug;

        $start  = $needsTiming ? microtime(true) : null;
        $result = $executor();

        if ($needsTiming) {
            $elapsed = (microtime(true) - $start) * 1000;

            if ($needsLogging) {
                QueryLogger::log($sql, $bindings, $elapsed);
            }

            if ($needsDebug) {
                error_log("[WPORM] {$elapsed}ms: {$sql}");
                if (!empty($bindings)) {
                    error_log("[WPORM] Bindings: " . print_r($bindings, true));
                }
            }
        }

        return $result;
    }

    public static function runTransaction($wpdb, \Closure $callback, int $attempts = 1) {
        $attempts = max(1, $attempts);

        for ($currentAttempt = 1; $currentAttempt <= $attempts; $currentAttempt++) {
            try {
                if ($wpdb->query('START TRANSACTION') === false) {
                    throw new \RuntimeException(
                        'Unable to start database transaction: ' . ($wpdb->last_error ?: 'unknown database error')
                    );
                }

                $result = $callback();
                if ($wpdb->query('COMMIT') === false) {
                    throw new \RuntimeException(
                        'Unable to commit database transaction: ' . ($wpdb->last_error ?: 'unknown database error')
                    );
                }
                return $result;
            } catch (\Throwable $e) {
                $wpdb->query('ROLLBACK');

                // Retry only on deadlock (1213) or lock-wait timeout (1205).
                if ($currentAttempt < $attempts && static::causedByDeadlock($e)) {
                    continue;
                }

                throw $e;
            }
        }
    }

    /**
     * Determine whether a Throwable was caused by a MySQL deadlock or
     * lock-wait timeout, which are safe to retry.
     *
     * MySQL error 1213 = "Deadlock found when trying to get lock"
     * MySQL error 1205 = "Lock wait timeout exceeded"
     *
     * @param \Throwable $e
     * @return bool
     */
    protected static function causedByDeadlock(\Throwable $e): bool {
        $message = $e->getMessage();
        return strpos($message, '1213') !== false
            || stripos($message, 'Deadlock') !== false
            || strpos($message, '1205') !== false
            || stripos($message, 'Lock wait timeout') !== false;
    }

    public function __call($method, $parameters) {
        $scopeMethod = 'scope' . ucfirst($method);
        if (method_exists($this->model, $scopeMethod)) {
            return $this->model->scope($method, ...$parameters);
        }

        if (strpos($method, 'where') === 0) {
            return $this->dynamicWhere($method, $parameters);
        }

        throw new \BadMethodCallException(
            "Method {$method} does not exist. If it's a query scope, "
            . "check that the model defines {$scopeMethod}()."
        );
    }

    /**
     * Add Eloquent-style WHERE clauses derived from a method name.
     *
     * StudlyCase column names are converted to snake_case, while "And" and
     * "Or" join multiple conditions:
     *   ->whereEmailAndFirstName($email, $firstName)
     *   ->whereStatusOrRole('active', 'admin')
     *
     * @param string $method
     * @param array $parameters
     * @return $this
     * @throws \BadMethodCallException
     * @throws \InvalidArgumentException
     */
    public function dynamicWhere($method, array $parameters) {
        $plan = $this->parseDynamicWhere($method);
        $expected = count($plan);
        $given = count($parameters);

        if ($given !== $expected) {
            throw new \InvalidArgumentException(
                "Dynamic where method {$method} expects {$expected} parameter(s), {$given} given."
            );
        }

        foreach ($plan as $index => $clause) {
            [$column, $boolean] = $clause;
            if ($boolean === 'or') {
                $this->orWhere($column, '=', $parameters[$index]);
            } else {
                $this->where($column, '=', $parameters[$index]);
            }
        }

        return $this;
    }

    /**
     * Parse and cache a dynamic where method into ordered column conditions.
     *
     * @param string $method
     * @return array<int, array{0: string, 1: string}>
     * @throws \BadMethodCallException
     */
    protected function parseDynamicWhere($method) {
        if (strpos($method, 'where') !== 0) {
            throw new \BadMethodCallException(
                "Dynamic where method {$method} must start with where."
            );
        }

        if (isset(static::$dynamicWhereCache[$method])) {
            return static::$dynamicWhereCache[$method];
        }

        $finder = substr($method, 5);
        if ($finder === '') {
            throw new \BadMethodCallException(
                "Dynamic where method {$method} must contain at least one column name."
            );
        }

        $segments = preg_split(
            '/(And|Or)(?=[A-Z])/',
            $finder,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        );

        $plan = [];
        $boolean = 'and';
        $expectsColumn = true;

        foreach ($segments as $segment) {
            if ($segment === 'And' || $segment === 'Or') {
                if ($expectsColumn || empty($plan)) {
                    throw new \BadMethodCallException(
                        "Dynamic where method {$method} contains an invalid boolean sequence."
                    );
                }

                $boolean = strtolower($segment);
                $expectsColumn = true;
                continue;
            }

            if (!$expectsColumn || !preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $segment)) {
                throw new \BadMethodCallException(
                    "Dynamic where method {$method} contains an invalid column segment."
                );
            }

            $column = strtolower(preg_replace('/(.)(?=[A-Z])/', '$1_', $segment));
            $plan[] = [$column, $boolean];
            $expectsColumn = false;
        }

        if (empty($plan) || $expectsColumn) {
            throw new \BadMethodCallException(
                "Dynamic where method {$method} is not a valid dynamic where."
            );
        }

        if (count(static::$dynamicWhereCache) >= static::DYNAMIC_WHERE_CACHE_LIMIT) {
            static::$dynamicWhereCache = [];
        }

        static::$dynamicWhereCache[$method] = $plan;
        return $plan;
    }

    // JSON WHERE CLAUSES
    public function whereJson($column, $operator = null, $value = null) {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        $jsonPath = $this->parseJsonPath($column);
        $this->wheres[] = "JSON_UNQUOTE(JSON_EXTRACT($jsonPath)) $operator %s";
        $this->bindings[] = $value;
        return $this;
    }

    public function orWhereJson($column, $operator = null, $value = null) {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        $jsonPath = $this->parseJsonPath($column);
        $this->wheres[] = "OR JSON_UNQUOTE(JSON_EXTRACT($jsonPath)) $operator %s";
        $this->bindings[] = $value;
        return $this;
    }

    public function whereJsonContains($column, $value) {
        $jsonPath = $this->parseJsonPath($column);
        $this->wheres[] = "JSON_CONTAINS(JSON_EXTRACT($jsonPath), %s)";
        $this->bindings[] = is_array($value) ? json_encode($value) : json_encode([$value]);
        return $this;
    }

    public function orWhereJsonContains($column, $value) {
        $jsonPath = $this->parseJsonPath($column);
        $this->wheres[] = "OR JSON_CONTAINS(JSON_EXTRACT($jsonPath), %s)";
        $this->bindings[] = is_array($value) ? json_encode($value) : json_encode([$value]);
        return $this;
    }

    public function whereJsonLength($column, $operator = null, $value = null) {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        $jsonPath = $this->parseJsonPath($column);
        $this->wheres[] = "JSON_LENGTH(JSON_EXTRACT($jsonPath)) $operator %s";
        $this->bindings[] = $value;
        return $this;
    }

    public function orWhereJsonLength($column, $operator = null, $value = null) {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        $jsonPath = $this->parseJsonPath($column);
        $this->wheres[] = "OR JSON_LENGTH(JSON_EXTRACT($jsonPath)) $operator %s";
        $this->bindings[] = $value;
        return $this;
    }

    /**
     * Add an INNER JOIN clause to the query.
     * Usage: ->join('table', 'table.col', '=', 'other.col')
     */
    public function join($table, $first = null, $operator = null, $second = null, $type = 'INNER') {
        if ($first instanceof \Closure) {
            // Support closure for advanced join conditions.
            // The sub-builder must NOT receive global scopes: its wheres are
            // spliced into the JOIN's ON clause, and global-scope constraints
            // (e.g. soft deletes) belong to the outer query's WHERE clause —
            // baking them into the ON condition would change join semantics.
            $join = new static($this->model, false);
            $first($join);
            $this->joins[] = [
                'type' => $type,
                'table' => $table,
                'clause' => $join->wheres ? '(' . implode(' AND ', $join->wheres) . ')' : '1=1',
                'bindings' => $join->bindings,
            ];
        } elseif ($first && $operator && $second) {
            Helpers::validateOperator($operator);
            $this->joins[] = [
                'type' => $type,
                'table' => $table,
                'clause' => Helpers::quoteIdentifier($first) . " $operator " . Helpers::quoteIdentifier($second),
                'bindings' => [],
            ];
        } else {
            $this->joins[] = [
                'type' => $type,
                'table' => $table,
                'clause' => null,
                'bindings' => [],
            ];
        }
        return $this;
    }

    /**
     * Add a LEFT JOIN clause to the query.
     */
    public function leftJoin($table, $first = null, $operator = null, $second = null) {
        return $this->join($table, $first, $operator, $second, 'LEFT');
    }

    /**
     * Add a RIGHT JOIN clause to the query.
     */
    public function rightJoin($table, $first = null, $operator = null, $second = null) {
        return $this->join($table, $first, $operator, $second, 'RIGHT');
    }

    /**
     * Add a CROSS JOIN clause to the query.
     * Usage: ->crossJoin('table')
     */
    public function crossJoin($table) {
        $this->joins[] = [
            'type' => 'CROSS',
            'table' => $table,
            'clause' => null,
            'bindings' => [],
        ];
        return $this;
    }

    /**
     * Add GROUP BY clause(s) to the query.
     */
    public function groupBy($columns) {
        if (!is_array($columns)) {
            $columns = func_get_args();
        }
        foreach ($columns as $col) {
            $this->groups[] = Helpers::quoteIdentifier($col);
        }
        return $this;
    }

    /**
     * Add a raw SQL GROUP BY expression, with optional bindings.
     * Usage: ->groupByRaw('DATE(created_at)')
     *        ->groupByRaw('YEAR(created_at), MONTH(created_at)')
     *
     * @param string $sql
     * @param array $bindings
     * @return $this
     */
    public function groupByRaw($sql, array $bindings = []) {
        $this->groups[] = ['raw' => $sql, 'bindings' => $bindings];
        return $this;
    }

    /**
     * Add a HAVING clause to the query.
     */
    public function having($column, $operator = null, $value = null) {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        $this->havings[] = [Helpers::quoteIdentifier($column) . " $operator %s", [$value]];
        return $this;
    }

    /**
     * Add a HAVING BETWEEN ... AND ... clause to the query.
     */
    public function havingBetween($column, array $values) {
        if (count($values) !== 2) {
            throw new \InvalidArgumentException('havingBetween expects exactly 2 values.');
        }
        $this->havings[] = [Helpers::quoteIdentifier($column) . " BETWEEN %s AND %s", $values];
        return $this;
    }

    /**
     * Add an OR HAVING clause to the query.
     * Example: ->orHaving('count', '>', 5)
     */
    public function orHaving($column, $operator = null, $value = null) {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        $this->havings[] = ["OR " . Helpers::quoteIdentifier($column) . " $operator %s", [$value]];
        return $this;
    }

    /**
     * Add an OR HAVING BETWEEN ... AND ... clause to the query.
     * Example: ->orHavingBetween('score', [10, 20])
     */
    public function orHavingBetween($column, array $values) {
        if (count($values) !== 2) {
            throw new \InvalidArgumentException('orHavingBetween expects exactly 2 values.');
        }
        $this->havings[] = ["OR " . Helpers::quoteIdentifier($column) . " BETWEEN %s AND %s", $values];
        return $this;
    }

    /**
     * Add a raw SQL HAVING clause, with optional bindings.
     * Usage: ->havingRaw('COUNT(*) > %s', [5])
     *        ->havingRaw('SUM(total) > %s', [1000])
     *
     * @param string $sql
     * @param array $bindings
     * @return $this
     */
    public function havingRaw($sql, array $bindings = []) {
        $this->havings[] = [$sql, $bindings];
        return $this;
    }

    /**
     * Add a raw SQL OR HAVING clause, with optional bindings.
     * Usage: ->orHavingRaw('SUM(total) > %s', [1000])
     *
     * @param string $sql
     * @param array $bindings
     * @return $this
     */
    public function orHavingRaw($sql, array $bindings = []) {
        $this->havings[] = ["OR $sql", $bindings];
        return $this;
    }

    /**
     * Disable global scopes for this query.
     * Usage: Model::query()->withoutGlobalScopes()
     */
    public function withoutGlobalScopes() {
        $this->applyGlobalScopes = false;
        return $this;
    }

    /**
     * Apply a scope class to this query (ad-hoc, not registered globally).
     *
     * Accepts a ScopeInterface instance, a closure, or a class-string that
     * implements ScopeInterface. Useful for one-off scopes without registering
     * them globally.
     *
     * Usage:
     *   // Apply a scope class instance
     *   User::query()->applyScope(new ActiveScope())->get();
     *
     *   // Apply a closure
     *   User::query()->applyScope(function($query, $model) {
     *       $query->where('active', true);
     *   })->get();
     *
     * @param \MJ\WPORM\Scopes\ScopeInterface|callable|string $scope
     * @return $this
     */
    public function applyScope($scope): self {
        if (is_string($scope) && class_exists($scope)) {
            if (!isset(static::$scopeInstances[$scope])) {
                static::$scopeInstances[$scope] = new $scope();
            }
            $scope = static::$scopeInstances[$scope];
        }

        if ($scope instanceof \MJ\WPORM\Scopes\ScopeInterface) {
            $scope->apply($this, $this->model);
        } elseif (is_callable($scope)) {
            $scope($this, $this->model);
        }

        return $this;
    }

    /**
     * Return the raw SQL with placeholders (for debugging).
     */
    public function toSql() {
        return $this->buildSelectQuery();
    }

    /**
     * Return the current bindings array (for debugging).
     *
     * Bindings must be returned in the same left-to-right order their
     * placeholders appear in the final SQL string (SELECT, then WHERE,
     * then GROUP BY, then HAVING, then each UNION/UNION ALL branch's own
     * SELECT/WHERE/GROUP BY/HAVING/ORDER BY bindings in turn, then this
     * query's own ORDER BY, which — when unions are present — applies to
     * the combined result set) so that $wpdb->prepare() substitutes them
     * correctly.
     */
    public function getBindings() {
        return [
            ...$this->getSelectBindings(),
            ...$this->getFromSubBindings(),
            ...$this->bindings,
            ...$this->getGroupByBindings(),
            ...$this->getHavingBindings(),
            ...$this->getUnionBindings(),
            ...$this->getOrderByBindings()
        ];
    }

    /**
     * Bindings contributed by the fromSub() derived table, which must appear
     * BEFORE SELECT and WHERE bindings in the final prepared statement because
     * the derived table SQL is rendered first (inside the FROM clause SQL
     * position doesn't matter for $wpdb->prepare — bindings are positional in
     * the order placeholders appear left-to-right in the SQL string; the FROM
     * derived-table subquery appears before WHERE in the SQL, so its bindings
     * must come first).
     */
    protected function getFromSubBindings(): array {
        return $this->fromSub ? $this->fromSub['bindings'] : [];
    }

    /**
     * Bindings from selectRaw() entries, in SELECT-list order.
     */
    protected function getSelectBindings() {
        $bindings = [];
        foreach ($this->selects as $select) {
            if (is_array($select) && isset($select['raw']) && !empty($select['bindings'])) {
                foreach ($select['bindings'] as $value) {
                    $bindings[] = $value;
                }
            }
        }
        return $bindings;
    }

    /**
     * Bindings from groupByRaw() entries, in GROUP BY-list order.
     */
    protected function getGroupByBindings() {
        $bindings = [];
        foreach ($this->groups as $group) {
            if (is_array($group) && isset($group['raw']) && !empty($group['bindings'])) {
                foreach ($group['bindings'] as $value) {
                    $bindings[] = $value;
                }
            }
        }
        return $bindings;
    }

    /**
     * Bindings from having()/havingBetween()/havingRaw() (and OR variants) entries.
     */
    protected function getHavingBindings() {
        $bindings = [];
        foreach ($this->havings as [$expr, $values]) {
            foreach ($values as $value) {
                $bindings[] = $value;
            }
        }
        return $bindings;
    }

    /**
     * Bindings from orderByRaw() entries.
     */
    protected function getOrderByBindings() {
        $bindings = [];
        foreach ($this->orders as $order) {
            if (is_array($order) && isset($order['raw']) && !empty($order['bindings'])) {
                foreach ($order['bindings'] as $value) {
                    $bindings[] = $value;
                }
            }
        }
        return $bindings;
    }

    /**
     * Dump the SQL and bindings for debugging.
     */
    public function dumpSql() {
        $sql = $this->toSql();
        $bindings = $this->getBindings();
        if (php_sapi_name() === 'cli') {
            echo "[WPORM][dumpSql] SQL: $sql\n";
            echo "[WPORM][dumpSql] Bindings: ".print_r($bindings, true)."\n";
        } else {
            echo '<pre>[WPORM][dumpSql] SQL: ' . htmlspecialchars($sql) . "\n";
            echo '[WPORM][dumpSql] Bindings: ' . htmlspecialchars(print_r($bindings, true)) . "</pre>\n";
        }
        return $this;
    }

    /**
     * Get the raw SQL query with bindings replaced (Laravel-style toRawSQL).
     * Usage: ->toRawSQL()
     * Returns the SQL string with bindings interpolated for debugging.
     */
    public function toRawSQL() {
        $sql = $this->toSql();
        $bindings = $this->getBindings();
        if (empty($bindings)) return $sql;
        // Use wpdb->prepare to safely interpolate bindings for debugging
        return $this->wpdb->prepare($sql, ...$bindings);
    }

    // Helper to convert 'col->foo->bar' to JSON_EXTRACT(col, '$.foo.bar')
    protected function parseJsonPath($column) {
        if (strpos($column, '->') === false && strpos($column, '=>') === false) {
            return $column;
        }
        $col = str_replace('=>', '->', $column);
        $parts = explode('->', $col);
        $field = array_shift($parts);
        $path = '$';
        foreach ($parts as $p) {
            $p = trim($p, "'\"");
            $path .= "." . $p;
        }
        return "$field, '$path'";
    }

    /**
     * Set the query to return distinct results (Eloquent-style).
     * Usage: ->distinct()
     */
    protected $isDistinct = false;

    public function distinct($value = true) {
        $this->isDistinct = (bool)$value;
        return $this;
    }

    /**
     * Conditionally add query constraints (Eloquent-style when()).
     * Usage: $query->when($condition, function($q) { ... }, function($q) { ... });
     *
     * @param mixed $value Condition value
     * @param callable $callback Callback if condition is truthy
     * @param callable|null $default Callback if condition is falsy
     * @return $this
     */
    public function when($value, callable $callback, ?callable $default = null) {
        if ($value) {
            $callback($this, $value);
        } elseif ($default) {
            $default($this, $value);
        }
        return $this;
    }

    /**
     * Pass the query builder to the given callback and return the builder
     * (Eloquent-style tap()). Designed for side-effects — logging, debugging,
     * conditional decoration — that should not change which builder is being
     * used. The callback's return value is always discarded.
     *
     * Usage:
     *   $users = User::query()
     *       ->where('active', true)
     *       ->tap(function($q) {
     *           error_log('[Debug] SQL: ' . $q->toSql());
     *       })
     *       ->orderBy('name')
     *       ->get();
     *
     *   // Also useful for applying a set of constraints without breaking
     *   // out of a fluent chain (e.g. inside a helper function):
     *   $query->tap([$this, 'applyDefaultScopes'])->get();
     *
     * @param callable $callback function(QueryBuilder $query): void
     * @return $this
     */
    public function tap(callable $callback): self {
        $callback($this);
        return $this;
    }

    /**
     * Pass the query builder to the given callback and return whatever the
     * callback returns (Eloquent-style pipe()). Unlike tap(), the return
     * value of the callback IS used — pipe() terminates (or transforms) the
     * fluent chain, letting you hand the builder off to another layer and
     * return its result inline.
     *
     * Usage:
     *   // Execute a reusable "scope" function and return the Collection:
     *   $users = User::query()
     *       ->where('active', true)
     *       ->pipe(function($q) {
     *           return $q->orderBy('name')->get();
     *       });
     *
     *   // Useful for injecting repository-level logic mid-chain without
     *   // losing the fluent style:
     *   $result = User::query()
     *       ->pipe([$userRepo, 'applySearchFilters'])
     *       ->paginate(20);
     *
     * @param callable $callback function(QueryBuilder $query): mixed
     * @return mixed Whatever the callback returns
     */
    public function pipe(callable $callback) {
        return $callback($this);
    }

    /**
     * Combine this query with another query using SQL UNION (duplicates removed),
     * Eloquent-style.
     *
     * Accepts either an already-built QueryBuilder instance (e.g. another
     * model's query()) or a Closure that receives a fresh QueryBuilder for
     * this same model to build the second query inline:
     *
     *   $first  = User::query()->where('votes', '>', 100);
     *   $second = User::query()->where('votes', '<', 10);
     *   $first->union($second)->get();
     *
     *   User::query()->where('votes', '>', 100)
     *       ->union(function($q) { $q->where('votes', '<', 10); })
     *       ->get();
     *
     * Any number of union()/unionAll() calls can be chained; each is applied
     * in the order it was added. The outer query's own orderBy()/limit()/
     * offset() (if any) apply to the *combined* result set, matching
     * Eloquent/Laravel's query builder semantics — each individual
     * branch's own ORDER BY/LIMIT (if set) is preserved by wrapping that
     * branch in parentheses.
     *
     * @param QueryBuilder|\Closure $query
     * @return $this
     */
    public function union($query) {
        $this->unions[] = ['query' => $this->resolveUnionQuery($query), 'all' => false];
        return $this;
    }

    /**
     * Combine this query with another query using SQL UNION ALL (duplicates
     * kept), Eloquent-style. See union() for usage — identical except
     * duplicate rows across the combined result sets are not removed.
     *
     * @param QueryBuilder|\Closure $query
     * @return $this
     */
    public function unionAll($query) {
        $this->unions[] = ['query' => $this->resolveUnionQuery($query), 'all' => true];
        return $this;
    }

    /**
     * Normalize the argument passed to union()/unionAll() into a QueryBuilder
     * instance. A Closure is invoked with a fresh builder for this model
     * (mirroring whereExists()/where() closure handling elsewhere in this
     * class); a QueryBuilder instance is used as-is.
     *
     * @param QueryBuilder|\Closure $query
     * @return QueryBuilder
     */
    protected function resolveUnionQuery($query) {
        if ($query instanceof \Closure) {
            $sub = new self($this->model);
            $query($sub);
            return $sub;
        }
        if (!($query instanceof self)) {
            throw new \InvalidArgumentException(
                'union()/unionAll() expects a QueryBuilder instance or a Closure, got ' . gettype($query)
            );
        }
        return $query;
    }

    /**
     * Build the SQL for a single union branch, wrapped in parentheses when it
     * carries its own ORDER BY/LIMIT/OFFSET (required by MySQL so the
     * branch's own ordering/limiting isn't ambiguously merged with the
     * outer query's), exactly as Eloquent does.
     *
     * @param QueryBuilder $branch
     * @return string
     */
    protected function buildUnionBranchSql(QueryBuilder $branch) {
        $branch->applySoftDeleteScope();
        $sql = $branch->buildSelectQuery();
        if (isset($branch->limit) || isset($branch->offset) || !empty($branch->orders)) {
            return "($sql)";
        }
        return $sql;
    }

    /**
     * Bindings contributed by all union()/unionAll() branches, in the order
     * the UNION clauses appear in the final SQL (each branch's own SELECT,
     * WHERE, GROUP BY, HAVING, ORDER BY bindings, in that order).
     *
     * @return array
     */
    protected function getUnionBindings() {
        $bindings = [];
        foreach ($this->unions as $union) {
            foreach ($union['query']->getBindings() as $value) {
                $bindings[] = $value;
            }
        }
        return $bindings;
    }

    /**
     * Build the WHERE clause string from $this->wheres, correctly handling OR prefixes.
     * Returns the clause WITHOUT the leading "WHERE" keyword, or empty string if no conditions.
     * Identifiers are already quoted at parse time (in where() / orWhere()).
     */
    protected function buildWhereClause() {
        if (empty($this->wheres)) {
            return '';
        }
        $where = '';
        foreach ($this->wheres as $i => $clause) {
            if ($i === 0) {
                $where .= $clause;
            } else {
                if (strpos(trim($clause), 'OR ') === 0) {
                    $where .= ' ' . $clause;
                } else {
                    $where .= ' AND ' . $clause;
                }
            }
        }
        return $where;
    }

    protected function buildSelectQuery() {
        $where = $this->buildWhereClause();
        // Quote columns in SELECT, passing raw entries through as-is.
        // Cache the result so repeated buildSelectQuery() calls on the
        // same builder (e.g. pluck → get → count) skip re-quoting.
        if ($this->quotedSelectsCache === null || $this->quotedSelectsCache['selects'] !== $this->selects) {
            $this->quotedSelectsCache = [
                'selects' => $this->selects,
                'quoted' => array_map(function($col) {
                    if (is_array($col) && isset($col['raw'])) {
                        return $col['raw'];
                    }
                    return Helpers::quoteIdentifier($col);
                }, $this->selects),
            ];
        }
        $selects = $this->quotedSelectsCache['quoted'];
        $sql = "SELECT ";
        if ($this->isDistinct) {
            $sql .= "DISTINCT ";
        }
        // FROM: either a derived table (fromSub) or a plain table name
        if ($this->fromSub !== null) {
            $fromExpr = "({$this->fromSub['sql']}) AS " . Helpers::quoteIdentifier($this->fromSub['alias']);
        } else {
            $fromExpr = Helpers::quoteIdentifier($this->table);
        }
        $sql .= implode(", ", $selects) . " FROM " . $fromExpr;
        $sql .= $this->buildJoinClause();
        if (!empty($where)) {
            $sql .= " WHERE $where";
        }
        // GROUP BY
        if (!empty($this->groups)) {
            $groups = array_map(function($g) {
                if (is_array($g) && isset($g['raw'])) {
                    return $g['raw'];
                }
                return Helpers::quoteIdentifier($g);
            }, $this->groups);
            $sql .= " GROUP BY " . implode(", ", $groups);
        }
        // HAVING
        if (!empty($this->havings)) {
            $havingParts = [];
            foreach ($this->havings as [$expr, $vals]) {
                $havingParts[] = $expr;
            }
            $sql .= " HAVING " . implode(' AND ', $havingParts);
        }
        // UNION / UNION ALL — combine with each registered branch. If this
        // query itself carries an ORDER BY/LIMIT/OFFSET, those apply to the
        // *combined* result set (added after the UNION clauses below), so
        // wrap the base query in parens too whenever unions are present and
        // it has its own ordering/limiting, exactly as Eloquent does.
        if (!empty($this->unions)) {
            if (isset($this->limit) || isset($this->offset) || !empty($this->orders)) {
                $sql = "($sql)";
            }
            foreach ($this->unions as $union) {
                $sql .= ($union['all'] ? ' UNION ALL ' : ' UNION ')
                      . $this->buildUnionBranchSql($union['query']);
            }
        }
        if (!empty($this->orders)) {
            $orderParts = [];
            foreach ($this->orders as $order) {
                // Support raw order entries with bindings
                if (is_array($order) && isset($order['raw'])) {
                    $orderParts[] = $order['raw'];
                    continue;
                }
                // Split by space to get column and direction
                if (preg_match('/^([a-zA-Z0-9_\.]+)\s+(asc|desc)$/i', $order, $m)) {
                    $orderParts[] = Helpers::quoteIdentifier($m[1]) . ' ' . strtoupper($m[2]);
                } elseif (preg_match('/^([a-zA-Z0-9_\.]+)$/', $order, $m)) {
                    $orderParts[] = Helpers::quoteIdentifier($m[1]);
                } else {
                    $orderParts[] = $order;
                }
            }
            $sql .= " ORDER BY " . implode(", ", $orderParts);
        }
        if (isset($this->limit)) {
            $sql .= " LIMIT {$this->limit}";
        }
        if (isset($this->offset)) {
            $sql .= " OFFSET {$this->offset}";
        }
        if ($this->lock !== null) {
            $sql .= " {$this->lock}";
        }
        return $sql;
    }

    /**
     * Build a SELECT * wrapping the full unioned query as a derived table.
     * Used by buildCountQuery() and aggregate() (sum/avg/min/max) when
     * union()/unionAll() branches are present, since both need to operate
     * on the *combined* result set rather than just the base query's rows.
     *
     * Temporarily swaps the outer query's SELECT list to a single '*'
     * (the actual column list is irrelevant once wrapped in COUNT(*)/
     * SUM(*)/etc., and leaving selectRaw() entries in place would otherwise
     * orphan their bindings — present in getBindings() but absent from the
     * generated SQL). The original select list is always restored before
     * returning, even if buildSelectQuery() throws.
     *
     * @return string
     */
    protected function buildUnionWrappedSubquery() {
        $selects = $this->selects;
        $this->selects = ['*'];
        try {
            return $this->buildSelectQuery();
        } finally {
            $this->selects = $selects;
        }
    }

    /**
     * Bindings matching buildUnionWrappedSubquery()'s SQL exactly: the outer
     * query's own WHERE/GROUP BY/HAVING bindings (no SELECT bindings, since
     * the select list is blanked to '*' while wrapped), followed by every
     * union branch's own bindings, followed by the outer ORDER BY bindings
     * (relevant only if a branch's own LIMIT/ORDER forced the base query to
     * be parenthesized; included for correctness/parity with getBindings()).
     *
     * @return array
     */
    protected function getUnionWrappedBindings() {
        return array_merge(
            $this->bindings,
            $this->getGroupByBindings(),
            $this->getHavingBindings(),
            $this->getUnionBindings(),
            $this->getOrderByBindings()
        );
    }

    /**
     * Render all registered JOIN clauses to a SQL string fragment.
     * Shared by buildSelectQuery(), buildCountQuery(), and buildDeleteQuery()
     * so that JOIN-dependent WHERE conditions (e.g. "profiles.user_id = users.id")
     * work correctly in every context.
     *
     * @return string  Empty string when no joins are registered.
     */
    protected function buildJoinClause(): string {
        if (empty($this->joins)) {
            return '';
        }

        $sql = '';
        foreach ($this->joins as $join) {
            $type  = $join['type'];
            $table = Helpers::quoteIdentifier($join['table']);

            if ($type === 'CROSS') {
                $sql .= " CROSS JOIN $table";
            } elseif ($join['clause']) {
                $clause = preg_replace_callback('/([a-zA-Z0-9_]+\.[a-zA-Z0-9_]+)/', function ($m) {
                    return Helpers::quoteIdentifier($m[1]);
                }, $join['clause']);
                $sql .= " $type JOIN $table ON {$clause}";
            } else {
                $sql .= " $type JOIN $table";
            }
        }

        return $sql;
    }

    protected function buildCountQuery() {
        // When union()/unionAll() branches are registered, COUNT(*) must
        // count rows in the *combined* result set (Eloquent's behavior),
        // which requires wrapping the full unioned SELECT as a derived table
        // rather than using the simple "SELECT COUNT(*) FROM table" form.
        if (!empty($this->unions)) {
            return "SELECT COUNT(*) FROM (" . $this->buildUnionWrappedSubquery() . ") AS wporm_union_count";
        }

        // FROM clause — honour fromSub() derived tables exactly as buildSelectQuery() does.
        if ($this->fromSub !== null) {
            $fromExpr = "({$this->fromSub['sql']}) AS " . Helpers::quoteIdentifier($this->fromSub['alias']);
        } else {
            $fromExpr = Helpers::quoteIdentifier($this->table);
        }

        $sql   = "SELECT COUNT(*) FROM " . $fromExpr;
        $sql  .= $this->buildJoinClause();
        $where = $this->buildWhereClause();
        if (!empty($where)) {
            $sql .= " WHERE $where";
        }
        return $sql;
    }

    protected function buildDeleteQuery() {
        if ($this->fromSub !== null) {
            throw new \RuntimeException('DELETE is not supported on derived tables (fromSub). Use a real table name instead.');
        }
        $sql   = "DELETE FROM " . Helpers::quoteIdentifier($this->table);
        $sql  .= $this->buildJoinClause();
        $where = $this->buildWhereClause();
        if (!empty($where)) {
            $sql .= " WHERE $where";
        }
        return $sql;
    }

    /**
     * Eager-load a single relation onto an array of already-hydrated models.
     *
     * All relationship types are driven by the relationContext metadata that
     * the relationship methods (hasOne, hasMany, belongsTo, belongsToMany,
     * hasManyThrough) embed on the returned QueryBuilder. This eliminates the
     * need for fragile reflection-based key inference.
     *
     * @param array  &$models    Array of model instances to populate (mutated in-place)
     * @param string  $relation  Name of the relation method on the model
     * @param mixed   $constraint Closure|array|null — additional query constraints or
     *                            an options array (keys: 'constraint', 'disableGlobalScopes')
     */
    protected function eagerLoadRelation(array &$models, $relation, $constraint = null) {
        if (empty($models)) return;

        $firstModel = $models[0];
        if (!method_exists($firstModel, $relation)) return;

        // ── Parse constraint / options array ──────────────────────────────────
        $disableGlobalScopes = false;
        $selectColumns = null;
        if (is_array($constraint)) {
            if (isset($constraint['disableGlobalScopes'])) {
                $disableGlobalScopes = (bool) $constraint['disableGlobalScopes'];
            }
            if (isset($constraint['columns']) && is_array($constraint['columns']) && !empty($constraint['columns'])) {
                // Limit which columns the relation query fetches (the required
                // mapping key columns are always included automatically).
                $selectColumns = array_values($constraint['columns']);
            }
            if (isset($constraint['constraint']) && is_callable($constraint['constraint'])) {
                $constraint = $constraint['constraint'];
            } else {
                $found = null;
                foreach ($constraint as $c) {
                    if (is_callable($c)) { $found = $c; break; }
                }
                $constraint = $found;
            }
        }

        // ── Call the relation on a *fresh* (attribute-less) instance so that
        //    belongsTo / hasOne etc. don't embed a single concrete FK value
        //    into the query — we always rebuild using whereIn below.        ──
        $modelClass = get_class($firstModel);
        $cacheKey   = $modelClass . '::' . $relation;
        $sampleQuery = null;

        if (isset(static::$relationContextCache[$cacheKey])) {
            $ctx  = static::$relationContextCache[$cacheKey];
            $type = $ctx['type'] ?? null;
        } else {
            $sampleQuery = (new $modelClass)->$relation();

            if (!($sampleQuery instanceof \MJ\WPORM\QueryBuilder)) {
                return;
            }

            $ctx  = $sampleQuery->getRelationContext();
            $type = $ctx['type'] ?? null;
            static::$relationContextCache[$cacheKey] = $ctx;
        }

        // ══════════════════════════════════════════════════════════════════════
        // belongsTo — FK lives on *this* model, PK lives on the related model
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'belongsTo') {
            $foreignKey = $ctx['foreignKey'];
            $ownerKey   = $ctx['ownerKey'];
            $relClass   = $ctx['related'];

            if (is_array($foreignKey) || is_array($ownerKey)) {
                $foreignKey = array_values((array) $foreignKey);
                $ownerKey = array_values((array) $ownerKey);
                if (count($foreignKey) !== count($ownerKey)) {
                    throw new \InvalidArgumentException('Composite relationship key counts must match.');
                }
                $tuples = [];
                foreach ($models as $m) {
                    $tuple = [];
                    $valid = true;
                    foreach ($foreignKey as $key) {
                        $value = $m->$key;
                        $tuple[] = $value;
                        $valid = $valid && $value !== null;
                    }
                    if ($valid) {
                        $tuples[] = $tuple;
                    }
                }
                if (empty($tuples)) {
                    foreach ($models as $m) $m->setEagerLoaded($relation, null);
                    return;
                }
                $query = $relClass::query(!$disableGlobalScopes)->whereCompositeIn($ownerKey, $tuples);
                $this->applyRelationColumnSelect($query, $ownerKey, $selectColumns);
                if ($constraint) $constraint($query);

                $map = [];
                foreach ($query->get() as $rel) {
                    $map[$this->relationTupleKey($ownerKey, $rel)] = $rel;
                }
                foreach ($models as $m) {
                    $key = $this->modelTupleKey($foreignKey, $m);
                    $m->setEagerLoaded($relation, $map[$key] ?? null);
                }
                return;
            }

            $ids = array_values(array_unique(array_filter(
                array_map(fn($m) => $m->$foreignKey, $models),
                fn($id) => $id !== null
            )));

            if (empty($ids)) {
                foreach ($models as $m) $m->setEagerLoaded($relation, null);
                return;
            }

            $query = $relClass::query(!$disableGlobalScopes)->whereIn($ownerKey, $ids);
            $this->applyRelationColumnSelect($query, [$ownerKey], $selectColumns);
            if ($constraint) $constraint($query);

            $map = [];
            foreach ($query->get() as $rel) {
                $key = $rel->$ownerKey;
                if ($key !== null) {
                    $map[$key] = $rel;
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, $this->lookupRelation($map, $m->$foreignKey));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // hasOne — FK on related table, single result per parent
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'hasOne') {
            $foreignKey = $ctx['foreignKey'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            if (is_array($foreignKey) || is_array($localKey)) {
                $foreignKey = array_values((array) $foreignKey);
                $localKey = array_values((array) $localKey);
                if (count($foreignKey) !== count($localKey)) {
                    throw new \InvalidArgumentException('Composite relationship key counts must match.');
                }
                $tuples = [];
                foreach ($models as $m) {
                    $tuple = [];
                    foreach ($localKey as $key) {
                        $tuple[] = $m->$key;
                    }
                    $tuples[] = $tuple;
                }
                $query = $relClass::query(!$disableGlobalScopes)->whereCompositeIn($foreignKey, $tuples);
                $this->applyRelationColumnSelect($query, $foreignKey, $selectColumns);
                if ($constraint) $constraint($query);

                $map = [];
                foreach ($query->get() as $rel) {
                    $key = $this->relationTupleKey($foreignKey, $rel);
                    if (!isset($map[$key])) {
                        $map[$key] = $rel;
                    }
                }
                foreach ($models as $m) {
                    $key = $this->modelTupleKey($localKey, $m);
                    $m->setEagerLoaded($relation, $map[$key] ?? null);
                }
                return;
            }

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query(!$disableGlobalScopes)->whereIn($foreignKey, $ids);
            $this->applyRelationColumnSelect($query, [$foreignKey], $selectColumns);
            if ($constraint) $constraint($query);

            $map = [];
            foreach ($query->get() as $rel) {
                // Keep only the first match (hasOne semantics)
                $key = $rel->$foreignKey;
                if ($key !== null && !isset($map[$key])) {
                    $map[$key] = $rel;
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, $this->lookupRelation($map, $m->$localKey));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // hasOneOfMany — single record with ordering from hasMany relationship
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'hasOneOfMany') {
            $foreignKey = $ctx['foreignKey'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            if (is_array($foreignKey) || is_array($localKey)) {
                $foreignKey = array_values((array) $foreignKey);
                $localKey = array_values((array) $localKey);
                if (count($foreignKey) !== count($localKey)) {
                    throw new \InvalidArgumentException('Composite relationship key counts must match.');
                }
                $tuples = [];
                foreach ($models as $m) {
                    $tuple = [];
                    foreach ($localKey as $key) {
                        $tuple[] = $m->$key;
                    }
                    $tuples[] = $tuple;
                }
                $query = $relClass::query(!$disableGlobalScopes)->whereCompositeIn($foreignKey, $tuples);
                $this->applyRelationColumnSelect($query, $foreignKey, $selectColumns);

                if ($sampleQuery === null) {
                    $sampleQuery = (new $modelClass)->$relation();
                }
                foreach ($sampleQuery->orders ?? [] as $order) {
                    if (is_array($order) && isset($order['raw'])) {
                        $query->reorder()->orderByRaw($order['raw'], $order['bindings'] ?? []);
                    } elseif (preg_match('/^([a-zA-Z0-9_\.]+)\s+(asc|desc)$/i', $order, $m)) {
                        $query->orderBy($m[1], strtolower($m[2]));
                    } elseif (preg_match('/^([a-zA-Z0-9_\.]+)$/', $order, $m)) {
                        $query->orderBy($m[1], 'asc');
                    }
                }
                if ($constraint) $constraint($query);

                $map = [];
                foreach ($query->get() as $rel) {
                    $key = $this->relationTupleKey($foreignKey, $rel);
                    if (!isset($map[$key])) $map[$key] = $rel;
                }
                foreach ($models as $m) {
                    $key = $this->modelTupleKey($localKey, $m);
                    $m->setEagerLoaded($relation, $map[$key] ?? null);
                }
                return;
            }

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query(!$disableGlobalScopes)
                ->whereIn($foreignKey, $ids);
            $this->applyRelationColumnSelect($query, [$foreignKey], $selectColumns);

            // Apply ordering from the sample query (latestOfMany, oldestOfMany, etc.)
            // Orders are stored as strings like "column direction" or arrays with 'raw' key
            if ($sampleQuery === null) {
                $sampleQuery = (new $modelClass)->$relation();
            }
            foreach ($sampleQuery->orders ?? [] as $order) {
                if (is_array($order) && isset($order['raw'])) {
                    $query->reorder()->orderByRaw($order['raw'], $order['bindings'] ?? []);
                } elseif (preg_match('/^([a-zA-Z0-9_\.]+)\s+(asc|desc)$/i', $order, $m)) {
                    $query->orderBy($m[1], strtolower($m[2]));
                } elseif (preg_match('/^([a-zA-Z0-9_\.]+)$/', $order, $m)) {
                    $query->orderBy($m[1], 'asc');
                }
            }

            if ($constraint) $constraint($query);

            $map = [];
            foreach ($query->get() as $rel) {
                // Keep only the first match per parent (hasOneOfMany semantics)
                $key = $rel->$foreignKey;
                if ($key !== null && !isset($map[$key])) {
                    $map[$key] = $rel;
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, $this->lookupRelation($map, $m->$localKey));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // hasMany — FK on related table, multiple results per parent
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'hasMany') {
            $foreignKey = $ctx['foreignKey'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            if (is_array($foreignKey) || is_array($localKey)) {
                $foreignKey = array_values((array) $foreignKey);
                $localKey = array_values((array) $localKey);
                if (count($foreignKey) !== count($localKey)) {
                    throw new \InvalidArgumentException('Composite relationship key counts must match.');
                }
                $tuples = [];
                foreach ($models as $m) {
                    $tuple = [];
                    foreach ($localKey as $key) {
                        $tuple[] = $m->$key;
                    }
                    $tuples[] = $tuple;
                }
                $query = $relClass::query(!$disableGlobalScopes)->whereCompositeIn($foreignKey, $tuples);
                $this->applyRelationColumnSelect($query, $foreignKey, $selectColumns);
                if ($constraint) $constraint($query);

                $grouped = [];
                foreach ($query->get() as $rel) {
                    $key = $this->relationTupleKey($foreignKey, $rel);
                    $grouped[$key][] = $rel;
                }
                foreach ($models as $m) {
                    $key = $this->modelTupleKey($localKey, $m);
                    $m->setEagerLoaded($relation, new \MJ\WPORM\Collection($grouped[$key] ?? [], $relClass));
                }
                return;
            }

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query(!$disableGlobalScopes)->whereIn($foreignKey, $ids);
            $this->applyRelationColumnSelect($query, [$foreignKey], $selectColumns);
            if ($constraint) $constraint($query);

            $grouped = [];
            foreach ($query->get() as $rel) {
                $key = $rel->$foreignKey;
                if ($key !== null) {
                    $grouped[$key][] = $rel;
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, new \MJ\WPORM\Collection($this->lookupRelation($grouped, $m->$localKey, []), $relClass));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // belongsToMany — many-to-many via pivot table
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'belongsToMany') {
            $pivotTable      = $ctx['pivotTable'];
            $foreignPivotKey = $ctx['foreignPivotKey']; // FK for *this* model on pivot
            $relatedPivotKey = $ctx['relatedPivotKey']; // FK for related model on pivot
            $localKey        = $ctx['localKey'];
            $relatedTable    = $ctx['relatedTable'];
            $relClass        = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $relatedInstance = new $relClass;
            $relatedPK       = $relatedInstance->getPrimaryKey();

            // Create the base query with the pivot FK aliased for grouping.
            // When column limiting is active, replace the related-table `*`
            // with the requested (table-qualified) columns; the pivot-FK
            // grouping alias is always kept.
            $query = $relClass::query(!$disableGlobalScopes);
            if ($selectColumns !== null) {
                $query->select(array_merge(
                    array_map(fn($c) => "$relatedTable.$c", array_values(array_unique($selectColumns))),
                    ["$pivotTable.$foreignPivotKey as _pivot_fk"]
                ));
            } else {
                $query->select(["$relatedTable.*", "$pivotTable.$foreignPivotKey as _pivot_fk"]);
            }
            $query->join($pivotTable, "$relatedTable.$relatedPK", '=', "$pivotTable.$relatedPivotKey")
                ->whereIn("$pivotTable.$foreignPivotKey", $ids);

            // Apply the constraint closure FIRST — user may call withPivot/withTimestamps/using
            if ($constraint) $constraint($query);

            // Read pivot configuration AFTER the constraint has run
            $pivotColumns   = $query->getPivotColumns();
            $pivotTimestamps = $query->getPivotTimestamps();
            $pivotClass     = $query->getPivotClass() ?? Pivot::class;

            // Add additional pivot column selects
            foreach ($pivotColumns as $col) {
                $query->selectRaw("$pivotTable.$col as _pivot_$col");
            }

            // Add pivot timestamps if requested (skip if already included via withPivot)
            if ($pivotTimestamps) {
                if (!in_array('created_at', $pivotColumns, true)) {
                    $query->selectRaw("$pivotTable.created_at as _pivot_created_at");
                }
                if (!in_array('updated_at', $pivotColumns, true)) {
                    $query->selectRaw("$pivotTable.updated_at as _pivot_updated_at");
                }
            }

            $hasPivotData = !empty($pivotColumns) || $pivotTimestamps;
            $grouped = [];
            foreach ($query->get() as $rel) {
                $pivotFk = $rel->_pivot_fk ?? null;
                if ($pivotFk !== null) {
                    $rel->forgetAttribute('_pivot_fk');

                    if ($hasPivotData) {
                        $pivotData = [$foreignPivotKey => $pivotFk];

                        foreach ($pivotColumns as $col) {
                            $pivotKey = "_pivot_$col";
                            $pivotData[$col] = $rel->$pivotKey ?? null;
                            $rel->forgetAttribute($pivotKey);
                        }

                        if ($pivotTimestamps && !in_array('created_at', $pivotColumns, true)) {
                            $pivotData['created_at'] = $rel->_pivot_created_at ?? null;
                            $rel->forgetAttribute('_pivot_created_at');
                        }
                        if ($pivotTimestamps && !in_array('updated_at', $pivotColumns, true)) {
                            $pivotData['updated_at'] = $rel->_pivot_updated_at ?? null;
                            $rel->forgetAttribute('_pivot_updated_at');
                        }

                        $rel->setEagerLoaded('pivot', new $pivotClass(null, $pivotData, $rel));
                    }

                    $grouped[$pivotFk][] = $rel;
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, new \MJ\WPORM\Collection($this->lookupRelation($grouped, $m->$localKey, []), $relClass));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // hasManyThrough — results reached via an intermediate (through) table
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'hasManyThrough') {
            $firstKey    = $ctx['firstKey'];    // FK on through table → this model
            $secondKey   = $ctx['secondKey'];   // FK on related table → through table
            $localKey    = $ctx['localKey'];    // PK on this model
            $relatedTable  = $ctx['relatedTable'];
            $throughTable  = $ctx['throughTable'];
            $throughPK     = $ctx['throughPK'];
            $relClass      = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            // Fetch related rows with the through-table FK so we can group by parent.
            // Column limiting replaces the related-table `*` with the requested
            // (table-qualified) columns; the grouping alias is always kept.
            $query = $relClass::query(!$disableGlobalScopes);
            if ($selectColumns !== null) {
                $query->select(array_merge(
                    array_map(fn($c) => "$relatedTable.$c", array_values(array_unique($selectColumns))),
                    ["$throughTable.$firstKey as _through_fk"]
                ));
            } else {
                $query->select(["$relatedTable.*", "$throughTable.$firstKey as _through_fk"]);
            }
            $query->join($throughTable, "$relatedTable.$secondKey", '=', "$throughTable.$throughPK")
                ->whereIn("$throughTable.$firstKey", $ids);

            if ($constraint) $constraint($query);

            $grouped = [];
            foreach ($query->get() as $rel) {
                $throughFk = $rel->_through_fk ?? null;
                if ($throughFk !== null) {
                    // Remove internal alias from output.
                    $rel->forgetAttribute('_through_fk');
                    $grouped[$throughFk][] = $rel;
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, new \MJ\WPORM\Collection($this->lookupRelation($grouped, $m->$localKey, []), $relClass));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // hasOneThrough — single record reached via an intermediate table
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'hasOneThrough') {
            $firstKey    = $ctx['firstKey'];
            $secondKey   = $ctx['secondKey'];
            $localKey    = $ctx['localKey'];
            $relatedTable  = $ctx['relatedTable'];
            $throughTable  = $ctx['throughTable'];
            $throughPK     = $ctx['throughPK'];
            $relClass      = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query(!$disableGlobalScopes);
            if ($selectColumns !== null) {
                $query->select(array_merge(
                    array_map(fn($c) => "$relatedTable.$c", array_values(array_unique($selectColumns))),
                    ["$throughTable.$firstKey as _through_fk"]
                ));
            } else {
                $query->select(["$relatedTable.*", "$throughTable.$firstKey as _through_fk"]);
            }
            $query->join($throughTable, "$relatedTable.$secondKey", '=', "$throughTable.$throughPK")
                ->whereIn("$throughTable.$firstKey", $ids);

            if ($constraint) $constraint($query);

            $map = [];
            foreach ($query->get() as $rel) {
                $throughFk = $rel->_through_fk ?? null;
                if ($throughFk !== null) {
                    $rel->forgetAttribute('_through_fk');
                    // Keep only the first match per parent (hasOne-style semantics)
                    if (!isset($map[$throughFk])) {
                        $map[$throughFk] = $rel;
                    }
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, $this->lookupRelation($map, $m->$localKey));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // morphOne — polymorphic one-to-one. Same shape as hasOne, plus a
        // "type" column filter so only rows owned by *this* model class (or
        // its morph-map alias) are matched.
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'morphOne') {
            $morphType  = $ctx['morphType'];
            $morphId    = $ctx['morphId'];
            $morphClass = $ctx['morphClass'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query(!$disableGlobalScopes)
                ->where($morphType, $morphClass)
                ->whereIn($morphId, $ids);
            $this->applyRelationColumnSelect($query, [$morphId], $selectColumns);
            if ($constraint) $constraint($query);

            $map = [];
            foreach ($query->get() as $rel) {
                // Keep only the first match per parent (hasOne-style semantics).
                $key = $rel->$morphId;
                if ($key !== null && !isset($map[$key])) {
                    $map[$key] = $rel;
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, $this->lookupRelation($map, $m->$localKey));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // morphMany — polymorphic one-to-many. Same idea as morphOne but
        // resolves to a Collection per parent.
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'morphMany') {
            $morphType  = $ctx['morphType'];
            $morphId    = $ctx['morphId'];
            $morphClass = $ctx['morphClass'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query(!$disableGlobalScopes)
                ->where($morphType, $morphClass)
                ->whereIn($morphId, $ids);
            $this->applyRelationColumnSelect($query, [$morphId], $selectColumns);
            if ($constraint) $constraint($query);

            $grouped = [];
            foreach ($query->get() as $rel) {
                $key = $rel->$morphId;
                if ($key !== null) {
                    $grouped[$key][] = $rel;
                }
            }
            foreach ($models as $m) {
                $m->setEagerLoaded($relation, new \MJ\WPORM\Collection($this->lookupRelation($grouped, $m->$localKey, []), $relClass));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════════
        // morphTo — inverse polymorphic. Parent rows may point to *different*
        // related model classes, so models are first grouped by their own
        // "type" column value, then one batched whereIn() query runs per
        // distinct related class found in the result set (still N+1-free:
        // one query per distinct type present, not per row).
        // ══════════════════════════════════════════════════════════════════════
        if ($type === 'morphTo') {
            $morphType = $ctx['morphType'];
            $morphId   = $ctx['morphId'];

            // Group this batch's rows by their own type-column value.
            $byType = [];
            foreach ($models as $m) {
                $rawType = $m->$morphType ?? null;
                $fk      = $m->$morphId ?? null;
                if ($rawType === null || $fk === null) {
                    $m->setEagerLoaded($relation, null);
                    continue;
                }
                $byType[$rawType][] = $m;
            }

            foreach ($byType as $rawType => $group) {
                $relClass = \MJ\WPORM\Model::getMorphedModel($rawType);
                if (!class_exists($relClass)) {
                    foreach ($group as $m) {
                        $m->setEagerLoaded($relation, null);
                    }
                    continue;
                }

                $relatedInstance = new $relClass;
                $ownerKey = $relatedInstance->getPrimaryKey();

                $ids = array_values(array_unique(array_map(fn($m) => $m->$morphId, $group)));

                $query = $relClass::query(!$disableGlobalScopes)->whereIn($ownerKey, $ids);
                $this->applyRelationColumnSelect($query, [$ownerKey], $selectColumns);
                if ($constraint) $constraint($query);

                $map = [];
                foreach ($query->get() as $rel) {
                    $key = $rel->$ownerKey;
                    if ($key !== null) {
                        $map[$key] = $rel;
                    }
                }
                foreach ($group as $m) {
                    $m->setEagerLoaded($relation, $this->lookupRelation($map, $m->$morphId));
                }
            }
            return;
        }

        // ── Unknown / unsupported relation type: no-op (fail silently) ───────
    }

    /**
     * Apply a limited column selection to a relation's query, automatically
     * keeping the mapping key column(s) required to distribute results back
     * onto the parent models (Eloquent does the same for its eager loads).
     *
     * @param QueryBuilder $query      The relation query being built.
     * @param array        $keyColumns Mapping column(s) on the related table that must be selected.
     * @param array|null   $columns    User-requested columns, or null for no limiting.
     * @return void
     */
    protected function applyRelationColumnSelect($query, array $keyColumns, ?array $columns): void {
        if ($columns === null || $columns === []) {
            return;
        }
        $query->select(array_values(array_unique(array_merge($keyColumns, $columns))));
    }

    /**
     * A null relationship key never matches a row, including one keyed by ''.
     */
    private function lookupRelation(array $dictionary, $key, $default = null) {
        return $key === null ? $default : ($dictionary[$key] ?? $default);
    }

    /**
     * Build a stable grouping key for a composite relationship tuple.
     *
     * @param array<int, string> $columns
     * @param \MJ\WPORM\Model $model
     * @return string
     */
    protected function modelTupleKey(array $columns, $model): string {
        return serialize(array_map(function ($column) use ($model) {
            return $model->$column;
        }, $columns));
    }

    /**
     * Build a stable grouping key from composite columns on a related model.
     *
     * @param array<int, string> $columns
     * @param \MJ\WPORM\Model $model
     * @return string
     */
    protected function relationTupleKey(array $columns, $model): string {
        return $this->modelTupleKey($columns, $model);
    }

    /**
     * Resolve a single withCount() relation onto an array of already-hydrated
     * models, setting `{alias}` (default "{relation}_count") as a plain
     * integer attribute on each model — not an eager-loaded relation object.
     *
     * Driven by the same relationContext metadata as eagerLoadRelation(), and
     * uses exactly one grouped `COUNT(*) ... GROUP BY <foreign key>` query
     * per relation (or, for belongsToMany/hasManyThrough, one joined grouped
     * query), regardless of how many parent models are in the batch — never
     * one query per row.
     *
     * @param array  &$models     Array of model instances to populate (mutated in-place)
     * @param string  $relation   Name of the relation method on the model
     * @param string  $alias      Output attribute name (e.g. "posts_count")
     * @param callable|null $constraint Additional query constraints for the count subquery
     */
    protected function loadRelationCount(array &$models, $relation, $alias, $constraint = null) {
        if (empty($models)) return;

        $firstModel = $models[0];
        if (!method_exists($firstModel, $relation)) {
            foreach ($models as $m) { $m->_forceSetAttribute($alias, 0); }
            return;
        }

        $modelClass = get_class($firstModel);
        $cacheKey   = $modelClass . '::' . $relation;

        if (isset(static::$relationContextCache[$cacheKey])) {
            $ctx  = static::$relationContextCache[$cacheKey];
            $type = $ctx['type'] ?? null;
        } else {
            $sampleQuery = $firstModel->$relation();
            if (!($sampleQuery instanceof \MJ\WPORM\QueryBuilder)) {
                foreach ($models as $m) { $m->_forceSetAttribute($alias, 0); }
                return;
            }
            $ctx  = $sampleQuery->getRelationContext();
            $type = $ctx['type'] ?? null;
            static::$relationContextCache[$cacheKey] = $ctx;
        }

        // ══════════════════════════════════════════════════════════════════
        // hasOne / hasMany / hasOneOfMany — COUNT(*) GROUP BY foreignKey on the related table
        // ══════════════════════════════════════════════════════════════════
        if ($type === 'hasOne' || $type === 'hasMany' || $type === 'hasOneOfMany') {
            $foreignKey = $ctx['foreignKey'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query()
                ->select(["$foreignKey as _wporm_count_key", "COUNT(*) as _wporm_count"])
                ->whereIn($foreignKey, $ids)
                ->groupBy($foreignKey);
            if ($constraint) $constraint($query);

            $counts = $this->fetchGroupedCounts($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($counts, $m->$localKey, 0));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════
        // belongsTo — COUNT(*) GROUP BY ownerKey on the related table
        // ══════════════════════════════════════════════════════════════════
        if ($type === 'belongsTo') {
            $foreignKey = $ctx['foreignKey'];
            $ownerKey   = $ctx['ownerKey'];
            $relClass   = $ctx['related'];

            $ids = array_values(array_unique(array_filter(
                array_map(fn($m) => $m->$foreignKey, $models),
                fn($id) => $id !== null
            )));

            if (empty($ids)) {
                foreach ($models as $m) { $m->_forceSetAttribute($alias, 0); }
                return;
            }

            $query = $relClass::query()
                ->select(["$ownerKey as _wporm_count_key", "COUNT(*) as _wporm_count"])
                ->whereIn($ownerKey, $ids)
                ->groupBy($ownerKey);
            if ($constraint) $constraint($query);

            $counts = $this->fetchGroupedCounts($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($counts, $m->$foreignKey, 0));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════
        // belongsToMany — COUNT(*) GROUP BY pivot foreign key, joined through
        // the pivot table (no need to touch the related table's own columns).
        // ══════════════════════════════════════════════════════════════════
        if ($type === 'belongsToMany') {
            $pivotTable      = $ctx['pivotTable'];
            $foreignPivotKey = $ctx['foreignPivotKey'];
            $relatedPivotKey = $ctx['relatedPivotKey'];
            $localKey        = $ctx['localKey'];
            $relatedTable    = $ctx['relatedTable'];
            $relClass        = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $relatedInstance = new $relClass;
            $relatedPK       = $relatedInstance->getPrimaryKey();

            $query = $relClass::query()
                ->select([
                    "$pivotTable.$foreignPivotKey as _wporm_count_key",
                    "COUNT(*) as _wporm_count",
                ])
                ->join($pivotTable, "$relatedTable.$relatedPK", '=', "$pivotTable.$relatedPivotKey")
                ->whereIn("$pivotTable.$foreignPivotKey", $ids)
                ->groupBy("$pivotTable.$foreignPivotKey");
            if ($constraint) $constraint($query);

            $counts = $this->fetchGroupedCounts($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($counts, $m->$localKey, 0));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════
        // hasManyThrough — COUNT(*) GROUP BY through-table foreign key,
        // joined through the intermediate table.
        // ══════════════════════════════════════════════════════════════════
        if ($type === 'hasManyThrough' || $type === 'hasOneThrough') {
            $firstKey     = $ctx['firstKey'];
            $secondKey    = $ctx['secondKey'];
            $localKey     = $ctx['localKey'];
            $relatedTable = $ctx['relatedTable'];
            $throughTable = $ctx['throughTable'];
            $throughPK    = $ctx['throughPK'];
            $relClass     = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query()
                ->select([
                    "$throughTable.$firstKey as _wporm_count_key",
                    "COUNT(*) as _wporm_count",
                ])
                ->join($throughTable, "$relatedTable.$secondKey", '=', "$throughTable.$throughPK")
                ->whereIn("$throughTable.$firstKey", $ids)
                ->groupBy("$throughTable.$firstKey");
            if ($constraint) $constraint($query);

            $counts = $this->fetchGroupedCounts($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($counts, $m->$localKey, 0));
            }
            return;
        }

        // ══════════════════════════════════════════════════════════════════
        // morphOne / morphMany — COUNT(*) GROUP BY morphId, filtered to rows
        // owned by this model's morph class.
        // ══════════════════════════════════════════════════════════════════
        if ($type === 'morphOne' || $type === 'morphMany') {
            $morphId    = $ctx['morphId'];
            $morphType  = $ctx['morphType'];
            $morphClass = $ctx['morphClass'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query()
                ->select(["$morphId as _wporm_count_key", "COUNT(*) as _wporm_count"])
                ->where($morphType, $morphClass)
                ->whereIn($morphId, $ids)
                ->groupBy($morphId);
            if ($constraint) $constraint($query);

            $counts = $this->fetchGroupedCounts($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($counts, $m->$localKey, 0));
            }
            return;
        }

        // ── Unsupported relation type (e.g. morphTo): default to 0, matching
        //    Eloquent's behavior of not supporting counts on morphTo. ───────
        foreach ($models as $m) {
            $m->_forceSetAttribute($alias, 0);
        }
    }

    /**
     * Run a grouped "<key>, COUNT(*)" query built by loadRelationCount() and
     * return a [groupKeyValue => count] map. Bypasses model hydration and
     * Collection wrapping entirely (this is an aggregate row shape, not a
     * row of the related model), reading directly via $wpdb.
     *
     * @param QueryBuilder $query
     * @return array<int|string, int>
     */
    protected function fetchGroupedCounts(QueryBuilder $query): array {
        $query->applySoftDeleteScope();
        $sql = $query->buildSelectQuery();
        $bindings = $query->getBindings();

        if (!empty($bindings)) {
            $rows = $this->executeWithLogging(
                fn() => $this->wpdb->get_results($this->wpdb->prepare($sql, ...$bindings), OBJECT_K),
                $sql,
                $bindings
            );
        } else {
            $rows = $this->executeWithLogging(
                fn() => $this->wpdb->get_results($sql, OBJECT_K),
                $sql
            );
        }

        $counts = [];
        if ($rows) {
            foreach ($rows as $key => $row) {
                $counts[$key] = (int) $row->_wporm_count;
            }
        }
        return $counts;
    }

    /**
     * Load an aggregate (SUM/AVG/MIN/MAX) of a related column onto each model.
     *
     * @param array   &$models
     * @param string  $relation   Relation method name
     * @param string  $column     Column on the related table to aggregate
     * @param string  $function   One of sum, avg, min, max
     * @param string  $alias      Attribute name to write on each model
     * @param callable|null $constraint
     */
    protected function loadRelationAggregate(array &$models, $relation, string $column, string $function, string $alias, $constraint = null) {
        if (empty($models)) return;

        $firstModel = $models[0];
        if (!method_exists($firstModel, $relation)) {
            foreach ($models as $m) { $m->_forceSetAttribute($alias, null); }
            return;
        }

        $modelClass = get_class($firstModel);
        $cacheKey   = $modelClass . '::' . $relation;

        if (isset(static::$relationContextCache[$cacheKey])) {
            $ctx  = static::$relationContextCache[$cacheKey];
            $type = $ctx['type'] ?? null;
        } else {
            $sampleQuery = $firstModel->$relation();
            if (!($sampleQuery instanceof \MJ\WPORM\QueryBuilder)) {
                foreach ($models as $m) { $m->_forceSetAttribute($alias, null); }
                return;
            }
            $ctx  = $sampleQuery->getRelationContext();
            $type = $ctx['type'] ?? null;
            static::$relationContextCache[$cacheKey] = $ctx;
        }
        $fn   = strtoupper($function);

        // ── hasOne / hasMany / hasOneOfMany ────────────────────────────
        if ($type === 'hasOne' || $type === 'hasMany' || $type === 'hasOneOfMany') {
            $foreignKey = $ctx['foreignKey'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query()
                ->select(["$foreignKey as _wporm_agg_key", "$fn($column) as _wporm_agg_value"])
                ->whereIn($foreignKey, $ids)
                ->groupBy($foreignKey);
            if ($constraint) $constraint($query);

            $map = $this->fetchGroupedAggregates($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($map, $m->$localKey));
            }
            return;
        }

        // ── belongsTo ──────────────────────────────────────────────────
        if ($type === 'belongsTo') {
            $foreignKey = $ctx['foreignKey'];
            $ownerKey   = $ctx['ownerKey'];
            $relClass   = $ctx['related'];

            $ids = array_values(array_unique(array_filter(
                array_map(fn($m) => $m->$foreignKey, $models),
                fn($id) => $id !== null
            )));

            if (empty($ids)) {
                foreach ($models as $m) { $m->_forceSetAttribute($alias, null); }
                return;
            }

            $query = $relClass::query()
                ->select(["$ownerKey as _wporm_agg_key", "$fn($column) as _wporm_agg_value"])
                ->whereIn($ownerKey, $ids)
                ->groupBy($ownerKey);
            if ($constraint) $constraint($query);

            $map = $this->fetchGroupedAggregates($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($map, $m->$foreignKey));
            }
            return;
        }

        // ── belongsToMany ──────────────────────────────────────────────
        if ($type === 'belongsToMany') {
            $pivotTable      = $ctx['pivotTable'];
            $foreignPivotKey = $ctx['foreignPivotKey'];
            $relatedPivotKey = $ctx['relatedPivotKey'];
            $localKey        = $ctx['localKey'];
            $relatedTable    = $ctx['relatedTable'];
            $relClass        = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $relatedInstance = new $relClass;
            $relatedPK       = $relatedInstance->getPrimaryKey();

            $query = $relClass::query()
                ->select([
                    "$pivotTable.$foreignPivotKey as _wporm_agg_key",
                    "$fn($relatedTable.$column) as _wporm_agg_value",
                ])
                ->join($pivotTable, "$relatedTable.$relatedPK", '=', "$pivotTable.$relatedPivotKey")
                ->whereIn("$pivotTable.$foreignPivotKey", $ids)
                ->groupBy("$pivotTable.$foreignPivotKey");
            if ($constraint) $constraint($query);

            $map = $this->fetchGroupedAggregates($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($map, $m->$localKey));
            }
            return;
        }

        // ── hasManyThrough / hasOneThrough ─────────────────────────────
        if ($type === 'hasManyThrough' || $type === 'hasOneThrough') {
            $firstKey     = $ctx['firstKey'];
            $secondKey    = $ctx['secondKey'];
            $localKey     = $ctx['localKey'];
            $relatedTable = $ctx['relatedTable'];
            $throughTable = $ctx['throughTable'];
            $throughPK    = $ctx['throughPK'];
            $relClass     = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query()
                ->select([
                    "$throughTable.$firstKey as _wporm_agg_key",
                    "$fn($relatedTable.$column) as _wporm_agg_value",
                ])
                ->join($throughTable, "$relatedTable.$secondKey", '=', "$throughTable.$throughPK")
                ->whereIn("$throughTable.$firstKey", $ids)
                ->groupBy("$throughTable.$firstKey");
            if ($constraint) $constraint($query);

            $map = $this->fetchGroupedAggregates($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($map, $m->$localKey));
            }
            return;
        }

        // ── morphOne / morphMany ───────────────────────────────────────
        if ($type === 'morphOne' || $type === 'morphMany') {
            $morphId    = $ctx['morphId'];
            $morphType  = $ctx['morphType'];
            $morphClass = $ctx['morphClass'];
            $localKey   = $ctx['localKey'];
            $relClass   = $ctx['related'];

            $ids = array_values(array_unique(array_map(fn($m) => $m->$localKey, $models)));

            $query = $relClass::query()
                ->select(["$morphId as _wporm_agg_key", "$fn($column) as _wporm_agg_value"])
                ->where($morphType, $morphClass)
                ->whereIn($morphId, $ids)
                ->groupBy($morphId);
            if ($constraint) $constraint($query);

            $map = $this->fetchGroupedAggregates($query);
            foreach ($models as $m) {
                $m->_forceSetAttribute($alias, $this->lookupRelation($map, $m->$localKey));
            }
            return;
        }

        // ── Unsupported (e.g. morphTo): default to null ────────────────
        foreach ($models as $m) {
            $m->_forceSetAttribute($alias, null);
        }
    }

    /**
     * Run a grouped "<key>, <AGG>()" query and return a [groupKeyValue => value] map.
     */
    protected function fetchGroupedAggregates(QueryBuilder $query): array {
        $query->applySoftDeleteScope();
        $sql = $query->buildSelectQuery();
        $bindings = $query->getBindings();

        if (!empty($bindings)) {
            $rows = $this->executeWithLogging(
                fn() => $this->wpdb->get_results($this->wpdb->prepare($sql, ...$bindings), OBJECT_K),
                $sql,
                $bindings
            );
        } else {
            $rows = $this->executeWithLogging(
                fn() => $this->wpdb->get_results($sql, OBJECT_K),
                $sql
            );
        }

        $map = [];
        if ($rows) {
            foreach ($rows as $key => $row) {
                $map[$key] = $row->_wporm_agg_value === null ? null : (float) $row->_wporm_agg_value;
            }
        }
        return $map;
    }

    // WHERE EXISTS / NOT EXISTS
    public function whereExists($callback) {
        $sub = new self($this->model);
        $callback($sub);
        $sql = $sub->buildSelectQuery();
        // Remove SELECT ... FROM ... to just the subquery
        $sql = preg_replace('/^SELECT\s+(?:DISTINCT\s+|STRAIGHT_JOIN\s+|HIGH_PRIORITY\s+|SQL_CALC_FOUND_ROWS\s+|SQL_NO_CACHE\s+|SQL_BUFFER_RESULT\s+)*(.*?)\s+FROM\s/i', 'SELECT 1 FROM ', $sql, 1);
        $this->wheres[] = "EXISTS ($sql)";
        $this->bindings = array_merge($this->bindings, $sub->getBindings());
        return $this;
    }
    public function orWhereExists($callback) {
        $sub = new self($this->model);
        $callback($sub);
        $sql = $sub->buildSelectQuery();
        $sql = preg_replace('/^SELECT\s+(?:DISTINCT\s+|STRAIGHT_JOIN\s+|HIGH_PRIORITY\s+|SQL_CALC_FOUND_ROWS\s+|SQL_NO_CACHE\s+|SQL_BUFFER_RESULT\s+)*(.*?)\s+FROM\s/i', 'SELECT 1 FROM ', $sql, 1);
        $this->wheres[] = "OR EXISTS ($sql)";
        $this->bindings = array_merge($this->bindings, $sub->getBindings());
        return $this;
    }
    public function whereNotExists($callback) {
        $sub = new self($this->model);
        $callback($sub);
        $sql = $sub->buildSelectQuery();
        $sql = preg_replace('/^SELECT\s+(?:DISTINCT\s+|STRAIGHT_JOIN\s+|HIGH_PRIORITY\s+|SQL_CALC_FOUND_ROWS\s+|SQL_NO_CACHE\s+|SQL_BUFFER_RESULT\s+)*(.*?)\s+FROM\s/i', 'SELECT 1 FROM ', $sql, 1);
        $this->wheres[] = "NOT EXISTS ($sql)";
        $this->bindings = array_merge($this->bindings, $sub->getBindings());
        return $this;
    }
    public function orWhereNotExists($callback) {
        $sub = new self($this->model);
        $callback($sub);
        $sql = $sub->buildSelectQuery();
        $sql = preg_replace('/^SELECT\s+(?:DISTINCT\s+|STRAIGHT_JOIN\s+|HIGH_PRIORITY\s+|SQL_CALC_FOUND_ROWS\s+|SQL_NO_CACHE\s+|SQL_BUFFER_RESULT\s+)*(.*?)\s+FROM\s/i', 'SELECT 1 FROM ', $sql, 1);
        $this->wheres[] = "OR NOT EXISTS ($sql)";
        $this->bindings = array_merge($this->bindings, $sub->getBindings());
        return $this;
    }

    /**
     * Update records matching the current query.
     * Usage:
     *   ->update(['col' => 'val', ...])
     *   ->update('col', 'val')
     * Returns number of affected rows.
     */
    public function update($data, $value = null) {
        $this->applySoftDeleteScope();
        if ($this->fromSub !== null) {
            throw new \RuntimeException('UPDATE is not supported on derived tables (fromSub). Use a real table name instead.');
        }
        if (!is_array($data)) {
            // Single column, value
            $data = [$data => $value];
        }
        if (empty($data)) {
            throw new \InvalidArgumentException('No data provided for update.');
        }
        $set = [];
        $bindings = [];
        foreach ($data as $col => $val) {
            $set[] = Helpers::quoteIdentifier($col) . ' = %s';
            $bindings[] = $val;
        }
        $sql = 'UPDATE ' . Helpers::quoteIdentifier($this->table) . ' SET ' . implode(', ', $set);
        $where = $this->buildWhereClause();
        if (!empty($where)) {
            $sql .= ' WHERE ' . $where;
        }
        $allBindings = array_merge($bindings, $this->bindings);
        if (!empty($allBindings)) {
            return $this->executeWithLogging(
                fn() => $this->wpdb->query($this->wpdb->prepare($sql, ...$allBindings)),
                $sql,
                $allBindings
            );
        } else {
            return $this->executeWithLogging(
                fn() => $this->wpdb->query($sql),
                $sql
            );
        }
    }

    /**
     * Insert or update multiple records in a single query (Eloquent-style upsert).
     *
     * Uses MySQL INSERT ... ON DUPLICATE KEY UPDATE syntax.
     *
     * @param array $values Array of records to upsert (each record is an associative array).
     * @param array|string $uniqueBy Column(s) that uniquely identify records (used for ON DUPLICATE KEY).
     * @param array|null $update Columns to update on duplicate. If null, all columns except $uniqueBy are updated.
     * @return int|false Number of affected rows or false on failure.
     * @throws \InvalidArgumentException if rows have inconsistent column sets.
     *
     * Usage:
     *   DB::table('users')->upsert([
     *       ['email' => 'a@test.com', 'name' => 'Alice', 'votes' => 1],
     *       ['email' => 'b@test.com', 'name' => 'Bob', 'votes' => 2],
     *   ], ['email'], ['name', 'votes']);
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if (empty($values)) {
            return 0;
        }

        // Normalize to array of arrays
        if (!isset($values[0]) || !is_array($values[0])) {
            $values = [$values];
        }

        // Every row must carry the same columns as the first — otherwise
        // missing keys would silently become NULL and extra keys be dropped.
        Helpers::validateConsistentColumns($values, 'upsert');

        $uniqueBy = (array) $uniqueBy;

        // Determine columns from first record
        $columns = array_keys($values[0]);

        // Add timestamps if the model supports them
        $hasTimestamps = $this->model->getTimestamps();
        $createdAtColumn = $this->model->getCreatedAtColumn();
        $updatedAtColumn = $this->model->getUpdatedAtColumn();

        if ($hasTimestamps) {
            $now = current_time('mysql');
            if (!in_array($createdAtColumn, $columns)) {
                $columns[] = $createdAtColumn;
            }
            if (!in_array($updatedAtColumn, $columns)) {
                $columns[] = $updatedAtColumn;
            }
            foreach ($values as $index => $row) {
                if (!isset($values[$index][$createdAtColumn])) {
                    $values[$index][$createdAtColumn] = $now;
                }
                if (!isset($values[$index][$updatedAtColumn])) {
                    $values[$index][$updatedAtColumn] = $now;
                }
            }
        }

        // If update columns not specified, update all columns except the unique key columns
        if ($update === null) {
            $update = array_values(array_diff($columns, $uniqueBy));
        }

        // Resolve table name with prefix
        $tableName = method_exists($this->model, 'getTable') ? $this->model->getTable() : $this->table;

        if (empty($update)) {
            // Nothing to update on duplicate — use INSERT IGNORE
            $placeholdersRow = '(' . implode(', ', array_fill(0, count($columns), '%s')) . ')';
            $allPlaceholders = implode(', ', array_fill(0, count($values), $placeholdersRow));
            $allValues = [];
            foreach ($values as $row) {
                foreach ($columns as $col) {
                    $allValues[] = $row[$col] ?? null;
                }
            }
            $sql = sprintf('INSERT IGNORE INTO %s (%s) VALUES %s', $tableName, implode(', ', array_map([Helpers::class, 'quoteIdentifier'], $columns)), $allPlaceholders);
            return $this->executeWithLogging(
                fn() => $this->wpdb->query($this->wpdb->prepare($sql, ...$allValues)),
                $sql,
                $allValues
            );
        }

        // Build placeholders
        $placeholdersRow = '(' . implode(', ', array_fill(0, count($columns), '%s')) . ')';
        $allPlaceholders = implode(', ', array_fill(0, count($values), $placeholdersRow));

        $allValues = [];
        foreach ($values as $row) {
            foreach ($columns as $col) {
                $allValues[] = $row[$col] ?? null;
            }
        }

        // Build ON DUPLICATE KEY UPDATE clause
        $updateParts = [];
        foreach ($update as $col) {
            $quoted = Helpers::quoteIdentifier($col);
            $updateParts[] = $quoted . ' = VALUES(' . $quoted . ')';
        }

        // Always update the updated_at timestamp on duplicate if timestamps are enabled
        if ($hasTimestamps && !in_array($updatedAtColumn, $update)) {
            $quoted = Helpers::quoteIdentifier($updatedAtColumn);
            $updateParts[] = $quoted . ' = VALUES(' . $quoted . ')';
        }

        $quotedColumns = array_map([Helpers::class, 'quoteIdentifier'], $columns);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s ON DUPLICATE KEY UPDATE %s',
            $tableName,
            implode(', ', $quotedColumns),
            $allPlaceholders,
            implode(', ', $updateParts)
        );

        return $this->executeWithLogging(
            fn() => $this->wpdb->query($this->wpdb->prepare($sql, ...$allValues)),
            $sql,
            $allValues
        );
    }

    /**
     * Create and save multiple records at once inside a single transaction
     * (Eloquent-style createMany). If any save fails, the whole operation is
     * rolled back and the exception is re-thrown.
     *
     * Usage: Model::query()->createMany([['col' => 'val'], ...])
     * Returns array of created model instances.
     */
    public function createMany(array $records) {
        $modelClass = get_class($this->model);
        return $this->transaction(function() use ($records, $modelClass) {
            $created = [];
            foreach ($records as $attributes) {
                $model = new $modelClass($attributes);
                if (!$model->save()) {
                    throw new \RuntimeException('Failed to save model in createMany');
                }
                $created[] = $model;
            }
            return $created;
        });
    }

    /**
     * Save multiple model instances at once inside a single transaction
     * (Eloquent-style saveMany). If any save fails, the whole operation is
     * rolled back and the exception is re-thrown.
     *
     * Usage: Model::query()->saveMany([$model1, $model2, ...])
     * Returns array of saved model instances.
     */
    public function saveMany(array $models) {
        return $this->transaction(function() use ($models) {
            $saved = [];
            foreach ($models as $model) {
                if (!$model->save()) {
                    throw new \RuntimeException('Failed to save model in saveMany');
                }
                $saved[] = $model;
            }
            return $saved;
        });
    }

    /**
     * Paginate the results (Eloquent-style).
     * Returns an array: [
     *   'data' => Collection,
     *   'total' => int,
     *   'per_page' => int,
     *   'current_page' => int,
     *   'last_page' => int,
     *   'from' => int,
     *   'to' => int
     * ]
     * Usage: ->paginate(10, 2) // 10 per page, page 2
     */
    protected function resolvePageFromRequest(): int
    {
        if (!is_array($_GET)) {
            return 1;
        }
        $page = isset($_GET['page']) ? abs((int)$_GET['page']) : 1;
        $page = max(1, $page);
        return min($page, $this->maxPage);
    }

    public function paginate($perPage = 15, $page = null) {
        $perPage = (int)$perPage;
        if ($page === null) {
            $page = $this->resolvePageFromRequest();
        }
        $page = max(1, min((int)$page, $this->maxPage));

        // Save mutable state that count() / applySoftDeleteScope() may alter,
        // then restore after the count query so get() applies the same scopes.
        $savedWheres             = $this->wheres;
        $savedBindings           = $this->bindings;
        $savedSoftDeleteApplied  = $this->softDeleteScopeApplied;
        $savedSelects            = $this->selects;
        $savedLimit              = $this->limit;
        $savedOffset             = $this->offset;

        $this->selects = ['*'];
        $total = $this->count();

        // Restore wheres/bindings/softDelete flag so get() applies the
        // soft-delete scope freshly (its guard flag is reset).
        $this->wheres                = $savedWheres;
        $this->bindings              = $savedBindings;
        $this->softDeleteScopeApplied = $savedSoftDeleteApplied;
        $this->selects               = $savedSelects;

        $this->limit($perPage)->offset(($page - 1) * $perPage);
        $results = $this->get();
        $this->limit = $savedLimit;
        $this->offset = $savedOffset;
        $lastPage = (int) ceil($total / $perPage);
        $from = $total ? (($page - 1) * $perPage) + 1 : 0;
        $to = $from + count($results) - 1;
        return [
            'data' => $results,
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => $lastPage,
            'from' => $from,
            'to' => $to
        ];
    }

    /**
     * Simple paginate (no total count, more efficient for large tables).
     * Returns an array: [
     *   'data' => Collection,
     *   'per_page' => int,
     *   'current_page' => int,
     *   'next_page' => int|null
     * ]
     * Usage: ->simplePaginate(10, 2)
     */
    public function simplePaginate($perPage = 15, $page = null) {
        $perPage = (int)$perPage;
        if ($page === null) {
            $page = $this->resolvePageFromRequest();
        }
        $page = max(1, min((int)$page, $this->maxPage));
        $savedLimit = $this->limit;
        $savedOffset = $this->offset;
        $this->limit($perPage + 1)->offset(($page - 1) * $perPage);
        $results = $this->get();
        $this->limit = $savedLimit;
        $this->offset = $savedOffset;
        $hasMore = count($results) > $perPage;
        $data = $hasMore ? $results->slice(0, $perPage) : $results;
        return [
            'data' => $data,
            'per_page' => $perPage,
            'current_page' => $page,
            'next_page' => $hasMore ? $page + 1 : null
        ];
    }

    /**
     * Process the query results in chunks, running one LIMIT/OFFSET query per
     * chunk instead of loading the whole result set into memory at once
     * (Eloquent-style chunk()).
     *
     * The callback receives a Collection of up to $count models for each
     * chunk. Returning `false` from the callback stops processing early.
     *
     * Usage:
     *   User::query()->where('active', true)->chunk(100, function($users) {
     *       foreach ($users as $user) {
     *           // ...
     *       }
     *   });
     *
     * @param int $count Number of records per chunk
     * @param callable $callback function(Collection $chunk, int $page): mixed
     * @return bool false if the callback stopped iteration early, true otherwise
     */
    public function chunk($count, callable $callback) {
        $count = max((int) $count, 1);
        $page = 1;

        // Snapshot every piece of builder state this method touches so it can
        // be restored no matter how the loop exits — normal completion, an
        // early `return false` from the callback, or a thrown exception.
        $originalLimit        = $this->limit;
        $originalOffset       = $this->offset;
        $originalSoftDelete   = $this->softDeleteScopeApplied;
        $originalWheres       = $this->wheres;
        $originalBindings     = $this->bindings;

        // Apply the soft-delete scope once up-front so get() doesn't
        // re-evaluate it on every iteration of the loop.
        $this->applySoftDeleteScope();

        try {
            while (true) {
                $this->limit($count)->offset(($page - 1) * $count);
                $results = $this->get();

                $numResults = count($results);
                if ($numResults === 0) {
                    break;
                }

                if ($callback($results, $page) === false) {
                    return false;
                }

                if ($numResults < $count) {
                    break;
                }

                $page++;
            }

            return true;
        } finally {
            // Restore everything — including the wheres/bindings added by
            // applySoftDeleteScope() — so the builder is never left with a
            // stale LIMIT/OFFSET or a half-applied soft-delete scope (guard
            // reset while its constraints still sit in $this->wheres).
            $this->limit                    = $originalLimit;
            $this->offset                   = $originalOffset;
            $this->softDeleteScopeApplied   = $originalSoftDelete;
            $this->wheres                   = $originalWheres;
            $this->bindings                 = $originalBindings;
        }
    }

    /**
     * Process the query results one record at a time, internally fetching
     * them in chunks for memory efficiency (Eloquent-style each()).
     *
     * The callback receives each individual model plus its zero-based index
     * across the whole result set. Returning `false` from the callback stops
     * processing early.
     *
     * Usage:
     *   User::query()->where('active', true)->each(function($user, $index) {
     *       // ...
     *   });
     *   User::query()->each(function($user) { ... }, 500); // custom chunk size
     *
     * @param callable $callback function(Model $item, int $index): mixed
     * @param int $count Number of records to fetch per underlying chunk query
     * @return bool false if the callback stopped iteration early, true otherwise
     */
    public function each(callable $callback, $count = 1000) {
        $index = 0;

        // Delegates to chunk(), inheriting its exception-safe restoration of
        // limit/offset and soft-delete scope state (wheres/bindings included).

        return $this->chunk($count, function($results) use ($callback, &$index) {
            foreach ($results as $item) {
                if ($callback($item, $index) === false) {
                    return false;
                }
                $index++;
            }
        });
    }

    /**
     * Lazily yield query results while fetching them in pages.
     *
     * Each page is hydrated through get(), so eager-loaded relations and
     * retrieved events behave the same as they do for regular query results.
     *
     * @param int $chunkSize Number of records to fetch per query
     * @return LazyCollection<int, Model|object>
     * @throws \InvalidArgumentException
     */
    public function lazy($chunkSize = 1000): LazyCollection {
        $chunkSize = (int) $chunkSize;
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be greater than zero.');
        }

        $modelClass = $this->model instanceof Model ? get_class($this->model) : null;
        return new LazyCollection(function () use ($chunkSize) {
            return $this->lazyGenerator($chunkSize);
        }, $modelClass);
    }

    /**
     * @param int $chunkSize
     * @return \Generator<int, Model|object>
     */
    protected function lazyGenerator(int $chunkSize): \Generator {
        // Keep pagination and soft-delete scope changes isolated from the
        // builder being iterated and allow that builder to be reused safely.
        $query = clone $this;
        $page = 1;

        do {
            $query->limit($chunkSize)->offset(($page - 1) * $chunkSize);
            $results = $query->get();

            foreach ($results as $result) {
                yield $result;
            }

            $page++;
        } while (count($results) === $chunkSize);
    }

    /**
     * Filter by existence of related records (Eloquent-style whereHas).
     *
     * Calls the relation method on a fresh model instance so that no
     * concrete FK value from a real row leaks into the existence subquery.
     * The relation context carried on the returned QueryBuilder drives all
     * key resolution — no reflection needed.
     *
     * Usage: ->whereHas('posts', function($q) { $q->where('published', 1); })
     */
    public function whereHas($relation, $constraint = null) {
        $this->applyRelationExistenceClause('whereExists', $relation, $constraint);
        return $this;
    }

    /**
     * OR version of whereHas.
     */
    public function orWhereHas($relation, $constraint = null) {
        $this->applyRelationExistenceClause('orWhereExists', $relation, $constraint);
        return $this;
    }

    /**
     * Filter by existence of related records (Eloquent-style whereRelation).
     *
     * Alias of whereHas() — identical behavior, provided for Eloquent API
     * parity. Calls the relation method on a fresh model instance so that
     * no concrete FK value from a real row leaks into the existence
     * subquery. The relation context carried on the returned QueryBuilder
     * drives all key resolution — no reflection needed.
     *
     * Usage: ->whereRelation('posts', function($q) { $q->where('published', 1); })
     */
    public function whereRelation($relation, $constraint = null) {
        $this->applyRelationExistenceClause('whereExists', $relation, $constraint);
        return $this;
    }

    /**
     * OR version of whereRelation.
     */
    public function orWhereRelation($relation, $constraint = null) {
        $this->applyRelationExistenceClause('orWhereExists', $relation, $constraint);
        return $this;
    }

    /**
     * Shared implementation for whereHas / orWhereHas.
     *
     * @param string   $existsMethod  'whereExists' or 'orWhereExists'
     * @param string   $relation      Relation method name on the model
     * @param callable|null $constraint Additional WHERE constraints for the subquery
     */
    protected function applyRelationExistenceClause($existsMethod, $relation, $constraint = null) {
        $model = $this->model;

        if (!method_exists($model, $relation)) {
            throw new \InvalidArgumentException(
                "Relation '$relation' not defined on model " . get_class($model)
            );
        }

        // Call on a *fresh* instance so no concrete attribute values pollute the subquery.
        $relQuery = $model->$relation();

        if (!($relQuery instanceof self)) {
            throw new \InvalidArgumentException(
                "Relation '$relation' must return a QueryBuilder"
            );
        }

        $ctx  = $relQuery->getRelationContext();
        $type = $ctx['type'] ?? null;

        $outerTable = $this->table;

        // ── belongsTo ────────────────────────────────────────────────────────
        // EXISTS (SELECT 1 FROM related WHERE related.ownerKey = outer.foreignKey [AND ...])
        if ($type === 'belongsTo') {
            $foreignKey = $ctx['foreignKey'];
            $ownerKey   = $ctx['ownerKey'];
            $relatedTable = $relQuery->table;
            $baseWhereCount = $ctx['baseWhereCount'] ?? 0;

            $this->$existsMethod(function($q) use (
                $relQuery, $relatedTable, $ownerKey, $foreignKey, $outerTable,
                $baseWhereCount, $constraint
            ) {
                $q->from($relatedTable)
                  ->whereColumn(
                      array_map(fn($key) => "$relatedTable.$key", (array) $ownerKey),
                      '=',
                      array_map(fn($key) => "$outerTable.$key", (array) $foreignKey)
                  );
                // Append only the user-added wheres (beyond the base FK constraint)
                foreach (array_slice($relQuery->wheres,   $baseWhereCount) as $w) {
                    $q->wheres[] = $w;
                }
                foreach (array_slice($relQuery->bindings, $baseWhereCount) as $b) {
                    $q->bindings[] = $b;
                }
                if ($constraint) $constraint($q);
            });
            return;
        }

        // ── hasOne / hasMany / hasOneOfMany ──────────────────────────────────
        // EXISTS (SELECT 1 FROM related WHERE related.foreignKey = outer.localKey [AND ...])
        if ($type === 'hasOne' || $type === 'hasMany' || $type === 'hasOneOfMany') {
            $foreignKey = $ctx['foreignKey'];
            $localKey   = $ctx['localKey'];
            $relatedTable = $relQuery->table;

            $this->$existsMethod(function($q) use (
                $relQuery, $relatedTable, $foreignKey, $localKey, $outerTable, $constraint
            ) {
                $q->from($relatedTable)
                  ->whereColumn(
                      array_map(fn($key) => "$relatedTable.$key", (array) $foreignKey),
                      '=',
                      array_map(fn($key) => "$outerTable.$key", (array) $localKey)
                  );
                if ($constraint) $constraint($q);
            });
            return;
        }

        // ── belongsToMany ─────────────────────────────────────────────────────
        // EXISTS (SELECT 1 FROM pivot WHERE pivot.foreignPivotKey = outer.localKey [AND ...])
        if ($type === 'belongsToMany') {
            $pivotTable      = $ctx['pivotTable'];
            $foreignPivotKey = $ctx['foreignPivotKey'];
            $localKey        = $ctx['localKey'];

            $this->$existsMethod(function($q) use (
                $pivotTable, $foreignPivotKey, $localKey, $outerTable, $constraint
            ) {
                $q->from($pivotTable)
                  ->whereColumn("$pivotTable.$foreignPivotKey", '=', "$outerTable.$localKey");
                if ($constraint) $constraint($q);
            });
            return;
        }

        // ── hasManyThrough / hasOneThrough ──────────────────────────────────
        // EXISTS (SELECT 1 FROM related JOIN through ON related.secondKey = through.throughPK
        //         WHERE through.firstKey = outer.localKey [AND ...])
        if ($type === 'hasManyThrough' || $type === 'hasOneThrough') {
            $firstKey     = $ctx['firstKey'];
            $secondKey    = $ctx['secondKey'];
            $localKey     = $ctx['localKey'];
            $relatedTable = $ctx['relatedTable'];
            $throughTable = $ctx['throughTable'];
            $throughPK    = $ctx['throughPK'];

            $this->$existsMethod(function($q) use (
                $relatedTable, $throughTable, $throughPK,
                $firstKey, $secondKey, $localKey, $outerTable, $constraint
            ) {
                $q->from($relatedTable)
                  ->join($throughTable, "$relatedTable.$secondKey", '=', "$throughTable.$throughPK")
                  ->whereColumn("$throughTable.$firstKey", '=', "$outerTable.$localKey");
                if ($constraint) $constraint($q);
            });
            return;
        }

        // ── morphOne / morphMany ─────────────────────────────────────────────
        // EXISTS (SELECT 1 FROM related WHERE related.morphId = outer.localKey
        //         AND related.morphType = ownerMorphClass [AND ...])
        if ($type === 'morphOne' || $type === 'morphMany') {
            $morphId    = $ctx['morphId'];
            $morphType  = $ctx['morphType'];
            $morphClass = $ctx['morphClass'];
            $localKey   = $ctx['localKey'];
            $relatedTable = $relQuery->table;

            $this->$existsMethod(function($q) use (
                $relatedTable, $morphId, $morphType, $morphClass,
                $localKey, $outerTable, $constraint
            ) {
                $q->from($relatedTable)
                  ->whereColumn("$relatedTable.$morphId", '=', "$outerTable.$localKey")
                  ->where("$relatedTable.$morphType", $morphClass);
                if ($constraint) $constraint($q);
            });
            return;
        }

        // ── morphTo ──────────────────────────────────────────────────────────
        // EXISTS (SELECT 1 FROM related WHERE related.ownerKey = outer.morphId)
        // Like Eloquent, morphTo() existence filtering assumes the related
        // class resolved from the *current* row context (a fresh model has
        // no row data, so this only works meaningfully when called on a
        // model instance that already carries a concrete type/id).
        if ($type === 'morphTo') {
            if (!empty($ctx['unresolved'])) {
                // No concrete related class could be resolved — fail safe to "no match".
                $this->wheres[] = ($existsMethod === 'orWhereExists' ? 'OR 0=1' : '0=1');
                return;
            }
            $morphId  = $ctx['morphId'];
            $ownerKey = $ctx['ownerKey'];
            $relatedTable = $relQuery->table;

            $this->$existsMethod(function($q) use (
                $relatedTable, $ownerKey, $morphId, $outerTable, $constraint
            ) {
                $q->from($relatedTable)
                  ->whereColumn("$relatedTable.$ownerKey", '=', "$outerTable.$morphId");
                if ($constraint) $constraint($q);
            });
            return;
        }

        // ── Unknown relation type: fall back to passing through existing wheres ──
        $this->$existsMethod(function($q) use ($relQuery, $constraint) {
            foreach ($relQuery->wheres   as $w) { $q->wheres[]   = $w; }
            foreach ($relQuery->bindings as $b) { $q->bindings[] = $b; }
            if ($constraint) $constraint($q);
        });
    }

    /**
     * Filter by existence of related records (Eloquent-style has).
     *
     * ->has('posts')           → at least 1 related record
     * ->has('posts', '>=', 5) → at least 5 related records
     * ->has('posts', '=', 2)  → exactly 2 related records
     *
     * Implemented as a WHERE (SELECT COUNT(*) FROM related WHERE ...) OPERATOR COUNT
     * correlated subquery so the count constraint is correctly enforced.
     */
    public function has($relation, $operator = '>=', $count = 1) {
        if (func_num_args() === 1) {
            $operator = '>=';
            $count    = 1;
        } elseif (func_num_args() === 2) {
            // has('posts', 5) → interpret second arg as $count
            $count    = $operator;
            $operator = '>=';
        }

        Helpers::validateOperator($operator);

        $model = $this->model;
        if (!method_exists($model, $relation)) {
            throw new \InvalidArgumentException(
                "Relation '$relation' not defined on model " . get_class($model)
            );
        }

        // Build the correlated subquery for the count.
        $relQuery = $model->$relation();
        if (!($relQuery instanceof self)) {
            throw new \InvalidArgumentException(
                "Relation '$relation' must return a QueryBuilder"
            );
        }

        $ctx  = $relQuery->getRelationContext();
        $type = $ctx['type'] ?? null;

        $outerTable = $this->table;

        // ── hasOne / hasMany / hasOneOfMany ─────────────────────────────────
        if ($type === 'hasOne' || $type === 'hasMany' || $type === 'hasOneOfMany') {
            $foreignKey   = $ctx['foreignKey'];
            $localKey     = $ctx['localKey'];
            $relatedTable = $relQuery->table;

            $sub = new self($this->model, false);
            $sub->from($relatedTable)
                ->select(["COUNT(*)"])
                ->whereColumn(
                    array_map(fn($key) => "$relatedTable.$key", (array) $foreignKey),
                    '=',
                    array_map(fn($key) => "$outerTable.$key", (array) $localKey)
                );

            $subSql = $sub->buildSelectQuery();
            $this->wheres[]   = "($subSql) $operator %s";
            $this->bindings[] = (int) $count;
            return $this;
        }

        // ── belongsTo ────────────────────────────────────────────────────────
        if ($type === 'belongsTo') {
            $foreignKey   = $ctx['foreignKey'];
            $ownerKey     = $ctx['ownerKey'];
            $relatedTable = $relQuery->table;

            $sub = new self($this->model, false);
            $sub->from($relatedTable)
                ->select(["COUNT(*)"])
                ->whereColumn(
                    array_map(fn($key) => "$relatedTable.$key", (array) $ownerKey),
                    '=',
                    array_map(fn($key) => "$outerTable.$key", (array) $foreignKey)
                );

            $subSql = $sub->buildSelectQuery();
            $this->wheres[]   = "($subSql) $operator %s";
            $this->bindings[] = (int) $count;
            return $this;
        }

        // ── belongsToMany ─────────────────────────────────────────────────────
        if ($type === 'belongsToMany') {
            $pivotTable      = $ctx['pivotTable'];
            $foreignPivotKey = $ctx['foreignPivotKey'];
            $localKey        = $ctx['localKey'];

            $sub = new self($this->model, false);
            $sub->from($pivotTable)
                ->select(["COUNT(*)"])
                ->whereColumn("$pivotTable.$foreignPivotKey", '=', "$outerTable.$localKey");

            $subSql = $sub->buildSelectQuery();
            $this->wheres[]   = "($subSql) $operator %s";
            $this->bindings[] = (int) $count;
            return $this;
        }

        // ── hasManyThrough / hasOneThrough ──────────────────────────────────
        if ($type === 'hasManyThrough' || $type === 'hasOneThrough') {
            $firstKey     = $ctx['firstKey'];
            $secondKey    = $ctx['secondKey'];
            $localKey     = $ctx['localKey'];
            $relatedTable = $ctx['relatedTable'];
            $throughTable = $ctx['throughTable'];
            $throughPK    = $ctx['throughPK'];

            $sub = new self($this->model, false);
            $sub->from($relatedTable)
                ->select(["COUNT(*)"])
                ->join($throughTable, "$relatedTable.$secondKey", '=', "$throughTable.$throughPK")
                ->whereColumn("$throughTable.$firstKey", '=', "$outerTable.$localKey");

            $subSql = $sub->buildSelectQuery();
            $this->wheres[]   = "($subSql) $operator %s";
            $this->bindings[] = (int) $count;
            return $this;
        }

        // ── morphOne / morphMany ─────────────────────────────────────────────
        if ($type === 'morphOne' || $type === 'morphMany') {
            $morphId    = $ctx['morphId'];
            $morphType  = $ctx['morphType'];
            $morphClass = $ctx['morphClass'];
            $localKey   = $ctx['localKey'];
            $relatedTable = $relQuery->table;

            $sub = new self($this->model, false);
            $sub->from($relatedTable)
                ->select(["COUNT(*)"])
                ->whereColumn("$relatedTable.$morphId", '=', "$outerTable.$localKey")
                ->where($morphType, $morphClass);

            $subSql = $sub->buildSelectQuery();
            $this->wheres[] = "($subSql) $operator %s";
            // $sub->bindings already holds the single binding contributed by
            // ->where($morphType, $morphClass) inside the parenthesized
            // subquery — it must precede the outer $count binding so
            // wpdb->prepare() substitutes placeholders left-to-right correctly.
            $this->bindings = array_merge($this->bindings, $sub->bindings, [(int) $count]);
            return $this;
        }

        // ── morphTo ──────────────────────────────────────────────────────────
        if ($type === 'morphTo') {
            if (!empty($ctx['unresolved'])) {
                $this->wheres[] = '0=1';
                return $this;
            }
            $morphId  = $ctx['morphId'];
            $ownerKey = $ctx['ownerKey'];
            $relatedTable = $relQuery->table;

            $sub = new self($this->model, false);
            $sub->from($relatedTable)
                ->select(["COUNT(*)"])
                ->whereColumn("$relatedTable.$ownerKey", '=', "$outerTable.$morphId");

            $subSql = $sub->buildSelectQuery();
            $this->wheres[]   = "($subSql) $operator %s";
            $this->bindings[] = (int) $count;
            return $this;
        }

        // ── Fallback: delegate to whereHas (existence only, count ignored) ───
        return $this->whereHas($relation);
    }

    /**
     * Find a model by its primary key, or multiple models by an array of
     * primary keys (Eloquent-style).
     *
     * Usage: Model::query()->find($id)         // single id  -> Model|null
     *        Model::query()->find([1, 2, 3])    // array of ids -> Collection
     *        Model::with('rel')->find($id)
     *
     * @param mixed $id A single primary key value, or an array of values.
     * @return Model|\MJ\WPORM\Collection|null Model|null for a single id,
     *         Collection for an array of ids (missing ids are simply
     *         omitted, same as Eloquent).
     */
    public function find($id) {
        $primaryKey = $this->model->getPrimaryKey();
        if (is_array($id)) {
            if (empty($id)) {
                return new \MJ\WPORM\Collection([], get_class($this->model));
            }
            return $this->whereIn($primaryKey, $id)->get();
        }
        return $this->where($primaryKey, $id)->first();
    }

    /**
     * Add a primary-key constraint to the query.
     *
     * @param mixed|array $id
     * @return $this
     */
    public function whereKey($id) {
        $primaryKey = $this->model->getPrimaryKey();
        return is_array($id)
            ? $this->whereIn($primaryKey, $id)
            : $this->where($primaryKey, $id);
    }

    /**
     * Find a model by its primary key, or throw a ModelNotFoundException if
     * no record matches (Eloquent-style). Identical to find() otherwise —
     * same single query, no extra DB round-trip is incurred just to check
     * existence first.
     *
     * When given an array of ids, behaves like Eloquent's findOrFail(): all
     * matching models are returned as a Collection, but if ANY of the
     * requested ids was not found, a ModelNotFoundException is thrown
     * listing every missing id (not just the first).
     *
     * Usage: Model::query()->findOrFail($id)
     *        Model::query()->findOrFail([1, 2, 3])
     *        Model::with('rel')->findOrFail($id)
     *
     * @param mixed $id A single primary key value, or an array of values.
     * @return Model|\MJ\WPORM\Collection
     * @throws ModelNotFoundException
     */
    public function findOrFail($id) {
        $result = $this->find($id);

        if (is_array($id)) {
            $primaryKey = $this->model->getPrimaryKey();
            $foundIds = [];
            foreach ($result as $model) {
                $foundIds[] = $model->$primaryKey;
            }
            $missingIds = array_values(array_diff($id, $foundIds));

            if (!empty($missingIds)) {
                throw (new ModelNotFoundException())->setModel(get_class($this->model), $missingIds);
            }

            return $result;
        }

        if ($result === null) {
            throw (new ModelNotFoundException())->setModel(get_class($this->model), $id);
        }

        return $result;
    }

    /**
     * Get the first result matching the query, or throw a
     * ModelNotFoundException if nothing matched (Eloquent-style).
     * Identical to first() otherwise.
     *
     * Usage: Model::query()->where('email', $email)->firstOrFail()
     *
     * @return Model
     * @throws ModelNotFoundException
     */
    public function firstOrFail() {
        $result = $this->first();

        if ($result === null) {
            throw (new ModelNotFoundException())->setModel(get_class($this->model));
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Aggregates & single-value helpers
    // -------------------------------------------------------------------------

    /**
     * Run an aggregate function (COUNT, SUM, AVG, MIN, MAX) against a column,
     * respecting the current WHERE/JOIN/GROUP BY constraints and the model's
     * soft-delete scope.
     *
     * @param string $function SQL aggregate function name, e.g. 'SUM', 'AVG'
     * @param string $column   Column to aggregate
     * @return mixed The scalar result, or null if no rows matched.
     */
    protected function aggregate($function, $column) {
        $this->applySoftDeleteScope();

        $quotedColumn = $column === '*' ? '*' : Helpers::quoteIdentifier($column);

        if (!empty($this->unions)) {
            // Aggregating over a unioned query means aggregating over the
            // *combined* result set (Eloquent's behavior), so wrap the full
            // unioned SELECT as a derived table rather than aggregating only
            // the base query's rows.
            $innerSql = $this->buildUnionWrappedSubquery();
            $sql = "SELECT $function($quotedColumn) as aggregate FROM ($innerSql) AS wporm_union_aggregate";
            $bindings = $this->getUnionWrappedBindings();
        } else {
            $selects = $this->selects;
            $this->selects = ["$function($quotedColumn) as aggregate"];

            $sql = $this->buildSelectQuery();
            $bindings = $this->getBindings();

            // Restore selects so the builder remains reusable.
            $this->selects = $selects;
        }

        if (!empty($bindings)) {
            $result = $this->executeWithLogging(
                fn() => $this->wpdb->get_row($this->wpdb->prepare($sql, ...$bindings), ARRAY_A),
                $sql,
                $bindings
            );
        } else {
            $result = $this->executeWithLogging(
                fn() => $this->wpdb->get_row($sql, ARRAY_A),
                $sql
            );
        }

        return $result['aggregate'] ?? null;
    }

    /**
     * Get the sum of a column's values.
     * Usage: Order::query()->where('status', 'paid')->sum('total')
     * @param string $column
     * @return float|int
     */
    public function sum($column) {
        $result = $this->aggregate('SUM', $column);
        return $result === null ? 0 : $result + 0; // +0 promotes numeric string to int|float
    }

    /**
     * Get the average of a column's values.
     * Usage: Product::query()->avg('price')
     * @param string $column
     * @return float|int|null
     */
    public function avg($column) {
        $result = $this->aggregate('AVG', $column);
        return $result === null ? null : $result + 0;
    }

    /**
     * Alias for avg().
     * @param string $column
     * @return float|int|null
     */
    public function average($column) {
        return $this->avg($column);
    }

    /**
     * Get the minimum value of a column.
     * Usage: Product::query()->min('price')
     * @param string $column
     * @return mixed
     */
    public function min($column) {
        $result = $this->aggregate('MIN', $column);
        return is_numeric($result) ? $result + 0 : $result;
    }

    /**
     * Get the maximum value of a column.
     * Usage: Product::query()->max('price')
     * @param string $column
     * @return mixed
     */
    public function max($column) {
        $result = $this->aggregate('MAX', $column);
        return is_numeric($result) ? $result + 0 : $result;
    }

    /**
     * Get a single column's value from the first matching row.
     * Usage: User::query()->where('id', 1)->value('email')
     * @param string $column
     * @return mixed|null
     */
    public function value($column) {
        $row = $this->select([$column])->first();
        if ($row === null) {
            return null;
        }
        $key = $this->resultColumnName($column);
        return $row->$key;
    }

    /**
     * Get a flat array (or key/value map) of a column's values across all
     * matching rows, without hydrating full models.
     * Usage: User::query()->pluck('email'); User::query()->pluck('email', 'id')
     * @param string $column
     * @param string|null $key
     * @return array
     */
    public function pluck($column, $key = null) {
        $this->applySoftDeleteScope();

        $columns = $key !== null ? [$column, $key] : [$column];

        if (!empty($this->unions)) {
            // Swapping just the outer query's SELECT list to $columns would
            // create a column-count mismatch against each union branch's
            // own (unmodified) SELECT list, which MySQL rejects. Wrap the
            // whole combined query as a derived table and select only the
            // requested column(s) from that, so pluck() reflects values
            // from the *combined* result set, matching get()/first().
            //
            // The derived table only exposes flattened result columns (no
            // table qualifiers survive a UNION), so reference each column
            // by its resolved result name rather than the raw $column/$key
            // (which may be table-qualified or carry its own "AS alias").
            $innerSql = $this->buildUnionWrappedSubquery();
            $resultNames = array_map([$this, 'resultColumnName'], $columns);
            $quotedColumns = array_map([Helpers::class, 'quoteIdentifier'], array_unique($resultNames));
            $sql = "SELECT " . implode(', ', $quotedColumns) . " FROM ($innerSql) AS wporm_union_pluck";
            $bindings = $this->getUnionWrappedBindings();
        } else {
            $selects = $this->selects;
            $this->selects = $columns;

            $sql = $this->buildSelectQuery();
            $bindings = $this->getBindings();

            $this->selects = $selects;
        }

        if ($this->debug) {
            error_log('[WPORM][pluck] SQL: ' . $sql);
            error_log('[WPORM][pluck] Bindings: ' . print_r($bindings, true));
        }

        if (!empty($bindings)) {
            $rows = $this->executeWithLogging(
                fn() => $this->wpdb->get_results($this->wpdb->prepare($sql, ...$bindings), ARRAY_A),
                $sql,
                $bindings
            );
        } else {
            $rows = $this->executeWithLogging(
                fn() => $this->wpdb->get_results($sql, ARRAY_A),
                $sql
            );
        }

        if (!$rows) {
            return [];
        }

        // Resolve the actual result column names, since quoteIdentifier()/aliasing
        // may differ from the raw column name passed in (e.g. 'table.col').
        $columnKey = $this->resultColumnName($column);
        $keyKey = $key !== null ? $this->resultColumnName($key) : null;

        $results = [];
        foreach ($rows as $row) {
            $value = $row[$columnKey] ?? null;
            if ($keyKey !== null) {
                $results[$row[$keyKey] ?? ''] = $value;
            } else {
                $results[] = $value;
            }
        }
        return $results;
    }

    /**
     * Resolve the array key a given select expression will appear under in
     * a $wpdb ARRAY_A result row (handles "table.column" and "col AS alias").
     * @param string $column
     * @return string
     */
    protected function resultColumnName($column) {
        if (preg_match('/\s+as\s+(.+)$/i', $column, $m)) {
            return trim($m[1], ' `');
        }
        if (strpos($column, '.') !== false) {
            $parts = explode('.', $column);
            return trim(end($parts), ' `');
        }
        return trim($column, ' `');
    }

    /**
     * Determine if any rows match the current query.
     * Usage: User::query()->where('email', $email)->exists()
     * @return bool
     */
    public function exists() {
        $this->applySoftDeleteScope();

        if (!empty($this->unions)) {
            // Swapping just the outer query's SELECT list to a constant
            // would create a column-count mismatch against each union
            // branch's own (unmodified) SELECT list, which MySQL rejects.
            // Wrap the whole combined query as a derived table instead, so
            // the column counts inside the UNION stay consistent and we
            // only need a single row to exist anywhere in the combined set.
            $innerSql = $this->buildUnionWrappedSubquery();
            $sql = "SELECT 1 as exists_flag FROM ($innerSql) AS wporm_union_exists LIMIT 1";
            $bindings = $this->getUnionWrappedBindings();
        } else {
            $selects = $this->selects;
            $originalLimit = $this->limit;
            $this->selects = ['1 as exists_flag'];

            // We only need to know whether at least one row matches.
            $this->limit(1);
            $sql = $this->buildSelectQuery();
            $bindings = $this->getBindings();

            // Restore selects AND limit so the builder remains fully
            // reusable afterward — mirrors the save/restore pattern
            // aggregate()/value()/pluck() already use for $this->selects.
            // Without this, exists() would permanently pin the builder's
            // LIMIT to 1 for any later get()/count()/paginate() call.
            $this->selects = $selects;
            $this->limit = $originalLimit;
        }

        if ($this->debug) {
            error_log('[WPORM][exists] SQL: ' . $sql);
            error_log('[WPORM][exists] Bindings: ' . print_r($bindings, true));
        }

        if (!empty($bindings)) {
            $result = $this->executeWithLogging(
                fn() => $this->wpdb->get_var($this->wpdb->prepare($sql, ...$bindings)),
                $sql,
                $bindings
            );
        } else {
            $result = $this->executeWithLogging(
                fn() => $this->wpdb->get_var($sql),
                $sql
            );
        }

        return $result !== null;
    }

    /**
     * Determine if no rows match the current query (inverse of exists()).
     * Usage: User::query()->where('email', $email)->doesntExist()
     * @return bool
     */
    public function doesntExist() {
        return !$this->exists();
    }

    // -------------------------------------------------------------------------
    // increment / decrement
    // -------------------------------------------------------------------------

    /**
     * Increment a column's value for all rows matching the current query.
     * Usage: User::query()->where('id', 1)->increment('votes');
     *        User::query()->where('id', 1)->increment('votes', 5);
     *        User::query()->where('id', 1)->increment('votes', 1, ['last_voted_at' => current_time('mysql')]);
     *
     * @param string $column Column to increment
     * @param int|float $amount Amount to increment by (default 1)
     * @param array $extra Additional column => value pairs to set in the same query
     * @return int|false Number of affected rows, or false on failure
     */
    public function increment($column, $amount = 1, array $extra = []) {
        return $this->incrementOrDecrement($column, $amount, $extra, '+');
    }

    /**
     * Decrement a column's value for all rows matching the current query.
     * Usage: User::query()->where('id', 1)->decrement('votes');
     *        User::query()->where('id', 1)->decrement('votes', 5);
     *
     * @param string $column Column to decrement
     * @param int|float $amount Amount to decrement by (default 1)
     * @param array $extra Additional column => value pairs to set in the same query
     * @return int|false Number of affected rows, or false on failure
     */
    public function decrement($column, $amount = 1, array $extra = []) {
        return $this->incrementOrDecrement($column, $amount, $extra, '-');
    }

    /**
     * Shared implementation for increment()/decrement(). Builds a single
     * UPDATE ... SET col = col +/- %d [, extra = %s ...] WHERE ... statement.
     *
     * @param string $column
     * @param int|float $amount
     * @param array $extra
     * @param string $sign '+' or '-'
     * @return int|false
     */
    protected function incrementOrDecrement($column, $amount, array $extra, $sign) {
        $quotedColumn = Helpers::quoteIdentifier($column);
        $set = ["$quotedColumn = $quotedColumn $sign %s"];
        $bindings = [$amount];

        // Auto-touch updated_at if the model supports timestamps, unless the
        // caller already provided a value for it via $extra.
        $updatedAtColumn = $this->model->getUpdatedAtColumn();
        if ($this->model->getTimestamps() && $updatedAtColumn && !array_key_exists($updatedAtColumn, $extra)) {
            $extra[$updatedAtColumn] = current_time('mysql');
        }

        foreach ($extra as $col => $val) {
            $set[] = Helpers::quoteIdentifier($col) . ' = %s';
            $bindings[] = $val;
        }

        $sql = 'UPDATE ' . Helpers::quoteIdentifier($this->table) . ' SET ' . implode(', ', $set);
        $where = $this->buildWhereClause();
        if (!empty($where)) {
            $sql .= ' WHERE ' . $where;
        }
        $allBindings = array_merge($bindings, $this->bindings);

        if ($this->debug) {
            error_log('[WPORM][incrementOrDecrement] SQL: ' . $sql);
            error_log('[WPORM][incrementOrDecrement] Bindings: ' . print_r($allBindings, true));
        }

        if (!empty($allBindings)) {
            return $this->executeWithLogging(
                fn() => $this->wpdb->query($this->wpdb->prepare($sql, ...$allBindings)),
                $sql,
                $allBindings
            );
        }
        return $this->executeWithLogging(
            fn() => $this->wpdb->query($sql),
            $sql
        );
    }
}
