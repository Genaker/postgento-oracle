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
-- Only for tests: the tables are tiny and made anew all the time, so a cheap plan is better than a perfect one
alter system set optimizer_dynamic_sampling=0;
alter system set "_optimizer_cost_based_transformation"=off;
alter system set commit_logging=batch;
alter system set commit_wait=nowait;
create user magento identified by magento default tablespace users quota unlimited on users;
grant create session, create table, create sequence, create trigger, create view, create procedure to magento;
grant db_developer_role to magento;
grant execute on sys.dbms_lock to magento;
exit
