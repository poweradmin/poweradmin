#!/bin/bash
# Load shared helpers before the application lifecycle. Keep all initialization
# in one shell so secrets, connection options and cleanup traps survive setup.
set -e

readonly scripts_dir=/opt/poweradmin/scripts

source "$scripts_dir/liblog.sh"
source "$scripts_dir/libvalues.sh"
source "$scripts_dir/libsecrets.sh"

source "$scripts_dir/poweradmin/env.sh"
source "$scripts_dir/libweb.sh"
source "$scripts_dir/libdatabase.sh"
source "$scripts_dir/libsqlite.sh"
source "$scripts_dir/libmysql.sh"
source "$scripts_dir/libpostgresql.sh"
source "$scripts_dir/libvalidation.sh"
source "$scripts_dir/libadmin.sh"
source "$scripts_dir/libconfig.sh"
source "$scripts_dir/libpermissions.sh"

source "$scripts_dir/poweradmin/setup.sh"
source "$scripts_dir/poweradmin/run.sh"

poweradmin_setup
poweradmin_run "$@"
