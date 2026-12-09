#!/bin/bash
# Installs the Sahdev root helper on this cPanel server. Run it as root from its own folder:
#   bash install.sh
# It copies two small programs into cPanel's folders for custom modules and changes nothing else. Run it again to
# update the helper; uninstall.sh takes it out.
set -euo pipefail
cd "$(dirname "$0")"

[ "$(id -u)" = 0 ] || { echo "Run this as root."; exit 1; }
[ -x /usr/local/cpanel/cpanel ] || { echo "This is not a cPanel server."; exit 1; }
for f in Helper Helper.conf SahdevHelper.pm; do
    [ -f "$f" ] || { echo "$f is missing from this folder."; exit 1; }
done

PERL=/usr/local/cpanel/3rdparty/bin/perl
[ -x "$PERL" ] || PERL=perl

# Check both files before anything is copied.
"$PERL" -I/usr/local/cpanel -c Helper >/dev/null
"$PERL" -I/usr/local/cpanel -c SahdevHelper.pm >/dev/null

install -d -o root -g root -m 0755 /usr/local/cpanel/bin/admin/Sahdev
install -o root -g root -m 0700 Helper /usr/local/cpanel/bin/admin/Sahdev/Helper
install -o root -g root -m 0644 Helper.conf /usr/local/cpanel/bin/admin/Sahdev/Helper.conf
install -o root -g root -m 0644 SahdevHelper.pm /usr/local/cpanel/Cpanel/API/SahdevHelper.pm
install -d -o root -g root -m 0700 /var/cpanel/sahdev-helper
# When WHMCS installs the helper (Diagnostic Tools > Root helpers), it brings an owner key: with it WHMCS may later
# remove the helper without the root password. A copy installed by hand has none and is removed by hand.
if [ -f owner.key ]; then
    install -o root -g root -m 0600 owner.key /var/cpanel/sahdev-helper/owner.key
fi

/usr/local/cpanel/bin/admin/Sahdev/Helper --bincheck

echo
echo "Installed the Sahdev root helper:"
sha256sum /usr/local/cpanel/bin/admin/Sahdev/Helper /usr/local/cpanel/Cpanel/API/SahdevHelper.pm
echo
echo "Next, in WHMCS: Diagnostic Tools > Test the root helper, with a test hosting account on this server."
