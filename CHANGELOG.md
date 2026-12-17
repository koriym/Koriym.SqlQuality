# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed
- `analyze` exits 2 when the directory holds no `*.sql` file and `--params` names none, and when every file was skipped (the report is still printed). Both exited 0
- `FullTableScan` reports an `UPDATE`, or a `DELETE ... ORDER BY <primary key> LIMIT n`, that walks the primary key to test a condition (`access_type` `index`, `key` `PRIMARY`); the evidence carries `access_type`. A run with `--fail-on` or `--baseline` counts it as a new issue: fix the statement or record the baseline again
- `FullTableScan` is `Info` for a scan without a condition directly under `LIMIT` that read fewer than 100 rows in `EXPLAIN ANALYZE`; `evidence.actual_rows` holds the count
- The description of a single-column index suggestion is `Add an index on <column>`
- The reasons a statement is not explained (`stacked SQL statements are not allowed`, `DDL statement is not explainable`, ...) end without ` in WD mode`

### Fixed
- A schema-qualified table (`FROM reporting.posts p`) was read as the table `reporting`, so its schema was empty and the index- and column-based detectors (`FunctionInvalidatesIndex`, `ImplicitTypeConversion`, `IneffectiveSort`, `LowCardinalityIndex`, `UnnecessaryDistinct`) said nothing about it. Table references are now parsed in one place, `TableReferences`; the schema is keyed by `reporting.posts` and read from that schema's `information_schema` rows, and `QueryContext::aliases()` maps the alias (or, unaliased, the bare name EXPLAIN reports) to it. Issue ids still use the name EXPLAIN reports, so baselines keep matching. An index suggestion names the qualified table in its DDL; `try-index` accepts a table qualified with the connection's own database and refuses one of another schema with a message saying to connect to that schema with `--dsn`. The `FROM` of `EXTRACT(YEAR FROM posts.created_at)` and similar functions is not read as a table reference, and an unqualified table keeps its name when the statement also reads a same-named table of another schema.
- The `PDO::MYSQL_ATTR_*` constants PHP 8.5 deprecates are no longer used: `MysqlAttribute` reads `Pdo\Mysql::ATTR_*` where that class exists (PHP 8.4+), and the old constants before PHP 8.4
- On a server whose `EXPLAIN FORMAT=JSON` defaults to format version 2 (MySQL 9.7 and 26.10) every statement failed with `InvalidExplainResult`. The session now selects `explain_json_format_version = 1` for its own statements
- `try-index` run by a user with ALTER but without INDEX added the trial index and then failed to drop it (`IndexCleanupFailed`), leaving it behind. The index is removed with `ALTER TABLE ... DROP INDEX`, which needs only ALTER; stderr names that statement
- An index suggestion for a `TEXT` or `BLOB` column carried a `ddl` MySQL rejects (error 1170). It now has no `ddl`, and its description shows the form with a prefix length to pass to `try-index`
- An index suggestion that named a JSON or spatial column carried a `ddl` `try-index` cannot add (errors 3152, 1252, 1070, 1846). It is now a `review` suggestion without `ddl`
- `FunctionInvalidatesIndex` was reported for a column the plan looks up by equality through its index (`ref`, `ref_or_null`, `eq_ref` or `const` with the column in `used_key_parts`)
- An index suggestion named a column twice (`CREATE INDEX idx_posts_title_title ON posts (title, title)`, which MySQL rejects with error 1060) when the condition tested the column twice (`title IN (...) AND title > ...`)
- In `UPDATE IGNORE posts p ...` and `UPDATE LOW_PRIORITY posts p ...` the modifier was read as the table, so the schema of `posts` was not read and an index suggestion named the alias as the table (`CREATE INDEX idx_p_title ON p (title)`)
- A table, schema or alias name containing `$` (`FROM posts$2024 p`) was cut at the `$`, so the schema of the table was not read and an index suggestion named the alias as the table. The invisible-index safety check of `try-index` covers such a table
- `IndexTrial` restores the caller's signal mask instead of unconditionally unblocking `SIGINT` and `SIGTERM`
- Aliases and columns containing `$` are read whole: `FunctionInvalidatesIndex`, `IneffectiveJoin`, `IneffectiveSort` and `UnnecessaryDistinct` now report on a statement such as `FROM posts p$1 WHERE YEAR(p$1.created_at) = 2024`. An alias like `on$1` and a column like `price$from` are no longer taken for the keyword they contain.
- In `SELECT ... FROM posts p ... FOR UPDATE OF p` the `OF` was read as a table with the alias `p`, so an index suggestion named it as the table (`CREATE INDEX idx_OF_title ON OF (title)`). The `UPDATE` of `FOR UPDATE` and of `ON DUPLICATE KEY UPDATE` names no table
- A table joined with `STRAIGHT_JOIN` (`FROM users u STRAIGHT_JOIN posts p ON ...`) was not read, so its schema was missing and an index suggestion named the alias as the table
- A column named as a keyword after a period (`m.from`, `m.update`, `m.join`) was read as the keyword when a name followed it (`SELECT m.from FROM messages m`, `ON u.id = m.from JOIN posts p`), so the table after it was not read and an index suggestion named the alias as the table
- An index suggestion has no `ddl` when the schema read for its table lacks one of the columns, as happens when two subqueries give the same alias to different tables; the description names the column
- The index name in a suggestion's `ddl` stays within 64 characters; a name that has to be cut ends in a checksum of the full name. A longer one was rejected by MySQL with error 1059
- `UnnecessaryDistinct` was reported where the statement without `DISTINCT` returns different rows: a join with or a read from a derived table (`FROM orders o JOIN (SELECT ...) d`, `FROM (SELECT user_id AS id FROM orders) x`), `GROUP BY ... WITH ROLLUP`, and `SELECT DISTINCT *` over a primary key that is an invisible column. A statement with a second `SELECT` or a `GROUP BY`, or whose plan reads anything but the one table it names, is left alone
- `UnnecessaryDistinct` was reported for a statement the server reads another way than its words suggest: `SELECT DISTINCT 1.id` (a number with an alias), a number or a keyword such as `NULL` where the primary key column has that name, a quoted name holding a space, a comma, a period or a quote, a table name with a multibyte character, and a versioned comment (`/*!80400 ... */`). A statement with such a quoted name, a multibyte character outside its string literals or a versioned comment is left alone
- A name made only of digits is read as a name: `UnnecessaryDistinct` ended with a PHP `TypeError` for a table or alias such as `` `2024` ``, `IneffectiveSort` did when an index such as `` `1` `` started with the `ORDER BY` columns, and `FunctionInvalidatesIndex` listed that index as a number in `evidence.indexes`
- A placeholder or a user variable named as a keyword (`:from`, `@from`, `@join`, `@update`) was read as the keyword, so the word after it was listed as a table in `context.schema` (`AND` for `>= :from AND ...`) and, for `SELECT :from AS d, id FROM orders`, the table itself was not read
- `FunctionInvalidatesIndex` was reported for a spatial column the plan searches through its SPATIAL index (`ST_Within(location, ...)` with the column in `used_key_parts`)
- A `--params` key that names a directory is listed under `skipped` as `SQL file not found`. It was listed as `empty SQL`, with a PHP notice on stderr

## [0.5.0] - 2026-11-05

Rebuilt for coding agents and CI: the tool measures and verifies, the caller writes the prose.

### Added
- `sql-quality compare`: runs an original and a rewritten SELECT (values hashed with their PHP type, floats with 17 significant digits; the order-independent checksum sums row hashes without a modulus, so multiplicities never cancel; both result sets read in one consistent-snapshot, read-only transaction and streamed unbuffered) in a read-only session and reports whether they return the same rows (`equivalent`, `same_order`, `same_columns`, `both_empty`, row counts and checksums), with the change in cost, time and issues. Exit 1 when not equivalent
- `sql-quality try-index`: adds a candidate index `INVISIBLE, ALGORITHM=INPLACE, LOCK=NONE`, measures the statement with `use_invisible_indexes=on` in its own session, and drops the index; `--keep` keeps an effective one, visible. Reports `used` and `effective` (`--min-improvement`, default 5%). Exit 1 when not effective. MySQL 8.0.18+. The session's `lock_wait_timeout` is 10 seconds during the trial so a table held by a transaction fails the trial instead of queueing behind it; stderr names the `DROP INDEX` before the index is added; a table with an invisible index already is refused (`InvisibleIndexesPresent`); an open transaction on the connection is refused (DDL would commit it); the index is dropped only when this run's ADD succeeded, so a same-named index another connection added just before it survives; the session is restored even when the run fails right after its first session change; SIGINT / SIGTERM drop the index before the process ends; an index merge (`union(a,b)`) counts as using the index, and only an access to the indexed table does
- `sql-quality analyze --baseline=FILE`: `baseline.new`, `resolved`, `persisting` and `unverified` against an earlier report; `--fail-on` then counts only the new issues
- `sql-quality explain --sql=SQL` and `--sql-file=-` (stdin); `--detail=full` for the EXPLAIN, schema and optimizer trace
- Issue `id`: type and location (`FullTableScan@posts`, `FunctionInvalidatesIndex@posts.created_at`, `#2` for a repeat; `@ . # \` inside a name are backslash-escaped so no two places share an id), stable across runs
- `optimizer_impact.cost_without_optimizer` and `optimizer_impact.hidden_issues`, the ids of issues only the no-optimizer plan has
- `summary.total_cost` in the `analyze` report
- `.json` params files, for `analyze` and the other commands
- `SQL_QUALITY_DSN`, `SQL_QUALITY_USER` and `SQL_QUALITY_PASSWORD` for the connection
- `UnboundParameter` naming the placeholders no parameter was given for, and `EmptyListParameter`
- `SqlFileAnalyzer::analyzeDirectory()`, `analyzeSql()`, `explainSql()`, `sqlFiles()` and `hiddenIssues()`; `SchemaReader`, `ParameterBinder`, `RewriteComparator`, `ResultFingerprint`, `IndexTrial`, `IndexDefinition`, `Baseline` and `Cli`
- `schema/compare-report.schema.json` and `schema/try-index-report.schema.json`
- `.claude/settings.json` enabling the bundled plugin in this repository
- `InvalidParameterValue` for an object, or a list holding a list or an object, given as a parameter value

### Changed
- `analyze` covers every `*.sql` file of `--sql-dir`, not only the files the params file names; `--params` is optional
- `explain` prints a summary by default; `context` needs `--detail=full`
- An unknown option is a usage error (exit 2) instead of being ignored
- `SqlFileAnalyzer`'s constructor is `(PDO, ExplainAnalyzer = new ExplainAnalyzer(), string $sqlDir = '.', ?OptimizerSettingsInterface)`
- The analysis result carries `without_optimizer` (`cost`, `issues`) instead of `optimizer_comparison`; `execution_time` is `null` for a statement that was not run
- The no-optimizer pass is no longer timed, which halves the queries each analysis runs
- `ExplainAnalyzer::MESSAGES` replaces `DEFAULT_MESSAGES`; `ExplainAnalyzer::queryCost()` replaces `calculateQueryCost()`
- Parameters are bound in one character-scanning pass (no regular expression, which emptied a statement with a literal or comment over ~16 KB) that skips string literals, quoted identifiers and comments: `:id` no longer matches the start of `:id2` or text inside `'Re: :id'`, an inserted value is never scanned again (the result no longer depends on the parameter order), and a value containing `$1` is inserted as is. Only the parameters the statement uses are checked, and a placeholder inside a `/*!NNNNN ... */` versioned comment is refused, since an older server skips that body regardless of quotes
- The CLI connects with `PDO::MYSQL_ATTR_MULTI_STATEMENTS` off and sets `autocommit = 1` for its session, so a server with `autocommit=0` works; a refused precondition (`ActiveTransactionRejected`) exits 2 instead of 255
- `INF` and `NAN` parameter values are refused (`InvalidParameterValue`)
- The cost of a `UNION` is the sum of its branches' `query_cost` instead of the 1.0 fallback
- Read-only SELECTs are timed with unbuffered, streamed fetches, so a large result set no longer exhausts `memory_limit`
- `analyze` lists `--sql-dir` with `scandir()` (a directory name with glob characters was not matched) and refuses an unreadable directory; the referenced tables are found with quote-aware comment stripping
- Output a PHP params file prints goes to stderr, and a `.json` params file must hold an object
- The skills use `vendor/bin/sql-quality`, and `sql-quality-fix` applies only rewrites `compare` proves equivalent and recommends only indexes `try-index` proves effective; it no longer runs DDL itself
- The CLI lives in `src/Cli.php`; `--version` prints the package version

### Removed
- `AIQueryAdvisor` and the per-query prompt files: the agent reading the JSON is the AI
- `--format=markdown`, `--output`, `MarkdownSummaryReportGenerator`, `QueryStatisticsCalculator`, `StatisticalQueryLevelClassifier` and their interfaces
- `--lang` and custom messages for `ExplainAnalyzer`; `UnknownMessageKey`
- `ExplainParser`, `ExplainTreeVisualizer`, `ExplainExplainer`, `TreeVisualizer` and `TreeNode`
- `SqlFileAnalyzer::analyzeSqlDirectory()`, `saveReports()` and `generateSummaryReport()`
- `mode` in the reports and `detector` on issues
- `.claude/commands/`, duplicates of the skills
- `demo/`

## [0.4.0] - 2026-10-16

### Added
- `QuoteRules`, how the server lexes quoted tokens under its `sql_mode` (`NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES`); `QueryContext::$quoteRules` carries it for the detectors

### Changed
- `SqlSafetyClassifier` takes a `QuoteRules`: `SqlFileAnalyzer` reads `@@session.sql_mode` once per public entry point, before any `EXPLAIN`, so a `\'` followed later by `;` is one statement under the default mode and a stacked statement under `NO_BACKSLASH_ESCAPES`, and a `"…"` identifier under `ANSI_QUOTES` cannot hide one either. A classifier built without rules keeps rejecting under every reading.
- `SqlSafetyClassifier::stripComments()` and `QueryContext::sqlWithoutComments()` follow the same rules
- With unknown quote rules the classifier evaluates the whole classification under every reading and keeps the least permissive result, not only the stacked-statement check; a locking construct hidden behind a comment under one reading is still reported as unsafe
- `DeepOffsetDetector` and `OrderByRandDetector` match on `QueryContext::sqlStructure()`, the statement with comments removed and every string literal and backtick identifier emptied, so `LIMIT` or `ORDER BY RAND()` inside a value or a name is not a finding
- `LowCardinalityIndexDetector` reports an index once per table and key, instead of once per `UNION` branch

### Fixed
- `ReadOnlySession::run()` ran the callback when `SET SESSION TRANSACTION READ ONLY` was refused on a connection in `ERRMODE_SILENT`; it now throws `ReadOnlySessionUnavailable`
- A failing optimizer-switch restore after a failing no-optimizer pass replaced the pass's exception; the pass's exception now propagates
- `ExplainAnalyzer` falls back to `DEFAULT_MESSAGES` for message keys the caller omits
- `CartesianProductDetector`, `FullTableScanDetector`, `IneffectiveJoinDetector`, `IneffectiveSortDetector` and `IneffectiveLikePatternDetector` no longer flag `JSON_TABLE`
- `ExplainAnalyzer` throws `UnknownMessageKey` for a message key it does not know
- The Issues column of the summary report lists the issues of the default plan, as the detail report does

## [0.3.0] - 2026-10-05

### Added
- `--fail-on=LEVEL` option and exit codes 0 / 1 / 2 for the CLI
- Skipped files and their reasons in the analysis result and the JSON output
- `ReadOnlySession` guard around query timing and `EXPLAIN ANALYZE`
- MySQL service and database-backed tests in CI
- `SqlFileAnalyzer::queryContext()` returning the `QueryContext` the detectors receive
- `ExplainAnalyzeParser` turning the text of `EXPLAIN ANALYZE` into a list of plan nodes
- `DependentSubqueryDetector` detecting correlated subqueries that run once per outer row
- `CartesianProductDetector` detecting joined tables with no key connecting them to the preceding tables
- `DeepOffsetDetector` detecting `LIMIT`/`OFFSET` pagination that scans and discards a large number of rows
- `OrderByRandDetector` detecting `ORDER BY RAND()` forcing a filesort over every matching row
- `EstimateDivergenceDetector` detecting `EXPLAIN ANALYZE` nodes where the row estimate diverges from the actual row count
- `sql-quality explain` command analyzing a single SQL file and printing structured JSON
- JSON Schema for the `analyze` and `explain` CLI output (`schema/analyze-report.schema.json`, `schema/explain-report.schema.json`)
- `NotExplainable`, `NotReadOnlySelect`, `InvalidExplainResult` and `QueryFailed` exceptions thrown by `SqlFileAnalyzer`, all extending its `RuntimeException`
- `InvalidSeverityThreshold` (rejected `--fail-on` value), `ReadOnlySessionUnavailable` (driver cannot report the session read-only flag) and `ActiveTransactionRejected` (`ReadOnlySession::run()` called on a connection with an open transaction) exceptions
- `OptimizerTrace::excerpt()` and `QueryContext::$optimizerTrace` / `optimizerTraceFor()`: an excerpt of `information_schema.OPTIMIZER_TRACE` (range analysis, considered access paths and index recheck per table of the final plan, subquery transformations and condition processing per statement) captured with the default-optimizer `EXPLAIN FORMAT=JSON`, `null` when the server has no trace, the privilege is missing or the trace was truncated
- `context.optimizer_trace` in the `explain` JSON output and in `tests/fixtures/*.json`

### Changed
- `analyzeSQLFiles()` returns results and skipped files instead of printing progress
- `analyzeSQLFiles()` and `analyze()` no longer take an output directory
- `--format=markdown` requires `--output`
- `FullTableScan` and `IneffectiveJoin` are reported as `Critical`
- `FullTableScanDetector` excludes internal temp tables (`<derived2>`, `<union1,2>`), reports `Info` below 100 rows examined, and suggests an index or review based on the attached condition
- `IneffectiveSortDetector` reports every `ordering_operation` with `using_filesort` over a full scan or 1000+ examined rows, and drops the query-cost, data-size, and backward-scan rules
- `FullTableScanDetector` reads the optimizer trace when an index exists but is not used: `evidence.optimizer_trace` names the cause (`cost`, `index_merge_union` or `join_key_only`) with the rows and costs the optimizer compared, and the suggestion follows the cause instead of the fixed review text
- `TemporaryTableGroupingDetector` reports every `grouping_operation` (or the `ordering_operation` above one) that uses a temporary table, with the tables beneath it, and ignores `union_result` and `duplicates_removal` temporary tables
- `LowCardinalityIndexDetector` judges by the leading key column's `CARDINALITY` over `table_rows` (at most 1%) on lookups examining 500+ rows, instead of `filtered`, and suggests a review
- `UnnecessaryDistinctDetector` checks the SELECT list of single-table `SELECT DISTINCT` statements against the table's primary key from the schema, instead of looking for a column named `id`, and suggests the statement without `DISTINCT`
- `IneffectiveJoinDetector` reports only inner tables of a `nested_loop` scanned in full (`ALL` / `index`) or joined through a join buffer, drops the row-count and cost thresholds, and suggests an index on the join column or a review
- `ImplicitTypeConversionDetector` reports a string-typed column (by schema) compared with a numeric literal in `attached_condition` or `index_condition`, at confidence 0.95 when MySQL warns 1739, and suggests quoting the literal
- `FunctionInvalidatesIndexDetector` reports a column wrapped in a function in `attached_condition` only when the column is in an index, names those indexes, and suggests a range rewrite for `DATE(col) = 'D'`
- `IneffectiveLikePatternDetector` reports each column with a leading-wildcard `LIKE` (not only a both-sided one) when the table is fully scanned or filters below 25%, and suggests a review
- `IneffectiveRangeScanDetector` reports only `index_merge` and `range` scans examining 1000+ rows with `filtered` below 20%, dropping the `ALL` + `IN`, `OR`, and multiple `possible_keys` rules
- `IneffectiveUnionDetector` reports the query specification count as evidence and suggests `UNION ALL` when the SQL has a plain `UNION`, or a review otherwise
- `ExcessiveDerivedTablesDetector` names each materialized derived table and the tables inside its subquery in evidence
- `MultiTableUpdateDetector` adds the summed `rows_examined_per_scan` of the updated tables to evidence
- `DetectorInterface::detect()` takes a `QueryContext` and returns a list of `Finding` instead of a bool
- Detected issues carry `detector`, `evidence` and `suggestion`; a detector reports each matching table separately
- `ExplainAnalyzer::analyze()` takes a `QueryContext` instead of the EXPLAIN array

### Fixed
- Per-query Markdown report was overwritten with the no-optimizer prompt
- `SqlSafetyClassifier` read the body of a MySQL versioned comment (`/*!NNNNN ... */`) as a comment, and a backslash inside a backtick identifier as an escape; either hid a second statement from the stacked-statement check, so it reached `EXPLAIN` and was executed
- `ReadOnlySession::run()` on a connection with an open transaction left that transaction writable
- CLI exits 2 instead of 255 when the params file cannot be loaded, and 2 instead of 0 with an empty report when the report cannot be encoded as JSON (invalid UTF-8 in the SQL)

## [0.2.0] - 2026-01-15

### Added
- **Claude Code Skills integration** - AI-powered SQL analysis and detector development assistance
- **New detector: `UnnecessaryDistinctDetector`** - Detects redundant DISTINCT operations
- **New detector: `LowCardinalityIndexDetector`** - Identifies inefficient low-cardinality indexes

### Improved
- Enhanced type safety with Psalm domain types throughout the codebase
- Added `#[Override]` attributes for better IDE support (requires symfony/polyfill-php83)

### Fixed
- Division by zero errors in `IneffectiveJoinDetector` and `SqlFileAnalyzer`
- Type safety in `QueryStatisticsCalculator` variance calculation

## [0.1.7] - 2025-01-14

Previous releases (details to be added)
