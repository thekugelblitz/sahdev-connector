#!/usr/bin/perl

# Offline test of the Sahdev root helper (server-helper/). Runs as root on Linux, in a new temporary folder, with a
# real unprivileged user standing in for the hosting account (its real home folder is never used):
#   sudo perl -I"$PWD/scratch/perl-stubs" scratch/test_root_helper.pl <unprivileged user>
# cPanel itself is not needed: scratch/perl-stubs stands in for cPanel's two modules.

use strict;
use warnings;
no warnings 'once';

use Cwd ();
use Digest::SHA ();
use File::Basename ();
use File::Temp ();
use IO::Compress::Gzip ();
use MIME::Base64 ();
use POSIX ();

my $user = shift @ARGV or die "usage: test_root_helper.pl <unprivileged user>\n";
die "Run this as root.\n" if $> != 0;
my @pw = getpwnam($user) or die "No user $user.\n";
my ( $uid, $gid ) = @pw[ 2, 3 ];
die "Pick an unprivileged user.\n" if !$uid || !$gid;
my $group  = getgrgid($gid);
my $nobody = ( getpwnam('nobody') )[2];
die "This test needs a user called nobody.\n" if !defined $nobody;

my $repo = Cwd::abs_path( File::Basename::dirname(__FILE__) . '/..' );
require "$repo/server-helper/Helper";    # the root program; loading it does not run it
require "$repo/server-helper/SahdevHelper.pm";

my ( $n, $failed ) = ( 0, 0 );

# The prototype makes both arguments scalars: a failed match in a list would otherwise vanish from the argument list.
sub check ($$) {
    my ( $cond, $what ) = @_;
    $n++;
    if ( !$cond ) { $failed++; print "FAIL: $what\n"; }
}

sub refused {
    my ( $code, $like, $what ) = @_;
    my $ok  = eval { $code->(); 1 };
    my $err = defined $@ ? $@ : '';
    $err =~ s/\s+\z//;
    print "$what: $err\n" if $ENV{SHOW};
    check( !$ok && $err =~ $like, $what . ' (got: ' . ( $ok ? 'no error' : $err ) . ')' );
}

sub put {
    my ( $path, $owner, $grp, $mode, $text ) = @_;
    open( my $f, '>', $path ) or die "$path: $!";
    print {$f} defined $text ? $text : "x\n";
    close($f);
    chown( $owner, $grp, $path );
    chmod( defined $mode ? $mode : 0644, $path );
}

sub owner {
    my @st = lstat( $_[0] );
    return @st ? "$st[4]:$st[5]" : 'gone';
}

# ---- A fake server in a temporary folder.
my $T = File::Temp::tempdir( 'sahdev-helper-XXXXXX', TMPDIR => 1, CLEANUP => 1 );
$T = Cwd::abs_path($T);
my $home = "$T/home/$user";
mkdir "$T/home";
mkdir $home;
chown( $uid, $gid, $home );
chmod( 0711, $home );
my $pub = "$home/public_html";
mkdir $pub;
chown( $uid, $gid, $pub );
chmod( 0750, $pub );
mkdir "$home/addon";
chown( $uid, $gid, "$home/addon" );

my $at = \%Sahdev::Helper::AT;
$at->{users}       = "$T/users";
$at->{userdomains} = "$T/userdomains";
$at->{userdata}    = "$T/userdata";
$at->{journal}     = "$T/journal";
$at->{error_logs}  = [ "$T/logs/error_log", "$T/logs/error_link", "$T/lsws.log" ];
$at->{mail_log}    = "$T/exim_mainlog";
$at->{lveinfo}     = "$T/lveinfo";
$at->{uapi}        = "$repo/server-helper/SahdevHelper.pm";
mkdir "$T/users";
put( "$T/users/$user", 0, 0, 0600, "USER=$user\n" );
put( "$T/userdomains", 0, 0, 0644, "example.test: $user\naddon.test: $user\nevil.test: $user\nother.test: someoneelse\n*: nobody\n" );
mkdir "$T/userdata";
mkdir "$T/userdata/$user";
put( "$T/userdata/$user/example.test", 0, 0, 0644, "---\ndocumentroot: $pub\n" );
put( "$T/userdata/$user/addon.test",   0, 0, 0644, "---\ndocumentroot: $home/addon\n" );
put( "$T/userdata/$user/evil.test",    0, 0, 0644, "---\ndocumentroot: /etc\n" );

{
    no warnings 'redefine';
    *Sahdev::Helper::_pw = sub { return $_[0] eq $user ? ( $user, 'x', $uid, $gid, '', '', '', $home, '/bin/bash' ) : () };
}
$Cpanel::AdminBin::Script::Call::CALLER = $user;
my $h = Sahdev::Helper->new;

# ---- 1. The fence: the cPanel username is required and must be the caller's.
refused( sub { $h->OWNERS(undef) }, qr/username is required/, 'no username' );
refused( sub { $h->OWNERS('') },    qr/username is required/, 'empty username' );
{
    local $Cpanel::AdminBin::Script::Call::CALLER = 'someoneelse';
    refused( sub { $h->OWNERS($user) }, qr/own user/, "another caller cannot ask about $user" );
    refused( sub { $h->HANDBACK( $user, 'public_html/x' ) }, qr/own user/, 'another caller cannot change files' );
}
{
    local $Cpanel::AdminBin::Script::Call::CALLER = 'root';
    refused( sub { $h->PROCS('root') }, qr/Not a cPanel username/, 'root is never an account' );
    local $Cpanel::AdminBin::Script::Call::CALLER = '../etc';
    refused( sub { $h->PROCS('../etc') }, qr/Not a cPanel username/, 'a name with a path is refused' );
}
rename( "$T/users/$user", "$T/users/away" );
refused( sub { $h->PROCS($user) }, qr/Not a cPanel account/, 'a user without a cPanel account record is refused' );
rename( "$T/users/away", "$T/users/$user" );
{
    my @all = Sahdev::Helper->_actions;
    check( "@all" eq 'ABOUT LOGS MAIL PROCS LIMITS OWNERS HANDBACK RESTORE STOP SELFTEST UPDATE UNINSTALL', 'the closed list of actions' );
    check( !Sahdev::Helper->_demo_actions, 'no action for demo accounts' );
}

# ---- 2. Web folders: public_html and the domains' document roots inside the home folder, never /etc.
my $acct  = $h->_account($user);
my @roots = Sahdev::Helper::_roots($acct);
check( "@roots" eq "$pub $home/addon", "web folders are public_html and the addon root (got @roots)" );

# ---- 3. OWNERS lists what the user does not own, inside the web folders only.
put( "$pub/index.php", $uid, $gid );
put( "$pub/root.php",  0,    0 );
mkdir "$pub/cache";
chown( $nobody, $gid, "$pub/cache" );
put( "$pub/cache/a.txt",  $nobody, $gid );
put( "$pub/suid",         0,       0, 04755 );
put( "$pub/daemon.txt",   1,       1 );
put( "$home/notweb.txt",  0,       0 );
put( "$home/addon/x.php", 0,       0 );
mkdir "$T/outside";
put( "$T/outside/secret",  0, 0, 0600, "secret\n" );
put( "$T/outside/hardsrc", 0, 0, 0644 );
symlink( "$T/outside", "$pub/evil" );
link( "$T/outside/hardsrc", "$pub/hard" );
my $list = $h->OWNERS($user);
my %got  = map { $_->{path} => $_ } @{ $list->{entries} };
check( join( ' ', sort keys %got ) eq 'addon/x.php public_html/cache public_html/cache/a.txt public_html/daemon.txt public_html/hard public_html/root.php public_html/suid',
    'OWNERS lists the others\' files of the web folders (got ' . join( ' ', sort keys %got ) . ')' );
check( $got{'public_html/root.php'}{to} eq "$user:$group" && $got{'public_html/root.php'}{owner} eq 'root:root', 'a root file would go to the user' );
check( $got{'public_html/cache'}{to} eq "$user:$group" && $got{'public_html/cache'}{type} eq 'dir', 'a folder of nobody would go to the user' );
check( $got{'public_html/suid'}{to} eq '' && $got{'public_html/suid'}{mode} eq '4755', 'a setuid file is listed but not offered' );
check( $got{'public_html/daemon.txt'}{to} eq '', 'a file of another user is listed but not offered' );
check( $got{'public_html/hard'}{to} eq '', 'a file with two names is listed but not offered' );
check( !grep( { /secret|notweb|evil/ } keys %got ), 'links are not followed and the home folder outside the web folders is left out' );
check( join( ' ', @{ $list->{roots} } ) eq 'public_html addon', 'OWNERS names the web folders' );
check( $h->OWNERS( $user, 'public_html/root.php' )->{entry}{to} eq "$user:$group", 'OWNERS of one file' );

# ---- 4. HANDBACK refuses everything outside its rule.
refused( sub { $h->HANDBACK( $user, 'public_html/index.php' ) },    qr/root or nobody/,           "the user's own file" );
refused( sub { $h->HANDBACK( $user, 'notweb.txt' ) },               qr/outside the account's web/, 'a file outside the web folders' );
refused( sub { $h->HANDBACK( $user, 'public_html/../notweb.txt' ) }, qr/not allowed/,              'a path with ..' );
refused( sub { $h->HANDBACK( $user, '/etc/passwd' ) },              qr/not allowed/,               'an absolute path' );
refused( sub { $h->HANDBACK( $user, 'public_html//root.php' ) },    qr/not allowed/,               'an empty path part' );
refused( sub { $h->HANDBACK( $user, 'public_html' ) },              qr/outside the account's web/, 'the web folder itself' );
refused( sub { $h->HANDBACK( $user, 'public_html/evil' ) },         qr/Could not open/,            'a link at the end of the path' );
refused( sub { $h->HANDBACK( $user, 'public_html/evil/secret' ) },  qr/outside the account's web/, 'a link inside the path' );
check( owner("$T/outside/secret") eq '0:0', 'the file behind the link is still root\'s' );
refused( sub { $h->HANDBACK( $user, 'public_html/hard' ) }, qr/more than one name/, 'a hard link' );
check( owner("$T/outside/hardsrc") eq '0:0', 'the hard-linked file is still root\'s' );
refused( sub { $h->HANDBACK( $user, 'public_html/suid' ) },       qr/root or nobody without setuid/, 'a setuid file' );
refused( sub { $h->HANDBACK( $user, 'public_html/daemon.txt' ) }, qr/root or nobody/,                'another user\'s file' );
check( owner("$pub/suid") eq '0:0' && owner("$pub/daemon.txt") eq '1:1', 'refused files are unchanged' );
check( !-e "$T/journal/$user.json", 'nothing written down for refusals' );

# ---- 5. HANDBACK and RESTORE.
my $r = $h->HANDBACK( $user, 'public_html/root.php' );
check( owner("$pub/root.php") eq "$uid:$gid", 'HANDBACK gives a root file to the user' );
check( $r->{before} eq 'root:root' && $r->{after} eq "$user:$group", 'HANDBACK says before and after' );
my @jst = stat("$T/journal");
check( @jst && ( $jst[2] & 07777 ) == 0700 && $jst[4] == 0, 'the record folder is root\'s alone' );
$h->HANDBACK( $user, 'public_html/cache' );
check( owner("$pub/cache") eq "$uid:$gid" && owner("$pub/cache/a.txt") eq "$nobody:$gid", 'a folder is given back, its contents are not' );
$h->HANDBACK( $user, 'addon/x.php' );
check( owner("$home/addon/x.php") eq "$uid:$gid", 'a file of the addon web folder' );

$r = $h->RESTORE( $user, 'public_html/root.php' );
check( owner("$pub/root.php") eq '0:0' && $r->{after} eq 'root:root', 'RESTORE gives it back to root' );
refused( sub { $h->RESTORE( $user, 'public_html/root.php' ) }, qr/not the account's now/, 'RESTORE twice' );
refused( sub { $h->RESTORE( $user, 'public_html/index.php' ) }, qr/did not give/,        'RESTORE of a file the helper never gave back' );
$h->RESTORE( $user, 'public_html/cache' );
check( owner("$pub/cache") eq "$nobody:$gid", 'RESTORE of a folder' );

$h->HANDBACK( $user, 'public_html/root.php' );
unlink("$pub/root.php");
put( "$pub/root.php", $uid, $gid );
refused( sub { $h->RESTORE( $user, 'public_html/root.php' ) }, qr/did not give/, 'RESTORE of a file replaced since' );
check( owner("$pub/root.php") eq "$uid:$gid", 'the new file stays the user\'s' );
# A new file often gets the inode number of the one just deleted (it did on the CI runner's ext4): the generation
# number tells them apart. This file system has one, and a record that differs only in it is another file.
{
    open( my $g, '<', "$pub/root.php" ) or die "open: $!";
    my @s   = stat($g);
    my $gen = Sahdev::Helper::_gen($g);
    # tmpfs (WSL's /tmp) has none, and never reuses inode numbers either; ext4 and xfs (a cPanel server's /home) have one.
    print "note: no inode generation numbers on this file system; the checks below use a stand-in number\n" if !defined $gen;
    my %now = ( path => 'public_html/root.php', dev => $s[0], ino => $s[1], gen => $gen // 7 );
    check( Sahdev::Helper::_same( {%now}, \%now ), 'the same file is the same' );
    check( !Sahdev::Helper::_same( { %now, gen => $now{gen} + 1 }, \%now ), 'same inode number, other generation: another file' );
    check( !Sahdev::Helper::_same( { %now, gen => undef }, \%now ), 'a record without a generation does not match a file with one' );
}

put( "$pub/old.php", 0, 0 );
$h->HANDBACK( $user, 'public_html/old.php' );
{
    open( my $in, '<', "$T/journal/$user.json" ) or die;
    local $/;
    my $records = JSON::PP::decode_json(<$in>);
    $_->{at} -= 49 * 3600 for @$records;
    open( my $out, '>', "$T/journal/$user.json" ) or die;
    print {$out} JSON::PP::encode_json($records);
}
refused( sub { $h->RESTORE( $user, 'public_html/old.php' ) }, qr/did not give/, 'no RESTORE after 48 hours' );

put( "$pub/s2.php", 0, 0 );
$h->HANDBACK( $user, 'public_html/s2.php' );
chmod( 04644, "$pub/s2.php" );
refused( sub { $h->RESTORE( $user, 'public_html/s2.php' ) }, qr/setuid or setgid/, 'RESTORE refuses a setuid file' );

put( "$T/journal/$user.json", 0, 0, 0600, 'not json' );
refused( sub { $h->HANDBACK( $user, 'public_html/suid' ) }, qr/root or nobody/, 'checks come before the record is read' );
put( "$pub/r3.php", 0, 0 );
refused( sub { $h->HANDBACK( $user, 'public_html/r3.php' ) }, qr/cannot be read; nothing was changed/, 'a damaged record stops a give-back' );
check( owner("$pub/r3.php") eq '0:0', 'nothing changed with a damaged record' );
unlink("$T/journal/$user.json");

# ---- 6. SELFTEST.
$r = $h->SELFTEST( $user, 'make' );
check( $r->{path} eq 'public_html/.sahdev-helper-test' && owner("$pub/.sahdev-helper-test") eq '0:0', 'SELFTEST make puts a root file in public_html' );
$h->HANDBACK( $user, $r->{path} );
check( owner("$pub/.sahdev-helper-test") eq "$uid:$gid", 'the test file is given back' );
$h->RESTORE( $user, $r->{path} );
check( owner("$pub/.sahdev-helper-test") eq '0:0', 'and taken back' );
$h->SELFTEST( $user, 'make' );
check( owner("$pub/.sahdev-helper-test") eq '0:0', 'SELFTEST make again replaces a test file left over' );
$h->SELFTEST( $user, 'clean' );
check( !-e "$pub/.sahdev-helper-test", 'SELFTEST clean removes it' );
symlink( "$T/outside/secret", "$pub/.sahdev-helper-test" );
refused( sub { $h->SELFTEST( $user, 'make' ) },  qr/in the way/, 'SELFTEST make with a link in the way' );
refused( sub { $h->SELFTEST( $user, 'clean' ) }, qr/in the way/, 'SELFTEST clean with a link in the way' );
check( owner("$T/outside/secret") eq '0:0' && -s "$T/outside/secret" == 7, 'the file behind the link is untouched' );
unlink("$pub/.sahdev-helper-test");
refused( sub { $h->SELFTEST( $user, 'other' ) }, qr/Unknown test step/, 'only make and clean' );
rename( $pub, "$home/public_html.real" );
symlink( "$T/outside", $pub );
refused( sub { $h->SELFTEST( $user, 'make' ) }, qr/no public_html folder/, 'a public_html that leads outside the home folder' );
check( !-e "$T/outside/.sahdev-helper-test", 'nothing was created outside' );
check( !grep( { $_ eq Cwd::abs_path("$T/outside") } Sahdev::Helper::_roots($acct) ), 'such a folder is no web folder' );
unlink($pub);
rename( "$home/public_html.real", $pub );

# ---- 7. PROCS and STOP.
my $child = fork();
die "fork: $!" if !defined $child;
if ( !$child ) {
    POSIX::setgid($gid);
    POSIX::setuid($uid);
    exec( 'sleep', '60' ) or POSIX::_exit(127);
}
select( undef, undef, undef, 0.5 );
my ($p) = grep { $_->{pid} == $child } @{ $h->PROCS($user)->{procs} };
check( $p && $p->{command} =~ /\Asleep 60/ && $p->{start} =~ /\A[0-9]+\z/, "PROCS lists the user's process" );
check( !grep( { $_->{pid} == 1 } @{ $h->PROCS($user)->{procs} } ), 'PROCS lists no process of another user' );
refused( sub { $h->STOP( $user, $child, 'x' ) },              qr/start time/,         'STOP needs the start time' );
refused( sub { $h->STOP( $user, $child, $p->{start} + 1 ) },  qr/another process/,    'STOP with another start time' );
refused( sub { $h->STOP( $user, 1, Sahdev::Helper::_proc(1)->{start} ) }, qr/own processes/, 'STOP of a root process' );
refused( sub { $h->STOP( $user, $$, 0 ) },                    qr/helper itself/,      'STOP of the helper' );
refused( sub { $h->STOP( $user, '1;2', 0 ) },                 qr/process number/,     'STOP with a bad number' );
$r = $h->STOP( $user, $child, $p->{start} );
check( $r->{stopped} eq 'TERM' && waitpid( $child, 0 ) == $child, 'STOP ends the user\'s process' );
refused( sub { $h->STOP( $user, $child, $p->{start} ) }, qr/No such process/, 'STOP of a process that is gone' );

# ---- 8. LOGS: only lines about this account.
mkdir "$T/logs";
put( "$T/logs/error_log", 0, 0, 0600, join "\n",
    "[Tue Dec 08 10:00:00 2026] [php:error] PHP Fatal error: x in $pub/index.php on line 3",
    "[Tue Dec 08 10:00:01 2026] [php:error] PHP Fatal error: y in /home/other/public_html/a.php on line 1",
    "[Tue Dec 08 10:00:02 2026] [security2:error] ModSecurity: Access denied with code 403 [hostname \"example.test\"] [uri \"/wp-login.php\"]",
    "[Tue Dec 08 10:00:03 2026] [security2:error] ModSecurity: Access denied with code 403 [hostname \"other.test\"]",
    "[Tue Dec 08 10:00:04 2026] [security2:error] ModSecurity: Access denied with code 403 [hostname \"xexample.test\"]",
    "[Tue Dec 08 10:00:05 2026] [core:error] AH00037: Symbolic link not allowed: $home/x/y\x07bell", '' );
symlink( "$T/logs/error_log", "$T/logs/error_link" );
put( "$T/lsws.log", 0, 0, 0600, join "\n",
    '2026-12-08 08:20:27.231578 [INFO] [123] [1.2.3.4:5678:HTTP2-1#APVH_example.test:443] File not found [x]',
    '2026-12-08 08:20:28.231578 [INFO] [123] [1.2.3.4:5678:HTTP2-1#APVH_other.test:443] File not found [y]',
    '2026-12-08 08:20:29.231578 [INFO] [123] [1.2.3.4:5678:HTTP2-1#APVH_example.test.evil:443] File not found [z]', '' );
my $logs = $h->LOGS($user);
my @texts = map { $_->{text} } @{ $logs->{lines} };
check( @texts == 4, 'LOGS keeps 4 lines, a log under two names read once (got ' . scalar(@texts) . ')' );
check( !grep( { /other|xexample|evil/ } @texts ), 'LOGS leaves out other accounts\' lines' );
check( $logs->{modsec} == 1, 'LOGS counts the ModSecurity line' );
check( !grep( { /\x07/ } @texts ), 'control characters are taken out' );
check( @{ $h->LOGS( $user, 1 )->{lines} } == 1, 'LOGS gives the newest lines asked for' );

# ---- 9. MAIL.
put( "$T/exim_mainlog", 0, 0, 0600, join "\n",
    "2026-12-08 10:00:00 1abc <= info\@example.test U=$user P=local S=123",
    '2026-12-08 10:00:01 1abc => someone@gmail.com <info@example.test> R=dkim_lookuphost T=dkim_remote_smtp',
    '2026-12-08 10:00:02 1abd <= x@other.test U=other P=local S=1',
    '2026-12-08 10:00:03 1abe => bob@example.testing R=x', '' );
my @mail = @{ $h->MAIL($user)->{lines} };
check( @mail == 2 && !grep( { /other\.test|testing/ } @mail ), 'MAIL keeps the account\'s two lines (got ' . scalar(@mail) . ')' );

# ---- 10. LIMITS.
check( $h->LIMITS($user)->{available} == 0, 'LIMITS without CloudLinux' );
put( "$T/lveinfo", 0, 0, 0755, "#!/bin/sh\necho \"args: \$*\"\n" );
my $lim = $h->LIMITS($user);
check( $lim->{available} == 1 && $lim->{text} =~ /\Aargs: --period 1d -u \Q$user\E\n\z/, 'LIMITS asks lveinfo about this user only' );
put( "$T/lveinfo", 0, 0, 0755, "#!/bin/sh\necho started\nsleep 20\n" );
local $at->{lve_seconds} = 1;
my $t0 = time;
$lim = $h->LIMITS($user);
check( time - $t0 <= 3 && $lim->{text} =~ /started/, 'LIMITS stops a program that takes too long' );

# ---- 11. ABOUT.
my $about = $h->ABOUT($user);
check( $about->{version} eq $Sahdev::Helper::VERSION && $about->{version} eq $Cpanel::API::SahdevHelper::VERSION, 'both parts have the same version' );
check( $about->{admin} eq Digest::SHA->new(256)->addfile("$repo/server-helper/Helper")->hexdigest, 'ABOUT gives the root program\'s fingerprint' );
check( $about->{uapi} eq Digest::SHA->new(256)->addfile("$repo/server-helper/SahdevHelper.pm")->hexdigest, 'ABOUT gives the UAPI module\'s fingerprint' );

# ---- 12. The UAPI module checks the username and passes on only the named arguments.
{

    package FakeArgs;
    sub new { my ( $c, %h ) = @_; return bless {%h}, $c }
    sub get { return $_[0]{ $_[1] } }

    package FakeResult;
    sub new       { return bless {}, shift }
    sub data      { $_[0]{data}  = $_[1]; return }
    sub raw_error { $_[0]{error} = $_[1]; return }
}
$Cpanel::user = $user;
$Cpanel::AdminBin::Call::ANSWER = { entry => 1 };
my $res = FakeResult->new;
check( Cpanel::API::SahdevHelper::owners( FakeArgs->new( user => $user, path => 'public_html/x', extra => 'no' ), $res ) == 1, 'owners passes' );
check( "@{ $Cpanel::AdminBin::Call::CALLS[-1] }" eq "Sahdev Helper OWNERS $user public_html/x" && $res->{data}{entry} == 1, 'owners calls OWNERS with the username and the path only' );
Cpanel::API::SahdevHelper::stop( FakeArgs->new( user => $user, pid => 12, start => 34 ), FakeResult->new );
check( "@{ $Cpanel::AdminBin::Call::CALLS[-1] }" eq "Sahdev Helper STOP $user 12 34", 'stop passes the number and the start time' );
my $calls = @Cpanel::AdminBin::Call::CALLS;
$res = FakeResult->new;
check( Cpanel::API::SahdevHelper::procs( FakeArgs->new( user => 'root' ), $res ) == 0 && $res->{error} =~ /own/, 'another username is refused before the root part' );
check( Cpanel::API::SahdevHelper::procs( FakeArgs->new(), FakeResult->new ) == 0, 'no username is refused' );
check( @Cpanel::AdminBin::Call::CALLS == $calls, 'refused calls never reach the root part' );
$Cpanel::AdminBin::Call::DIE = "No such user.\n";
$res = FakeResult->new;
check( Cpanel::API::SahdevHelper::procs( FakeArgs->new( user => $user ), $res ) == 0 && $res->{error} eq 'No such user.', 'the root part\'s refusal comes back as the error' );
$Cpanel::AdminBin::Call::DIE = undef;
Cpanel::API::SahdevHelper::update( FakeArgs->new( user => $user, manifest => 'm', admin => 'a', conf => 'c', uapi => 'u', path => 'no' ), FakeResult->new );
check( "@{ $Cpanel::AdminBin::Call::CALLS[-1] }" eq "Sahdev Helper UPDATE $user m a c u", 'update passes the manifest and the three files in order' );
Cpanel::API::SahdevHelper::uninstall( FakeArgs->new( user => $user, order => 'o' ), FakeResult->new );
check( "@{ $Cpanel::AdminBin::Call::CALLS[-1] }" eq "Sahdev Helper UNINSTALL $user o", 'uninstall passes the order only' );

# ---- 13. The Ed25519 check: RFC 8032 test 1, and a throwaway test key's signatures (never the release key).
{
    my $rfc_pub = pack( 'H*', 'd75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a' );
    my $rfc_sig = pack( 'H*', 'e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e065224901555fb8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b' );
    check( Sahdev::Helper::_ed25519_verify( $rfc_sig, '', $rfc_pub ), 'RFC 8032 test 1 verifies' );
    check( !Sahdev::Helper::_ed25519_verify( $rfc_sig, 'x', $rfc_pub ), 'another message does not' );
    my $pub = MIME::Base64::decode_base64('6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw=');
    my $sig = pack( 'H*', '3965a4858e0beb626c723e00b2ebefbac79b3dfb2e0129c20a4dab5d11aa8f2e1feb86ce3d423922969659dc680af2b46d0dbafa0ec05be0d833677b3061f309' );
    check( Sahdev::Helper::_ed25519_verify( $sig, 'r', $pub ), 'a signature made by sodium verifies' );
    for my $at_byte ( 0, 31, 32, 63 ) {
        my $bad = $sig;
        substr( $bad, $at_byte, 1 ) = chr( ord( substr( $bad, $at_byte, 1 ) ) ^ 0x01 );
        check( !Sahdev::Helper::_ed25519_verify( $bad, 'r', $pub ), "a signature with byte $at_byte changed does not" );
    }
    check( !Sahdev::Helper::_ed25519_verify( $sig, 'r', $rfc_pub ), 'another key does not' );
    check( !Sahdev::Helper::_ed25519_verify( substr( $sig, 0, 63 ), 'r', $pub ), 'a short signature does not' );
}

# ---- 14. UPDATE: only a newer helper the release key signed, checked by Perl, written next to its place and renamed.
# The manifests below are signed with the throwaway test key of section 13 (scratchpad helper_fixtures.php made them).
{
    my %tok = (
        good    => 'eyJraW5kIjoiaGVscGVyIiwidmVyc2lvbiI6IjkuMC4wIiwiZmlsZXMiOnsiSGVscGVyIjoiYzE3MTFjZDY0ZDE2OTY3NjJmMjQwNGM5NmIzNWFlOWZlNmJlZGI5OWRhM2NjZDQ4MmEwMThiYzg2MzNhYzYxYSIsIkhlbHBlci5jb25mIjoiN2JiYmY0NTM0ZWY0ZTdkMzAxNGMwODgyMGM1YjdmOGRiMDVmOWJmNDU0YjVlNzBmODFkNzA3ZTJjMzQ4NTVjMCIsIlNhaGRldkhlbHBlci5wbSI6ImI5YmVlZTlhNmFhNGEyMTU1ZDk2MTZjNjI1OWJjMjQ3YjMyNjk2ODA4YzZmNzBjYmMxMGE3N2QxMjJhY2QzNjcifX0.9ZmarduamDr0pkq6g6tDehdlGDDphEGmNWNWJ4_X3-ECw4qowoAA9hgBD9ZTzeD4c6D3tbxUMjWpEykuV3HXCw',
        old     => 'eyJraW5kIjoiaGVscGVyIiwidmVyc2lvbiI6IjEuMC4wIiwiZmlsZXMiOnsiSGVscGVyIjoiYzE3MTFjZDY0ZDE2OTY3NjJmMjQwNGM5NmIzNWFlOWZlNmJlZGI5OWRhM2NjZDQ4MmEwMThiYzg2MzNhYzYxYSIsIkhlbHBlci5jb25mIjoiN2JiYmY0NTM0ZWY0ZTdkMzAxNGMwODgyMGM1YjdmOGRiMDVmOWJmNDU0YjVlNzBmODFkNzA3ZTJjMzQ4NTVjMCIsIlNhaGRldkhlbHBlci5wbSI6ImI5YmVlZTlhNmFhNGEyMTU1ZDk2MTZjNjI1OWJjMjQ3YjMyNjk2ODA4YzZmNzBjYmMxMGE3N2QxMjJhY2QzNjcifX0.aZuuKfNA4M2xDv3ykw1vHAu3vsAnaURU7DeljGffdxFMSwWJoqx8txEtJq_yJS2ZzK9cF89Nh2oGfGx1biGeCQ',
        broken  => 'eyJraW5kIjoiaGVscGVyIiwidmVyc2lvbiI6IjkuMC4xIiwiZmlsZXMiOnsiSGVscGVyIjoiZDhlY2JmZDNiZWU5MzRiZTMxODA2NjRkZjBlMDk3ODI2NjI2MzhlY2UzM2Y2YzgxNmJmYjdhNTZmODAyYzIwNSIsIkhlbHBlci5jb25mIjoiN2JiYmY0NTM0ZWY0ZTdkMzAxNGMwODgyMGM1YjdmOGRiMDVmOWJmNDU0YjVlNzBmODFkNzA3ZTJjMzQ4NTVjMCIsIlNhaGRldkhlbHBlci5wbSI6ImI5YmVlZTlhNmFhNGEyMTU1ZDk2MTZjNjI1OWJjMjQ3YjMyNjk2ODA4YzZmNzBjYmMxMGE3N2QxMjJhY2QzNjcifX0.eg7gzA_ciLwoHj7Nv_5ZbusZudbbFFZtE-5kPRkhL2nsN1MkoheKmxIq4-zHmyD1Yzv_8JiTiHiMrqpeTH0mBg',
        release => 'eyJ2ZXJzaW9uIjoiOS4wLjAiLCJzaGEyNTYiOiJhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhIiwic2l6ZSI6MSwibWluX3BocCI6IjcuNCJ9.xaExqJa8kUvJszSaQ-Jsf_1jbuSLueP5WQYUcVQGPh5-TzGtB2oq43zXBAJGr_jyFDLoc3M_OMPXcjkep0ATCA',
    );
    my %new = (
        helper => "package Sahdev::Helper;\nour \$VERSION = '9.0.0';\n1;\n",
        conf   => "mode=full\n",
        uapi   => "package Cpanel::API::SahdevHelper;\nour \$VERSION = '9.0.0';\n1;\n",
        broken => "package Sahdev::Helper;\nsub {\n",
    );
    my $pack = sub { my $gz; IO::Compress::Gzip::gzip( \$_[0] => \$gz ) or die; return MIME::Base64::encode_base64( $gz, '' ) };
    local $Sahdev::Helper::RELEASE_KEY = '6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw=';
    mkdir "$T/admin";
    mkdir "$T/api";
    local $at->{admin_bin}  = "$T/admin/Helper";
    local $at->{admin_conf} = "$T/admin/Helper.conf";
    local $at->{uapi}       = "$T/api/SahdevHelper.pm";
    local $at->{perl_inc}   = "$repo/scratch/perl-stubs";
    put( $at->{admin_bin},  0, 0, 0700, "old helper\n" );
    put( $at->{admin_conf}, 0, 0, 0644, "mode=full\n" );
    put( $at->{uapi},       0, 0, 0644, "old uapi\n" );
    my $read = sub { open( my $f, '<', $_[0] ) or return ''; local $/; return scalar <$f> };
    my $same = sub {
        return $read->( $at->{admin_bin} ) eq "old helper\n" && $read->( $at->{uapi} ) eq "old uapi\n"
          && !grep { -e "$_.sahdev-new" } ( $at->{admin_bin}, $at->{uapi}, $at->{admin_conf} );
    };
    my @files = ( $pack->( $new{helper} ), $pack->( $new{conf} ), $pack->( $new{uapi} ) );
    refused( sub { $h->UPDATE( $user, 'nonsense', @files ) }, qr/no signed manifest/, 'an update without a signed manifest' );
    ( my $forged = $tok{good} ) =~ s/\.(.)/'.' . ( $1 eq 'A' ? 'B' : 'A' )/e;
    refused( sub { $h->UPDATE( $user, $forged, @files ) }, qr/not signed with the Sahdev release key/, 'a manifest with another signature' );
    {
        local $Sahdev::Helper::RELEASE_KEY = MIME::Base64::encode_base64( pack( 'H*', 'd75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a' ), '' );
        refused( sub { $h->UPDATE( $user, $tok{good}, @files ) }, qr/not signed with the Sahdev release key/, 'a manifest signed with a key that is not the release key' );
    }
    refused( sub { $h->UPDATE( $user, $tok{release}, @files ) }, qr/cannot be read/, 'a connector release manifest is not a helper manifest' );
    refused( sub { $h->UPDATE( $user, $tok{old}, @files ) }, qr/Only a newer helper/, 'an older or equal helper is refused' );
    refused( sub { $h->UPDATE( $user, $tok{good}, $pack->("something else\n"), @files[ 1, 2 ] ) }, qr/not the one the release signed/, 'a file the manifest does not name' );
    refused( sub { $h->UPDATE( $user, $tok{good}, 'not base64 !', @files[ 1, 2 ] ) }, qr/not the one the release signed/, 'a file that is not gzip in base64' );
    refused( sub { $h->UPDATE( $user, $tok{broken}, $pack->( $new{broken} ), @files[ 1, 2 ] ) }, qr/Perl does not accept/, 'a helper Perl does not accept is never put in place' );
    check( $same->(), 'after every refusal the old files are there and no new file is left behind' );
    {
        local $Cpanel::AdminBin::Script::Call::CALLER = 'someoneelse';
        refused( sub { $h->UPDATE( $user, $tok{good}, @files ) }, qr/own user/, 'the fence holds for UPDATE too' );
    }
    my $r = $h->UPDATE( $user, $tok{good}, @files );
    check( $r->{version} eq '9.0.0' && $r->{was} eq $Sahdev::Helper::VERSION, 'the update says the new and the old version' );
    check( $read->( $at->{admin_bin} ) eq $new{helper} && $read->( $at->{admin_conf} ) eq $new{conf} && $read->( $at->{uapi} ) eq $new{uapi}, 'all three files are the signed ones' );
    check( ( ( lstat( $at->{admin_bin} ) )[2] & 07777 ) == 0700 && ( ( lstat( $at->{uapi} ) )[2] & 07777 ) == 0644 && owner( $at->{admin_bin} ) eq '0:0', 'with the modes and owner install.sh gives' );
}

# ---- 15. UNINSTALL: only an order made with the owner key WHMCS brought at install, once, within the hour.
{
    mkdir "$T/admin2";
    local $at->{admin_bin}  = "$T/admin2/Helper";
    local $at->{admin_conf} = "$T/admin2/Helper.conf";
    local $at->{uapi}       = "$T/admin2/SahdevHelper.pm";
    put( $_, 0, 0, 0644 ) for ( $at->{admin_bin}, $at->{admin_conf}, $at->{uapi} );
    mkdir $at->{journal};
    my $key   = '11' x 32;
    my $order = sub {
        my ( $nonce, $exp, $k ) = @_;
        return "$nonce.$exp." . Digest::SHA::hmac_sha256_hex( "uninstall:$nonce:$exp", pack( 'H*', defined $k ? $k : $key ) );
    };
    check( !$h->ABOUT($user)->{owner}, 'ABOUT: no owner key on a helper installed by hand' );
    refused( sub { $h->UNINSTALL( $user, $order->( 1, time + 60 ) ) }, qr/installed by hand/, 'without an owner key the helper is removed by hand only' );
    put( "$at->{journal}/owner.key", 0, 0, 0600, "$key\n" );
    check( $h->ABOUT($user)->{owner} == 1, 'ABOUT: the owner key is there' );
    refused( sub { $h->UNINSTALL( $user, 'nonsense' ) }, qr/Not a remove order/, 'not an order' );
    refused( sub { $h->UNINSTALL( $user, $order->( 2, time + 60, '22' x 32 ) ) }, qr/not signed by the WHMCS/, 'an order made with another key' );
    refused( sub { $h->UNINSTALL( $user, $order->( 3, time - 1 ) ) }, qr/expired/, 'an expired order' );
    refused( sub { $h->UNINSTALL( $user, $order->( 4, time + 7200 ) ) }, qr/expired/, 'an order for more than an hour' );
    put( "$at->{journal}/owner.nonce", 0, 0, 0600, "50\n" );
    refused( sub { $h->UNINSTALL( $user, $order->( 50, time + 60 ) ) }, qr/used already/, 'an order used before' );
    {
        local $Cpanel::AdminBin::Script::Call::CALLER = 'someoneelse';
        refused( sub { $h->UNINSTALL( $user, $order->( 51, time + 60 ) ) }, qr/own user/, 'the fence holds for UNINSTALL too' );
    }
    check( -f $at->{admin_bin} && -f $at->{uapi}, 'nothing was removed by a refused order' );
    my $r = $h->UNINSTALL( $user, $order->( 51, time + 60 ) );
    check( $r->{removed} && !-e $at->{admin_bin} && !-e $at->{admin_conf} && !-e $at->{uapi} && !-e $at->{journal} && !-e "$T/admin2", 'a right order removes the helper and its records' );
}

if ($failed) {
    print "FAILED: $failed of $n root helper checks\n";
    exit 1;
}
print "PASS: root helper, $n checks\n";
