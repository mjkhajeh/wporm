<?php

namespace MJ\WPORM;

use wpdb;

class QueryBuilder {
    protected $table;
    protected $model;
    protected $wpdb;
    protected $selects = [];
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

    /** Active WPORM transaction depth per wpdb connection. */
    private static $transactionLevels = [];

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
        $this->relationContext = array_merge($metadata, [
            'type' => $type,
            'baseWhereCount' => count($this->wheres),
            'baseBindingCount' => count($this->bindings),
        ]);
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
        $prefix = $this->wpdb->prefix;
        $this->table = strpos($table, '.') === false && strpos($table, $prefix) !== 0 ? $prefix . $table : $table;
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
            $sub = DB::table($this->table);
            $query($sub);
            $query = $sub;
        }

        if ($query instanceof self) {
            return $query->compileSelect();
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
        if ($column instanceof \Closure || is_array($column)) {
            $nested = new self($this->model, false);
            if ($column instanceof \Closure) {
                $column($nested);
            } else {
                foreach ($column as $key => $condition) {
                    if (is_int($key) && is_array($condition)) {
                        $nested->where(...array_values($condition));
                    } else {
                        $nested->where($key, '=', $condition);
                    }
                }
            }
            if ($nested->wheres) {
                $this->whereRaw('(' . $nested->buildWhereClause() . ')', $nested->bindings);
            }
            return $this;
        }
        if ($operator instanceof \Closure) {
            return $this->whereSub($column, '=', $operator);
        }
        if ($value instanceof \Closure) {
            return $this->whereSub($column, $operator, $value);
        }
        if (func_num_args() <= 2) {
            $value = $operator;
            $operator = '=';
        }
        Helpers::validateOperator($operator);
        if ($value === null) {
            $comparison = strtoupper(trim($operator));
            if (in_array($comparison, ['=', 'IS', '<=>'], true)) {
                return $this->whereNull($column);
            }
            if (in_array($comparison, ['!=', '<>', 'IS NOT'], true)) {
                return $this->whereNotNull($column);
            }
            throw new \InvalidArgumentException('Invalid comparison operator for NULL.');
        }
        // Cast DateTime for casted columns
        if (isset($this->casts[$column])) {
            $cast = $this->casts[$column];
            if (($cast === 'datetime' || $cast === 'timestamp') && $value instanceof \DateTimeInterface) {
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
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        }
        $this->wheres[] = Helpers::quoteIdentifier($column) . " $operator %s";
        $this->bindings[] = is_bool($value) ? (int) $value : $value;
        return $this;
    }

    public function orWhere($column, $operator = null, $value = null) {
        $before = count($this->wheres);
        $this->where(...func_get_args());
        if (count($this->wheres) > $before) {
            $this->wheres[$before] = 'OR ' . $this->wheres[$before];
        }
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
        return $this->addIn($column, $values, false, false);
    }

    private function addIn($column, array $values, bool $not, bool $or) {
        if (is_array($column)) {
            $method = $not ? 'whereCompositeNotIn' : 'whereCompositeIn';
            return $this->$method($column, $values, $or ? 'OR' : 'AND');
        }
        $prefix = $or ? 'OR ' : '';
        if (!$values) {
            return $this->whereRaw($prefix . ($not ? '1=1' : '0=1'));
        }
        $placeholders = [];
        $bindings = [];
        foreach ($values as $value) {
            $placeholders[] = $value === null ? 'NULL' : '%s';
            if ($value !== null) {
                $bindings[] = is_bool($value) ? (int) $value : $value;
            }
        }
        $operator = $not ? ' NOT IN ' : ' IN ';
        $sql = $prefix . Helpers::quoteIdentifier($column) . $operator . '(' . implode(', ', $placeholders) . ')';
        return $this->whereRaw($sql, $bindings);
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
        return $this->addIn($column, $values, true, false);
    }

    public function orWhereIn($column, array $values) {
        return $this->addIn($column, $values, false, true);
    }

    public function orWhereNotIn($column, array $values) {
        return $this->addIn($column, $values, true, true);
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
            return $this->whereRaw(strtoupper($boolean) === 'OR' ? 'OR 1=1' : '1=1');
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
        return $this->negatedWhere(func_get_args(), '');
    }

    public function orWhereNot($column, $operator = null, $value = null) {
        return $this->negatedWhere(func_get_args(), 'OR ');
    }

    private function negatedWhere(array $arguments, string $prefix) {
        $nested = new self($this->model, false);
        $nested->where(...$arguments);
        if ($nested->wheres) {
            $this->whereRaw($prefix . 'NOT (' . $nested->buildWhereClause() . ')', $nested->bindings);
        }
        return $this;
    }

    public function whereAny(array $conditions) {
        return $this->conditionGroup($conditions, 'OR', '');
    }

    public function orWhereAny(array $conditions) {
        return $this->conditionGroup($conditions, 'OR', 'OR ');
    }

    public function whereAll(array $conditions) {
        return $this->conditionGroup($conditions, 'AND', '');
    }

    public function orWhereAll(array $conditions) {
        return $this->conditionGroup($conditions, 'AND', 'OR ');
    }

    public function whereNone(array $conditions) {
        return $this->conditionGroup($conditions, 'OR', 'NOT ');
    }

    public function orWhereNone(array $conditions) {
        return $this->conditionGroup($conditions, 'OR', 'OR NOT ');
    }

    private function conditionGroup(array $conditions, string $boolean, string $prefix) {
        $group = new self($this->model, false);
        foreach ($conditions as $condition) {
            if (is_array($condition) && in_array(count($condition), [2, 3], true)) {
                $group->where(...array_values($condition));
            } elseif (is_string($condition)) {
                $group->whereRaw($condition);
            }
        }
        if ($group->wheres) {
            $this->whereRaw($prefix . '(' . implode(" $boolean ", $group->wheres) . ')', $group->bindings);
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
        $this->wheres[] = Helpers::quoteIdentifier($column) . " < NOW()";
        return $this;
    }
    public function whereFuture($column) {
        $this->wheres[] = Helpers::quoteIdentifier($column) . " > NOW()";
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
     * Usage: ->orderByRaw('FIELD(status, %s, %s)', ['active','pending'])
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
        if ((int) $limit >= 0) {
            $this->limit = (int) $limit;
        }
        return $this;
    }

    public function offset($offset) {
        $this->offset = max(0, (int) $offset);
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
                $this->with += [$value => null];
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
        foreach (is_array($relations) ? $relations : func_get_args() as $name) {
            foreach (array_keys($this->with) as $loaded) {
                if ($loaded === $name || strpos($loaded, $name . '.') === 0) {
                    unset($this->with[$loaded]);
                }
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
                $this->withCount[$alias] = ['relation' => $relation, 'constraint' => null];
            } else {
                // $key is the relation name (optionally "rel as alias"), $value is the constraint.
                [$relation, $alias] = $this->parseWithCountName($key);
                $this->withCount[$alias] = ['relation' => $relation, 'constraint' => $value];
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
                $this->withAggregate[$alias] = [
                    'column'     => $column,
                    'function'   => $function,
                    'relation'   => $relation,
                    'constraint' => null,
                ];
            } else {
                [$relation, $alias] = $this->parseWithAggregateName($key, $function);
                $this->withAggregate[$alias] = [
                    'column'     => $column,
                    'function'   => $function,
                    'relation'   => $relation,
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

    /** Apply model scopes to a snapshot shared by SQL and binding compilation. */
    private function scopedQuery(): self {
        $query = clone $this;
        if ($query->applyGlobalScopes && $query->model instanceof Model) {
            $query->model::applyGlobalScopes($query);
        }
        if ($query->model->getSoftDeletes() && ($query->onlyTrashed || !$query->withTrashed)) {
            $query->groupWhereSlice(0);
            $column = $query->table . '.' . $query->model->getDeletedAtColumn();
            if ($query->model->getSoftDeleteType() === 'boolean') {
                $query->where($column, $query->onlyTrashed ? 1 : 0);
            } elseif ($query->onlyTrashed) {
                $query->whereNotNull($column);
            } else {
                $query->whereNull($column);
            }
        }
        foreach ($query->unions as $i => $union) {
            $query->unions[$i]['query'] = $union['query']->scopedQuery();
        }
        return $query;
    }

    /** Keep disjunctions together when a scope adds another condition. */
    private function groupWhereSlice(int $offset): void {
        $slice = array_slice($this->wheres, $offset);
        foreach ($slice as $where) {
            if (stripos(ltrim($where), 'OR ') === 0) {
                $prefix = $offset && stripos(ltrim($slice[0]), 'OR ') === 0 ? 'OR ' : '';
                array_splice($this->wheres, $offset, count($slice), [$prefix . '(' . $this->compileConditions($slice) . ')']);
                break;
            }
        }
    }

    private function compileSelect(): array {
        $query = $this->scopedQuery();
        return [$query->buildSelectQuery(), $query->compiledBindings()];
    }

    /** Restore the trashed rows matching the query. */
    public function restore() {
        if (!$this->model->getSoftDeletes()) {
            return false;
        }
        $query = clone $this;
        $query->onlyTrashed = true;
        $value = $this->model->getSoftDeleteType() === 'boolean' ? 0 : null;
        return $query->update([$this->model->getDeletedAtColumn() => $value]);
    }

    private function forHydration(): self {
        $query = $this->scopedQuery();
        if (!$query->selects) {
            $query->selects = ['*'];
        }
        foreach ($query->pivotFields() as $column) {
            $query->selects[] = $query->relationContext['pivotTable'] . '.' . $column . ' as _pivot_' . $column;
        }
        return $query;
    }

    private function pivotFields(): array {
        if (($this->relationContext['type'] ?? null) !== 'belongsToMany'
            || (!$this->withPivot && !$this->pivotTimestamps && !$this->pivotClass)) {
            return [];
        }
        $keys = [$this->relationContext['foreignPivotKey'], $this->relationContext['relatedPivotKey']];
        $timestamps = $this->pivotTimestamps ? ['created_at', 'updated_at'] : [];
        return array_unique(array_merge($keys, $this->withPivot, $timestamps));
    }

    private function hydrateRow(array $row, array $pivotFields) {
        if (!$this->model instanceof Model) {
            return (object) $row;
        }
        $pivot = [];
        foreach ($pivotFields as $column) {
            $alias = '_pivot_' . $column;
            $pivot[$column] = $row[$alias];
            unset($row[$alias]);
        }
        $instance = $this->model->newFromBuilder($row);
        if ($pivotFields) {
            $class = $this->pivotClass ?? Pivot::class;
            $instance->setEagerLoaded('pivot', new $class(null, $pivot, $instance));
        }
        $instance->fireModelEvent('retrieved');
        return $instance;
    }

    public function get() {
        return $this->forHydration()->fetchModels();
    }

    private function fetchModels() {
        $sql = $this->buildSelectQuery();
        $bindings = $this->compiledBindings();
        $results = $this->executeWithLogging(
            fn() => $this->wpdb->get_results($this->prepareSql($sql, $bindings), ARRAY_A),
            $sql,
            $bindings
        );
        if (!$results) return new \MJ\WPORM\Collection([], get_class($this->model));
        $modelClass = get_class($this->model);
        $pivotFields = $this->pivotFields();
        $models = array_map(fn($row) => $this->hydrateRow($row, $pivotFields), $results);
        $relations = [];
        $nested = [];
        foreach ($this->with as $path => $constraint) {
            $parts = explode('.', $path, 2);
            $name = $parts[0];
            if (isset($parts[1])) {
                $nested[$name][$parts[1]] = $constraint;
                $relations += [$name => null];
            } else {
                $relations[$name] = $constraint;
            }
        }
        foreach ($relations as $name => $constraint) {
            $this->eagerLoadRelation($models, $name, $constraint, $nested[$name] ?? []);
        }
        foreach ($this->withCount as $alias => $spec) {
            $this->loadRelationAggregate($models, $spec['relation'], '*', 'count', $alias, $spec['constraint']);
        }
        foreach ($this->withAggregate as $alias => $spec) {
            $this->loadRelationAggregate($models, $spec['relation'], $spec['column'], $spec['function'], $alias, $spec['constraint']);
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
        $query = $this->forHydration();
        $sql = $query->buildSelectQuery();
        $bindings = $query->compiledBindings();
        $rows = $query->executeWithLogging(
            fn() => $query->wpdb->get_results($query->prepareSql($sql, $bindings), ARRAY_A), $sql, $bindings
        );
        $fields = $query->pivotFields();
        foreach ($rows ?: [] as $row) {
            yield $query->hydrateRow($row, $fields);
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
        $query = $this->scopedQuery();
        if ($query->groups || $query->havings || $query->unions || $query->isDistinct) {
            $sql = 'SELECT COUNT(*) FROM (' . $query->buildSelectQuery() . ') AS wporm_count';
            $bindings = $query->compiledBindings();
        } else {
            $query->selects = ['COUNT(*)'];
            $query->orders = [];
            $query->limit = $query->offset = $query->lock = null;
            $sql = $query->buildSelectQuery();
            $bindings = $query->compiledBindings();
        }
        return (int) $this->executeWithLogging(
            fn() => $this->wpdb->get_var($this->prepareSql($sql, $bindings)), $sql, $bindings
        );
    }

    public function delete() {
        if ($this->model->getSoftDeletes()) {
            $value = $this->model->getSoftDeleteType() === 'boolean' ? 1 : current_time('mysql');
            return $this->update([$this->model->getDeletedAtColumn() => $value]);
        }
        $query = $this->scopedQuery();
        $table = Helpers::quoteIdentifier($query->table);
        $sql = $query->joins ? "DELETE $table FROM $table" : "DELETE FROM $table";
        return $query->executeWrite($sql . $query->buildJoinClause(), $query->joinBindings());
    }

    /**
     * Truncate the model's table.
     * Usage: Model::query()->truncate();
     * This executes a TRUNCATE TABLE statement for the current model table.
     */
    public function truncate() {
        $this->requireWritableTable();
        $sql = 'TRUNCATE TABLE ' . Helpers::quoteIdentifier($this->table);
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
     * Nested transactions use savepoints on the same connection.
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
        self::beginOn($this->wpdb);
    }

    /**
     * Commit the current database transaction.
     * @return void
     */
    public function commit() {
        self::finishOn($this->wpdb, true);
    }

    /**
     * Roll back the current database transaction.
     * @return void
     */
    public function rollBack() {
        self::finishOn($this->wpdb, false);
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
        $outermost = empty(self::$transactionLevels[spl_object_id($wpdb)]);
        $attempts = $outermost ? max(1, $attempts) : 1;
        for ($attempt = 1; ; $attempt++) {
            self::beginOn($wpdb);
            try {
                $result = $callback();
                self::finishOn($wpdb, true);
                return $result;
            } catch (\Throwable $e) {
                try {
                    self::finishOn($wpdb, false);
                } catch (\RuntimeException $rollbackError) {
                    // InnoDB drops all savepoints when a deadlock rolls back the transaction.
                    if (!self::causedByDeadlock($e)) {
                        throw new \RuntimeException($rollbackError->getMessage(), 0, $e);
                    }
                }
                if ($attempt >= $attempts || !self::causedByDeadlock($e)) {
                    throw $e;
                }
            }
        }
    }

    private static function beginOn($wpdb): void {
        $id = spl_object_id($wpdb);
        $level = (self::$transactionLevels[$id] ?? 0) + 1;
        $sql = $level === 1 ? 'START TRANSACTION' : 'SAVEPOINT wporm_' . $level;
        if ($wpdb->query($sql) === false) {
            throw new \RuntimeException('Unable to start database transaction: ' . $wpdb->last_error);
        }
        self::$transactionLevels[$id] = $level;
    }

    private static function finishOn($wpdb, bool $commit): void {
        $id = spl_object_id($wpdb);
        $level = self::$transactionLevels[$id] ?? 0;
        if (!$level) {
            return;
        }
        $sql = $commit ? 'COMMIT' : 'ROLLBACK';
        if ($level > 1) {
            $sql = ($commit ? 'RELEASE SAVEPOINT ' : 'ROLLBACK TO SAVEPOINT ') . 'wporm_' . $level;
        }
        $result = $wpdb->query($sql);
        // A failed commit is still eligible for rollback by the caller.
        if (!$commit || $result !== false) {
            if ($level === 1) {
                unset(self::$transactionLevels[$id]);
            } else {
                self::$transactionLevels[$id] = $level - 1;
            }
        }
        if ($result === false) {
            throw new \RuntimeException("Transaction command $sql failed: " . $wpdb->last_error);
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
        if ($this->model instanceof Model && in_array($method, ['withTrashed', 'onlyTrashed', 'withoutTrashed'], true)) {
            return $this->model::$method($this);
        }
        $scopeMethod = 'scope' . ucfirst($method);
        if (method_exists($this->model, $scopeMethod)) {
            $this->groupWhereSlice(0);
            $before = count($this->wheres);
            $result = $this->model->$scopeMethod($this, ...$parameters);
            $this->groupWhereSlice($before);
            return $result ?? $this;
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
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        $jsonPath = $this->parseJsonPath($column);
        $this->wheres[] = "JSON_CONTAINS(JSON_EXTRACT($jsonPath), %s)";
        $this->bindings[] = $json;
        return $this;
    }

    public function orWhereJsonContains($column, $value) {
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        $jsonPath = $this->parseJsonPath($column);
        $this->wheres[] = "OR JSON_CONTAINS(JSON_EXTRACT($jsonPath), %s)";
        $this->bindings[] = $json;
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
        $type = strtoupper(trim($type));
        if (!in_array($type, ['INNER', 'LEFT', 'RIGHT', 'CROSS'], true)) {
            throw new \InvalidArgumentException('Unsupported join type.');
        }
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
                'clause' => $join->wheres ? '(' . $join->buildWhereClause() . ')' : '1=1',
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

        $this->groupWhereSlice(0);
        $before = count($this->wheres);
        if ($scope instanceof \MJ\WPORM\Scopes\ScopeInterface) {
            $scope->apply($this, $this->model);
        } elseif (is_callable($scope)) {
            $scope($this, $this->model);
        }
        $this->groupWhereSlice($before);

        return $this;
    }

    /**
     * Return the raw SQL with placeholders (for debugging).
     */
    public function toSql() {
        return $this->forHydration()->buildSelectQuery();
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
        return $this->forHydration()->compiledBindings();
    }

    private function joinBindings(): array {
        $bindings = [];
        foreach ($this->joins as $join) {
            $bindings = array_merge($bindings, $join['bindings']);
        }
        return $bindings;
    }

    private function compiledBindings(): array {
        return [
            ...$this->getSelectBindings(),
            ...$this->getFromSubBindings(),
            ...$this->joinBindings(),
            ...$this->bindings,
            ...$this->getGroupByBindings(),
            ...$this->getHavingBindings(),
            ...$this->getUnionBindings(),
            ...$this->getOrderByBindings()
        ];
    }

    /**
     * Bindings for the derived FROM table follow the SELECT-list bindings.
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
        $query = $this->forHydration();
        $sql = $query->buildSelectQuery();
        $bindings = $query->compiledBindings();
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
        $query = $this->forHydration();
        $sql = $query->buildSelectQuery();
        $bindings = $query->compiledBindings();
        if (empty($bindings)) return $sql;
        // Use wpdb->prepare to safely interpolate bindings for debugging
        return $this->wpdb->prepare($sql, ...$bindings);
    }

    // Helper to convert 'col->foo->bar' to JSON_EXTRACT(col, '$.foo.bar')
    protected function parseJsonPath($column) {
        $parts = explode('->', str_replace('=>', '->', $column));
        $field = Helpers::quoteIdentifier(array_shift($parts));
        $path = '$';
        foreach ($parts as $part) {
            $path .= '.' . trim($part, "'\"");
        }
        $this->bindings[] = $path;
        return "$field, %s";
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
            foreach ($union['query']->compiledBindings() as $value) {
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
        return $this->compileConditions($this->wheres);
    }

    private function compileConditions(array $conditions): string {
        $sql = '';
        foreach ($conditions as $clause) {
            $clause = trim($clause);
            if ($sql === '') {
                $sql = preg_replace('/^OR\s+/i', '', $clause);
            } else {
                $sql .= (stripos($clause, 'OR ') === 0 ? ' ' : ' AND ') . $clause;
            }
        }
        return $sql;
    }

    protected function buildSelectQuery() {
        $where = $this->buildWhereClause();
        $selects = array_map(function ($column) {
            return is_array($column) ? $column['raw'] : Helpers::quoteIdentifier($column);
        }, $this->selects ?: ['*']);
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
        if ($where !== '') {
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
            $sql .= " HAVING " . $this->compileConditions($havingParts);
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
        $sql .= $this->buildOrderClause();
        if ($this->offset !== null && $this->limit === null) {
            $sql .= ' LIMIT 18446744073709551615';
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

    private function buildOrderClause(): string {
        $orders = array_map(fn($order) => is_array($order) ? $order['raw'] : $order, $this->orders);
        return $orders ? ' ORDER BY ' . implode(', ', $orders) : '';
    }

    /**
     * Render all registered JOIN clauses to a SQL string fragment.
     * Used by reads and writes that reference joined tables.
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
                $sql .= " $type JOIN $table ON " . $join['clause'];
            } else {
                $sql .= " $type JOIN $table";
            }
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
    protected function eagerLoadRelation(array &$models, $relation, $constraint = null, array $nested = []) {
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

        $query = $this->relationForBatch($relation);
        $ctx = $query->relationContext;
        $type = $ctx['type'];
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
                if (!is_subclass_of($relClass, Model::class)) {
                    foreach ($group as $m) {
                        $m->setEagerLoaded($relation, null);
                    }
                    continue;
                }

                $relatedInstance = new $relClass;
                $ownerKey = $relatedInstance->getPrimaryKey();

                $ids = array_values(array_unique(array_map(fn($m) => $m->$morphId, $group)));

                $query = $relClass::query(!$disableGlobalScopes)->with($nested)->whereIn($ownerKey, $ids);
                if ($selectColumns !== null) {
                    $query->select(array_unique(array_merge($selectColumns, [$ownerKey])));
                }
                if ($constraint) $constraint($query);

                $map = [];
                foreach ($query->get() as $rel) {
                    $key = $rel->$ownerKey;
                    if ($key !== null) {
                        $map[$key] = $rel;
                    }
                }
                foreach ($group as $m) {
                    $m->setEagerLoaded($relation, $map[$m->$morphId] ?? null);
                }
            }
            return;
        }

        $query->with($nested);
        if ($disableGlobalScopes) {
            $query->withoutGlobalScopes();
        }
        [$parentKeys, $relatedKeys] = $query->relationKeys();
        $single = in_array($type, ['belongsTo', 'hasOne', 'hasOneOfMany', 'hasOneThrough', 'morphOne'], true);
        $matches = [];
        if ($query->constrainToParents($models, $parentKeys, $relatedKeys)) {
            if ($selectColumns !== null) {
                $columns = array_map(fn($column) => $query->table . '.' . $column, $selectColumns);
                foreach ($relatedKeys as $key) {
                    if (strpos($key, $query->table . '.') === 0) {
                        $columns[] = $key;
                    }
                }
                $query->select(array_unique($columns));
            }
            if ($constraint) {
                $constraint($query);
            }
            if (!$query->selects) {
                $query->selects = [$query->table . '.*'];
            }
            $aliases = $query->selectMatchingKeys($relatedKeys);
            foreach ($query->get() as $row) {
                $key = $this->tupleKey($row, $aliases);
                foreach ($aliases as $alias) {
                    $row->forgetAttribute($alias);
                }
                $matches[$key][] = $row;
            }
        }
        foreach ($models as $parent) {
            $rows = $matches[$this->tupleKey($parent, $parentKeys)] ?? [];
            $parent->setEagerLoaded($relation, $single ? ($rows[0] ?? null) : new Collection($rows, $ctx['related']));
        }
    }

    /** Keep the declared joins, scopes, filters and ordering, replacing only the single-parent predicates. */
    private function relationForBatch($relation): self {
        if (!method_exists($this->model, $relation) || method_exists(Model::class, $relation)) {
            throw new \InvalidArgumentException("Unknown relationship: $relation");
        }
        $query = $this->model->$relation();
        if (!$query instanceof self || empty($query->relationContext['type'])) {
            throw new \InvalidArgumentException("$relation must return a relationship query.");
        }
        $ctx = $query->relationContext;
        $query->wheres = array_slice($query->wheres, $ctx['baseWhereCount']);
        $query->bindings = array_slice($query->bindings, $ctx['baseBindingCount']);
        $query->groupWhereSlice(0);
        $query->limit = null;
        if ($ctx['type'] === 'morphOne' || $ctx['type'] === 'morphMany') {
            $query->where($query->table . '.' . $ctx['morphType'], $ctx['morphClass']);
        }
        return $query;
    }

    /** Return the matching columns on the parent and the related query, respectively. */
    private function relationKeys(): array {
        $ctx = $this->relationContext;
        $table = $this->table;
        switch ($ctx['type']) {
            case 'belongsTo':
                $parent = $ctx['foreignKey'];
                $related = $ctx['ownerKey'];
                break;
            case 'belongsToMany':
                $parent = $ctx['localKey'];
                $table = $ctx['pivotTable'];
                $related = $ctx['foreignPivotKey'];
                break;
            case 'hasManyThrough':
            case 'hasOneThrough':
                $parent = $ctx['localKey'];
                $table = $ctx['throughTable'];
                $related = $ctx['firstKey'];
                break;
            case 'morphMany':
            case 'morphOne':
                $parent = $ctx['localKey'];
                $related = $ctx['morphId'];
                break;
            default:
                $parent = $ctx['localKey'];
                $related = $ctx['foreignKey'];
        }
        return [(array) $parent, array_map(fn($key) => "$table.$key", (array) $related)];
    }

    private function selectMatchingKeys(array $columns): array {
        $aliases = [];
        foreach ($columns as $i => $column) {
            $alias = '_wporm_key_' . $i;
            $this->selects[] = "$column as $alias";
            $aliases[] = $alias;
        }
        return $aliases;
    }

    private function tupleKey($row, array $columns): string {
        if (count($columns) === 1) {
            $value = $row->{$columns[0]};
            return $value === null ? '' : 'v' . $value;
        }
        return serialize(array_map(function ($column) use ($row) {
            $value = $row->$column;
            return $value === null ? null : (string) $value;
        }, $columns));
    }

    private function constrainToParents(array $parents, array $parentKeys, array $relatedKeys): bool {
        $tuples = [];
        foreach ($parents as $parent) {
            $tuple = array_map(fn($key) => $parent->$key, $parentKeys);
            if (!in_array(null, $tuple, true)) {
                $tuples[serialize($tuple)] = $tuple;
            }
        }
        if (!$tuples) {
            return false;
        }
        if (count($relatedKeys) === 1) {
            $this->whereIn($relatedKeys[0], array_column($tuples, 0));
        } else {
            $this->whereCompositeIn($relatedKeys, $tuples);
        }
        return true;
    }

    /** Fetch the aggregate for every parent in one grouped query. */
    protected function loadRelationAggregate(array &$models, $relation, string $column, string $function, string $alias, $constraint = null) {
        $default = $function === 'count' ? 0 : null;
        $map = [];
        $parentKeys = [];
        if (method_exists($this->model, $relation)) {
            $query = $this->relationForBatch($relation);
            if ($query->relationContext['type'] !== 'morphTo') {
                [$parentKeys, $relatedKeys] = $query->relationKeys();
                if ($query->constrainToParents($models, $parentKeys, $relatedKeys)) {
                    if ($constraint) {
                        $constraint($query);
                    }
                    $query->selects = [];
                    $query->orders = [];
                    $aliases = $query->selectMatchingKeys($relatedKeys);
                    if ($column !== '*' && strpos($column, '.') === false) {
                        $column = $query->table . '.' . $column;
                    }
                    $query->selectRaw(strtoupper($function) . '(' . Helpers::quoteIdentifier($column) . ') AS _wporm_value');
                    $query->groupBy($relatedKeys);
                    [$sql, $bindings] = $query->compileSelect();
                    $rows = $query->executeWithLogging(
                        fn() => $query->wpdb->get_results($query->prepareSql($sql, $bindings)), $sql, $bindings
                    );
                    foreach ($rows ?: [] as $row) {
                        $value = $row->_wporm_value;
                        $map[$this->tupleKey($row, $aliases)] = $function === 'count' ? (int) $value : ($value === null ? null : (float) $value);
                    }
                }
            }
        }
        foreach ($models as $parent) {
            $parent->_forceSetAttribute($alias, $map[$this->tupleKey($parent, $parentKeys)] ?? $default);
        }
    }

    // WHERE EXISTS / NOT EXISTS
    public function whereExists($callback) {
        return $this->addExists($callback, 'EXISTS');
    }
    public function orWhereExists($callback) {
        return $this->addExists($callback, 'OR EXISTS');
    }
    public function whereNotExists($callback) {
        return $this->addExists($callback, 'NOT EXISTS');
    }
    public function orWhereNotExists($callback) {
        return $this->addExists($callback, 'OR NOT EXISTS');
    }

    private function addExists($callback, string $operator) {
        $sub = DB::table($this->table);
        $callback($sub);
        [$sql, $bindings] = $sub->compileSelect();
        return $this->whereRaw("$operator ($sql)", $bindings);
    }

    /**
     * Update records matching the current query.
     * Usage:
     *   ->update(['col' => 'val', ...])
     *   ->update('col', 'val')
     * Returns number of affected rows.
     */
    public function update($data, $value = null) {
        $data = is_array($data) ? $data : [$data => $value];
        if (!$data) {
            throw new \InvalidArgumentException('No data provided for update.');
        }
        return $this->writeUpdate($data);
    }

    private function writeUpdate(array $data, array $set = [], array $bindings = []) {
        $query = $this->scopedQuery();
        if ($query->model->getTimestamps()) {
            $column = $query->model->getUpdatedAtColumn();
            if ($column && !array_key_exists($column, $data)) {
                $data[$column] = current_time('mysql');
            }
        }
        foreach ($data as $column => $value) {
            $set[] = Helpers::quoteIdentifier($column) . ' = ' . ($value === null ? 'NULL' : '%s');
            if ($value !== null) {
                $bindings[] = is_bool($value) ? (int) $value : $value;
            }
        }
        $sql = 'UPDATE ' . Helpers::quoteIdentifier($query->table) . $query->buildJoinClause() . ' SET ' . implode(', ', $set);
        return $query->executeWrite($sql, array_merge($query->joinBindings(), $bindings));
    }

    private function requireWritableTable(): void {
        if ($this->fromSub !== null) {
            throw new \LogicException('This write requires a real table.');
        }
    }

    private function executeWrite(string $sql, array $bindings) {
        $this->requireWritableTable();
        if ($this->offset || $this->groups || $this->havings || $this->unions
            || ($this->joins && ($this->orders || $this->limit !== null))) {
            throw new \LogicException('This combination of query constraints is unsupported for a write.');
        }
        $where = $this->buildWhereClause();
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }
        $sql .= $this->buildOrderClause();
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;
        }
        $bindings = array_merge($bindings, $this->bindings, $this->getOrderByBindings());
        return $this->executeWithLogging(
            fn() => $this->wpdb->query($this->prepareSql($sql, $bindings)), $sql, $bindings
        );
    }

    private function prepareSql(string $sql, array $bindings): string {
        if (!$bindings) {
            return $sql;
        }
        $prepared = $this->wpdb->prepare($sql, ...$bindings);
        if ($prepared === null || $prepared === '') {
            throw new \RuntimeException('Could not prepare the query with the supplied bindings.');
        }
        return $prepared;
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

        // Keep the original creation time on duplicate keys.
        if ($update === null && $hasTimestamps) {
            $uniqueBy[] = $createdAtColumn;
        }
        // If update columns not specified, update all columns except the unique key columns
        if ($update === null) {
            $update = array_values(array_diff($columns, $uniqueBy));
        }

        $this->requireWritableTable();
        $tableName = Helpers::quoteIdentifier($this->table);
        $bindings = [];
        $tuples = [];
        foreach ($values as $row) {
            $tuple = [];
            foreach ($columns as $column) {
                $value = $row[$column];
                $tuple[] = $value === null ? 'NULL' : '%s';
                if ($value !== null) {
                    $bindings[] = is_bool($value) ? (int) $value : $value;
                }
            }
            $tuples[] = '(' . implode(', ', $tuple) . ')';
        }
        $quoted = array_map([Helpers::class, 'quoteIdentifier'], $columns);
        $verb = $update ? 'INSERT' : 'INSERT IGNORE';
        $sql = "$verb INTO $tableName (" . implode(', ', $quoted) . ') VALUES ' . implode(', ', $tuples);
        if (!$update) {
            return $this->executeWithLogging(
                fn() => $this->wpdb->query($this->prepareSql($sql, $bindings)), $sql, $bindings
            );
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

        $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updateParts);
        return $this->executeWithLogging(
            fn() => $this->wpdb->query($this->prepareSql($sql, $bindings)), $sql, $bindings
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
        $page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
        $page = max(1, $page);
        return min($page, $this->maxPage);
    }

    public function paginate($perPage = 15, $page = null) {
        $perPage = (int)$perPage;
        if ($perPage < 1) {
            throw new \InvalidArgumentException('Page size must be positive.');
        }
        if ($page === null) {
            $page = $this->resolvePageFromRequest();
        }
        $page = max(1, min((int)$page, $this->maxPage));

        $query = clone $this;
        $query->limit = $query->offset = null;
        $total = $query->count();
        $results = $query->limit($perPage)->offset(($page - 1) * $perPage)->get();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $from = count($results) ? (($page - 1) * $perPage) + 1 : null;
        $to = $from === null ? null : $from + count($results) - 1;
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
        if ($perPage < 1) {
            throw new \InvalidArgumentException('Page size must be positive.');
        }
        if ($page === null) {
            $page = $this->resolvePageFromRequest();
        }
        $page = max(1, min((int)$page, $this->maxPage));
        $query = clone $this;
        $results = $query->limit($perPage + 1)->offset(($page - 1) * $perPage)->get();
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
        $page = 1;
        foreach ($this->pages(max(1, (int) $count)) as $results) {
            if ($callback($results, $page++) === false) {
                return false;
            }
        }
        return true;
    }

    private function pages(int $size): \Generator {
        $query = clone $this;
        $remaining = $this->limit;
        $offset = $this->offset ?? 0;
        $query->addDefaultPageOrder();
        while ($remaining === null || $remaining > 0) {
            $limit = $remaining === null ? $size : min($remaining, $size);
            $results = $query->limit($limit)->offset($offset)->get();
            $count = count($results);
            if (!$count) {
                break;
            }
            yield $results;
            unset($results);
            if ($count < $limit) {
                break;
            }
            $offset += $count;
            if ($remaining !== null) {
                $remaining -= $count;
            }
        }
    }

    private function addDefaultPageOrder(): void {
        if (!$this->orders && $this->model instanceof Model) {
            $key = $this->model->getPrimaryKey();
            // A UNION's outer ORDER BY can only refer to output columns.
            $this->orderBy($this->unions ? $key : $this->table . '.' . $key);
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
     * @throws \RuntimeException When a raw table query has no explicit order.
     */
    public function lazy($chunkSize = 1000): LazyCollection {
        $chunkSize = (int) $chunkSize;
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be greater than zero.');
        }

        $this->addDefaultPageOrder();
        if (!$this->orders) {
            throw new \RuntimeException('Call orderBy() before lazy() on a table query.');
        }
        $offset = $this->offset;
        $limit = $this->limit;
        $modelClass = $this->model instanceof Model ? get_class($this->model) : null;
        return new LazyCollection(function () use ($chunkSize, $offset, $limit) {
            $query = clone $this;
            $query->offset = $offset;
            $query->limit = $limit;
            return $query->lazyGenerator($chunkSize);
        }, $modelClass);
    }

    /**
     * @param int $chunkSize
     * @return \Generator<int, Model|object>
     */
    protected function lazyGenerator(int $chunkSize): \Generator {
        foreach ($this->pages($chunkSize) as $results) {
            foreach ($results as $result) {
                yield $result;
            }
            unset($results);
        }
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
        $query = $this->correlatedRelation($relation, $constraint);
        $prefix = $existsMethod === 'orWhereExists' ? 'OR ' : '';
        [$sql, $bindings] = $query->compileSelect();
        $this->whereRaw($prefix . "EXISTS ($sql)", $bindings);
    }

    private function correlatedRelation($relation, $constraint): self {
        $query = $this->relationForBatch($relation);
        if ($query->relationContext['type'] === 'morphTo') {
            // A model query has no concrete morph target until the parent is hydrated.
            return DB::table($this->table)->whereRaw('0=1');
        }
        if ($constraint) {
            $constraint($query);
        }
        $query->orders = [];
        $query->selects = [];
        [$parentKeys, $relatedKeys] = $query->relationKeys();
        if ($query->table === $this->table) {
            // A derived table keeps the two sides of a self-relation unambiguous.
            $aliases = $query->selectMatchingKeys($relatedKeys);
            $query = DB::table($query, 'wporm_related');
            $relatedKeys = array_map(fn($alias) => "wporm_related.$alias", $aliases);
        }
        $query->groupWhereSlice(0);
        $parentKeys = array_map(fn($key) => $this->table . '.' . $key, $parentKeys);
        $query->whereColumn($relatedKeys, '=', $parentKeys);
        $query->selects = [['raw' => '1']];
        return $query;
    }

    /** Filter parents by the number of matching related records. */
    public function has($relation, $operator = '>=', $count = 1) {
        if (func_num_args() === 2 && is_numeric($operator)) {
            $count = $operator;
            $operator = '>=';
        }
        Helpers::validateOperator($operator);
        if ($operator === '>=' && (int) $count === 1) {
            return $this->whereHas($relation);
        }
        $query = $this->correlatedRelation($relation, null);
        $query->selects = ['COUNT(*)'];
        [$sql, $bindings] = $query->compileSelect();
        $bindings[] = (int) $count;
        return $this->whereRaw("($sql) $operator %d", $bindings);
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
        $query = $this->scopedQuery();
        $quotedColumn = Helpers::quoteIdentifier($column);
        if ($query->unions) {
            $quotedColumn = Helpers::quoteIdentifier($this->resultColumnName($column));
            $sql = "SELECT $function($quotedColumn) AS aggregate FROM (" . $query->buildSelectQuery() . ') AS wporm_union';
        } else {
            $query->selects = [['raw' => "$function($quotedColumn) AS aggregate"]];
            if (!$query->groups) {
                $query->orders = [];
            }
            $sql = $query->buildSelectQuery();
        }
        $bindings = $query->compiledBindings();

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
        $row = (clone $this)->select([$column])->first();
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
        $query = $this->scopedQuery();
        $columns = $key === null || $key === $column ? [$column] : [$column, $key];
        if ($query->unions) {
            $names = array_map([$this, 'resultColumnName'], $columns);
            $quoted = array_map([Helpers::class, 'quoteIdentifier'], array_unique($names));
            $sql = 'SELECT ' . implode(', ', $quoted) . ' FROM (' . $query->buildSelectQuery() . ') AS wporm_union';
        } else {
            $query->selects = $columns;
            $sql = $query->buildSelectQuery();
        }
        $bindings = $query->compiledBindings();

        // wpdb already buffers row objects. ARRAY_A would copy every row before extraction.
        $rows = $this->executeWithLogging(
            fn() => $this->wpdb->get_results($bindings ? $this->wpdb->prepare($sql, ...$bindings) : $sql),
            $sql,
            $bindings
        );

        if (!$rows) {
            return [];
        }

        $columnKey = $this->resultColumnName($column);
        $keyKey = $key !== null ? $this->resultColumnName($key) : null;

        $results = [];
        foreach ($rows as $row) {
            $value = $row->$columnKey ?? null;
            if ($keyKey !== null) {
                $results[$row->$keyKey ?? ''] = $value;
            } else {
                $results[] = $value;
            }
        }
        return $results;
    }

    /**
     * Resolve a result field name, including a qualified column or an AS alias.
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
        [$inner, $bindings] = $this->compileSelect();
        $sql = "SELECT EXISTS($inner)";
        return (bool) $this->executeWithLogging(
            fn() => $this->wpdb->get_var($this->prepareSql($sql, $bindings)), $sql, $bindings
        );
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
        if (!is_numeric($amount)) {
            throw new \InvalidArgumentException('The increment or decrement amount must be numeric.');
        }
        $quoted = Helpers::quoteIdentifier($column);
        return $this->writeUpdate($extra, ["$quoted = $quoted $sign %s"], [$amount]);
    }
}
