<?php // ways to write many rows, give ids and keep unique keys
$db = new PDO('oci:dbname=//127.0.0.1:1522/FREEPDB1;charset=AL32UTF8', 'magento', 'magento', [PDO::ATTR_ERRMODE => 2]);
$t = function (string $name, callable $f) { $m = microtime(true); try { $r = $f(); } catch (Throwable $x) { $r = 'ERROR ' . substr(strtok($x->getMessage(), "\n"), 0, 170); } echo str_pad($name, 58), substr(json_encode($r), 0, 230), ' ', round((microtime(true) - $m) * 1000), " ms\n"; };
$run = function (string $sql, array $b = []) use ($db) { $p = $db->prepare($sql); foreach ($b as $k => $v) { $p->bindParam($k + 1, $b[$k], PDO::PARAM_STR, strlen((string) $v) + 1); } $p->execute(); return $p; };
$q = fn(string $sql, array $b = []) => $run($sql, $b)->fetchAll(PDO::FETCH_NUM);
foreach (['drop table "w" cascade constraints', 'drop sequence "s1"'] as $s) { try { $db->exec($s); } catch (PDOException) {} }
$db->exec('create sequence "s1"');
$db->exec('create table "w" ("id" number(10) default on null "s1".nextval primary key, "a" varchar2(50 char) collate binary_ci, "b" varchar2(32767), "c" clob, "n" number(12,4)) ');
$db->exec('create unique index "UA#1" on "w" ("a") annotations (magento \'a\')');
$json = fn(int $from, int $n) => json_encode(array_map(fn($i) => ["k$i", $i % 7 ? "b$i" : "\0", null, 1.5], range($from, $from + $n - 1)));
$src = 'select * from json_table(?, \'$[*]\' columns ("a" varchar2(32767) path \'$[0]\', "b" varchar2(32767) path \'$[1]\', "c" clob path \'$[2]\', "n" varchar2(100) path \'$[3]\'))';
$t('insert 500 rows through JSON', fn() => $run("insert into \"w\" (\"a\",\"b\",\"c\",\"n\") $src", [$json(0, 500)])->rowCount());
$t('insert 500 more, same SQL', fn() => $run("insert into \"w\" (\"a\",\"b\",\"c\",\"n\") $src", [$json(500, 500)])->rowCount());
$t('read an empty text from JSON', fn() => $q('select "id","a","b","c","n" from "w" where "a" in (\'k0\',\'K1\') order by "id"'));
$merge = "merge into \"w\" t using ($src) s on (t.\"a\"=s.\"a\") when matched then update set t.\"b\"=s.\"b\",t.\"n\"=t.\"n\"+s.\"n\" when not matched then insert (\"a\",\"b\",\"c\",\"n\") values (s.\"a\",s.\"b\",s.\"c\",s.\"n\")";
$t('merge 500 rows through JSON', fn() => $run($merge, [$json(800, 500)])->rowCount());
$t('merge 500 rows, same SQL', fn() => $run($merge, [$json(800, 500)])->rowCount());
$t('the same as SELECT ... UNION ALL', function () use ($run) { $b = []; for ($i = 0; $i < 500; $i++) { array_push($b, "u$i", 'x', null, 1); } return $run('merge into "w" t using (' . implode(' union all ', array_fill(0, 500, 'select ? "a",? "b",? "c",? "n" from dual')) . ') s on (t."a"=s."a") when matched then update set t."b"=s."b" when not matched then insert ("a","b","n") values (s."a",s."b",s."n")', $b)->rowCount(); });
foreach ([3900, 9000, 32000, 40000] as $n) { $t("JSON bind of $n bytes", fn() => $run($merge, [json_encode([['long', str_repeat('x', $n - 20), null, 1]])])->rowCount()); }
$t('100000 bytes in pieces', function () use ($run, $merge) { $j = json_encode([['long2', 'b', str_repeat('y', 100000), 1]]); $p = str_split($j, 30000); return $run(str_replace('json_table(?,', 'json_table(' . implode('||', array_fill(0, count($p), 'to_clob(?)')) . ',', $merge), $p)->rowCount(); });
$t('its length', fn() => $q('select length("c") from "w" where "a"=\'long2\''));
$t('Cyrillic pieces cut inside of a letter', function () use ($run, $merge) { $j = json_encode([['long3', 'b', str_repeat('ї', 60000), 1]], JSON_UNESCAPED_UNICODE); $p = mb_str_split($j, 15000); return $run(str_replace('json_table(?,', 'json_table(' . implode('||', array_fill(0, count($p), 'to_clob(?)')) . ',', $merge), $p)->rowCount(); });
$t('take 5 ids at once', fn() => $q('select "s1".nextval from dual connect by level<=5'));
$bump = 'declare pragma autonomous_transaction; n number; begin select last_number into n from user_sequences where sequence_name=\'s1\'; if n<=9000 then execute immediate \'alter sequence "s1" restart start with 9001\'; end if; end;';
$t('move the sequence inside of a transaction', function () use ($db, $run, $bump, $q) { $db->beginTransaction(); $run('insert into "w" ("id","a") values (9000,\'explicit\')'); $db->exec($bump); $run('insert into "w" ("a") values (\'next\')'); $id = $q('select "s1".currval from dual')[0][0]; $db->rollBack(); return [$id, 'left after the rollback', $q('select count(*) from "w" where "id">=9000')[0][0]]; });
$t('unique (a, null) twice, plain index', function () use ($db, $run) { try { $db->exec('drop table "u"'); } catch (PDOException) {} $db->exec('create table "u" ("a" number, "b" number)'); $db->exec('create unique index "UU#1" on "u" ("a","b")'); $run('insert into "u" values (1,null)'); return $run('insert into "u" values (1,null)')->rowCount(); });
$t('the same with CASE', function () use ($db, $run) { $db->exec('truncate table "u"'); $db->exec('drop index "UU#1"'); $db->exec('create unique index "UU#1" on "u" (case when "b" is not null then "a" end,"b") annotations (magento \'a,b\')'); $run('insert into "u" values (1,null)'); return $run('insert into "u" values (1,null)')->rowCount(); });
$t('and (1,1) twice', function () use ($run) { $run('insert into "u" values (1,1)'); return $run('insert into "u" values (1,1)')->rowCount(); });
$t('annotation of an index', fn() => $q("select object_name,object_type,annotation_value from user_annotations_usage where object_name in ('u','UU#1')"));
$t('default as text', fn() => $q("select column_name,data_default_vc from user_tab_columns where table_name='w' and data_default_vc is not null"));
$t('update by a join through merge', fn() => $run('merge into "w" t using (select "w".rowid rid, any_value("u"."b") c0 from "w" inner join "u" on "u"."a"="w"."id" group by "w".rowid) s on (t.rowid=s.rid) when matched then update set t."n"=s.c0')->rowCount());
$t('two long values in one insert, long last', fn() => $run('insert into "w" ("a","n","b","c") values (?,?,?,?)', ['LL', 1, str_repeat('z', 20000), str_repeat('z', 200000)])->rowCount());
$t('a number column: scale in the metadata', fn() => [$db->query('select "n" from "w"')->getColumnMeta(0)['scale'], $q('select "n",-0.5 from "w" where "a"=\'k5\'')]);
foreach (['drop table "w" cascade constraints', 'drop table "u"', 'drop sequence "s1"'] as $s) { $db->exec($s); }
