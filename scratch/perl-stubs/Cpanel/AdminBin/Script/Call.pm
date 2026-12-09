package Cpanel::AdminBin::Script::Call;

# Test stand-in for cPanel's base class of admin applications: the caller is whoever the test says.
use strict;
use warnings;

our $CALLER;

sub new { return bless {}, shift }

sub run { return }

sub get_caller_username { return $CALLER }

1;
