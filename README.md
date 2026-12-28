# Oracle Database for Magento

An adapter that lets Magento keep its data in Oracle Database 23ai or newer. It is a separate module: if Oracle is chosen
in `env.php`, this module works; other databases are not touched.

<p align="center"><img src="https://raw.githubusercontent.com/Genaker/postgento-oracle/main/docs/images/logo.png" alt="Magento for Oracle" width="280"></p>

It is part of [PostGento](https://github.com/Genaker/postgento), Magento on PostgreSQL. The adapter for PostgreSQL, which is ready
for use, is [postgento-compatibility](https://github.com/Genaker/postgento-compatibility).

**State: ready for enterprise projects.** The shop works with Magento's sample data: installation, storefront, cart, orders, admin, reports,
import and export. Magento's own integration tests run on Oracle for every change: about 8,500 tests, 18 fail for
known reasons, listed [here](https://github.com/Genaker/postgento/blob/main/.github/postgres/known-failures.txt) and
[here](.github/oracle/known-failures.txt).

Start a project with a copy of your shop on your edition of Oracle. The tests run on Oracle AI Database 26ai Free; other
editions, Real Application Clusters and long load with many customers are not tested yet.

| Step | State |
|---|---|
| Connection, queries, writing, tables, indexes, triggers | done, tested on Oracle 26ai Free |
| Empty text and `NULL` | done |
| `setup:install`, `setup:upgrade` (declarative schema) | done, no differences to `db_schema.xml` in 360 tables |
| Indexers, catalog, cart, orders, admin | done with 2,046 products of the sample data |
| Moving a MySQL store, `oracle:migrate` | done, see [below](#move-a-mysql-store-to-oracle) |
| Magento's integration tests | done, they run on GitHub Actions for every change |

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
  its columns. The table is dropped when nobody works with it any more.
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

- Oracle plans a query by the numbers of rows that it saved earlier. The tables of the indexers are often empty at that
  moment, and then the price index of 125,000 products took more than 10 minutes. So `setup:upgrade` removes these numbers
  for such tables and locks them, and Oracle looks into the table instead: 47 seconds. Leave the parameter
  `optimizer_dynamic_sampling` at its default, 2, or higher.

## Installation

The module needs the core of [PostGento](https://github.com/Genaker/postgento), where a module can bring the database. The
adapter of PostgreSQL cannot be in the same shop yet, so take it out first:

```bash
git clone https://github.com/Genaker/postgento.git shop && cd shop
composer remove --no-update genaker/postgento-compatibility genaker/postgento-search
rm -r app/etc/postgento
composer update "genaker/*"
git clone https://github.com/Genaker/postgento-oracle.git app/code/Genaker/OracleCompat
```

Then install the shop:

```bash
bin/magento setup:install --db-engine=oracle --db-host=127.0.0.1:1521 --db-name=FREEPDB1 --db-user=magento ...
```

`db-name` is the name of the service.

The admin shows the name and the version of the database at the bottom of every page, under the
version of Magento.

### Optional: the JSON index

[Genaker_OracleJsonIndex](https://github.com/Genaker/postgento-oracle-json-index) keeps the attributes of a product in one
JSON document. The next table shows what it gives.

## Speed next to MySQL

The same shop with 124,914 products on both. The time of a whole Magento product collection in the admin, in milliseconds:
the count and the first 20 products, PHP included. All returned the same products in the same order.

| List | MySQL 8.4 | Oracle | Oracle with the JSON index |
|---|---|---|---|
| Sorted by name | 536 | 114 | 8 |
| Sorted by price | 476 | 72 | 8 |
| Price range, sorted by name | 790 | 88 | 18 |
| Status and visibility, sorted by name | 1,836 | 269 | 43 |
| Price, color and status, sorted by name | 920 | 239 | 56 |
| Exact URL key | 385 | 89 | 91 |
| Part of the name | 454 | 246 | 250 |
| One color, sorted by price | 60 | 39 | 40 |

Medians of several rounds on 27 December 2026, on one computer: MySQL with 1 GB of cache, Oracle AI Database 26ai Free in
Docker with 1.5 GB of memory and 2 processors.

The search of the order list, 300,000 orders:

| Search | MySQL 8.4 | Oracle |
|---|---|---|
| Part of an e-mail, one order found | 795 | 512 |
| Part of a surname, 2,500 to 12,500 orders found | 299 | 140 |
| Nothing found | 823 | 510 |
| Number of an order | 1 | 4 |
| Filter by the name of the customer | 114 | 185 |

MySQL is faster in other places. Rebuilding the price index took 23 to 28 seconds on MySQL and 31 on Oracle, and lists in the
order of ids take 1 to 2 ms on MySQL and 2 to 4 on Oracle.

## Move a MySQL store to Oracle

Install a new store of the same version on Oracle (see above), with `crypt/key` of the old store in its
`app/etc/env.php`. Then close the old store, so no order arrives during the copy:

```bash
# in the old store
bin/magento maintenance:enable
bin/magento cron:remove

# in the new store
export MYSQL_PWD='...'
bin/magento oracle:migrate --host=old-server:3306 --dbname=magento --user=magento --dry-run
bin/magento oracle:migrate --host=old-server:3306 --dbname=magento --user=magento
bin/magento setup:upgrade
bin/magento indexer:reindex
bin/magento cache:flush
```

`--dry-run` only checks both stores and shows what will be copied. Add `--prefix=...` if the old tables have a prefix. A
user with the `SELECT` right is enough, the old database is only read. PHP of the new store needs `pdo_mysql` too.

When both stores are on the same server, `--from=/path/to/old/magento` replaces these options. The command then reads the
database settings from `app/etc/env.php` there, and does not start if the old store is not in maintenance mode or its
encryption key is missing in the new one. Without `--from` check these two yourself.

- **All data of the new database is replaced**, including settings and admin users. Only the address and index prefix of
  the search engine stay.
- **After an error the new store is not complete.** Oracle saves every change of a structure at once, so the copy cannot be
  undone as a whole. Solve the problem and run the same command again: it starts from the beginning and also switches on
  the indexes, links and triggers that the first one left off.
- Tables and columns of third-party modules are created and copied too. If one of them cannot be moved, it is reported and
  the rest continues. An error in a table of Magento itself stops the copy.
- After each table the number of rows and a total of every column are compared with MySQL.
- If orders, carts or customers were saved in the old store during the copy, the command ends with an error.
- Index tables, cache, sessions and the cron schedule are not copied, because Magento fills them again.
- Rows whose parent row is gone are copied. Their foreign key then checks only new rows, and it is reported.
- Zero dates (`0000-00-00`) become `NULL`, or 1970-01-01 when the column is required.
- A text over 32,767 bytes in a column of the type `text` stops the copy, see [Limits](#limits).
- Copy `pub/media` yourself, and check the addresses of the site and of other services in the settings.
- `--skip="report_*,..."` leaves out tables you do not need.

## Settings

```php
'connection' => ['default' => [
    'host' => '127.0.0.1:1521', 'dbname' => 'FREEPDB1', 'username' => 'magento', 'password' => '...',
    'type' => 'oracle', 'persistent' => true, 'active' => '1',
]]
```

With `persistent`, PHP keeps the connection for the next request, which saves about 40 ms each time. The module cleans it
first: an open transaction, locks and rows in temporary tables do not reach the next request. Commands never keep their
connection. Oracle needs a process for each kept connection, so its parameter `processes` has to be higher than the number
of PHP workers.

The search field of the order list uses an index: `setup:upgrade` creates `SALES_ORDER_GRID_SEARCH` with the order number, both
names and the e-mail in small letters. It is an ordinary index, Oracle Text is not needed.

The user needs `create session, create table, create sequence, create trigger, create view, create procedure`, space in its
tablespace, and for the locks `grant execute on sys.dbms_lock`. PHP needs the extension `pdo_oci`.

## Tests

```bash
MAGENTO_ROOT=/path/to/magento vendor/bin/phpunit -c phpunit.xml.dist
```

Tests in `Test/Integration` need a real Oracle, see `ORACLE_*` in `phpunit.xml.dist`; they use only tables `oc_*`.
One test empties the database, and it is skipped if there are other tables. Give the tests a user of their own anyway.
What was checked before the work began is in [CHECK.md](CHECK.md).
