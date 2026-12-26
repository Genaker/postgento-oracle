set echo off feedback off
alter pluggable database FREEPDB1 close immediate;
alter pluggable database FREEPDB1 open upgrade;
alter session set container=FREEPDB1;
alter system set max_string_size=extended;
@?/rdbms/admin/utl32k.sql
alter session set container=CDB$ROOT;
alter pluggable database FREEPDB1 close;
alter pluggable database FREEPDB1 open;
alter session set container=FREEPDB1;
grant create trigger, create view, create sequence to magento;
show parameter max_string_size
exit
