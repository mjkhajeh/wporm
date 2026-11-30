<?php
// Run after loading WordPress and WPORM's Composer autoloader.
// Fixtures live in connection-local temporary tables and disappear on disconnect.
namespace MJ\WPORM\Example\Regression;

use MJ\WPORM\Collection;
use MJ\WPORM\DB;
use MJ\WPORM\Model;

class Entry extends Model {
    protected $table = 'wporm_check_entries';
    protected $guarded = [];
    protected $timestamps = false;
    protected $softDeletes = true;
    protected $casts = ['payload' => 'json', 'score' => 'int'];

    public function getLabelAttribute($value) {
        return strtoupper($value);
    }

    protected function scopeInGroup($query, $group) {
        $query->where('group_id', $group);
    }

    public function children() {
        return $this->hasMany(ChildEntry::class, 'entry_id')->where('enabled', 1)->orderBy('id', 'desc');
    }

    public function latestChild() {
        return $this->hasOne(ChildEntry::class, 'entry_id')->latestOfMany('id');
    }

    public function links() {
        return $this->belongsToMany(self::class, 'wporm_check_children', 'entry_id', 'enabled')->withPivot('removed');
    }

    public function descendants() {
        return $this->hasManyThrough(self::class, ChildEntry::class, 'entry_id', 'group_id');
    }

    public function compositeChildren() {
        return $this->hasMany(ChildEntry::class, ['entry_id', 'enabled'], ['id', 'group_id']);
    }

    public function siblings() {
        return $this->hasMany(self::class, 'group_id', 'group_id');
    }
}

class ChildEntry extends Model {
    protected $table = 'wporm_check_children';
    protected $timestamps = false;
    protected $softDeletes = true;
    protected $softDeleteType = 'boolean';
    protected $deletedAtColumn = 'removed';

    public function parentEntry() {
        return $this->belongsTo(Entry::class, 'entry_id');
    }
}

class PrunableChild extends ChildEntry {
    use \MJ\WPORM\MassPrunable;

    public function prunable() {
        return static::query()->where('entry_id', 1);
    }
}

function check($condition, $description) {
    if (!$condition) {
        throw new \RuntimeException($description);
    }
}

global $wpdb;
$entries = Entry::tableName();
$children = ChildEntry::tableName();
check($wpdb->query("CREATE TEMPORARY TABLE `$entries` (
    id int PRIMARY KEY, label varchar(30), group_id int, payload text, score int, deleted_at datetime NULL
) ENGINE=InnoDB") !== false, 'Create entries fixture');
check($wpdb->query("CREATE TEMPORARY TABLE `$children` (
    id int PRIMARY KEY, entry_id int NULL, enabled int, removed tinyint DEFAULT 0
) ENGINE=InnoDB") !== false, 'Create children fixture');
try {
    $first = Entry::create(['id' => 1, 'label' => 'first', 'group_id' => 1, 'score' => null, 'payload' => ['a' => 1]]);
    Entry::upsert([
        ['id' => 2, 'label' => 'second', 'group_id' => 1, 'score' => 2, 'payload' => 'false'],
        ['id' => 3, 'label' => 'third', 'group_id' => 2, 'score' => null, 'payload' => '0'],
    ], 'id');
    check($first->exists && (int) $first->id === 1, 'Retain the supplied primary key');
    $queriesBefore = $wpdb->num_queries;
    check(Entry::orderBy('id')->pluck("$entries.score") === [null, '2', null], 'Pluck qualified columns and keep SQL NULLs');
    check(Entry::where('id', '>=', 2)->orderBy('id')->pluck('label AS caption', "$entries.id") === [2 => 'second', 3 => 'third'], 'Pluck raw values by key with an alias and bound filter');
    check(Entry::orderBy('id')->pluck("COALESCE(score, '') AS value") === ['', '2', ''], 'Preserve empty strings when plucking a single column');
    check(Entry::orderBy('id')->pluck('id', 'id') === [1 => '1', 2 => '2', 3 => '3'], 'Use the same column for values and keys');
    check($wpdb->num_queries === $queriesBefore + 4, 'Each pluck issues one data query');
    $row = Entry::findOrFail(1);
    check($row->payload === ['a' => 1] && $row->score === null && $row->isClean(), 'Hydrate JSON and nullable casts');
    check($row->replicate()->payload === $row->payload && $row->getOriginal()['label'] === 'first', 'Replicate raw attributes and retain original keys');
    check($row->label === 'FIRST' && $row->toArray()['label'] === 'FIRST', 'Resolve accessors consistently');
    check(Entry::find(2)->payload === false && Entry::find(3)->payload === 0, 'Preserve scalar JSON values');
    check($row->update(['label' => 'changed']) && Entry::find(2)->label === 'SECOND', 'Limit instance updates to their row');

    $query = Entry::where('id', 1)->inGroup(1);
    check($query->count() === 1 && $query->exists(), 'Preserve preceding filters when applying a local scope');
    check(Entry::where('score', null)->count() === 2 && Entry::where('score', '!=', null)->count() === 1, 'Match SQL NULL');
    check(Entry::query()->orWhere('id', 1)->orWhere('id', 2)->count() === 2, 'Compile a leading OR');
    check(Entry::whereNot('id', '>', 1)->count() === 1, 'Negate a comparison');
    check(Entry::where('id', 2)->update(['score' => null]) === 1 && Entry::find(2)->score === null, 'Write SQL NULL');
    check(Entry::where('id', 1)->delete() === 1 && Entry::onlyTrashed()->count() === 1, 'Bulk soft delete retains the row');
    check(!Entry::query()->orWhere('id', 1)->orWhere('id', 9)->exists(), 'Soft deletion scopes the full disjunction');
    check($row->fresh()->trashed() && $row->refresh()->trashed(), 'Refetch a trashed row by primary key');
    check(Entry::query()->where('id', 1)->restore() === 1 && $query->exists(), 'Restore through the existing builder');
    Entry::addGlobalScope('group', fn($q) => $q->where('group_id', 1));
    check(Entry::where('id', 1)->orWhere('id', 3)->count() === 1, 'Keep a global scope outside an OR');
    check(Entry::query()->withoutGlobalScopes()->count() === 3, 'Remove a registered global scope from a builder');
    Entry::removeGlobalScope('group');

    ChildEntry::upsert([
        ['id' => 11, 'entry_id' => 1, 'enabled' => 1, 'removed' => 0],
        ['id' => 12, 'entry_id' => 1, 'enabled' => 1, 'removed' => 0],
        ['id' => 13, 'entry_id' => 1, 'enabled' => 0, 'removed' => 0],
        ['id' => 14, 'entry_id' => 2, 'enabled' => 1, 'removed' => 1],
        ['id' => 15, 'entry_id' => null, 'enabled' => 1, 'removed' => 0],
    ], 'id');
    $parent = Entry::with('children', 'latestChild')->withCount('children')
        ->withCount(['children as high_count' => fn($q) => $q->where('id', '>', 11)])
        ->withSum('children', 'id')->findOrFail(1);
    check(isset($parent->toArray()['latestChild']), 'Eager load both relations passed to the model');
    check($parent->children->pluck('id') === ['12', '11'] && (int) $parent->latestChild->id === 13, 'Respect declared filters and ordering during eager loading');
    check($parent->children_count === 2 && $parent->high_count === 1 && $parent->children_sum == 23, 'Keep separate related counts and aggregates');
    check(Entry::has('children', '=', 2)->count() === 1 && Entry::whereHas('children')->count() === 1, 'Apply related scopes and filters in existence queries');
    check(Entry::has('siblings', '>=', 2)->count() === 2, 'Correlate self-relations');
    check((new Entry)->children->isEmpty(), 'An unsaved parent cannot match orphan children');
    check(ChildEntry::query()->onlyTrashed()->restore() === 1 && ChildEntry::onlyTrashed()->count() === 0, 'Restore boolean soft deletes');

    $nested = Entry::with('children.parentEntry')->findOrFail(1)->toArray();
    check($nested['children'][0]['parentEntry']['label'] === 'CHANGED', 'Load documented dot-separated relationship paths');
    $pivot = Entry::with('links')->findOrFail(1)->links->first()->pivot;
    check((int) $pivot->entry_id === 1 && (int) $pivot->enabled === 1, 'Hydrate both pivot keys when eager loading');
    check((int) $row->links()->first()->pivot->entry_id === 1, 'Hydrate pivot data on a direct relationship query');
    $composite = Entry::with('compositeChildren')->withCount('compositeChildren')->findOrFail(1);
    check($composite->compositeChildren->count() === 2 && $composite->compositeChildren_count === 2, 'Match and count on both composite keys');
    Entry::where('id', 3)->update(['group_id' => 11]);
    check((int) Entry::with('descendants')->findOrFail(1)->descendants->first()->id === 3, 'Match through the intermediate table');
    check(Entry::whereHas('descendants')->count() === 1, 'Correlate a through relationship back to the same table');
    Entry::where('id', 3)->update(['group_id' => 2]);
    check(Entry::whereJson('payload->a', 1)->count() === 1 && Entry::whereJsonLength('payload', 1)->count() === 3, 'Query JSON paths and the root document');
    $projected = Entry::selectRaw('COUNT(*) as total')->first()->toArray();
    check(array_keys($projected) === ['total'] && (int) $projected['total'] === 3, 'Select an aggregate without adding a wildcard');
    $derived = DB::table(function ($q) {
        $q->from('wporm_check_entries')->select('group_id')->where('id', 2);
    }, 'derived');
    check($derived->count() === 1 && (int) $derived->value('group_id') === 1, 'Resolve prefixed tables and bindings in a derived query');

    $grouped = Entry::select('group_id')->selectRaw('COUNT(*) AS members')->groupBy('group_id')
        ->having('members', '>', 1)->orHaving('members', '=', 1)->orderBy('group_id');
    $page = $grouped->paginate(1, 2);
    check($page['total'] === 2 && $page['to'] === 2 && (int) $page['data']->first()->group_id === 2, 'Count grouped pagination results');
    check($grouped->paginate(1, 9)['from'] === null, 'Report an empty page range');
    $union = Entry::select('id')->where('id', 2)->unionAll(Entry::select('id')->where('id', 3));
    check($union->count() === 2 && $union->sum('id') == 5 && $union->pluck('id') === ['2', '3'], 'Preserve union projections and bindings');
    check($union->lazy(1)->pluck('id')->all() === ['2', '3'], 'Page a union using the output primary key');
    $joined = DB::table($entries)->join($children, function ($join) use ($entries, $children) {
        $join->whereColumn("$entries.id", "$children.entry_id")->where("$children.enabled", 1);
    })->where("$entries.id", 1);
    check($joined->count() === 2, 'Bind JOIN values before WHERE values');
    check(Entry::orderBy('id')->offset(1)->limit(1)->lazy(2)->pluck('id')->all() === ['2'], 'Respect limits and offsets across lazy pages');
    $builder = Entry::orderBy('id', 'desc')->offset(1)->limit(2);
    $before = $wpdb->num_queries;
    $stream = $builder->lazy(1);
    $builder->offset(0)->limit(1);
    check($wpdb->num_queries === $before, 'Creating a lazy stream issues no data query');
    check($stream->take(1)->pluck('id')->all() === ['2'] && $wpdb->num_queries === $before + 1, 'Stop at a page boundary without fetching ahead');
    check($stream->pluck('id')->all() === ['2', '1'] && $builder->pluck('id') === ['3'], 'Replay the captured window and preserve the reused builder');
    check(Entry::lazy(2)->take(-2)->map(fn($item) => $item->id)->all() === [1 => '2', 2 => '3'], 'Keep the last items and their stream keys across pages');
    $before = $wpdb->num_queries;
    try {
        DB::table($entries)->lazy(2);
        throw new \LogicException('An unordered raw lazy query should fail immediately');
    } catch (\RuntimeException $expected) {}
    check($wpdb->num_queries === $before, 'Reject an unordered raw query before querying the database');

    try {
        DB::transaction(function () {
            Entry::where('id', 1)->update(['score' => 10]);
            DB::transaction(fn() => Entry::where('id', 2)->update(['score' => 20]));
            throw new \DomainException();
        });
    } catch (\DomainException $expected) {}
    check(Entry::where('score', null)->count() === 3, 'Outer rollback includes successful inner writes');

    DB::transaction(function () {
        Entry::where('id', 1)->update(['score' => 4]);
        try {
            DB::transaction(function () {
                Entry::where('id', 1)->update(['score' => 5]);
                throw new \DomainException();
            });
        } catch (\DomainException $expected) {}
    });
    check(Entry::find(1)->score === 4, 'An inner rollback preserves the outer transaction');
    $identity = Entry::find(3);
    $identity->id = 4;
    check($identity->save() && Entry::find(3) === null && Entry::find(4)->label === 'THIRD', 'Save a changed primary key using its original identity');
    $identity->id = 2;
    check($identity->forceDelete() && Entry::find(2) !== null && Entry::find(4) === null, 'Delete by stored identity');
    $numbers = new Collection([4 => 6, 8 => null, 9 => 0]);
    check($numbers->toArray() === $numbers->all() && $numbers->avg() === 3 && $numbers->take(-1)->all() === [9 => 0], 'Preserve scalar collection values and keys');
    check($numbers->filter(fn($v, $k) => $k === 4)->all() === [4 => 6], 'Pass keys to collection callbacks');

    check(PrunableChild::prune(2) === 3 && ChildEntry::withTrashed()->where('entry_id', 1)->count() === 0, 'Mass pruning permanently removes selected batches');
    $row = Entry::findOrFail(2);
    $events = [];
    Entry::deleting(function () use (&$events) { $events[] = 'deleting'; });
    Entry::deleted(function () use (&$events) { $events[] = 'deleted'; });
    check($row->delete() && $events === ['deleting', 'deleted'] && $row->isClean(), 'Soft deletion fires lifecycle events and synchronizes its columns');
    ChildEntry::where('entry_id', 2)->delete();
    check($row->restore() && $row->forceDeleteWith(['children']), 'Cascade a permanent deletion in a transaction');
    check(ChildEntry::withTrashed()->where('entry_id', 2)->count() === 0, 'Remove the related row during a cascade');
    check(Entry::query()->truncate() !== false && Entry::withTrashed()->count() === 0, 'Truncate a quoted table');
} finally {
    $wpdb->query("DROP TEMPORARY TABLE IF EXISTS `$children`, `$entries`");
}
