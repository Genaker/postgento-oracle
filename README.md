# Oracle Database for Magento

An adapter that lets Magento keep its data in Oracle Database 23ai or newer. It is a separate module: if Oracle is chosen
in `env.php`, this module works; other databases are not touched.

**State: early.** The adapter and its SQL work and are tested on a real Oracle. Magento is not installed on it yet:
`setup:install` needs the declarative schema for Oracle, which is the next step.

| Step | State |
|---|---|
| Connection, queries, writing, tables, indexes, triggers | done, tested on Oracle 26ai Free |
| Empty text and `NULL` | done |
| `setup:install` (declarative schema) | next |
| Indexers, catalog, cart, orders, admin | after that |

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
| Types that Oracle does not have | The original type is kept as an annotation of the column |

## Limits

- The database needs `MAX_STRING_SIZE=EXTENDED`: columns `text` are `varchar2(32767)`. A longer text gives an error;
  `mediumtext` and `longtext` are `CLOB` and have no such limit.
- `CREATE`, `ALTER` and temporary tables close the open transaction, as Oracle always does.
- Temporary tables are global temporary tables: two processes cannot create one with the same name at the same time.
- Full text indexes are not created. The search stays in OpenSearch.
- Reports that read the tables directly see an empty text as `chr(0)`.

- Magento writes many values into the SQL itself, and Oracle prepares such a query for each value again: about 1.7 ms for a
  row by its key, and 0.75 ms with a parameter. `cursor_sharing=force` did not change that.

## Settings

```php
'connection' => ['default' => [
    'host' => '127.0.0.1:1521', 'dbname' => 'FREEPDB1', 'username' => 'magento', 'password' => '...',
    'type' => 'oracle', 'persistent' => true, 'active' => '1',
]]
```

The user needs `create session, create table, create sequence, create trigger, create view` and space in its tablespace.
PHP needs the extension `pdo_oci`.

## Tests

```bash
MAGENTO_ROOT=/path/to/magento vendor/bin/phpunit -c phpunit.xml.dist
```

Tests in `Test/Integration` need a real Oracle, see `ORACLE_*` in `phpunit.xml.dist`; they use only tables `oc_*`.
What was checked before the work began is in [CHECK.md](CHECK.md).
