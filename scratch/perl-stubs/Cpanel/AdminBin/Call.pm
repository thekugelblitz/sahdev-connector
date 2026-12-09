package Cpanel::AdminBin::Call;

# Test stand-in for cPanel's call into an admin application: records each call, answers what the test says.
use strict;
use warnings;

our ( @CALLS, $ANSWER, $DIE );

sub call {
    push @CALLS, [@_];
    die $DIE if defined $DIE;
    return $ANSWER;
}

1;
