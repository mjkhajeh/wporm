# Graph Report - ORM  (2026-12-01)

## Corpus Check
- 76 files · ~92,185 words
- Verdict: corpus is large enough that graph structure adds value.
- Unclassified: 2 file(s) not represented in the graph (top: (none) 2)

## Summary
- 1178 nodes · 2241 edges · 98 communities (22 shown, 76 thin omitted)
- Extraction: 93% EXTRACTED · 7% INFERRED · 0% AMBIGUOUS · INFERRED: 157 edges (avg confidence: 0.85)
- Token cost: 0 input · 0 output

## Community Hubs (Navigation)
- QueryBuilder addIn()
- Blueprint addColumn()
- DynamicWhereUser DemoProduct
- ChildEntry Entry
- Array Cast Boolean Cast
- DB ExampleWithAppends
- SchemaBuilder  construct()
- Helpers renameColumn()
- implode() validateConsistentColumns()
- Collection after()
- LazyCollection all()
- hydrateRow() prepareSql()
- Created Creating
- ExampleWithAppends Parts
- ColumnDefinition  call()
- count() LazyCollection.php
- MassAssignmentException ModelNotFoundException
- addDefaultPageOrder() chunk()
- Link Option
- Collection $dispatchesEvents
- Pivot  construct()
- composer.json authors
- Casting and toArray() Debug Property
- Collection.php
- Record Creation delete()
- average() avg()
- Aggregate Sub Selects belongsTo()
- castGet() decrement()
- User comments()
- CastableInterface JsonCast
- EventDispatcher callListener()
- User booted()
- WREPost WREUser
- Comment author()
- after() Closure
- decimal() double()
- flatten() flattenItems()
- User WhenExample.php
- Attribute Accessors and Mutators Attribute
- JOIN Clauses Query API
- Scope ScopeInterface
- WordPress Core Models WordPress Core
- Batch Processing chunk()
- TermTaxonomy posts()
- Composer PSR 4 Autoloading WordPress
- ExampleSpecialist ExampleSpecialistSpeciality
- Review product()
- Prunable prunable()
- Blog meta()
- Site blogs()
- Term meta()
- TermRelationship post()
- ColumnDefinition Column Modifiers
- Blueprint Column Types Foreign Key
- Product reviews()
- BlogMeta blog()
- CommentMeta comment()
- SiteMeta network()
- TermMeta term()
- UserMeta user()
- Product Product.php
- TruncateItem TruncateExample.php
- Repository Guidelines
- Blueprint Column Types Documentation
- Aggregate Methods
- Dynamic WHERE Clauses
- Insert or Ignore
- Pagination
- Row Locking
- WordPress Core Models Documentation

## God Nodes (most connected - your core abstractions)
1. `QueryBuilder` - 233 edges
2. `Model` - 198 edges
3. `Blueprint` - 126 edges
4. `Collection` - 86 edges
5. `LazyCollection` - 49 edges
6. `SchemaBuilder` - 31 edges
7. `WordPressModel` - 21 edges
8. `WPORM` - 19 edges
9. `DB` - 17 edges
10. `ModelEvent` - 16 edges

## Surprising Connections (you probably didn't know these)
- `User` --inherits--> `Model`  [EXTRACTED]
  Example/WhenExample.php → Model.php
- `Model Community Hub` --rationale_for--> `Model`  [INFERRED]
  graphify-out/memory/query_20261026_230355_2c8a9910_why_does_model_connect_so_many_communities__includ.md → Readme.md
- `Model Community Hub` --rationale_for--> `save()`  [INFERRED]
  graphify-out/memory/query_20261026_230355_2c8a9910_why_does_model_connect_so_many_communities__includ.md → Methods.md
- `Model Community Hub` --rationale_for--> `Relationships`  [INFERRED]
  graphify-out/memory/query_20261026_230355_2c8a9910_why_does_model_connect_so_many_communities__includ.md → Methods.md
- `Model Community Hub` --rationale_for--> `Eager Loading`  [INFERRED]
  graphify-out/memory/query_20261026_230355_2c8a9910_why_does_model_connect_so_many_communities__includ.md → Methods.md

## Import Cycles
- None detected.

## Hyperedges (group relationships)
- **WordPress Multisite Model Access Pattern** — wordpresscore_core_models, wordpresscore_wordpress_model, wordpresscore_multisite_resolution [EXTRACTED 1.00]
- **Query Construction Pipeline** — readme_query_builder, methods_query, methods_where, methods_subqueries, methods_join, methods_row_locking [INFERRED 0.85]
- **Model Persistence Lifecycle** — readme_model, methods_persistence, methods_save, methods_delete, methods_events, methods_observers [INFERRED 0.95]
- **Relationship Loading System** — methods_relationships, methods_eager_loading, methods_with_count, methods_aggregate_subselect, methods_where_has, methods_polymorphic [INFERRED 0.95]

## Communities (98 total, 76 thin omitted)

### Community 1 - "Blueprint addColumn()"
Cohesion: 0.07
Nodes (3): Blueprint, Schema Indexing, SchemaBuilder

### Community 2 - "DynamicWhereUser DemoProduct"
Cohesion: 0.05
Nodes (3): DynamicWhereUser, DemoProduct, Model

### Community 3 - "ChildEntry Entry"
Cohesion: 0.05
Nodes (15): Anonymous Model, Closure-Based FROM, Derived Table, Plain Table Query, QueryBuilder-Based FROM, Raw Insert, WordPress Table Prefixing, DB Table Upsert (+7 more)

### Community 4 - "Array Cast Boolean Cast"
Cohesion: 0.05
Nodes (46): Array Cast, Boolean Cast, CastableInterface, Attribute Casting, Custom Cast, DateTime Cast, Float Cast, Integer Cast (+38 more)

### Community 5 - "DB ExampleWithAppends"
Cohesion: 0.06
Nodes (4): DB, ExampleWithAppends, Parts, QueryLogger

### Community 6 - "SchemaBuilder  construct()"
Cohesion: 0.11
Nodes (4): {closure#1}(), {closure#2}(), {closure#1}(), SchemaBuilder

### Community 11 - "hydrateRow() prepareSql()"
Cohesion: 0.08
Nodes (11): {closure#16}(), {closure#17}(), {closure#18}(), {closure#19}(), {closure#2}(), {closure#29}(), {closure#3}(), {closure#5}() (+3 more)

### Community 13 - "Created Creating"
Cohesion: 0.13
Nodes (15): Created, Creating, Deleted, Deleting, Restored, Restoring, Retrieved, Saved (+7 more)

### Community 17 - "ExampleWithAppends Parts"
Cohesion: 0.11
Nodes (5): ExampleWithAppends, Parts, Product, Review, User

### Community 28 - "Link Option"
Cohesion: 0.14
Nodes (6): Link, Option, PostMeta, RegistrationLog, Signup, WordPressModel

### Community 29 - "Collection $dispatchesEvents"
Cohesion: 0.17
Nodes (13): Collection, $dispatchesEvents, EventDispatcher, Model Events, Find or Fail, MassPrunable, WPORM Model Methods, Observers (+5 more)

### Community 33 - "composer.json authors"
Cohesion: 0.17
Nodes (11): authors, autoload, classmap, psr-4, description, license, name, MJ\\WPORM\\ (+3 more)

### Community 34 - "Casting and toArray() Debug Property"
Cohesion: 0.20
Nodes (9): Debug Property, dumpSql(), Error Logging, exists() Mid-Chain, $wpdb last_query, WPORM Query Debugging, Query Monitor, Repeatable Inspection (+1 more)

### Community 38 - "Record Creation delete()"
Cohesion: 0.22
Nodes (8): Record Creation, Eager Loading, Global Scopes, Persistence, save(), Scope Class, ScopeInterface, Upsert

### Community 40 - "average() avg()"
Cohesion: 0.20
Nodes (4): {closure#11}(), {closure#12}(), {closure#15}(), {closure#16}()

### Community 41 - "Aggregate Sub Selects belongsTo()"
Cohesion: 0.20
Nodes (5): Aggregate Sub-Selects, Morph Map, Polymorphic Relationships, Relationships, Relationship Existence Filtering

### Community 55 - "Attribute Accessors and Mutators Attribute"
Cohesion: 0.33
Nodes (6): Attribute Accessors and Mutators, Attribute Utilities, Dirty Tracking, Hidden and Visible Attributes, Mass Assignment Protection, Touches

### Community 56 - "JOIN Clauses Query API"
Cohesion: 0.33
Nodes (6): JOIN Clauses, Query API, Raw SQL Expressions, Subqueries, UNION Queries, WHERE Clauses

### Community 58 - "WordPress Core Models WordPress Core"
Cohesion: 0.40
Nodes (5): WordPress Core Models, WordPress Core Model Relationships, Multisite Table Resolution, WordPress Domain APIs, WordPressModel Base Class

### Community 60 - "Batch Processing chunk()"
Cohesion: 0.40
Nodes (3): Batch Processing, lazy(), LazyCollection

### Community 62 - "Composer PSR 4 Autoloading WordPress"
Cohesion: 0.50
Nodes (3): Composer PSR-4 Autoloading, WordPress $wpdb API, WPORM

### Community 71 - "Blueprint Column Types Foreign Key"
Cohesion: 0.67
Nodes (3): Blueprint Column Types, Foreign Key Column Types, Timestamp and Soft-Delete Columns

## Ambiguous Edges - Review These
- `Model Events` → `MassPrunable`  [AMBIGUOUS]
  Methods.md · relation: rationale_for

## Knowledge Gaps
- **81 isolated node(s):** `Repository Guidelines`, `WordPress $wpdb API`, `Composer PSR-4 Autoloading`, `Blueprint Column Types Documentation`, `ColumnDefinition` (+76 more)
  These have ≤1 connection - possible missing edges or undocumented components. (Counts symbols only; 391 node(s) total have ≤1 connection when file, concept and rationale nodes are included.)
- **76 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.

## Suggested Questions
_Questions this graph is uniquely positioned to answer:_

- **Why does `Model` connect `DynamicWhereUser DemoProduct` to `ChildEntry Entry`, `DB ExampleWithAppends`, `SchemaBuilder  construct()`, `Collection after()`, `all()  call()`, `Created Creating`, `ExampleWithAppends Parts`, `class basename() belongsTo()`, `date() bootIfNotBooted()`, `applyGlobalScopes() getGlobalScopes()`, `create() firstOrCreate()`, `MassAssignmentException ModelNotFoundException`, `Link Option`, `delete() deletePermanently()`, `Pivot  construct()`, `datetime() foreign()`, `convert to pascal case() applyVisibility()`, `castGet() decrement()`, `User booted()`, `WREPost WREUser`, `User WhenExample.php`, `Scope ScopeInterface`, `ExampleSpecialist ExampleSpecialistSpeciality`, `Review product()`, `Product reviews()`, `Product Product.php`, `TruncateItem TruncateExample.php`?**
  _High betweenness centrality (0.429) - this node is a cross-community bridge._
- **Are the 5 inferred relationships involving `Collection` (e.g. with `.collect()` and `.toArray()`) actually correct?**
  _`Collection` has 5 INFERRED edges - model-reasoned connections that need verification._
- **What connects `Repository Guidelines`, `WordPress $wpdb API`, `Composer PSR-4 Autoloading` to the rest of the system?**
  _81 weakly-connected nodes found - possible documentation gaps or missing edges._
- **Should `QueryBuilder addIn()` be split into smaller, more focused modules?**
  _Cohesion score 0.05084745762711865 - nodes in this community are weakly interconnected._
- **Why does `QueryBuilder` connect `QueryBuilder addIn()` to `ChildEntry Entry`, `validateOperator() having()`, `Helpers renameColumn()`, `implode() validateConsistentColumns()`, `LazyCollection all()`, `hydrateRow() prepareSql()`, `buildJoinClause() decrement()`, `createSub() from()`, `class basename() belongsTo()`, `applyGlobalScopes() getGlobalScopes()`, `create() firstOrCreate()`, `addExists() applyRelationExistenceClause()`, `buildWhereClause() compileConditions()`, `Scope ScopeInterface`, `MassAssignmentException ModelNotFoundException`, `addDefaultPageOrder() chunk()`?**
  _High betweenness centrality (0.375) - this node is a cross-community bridge._
- **Should `Blueprint addColumn()` be split into smaller, more focused modules?**
  _Cohesion score 0.07380520266182698 - nodes in this community are weakly interconnected._

### Low-confidence Hints
_AMBIGUOUS edges — the extractor was unsure. Verify before acting on these._

- **What is the exact relationship between `Model Events` and `MassPrunable`?**
  _Edge tagged AMBIGUOUS (relation: rationale_for) - confidence is low._