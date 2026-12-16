#!/bin/sh
# Runs ONCE: only when the MySQL data volume is first initialised, that is
# when the mysql_data volume is empty. It never runs again on later starts,
# deployments or restarts, and never touches existing data.
#
# The MySQL image has already created the central database (MYSQL_DATABASE,
# for example rasahub) and the application user (MYSQL_USER) with full rights
# on it.
#
# Every tenant has a database of its own, which the application creates when
# the tenant is created, named after its company acronym: rasahub_dc for DC
# (see config/tenancy.php and App\Tenancy\TenantDatabase). This grants the
# application user full rights on databases matching rasahub_* and nothing
# more: no global privileges and no right to grant privileges to others.
#
# The pattern must match the tenant database prefix. That is MYSQL_DATABASE
# followed by _, unless TENANT_DATABASE_PREFIX is set in app.env.
#
# Unlike docker-local/, no testing database is created: tests never run
# against production.
set -eu

mysql -uroot -p"${MYSQL_ROOT_PASSWORD}" <<SQL
GRANT ALL PRIVILEGES ON \`${MYSQL_DATABASE}\_%\`.* TO '${MYSQL_USER}'@'%';
SQL
