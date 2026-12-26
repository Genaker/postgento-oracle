# Can Magento run on Oracle? Check of 26 December 2026

Oracle AI Database 26ai Free (23.26.4) in Docker, `pdo_oci` 1.2.0 with Instant Client 19.16, PHP 8.4, macOS on Intel.

Nothing of Magento ran on Oracle yet. The check covers the shapes of the queries and whether Oracle can parse them.

## Queries of a real shop

25,246 recorded calls: all indexers, cron, 15 shop pages, 10 guest orders, product saves, admin lists. 372 tables made in Oracle.
The recording comes from PostGento, so the Postgres adapter had already rewritten the queries.

| | Different queries (483) | Calls |
|---|---|---|
| After quoting names, `LIMIT` and `AS` | 342 (71%) | 62% |
| Also with rules for new ids, casts, temporary tables, and upserts counted without their conflict part | 422 (87%) | 98% |

- Parsed only (`DBMS_SQL.PARSE`), not run: results and speed are not compared.
- 44 upserts were parsed as plain inserts. `MERGE` was checked by hand on a small table.
- Of the 61 that are left, at least 9 fail only because the check did not make their temporary tables.

## What needs a rule in the adapter

| Subject | Oracle | Rule |
|---|---|---|
| Empty string | stored as null; `= ''` finds nothing, `!= 'x'` skips it | make the 144 required text columns nullable, read null as `''` there, rewrite the comparisons |
| Unique key with an empty string | one column: two are accepted, MySQL refuses | unique index on `coalesce(col, chr(0))` |
| Letter case | exact | column with `collate binary_ci`; needs `MAX_STRING_SIZE=EXTENDED` |
| `text` | `CLOB` cannot be compared, grouped or sorted | `varchar2(32767)`; `CLOB` only for `mediumtext` and `longtext` |
| Bound values over 4000 bytes | the driver refuses them | give the driver the length; 2 million characters work |
| Upsert | no `ON DUPLICATE KEY` | `MERGE` |
| New id | no `lastInsertId()` | `RETURNING ... INTO`, or `currval` |
| `GROUP BY` the primary key | other columns are refused | `ANY_VALUE()` |
| `UNION` of numbers and text | refused | `to_char()` |
| `GET_LOCK`, `CONCAT_WS`, `UTC_TIMESTAMP` | missing | `DBMS_LOCK`, own functions |
| Making a table, temporary ones too | saves the open transaction | make the temporary tables before the transaction |
| `UPDATE ... FROM` with the same column in both tables | refused as ambiguous in 4 queries | `MERGE`, or other names |

Works without a rule: conditions as numbers, `SELECT` without `FROM`, `UPDATE` and `DELETE` with a join, 5,000 values in `IN`,
`FOR UPDATE SKIP LOCKED`, names of 64 characters, id 0, triggers for the change log, JSON columns, vectors.

## Speed, only a hint

One row by its key 1.7 ms, 1,000 inserts 1.5 s, new connection 85 ms, persistent 2 ms. The database had 2 GB of memory and
the computer was busy with tests.

## Requirements for a shop

- `MAX_STRING_SIZE=EXTENDED`. It cannot be switched back.
- PHP with `pdo_oci`, which is built from PECL and needs Oracle's client.
