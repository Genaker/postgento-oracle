-- Long texts need MAX_STRING_SIZE=EXTENDED, and that can be changed only while the database is open for an upgrade
whenever sqlerror exit failure
alter pluggable database FREEPDB1 close immediate;
alter pluggable database FREEPDB1 open upgrade;
alter session set container=FREEPDB1;
alter system set max_string_size=extended;
@?/rdbms/admin/utl32k.sql
alter session set container=CDB$ROOT;
alter pluggable database FREEPDB1 close immediate;
alter pluggable database FREEPDB1 open;
alter session set container=FREEPDB1;
create user magento identified by magento default tablespace users quota unlimited on users;
grant create session, create table, create sequence, create trigger, create view, create procedure to magento;
grant db_developer_role to magento;
grant execute on sys.dbms_lock to magento;
exit
