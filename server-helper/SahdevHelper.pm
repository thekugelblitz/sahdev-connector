package Cpanel::API::SahdevHelper;

# Sahdev root helper: the part cPanel runs as the hosting account's own user (UAPI module SahdevHelper). Sahdev calls
# it through WHM as that user. It checks that the cPanel username given is this account's own, then passes the call
# to the root part (bin/admin/Sahdev/Helper), which checks the name again against the user cPanel says is calling.
#
# Installed by install.sh as /usr/local/cpanel/Cpanel/API/SahdevHelper.pm (root, 0644).

use strict;
use warnings;

use Cpanel::AdminBin::Call ();

our $VERSION = '1.1.0';

# UAPI function => [root action, the extra arguments it takes, in order]. Nothing else is passed on.
my %PASS = (
    about    => [ 'ABOUT',    [] ],
    logs     => [ 'LOGS',     ['lines'] ],
    mail     => [ 'MAIL',     ['lines'] ],
    procs    => [ 'PROCS',    [] ],
    limits   => [ 'LIMITS',   [] ],
    owners   => [ 'OWNERS',   ['path'] ],
    handback => [ 'HANDBACK', ['path'] ],
    restore  => [ 'RESTORE',  ['path'] ],
    stop     => [ 'STOP',     [ 'pid', 'start' ] ],
    selftest => [ 'SELFTEST', ['step'] ],
    update    => [ 'UPDATE',    [ 'manifest', 'admin', 'conf', 'uapi' ] ],
    uninstall => [ 'UNINSTALL', ['order'] ],
);

sub about    { return _pass( 'about',    @_ ) }
sub logs     { return _pass( 'logs',     @_ ) }
sub mail     { return _pass( 'mail',     @_ ) }
sub procs    { return _pass( 'procs',    @_ ) }
sub limits   { return _pass( 'limits',   @_ ) }
sub owners   { return _pass( 'owners',   @_ ) }
sub handback { return _pass( 'handback', @_ ) }
sub restore  { return _pass( 'restore',  @_ ) }
sub stop     { return _pass( 'stop',     @_ ) }
sub selftest { return _pass( 'selftest', @_ ) }
sub update    { return _pass( 'update',    @_ ) }
sub uninstall { return _pass( 'uninstall', @_ ) }

sub _pass {
    my ( $function, $args, $result ) = @_;
    my ( $action, $names ) = @{ $PASS{$function} };
    my $user = $args->get('user');
    if ( !defined $user || !length $user || !defined $Cpanel::user || $user ne $Cpanel::user ) {
        _error( $result, "The cPanel username is required, and it must be this account's own." );
        return 0;
    }
    my @values = map { my $v = $args->get($_); defined $v ? "$v" : '' } @$names;
    my $data;
    my $ok = eval { $data = Cpanel::AdminBin::Call::call( 'Sahdev', 'Helper', $action, $user, @values ); 1 };
    if ( !$ok ) {
        my $why = defined $@ ? "$@" : '';
        $why =~ s/\s+\z//;
        _error( $result, length $why ? $why : 'The root helper did not answer.' );
        return 0;
    }
    $result->data($data);
    return 1;
}

# The text as it is: an error message may hold brackets, which cPanel's error() would read as placeholders.
sub _error {
    my ( $result, $text ) = @_;
    return $result->raw_error($text) if $result->can('raw_error');
    return $result->error( '[_1]', $text );
}

1;
