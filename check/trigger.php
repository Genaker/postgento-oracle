<?php // a trigger that reads columns compared without letter case
$d=new PDO("oci:dbname=//127.0.0.1:1522/FREEPDB1;charset=AL32UTF8","magento","magento",[PDO::ATTR_ERRMODE=>2]);
$t=function($n,$f){try{$r=$f();}catch(Throwable $x){$r='ERROR '.substr(strtok($x->getMessage(),"\n"),0,150);}echo str_pad($n,50),json_encode($r),"\n";};
foreach(['oc_t','oc_l'] as $x) $d->exec("drop table if exists $x purge");
$d->exec('create table oc_t (id number primary key, name varchar2(200 char) collate binary_ci, body varchar2(32767) collate binary_ci, big clob)');
$d->exec('create table oc_l (id number)'); $d->exec("insert into oc_t values (1,'a','b','c')");
foreach(['name'=>'name collate using_nls_comp','name (with cast)'=>'cast(name as varchar2(200 char)) collate using_nls_comp','body'=>'body collate using_nls_comp'] as $n=>$e){
 $c='v$'.substr(md5($n),0,4); $t("virtual column of $n",fn()=>$d->exec("alter table oc_t add ($c invisible generated always as ($e) virtual)"));
 $t("  trigger",function()use($d,$c){$d->exec("create or replace trigger oc_trg after update on oc_t for each row begin if not((:new.$c is null and :old.$c is null) or (:new.$c is not null and :old.$c is not null and :new.$c = :old.$c)) then insert into oc_l values (:new.id); end if; end;");return $d->query("select text from user_errors where name='OC_TRG'")->fetchAll(7);});
 $t("  same value, other value, other case",function()use($d,$n){$k=strtok($n,' ');$d->exec('delete from oc_l');$r=[];foreach(['x','x','y','Y',''] as $v){$d->exec("update oc_t set $k='$v'");$r[]=$d->query('select count(*) from oc_l')->fetchColumn();}return $r;});
 $d->exec('drop trigger if exists oc_trg');}
$t('columns shown', fn()=>$d->query("select column_name from user_tab_columns where table_name='OC_T'")->fetchAll(7));
$t('select *', fn()=>array_keys($d->query("select * from oc_t")->fetch(2)));
$t('insert without a list of columns', fn()=>$d->exec("insert into oc_t values (2,'a','b','c')"));
$t('a CLOB in a trigger',function()use($d){$d->exec("create or replace trigger oc_trg after update on oc_t for each row begin if dbms_lob.compare(:new.big,:old.big)!=0 then insert into oc_l values (9); end if; end;");$d->exec("update oc_t set big='zz' where id=1");return $d->query('select count(*) from oc_l where id=9')->fetchColumn();});
$t('drop the column under it', fn()=>$d->exec('alter table oc_t drop column name cascade constraints'));
foreach(['oc_t','oc_l'] as $x) $d->exec("drop table if exists $x purge");
