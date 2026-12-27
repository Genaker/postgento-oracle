# Oracle Database for Magento

An adapter that lets Magento keep its data in Oracle Database 23ai or newer. It is a separate module: if Oracle is chosen
in `env.php`, this module works; other databases are not touched.

**State: in development, not for real shops yet.** `setup:install` runs to its end, and the shop works with Magento's sample data: storefront,
cart, orders, admin, reports, import and export. Magento's own integration tests are the current step.

| Step | State |
|---|---|
| Connection, queries, writing, tables, indexes, triggers | done, tested on Oracle 26ai Free |
| Empty text and `NULL` | done |
| `setup:install`, `setup:upgrade` (declarative schema) | done, no differences to `db_schema.xml` in 360 tables |
| Indexers, catalog, cart, orders, admin | done with 2,046 products of the sample data |
| Magento's integration tests | in progress, they run on GitHub Actions |

## How it works

| MySQL | Oracle |
|---|---|
| `''` and `NULL` are different | An empty text is stored as one character, `chr(0)`, and taken out when it is read. Magento sees no difference |
| Names in any letters | All names are in capital letters, so `select * from catalog_product_entity` works in any tool |
| Texts are compared without letter case | Columns have the collation `binary_ci` |
| `AUTO_INCREMENT` | A sequence for each table. An id written by hand moves it, without closing the transaction |
| `ON DUPLICATE KEY UPDATE`, `INSERT IGNORE` | `MERGE` |
| Many rows in one `INSERT` | One JSON parameter: 500 rows take about 20 ms instead of 700 ms |
| `LIMIT 20, 10` | `OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY` |
| Columns that are not in `GROUP BY` | `ANY_VALUE()` |
| `NULL` many times in a unique key | An index with `CASE`, and a plain one for the search |
| `ON UPDATE CURRENT_TIMESTAMP` | A trigger |
| `IF`, `IFNULL`, `GROUP_CONCAT`, `MATCH ... AGAINST` and others in the text of a query | Translated, but only after Oracle refused the query |
| A second index on the same columns, full text indexes | Oracle cannot have them: they are written down as an annotation of the table, and Magento sees them |
| `GET_LOCK()`, `FIND_IN_SET()` | Functions of this module in the database |
| `DROP DATABASE`, for `setup:uninstall` and a new installation | Everything that belongs to the database user is dropped |
| The order of rows that a query leaves open | The primary key is added to `ORDER BY`: MySQL returns rows in this order |
| Long texts in `DISTINCT`, `ORDER BY` and conditions | Compared by their first letters, returned in full |
| Types that Oracle does not have | The original type is kept as an annotation of the column |

## Limits

- The database needs `MAX_STRING_SIZE=EXTENDED`: columns `text` are `varchar2(32767)`. A longer text gives an error;
  `mediumtext` and `longtext` are `CLOB` and have no such limit.
- `CREATE` and `ALTER` of a permanent table close the open transaction, as in MySQL. Temporary tables leave it open.
- Temporary tables are global temporary tables. Two processes can work with one name at the same time, but then they share
  its columns, and the process that made the table must not drop it inside a transaction while the other still needs it.
- Full text indexes are not created: the search of the admin grids reads all rows with `LIKE`. The catalog search stays in
  OpenSearch.
- A text over 32,767 bytes cannot be in `GROUP BY`.
- Numbers of new rows can have gaps: a row that brings its own id takes a number of the sequence too. The
  numbers of orders, invoices, shipments and credit memos are not kept in memory, so a crash of the database does not skip any.
- This module and the one for Postgres cannot be in the same shop yet.
- Reports that read the tables directly see an empty text as `chr(0)`.
- Magento writes many values into the SQL itself, and Oracle would prepare such a query again for each value. The module
  sets `cursor_sharing=force` for its sessions, so a query is prepared once. A large index query took about 300 ms before
  and takes about 3 ms when it comes again.
- A list of more than 50 ids in `IN (...)` is sent as one JSON value. Oracle needed 43 seconds to prepare one query of the
  category index with a long list; now the whole index of a shop with 2,000 products takes 1 to 2 seconds.

## Installation

```bash
bin/magento setup:install --db-engine=oracle --db-host=127.0.0.1:1521 --db-name=FREEPDB1 --db-user=magento ...
```

`db-name` is the name of the service.

The admin shows the name and the version of the database at the bottom of every page, under the
version of Magento.

## Settings

```php
'connection' => ['default' => [
    'host' => '127.0.0.1:1521', 'dbname' => 'FREEPDB1', 'username' => 'magento', 'password' => '...',
    'type' => 'oracle', 'persistent' => true, 'active' => '1',
]]
```

The user needs `create session, create table, create sequence, create trigger, create view, create procedure`, space in its
tablespace, and for the locks `grant execute on sys.dbms_lock`. PHP needs the extension `pdo_oci`.

## Tests

```bash
MAGENTO_ROOT=/path/to/magento vendor/bin/phpunit -c phpunit.xml.dist
```

Tests in `Test/Integration` need a real Oracle, see `ORACLE_*` in `phpunit.xml.dist`; they use only tables `oc_*`.
One test empties the database, and it is skipped if there are other tables. Give the tests a user of their own anyway.
What was checked before the work began is in [CHECK.md](CHECK.md).
