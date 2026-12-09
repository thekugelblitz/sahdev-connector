#!/bin/bash
# Takes the Sahdev root helper off this cPanel server. Run it as root:
#   bash uninstall.sh
# The helper's record of files it gave back goes too, so those give-backs can no longer be undone.
set -euo pipefail

[ "$(id -u)" = 0 ] || { echo "Run this as root."; exit 1; }

rm -f /usr/local/cpanel/Cpanel/API/SahdevHelper.pm
rm -f /usr/local/cpanel/bin/admin/Sahdev/Helper /usr/local/cpanel/bin/admin/Sahdev/Helper.conf
rmdir /usr/local/cpanel/bin/admin/Sahdev 2>/dev/null || true
rm -rf /var/cpanel/sahdev-helper

echo "The Sahdev root helper is removed from this server."
