# sodium_compat (subset)

Unmodified files from https://github.com/paragonie/sodium_compat, tag v1.25.2 (commit 04ba50f2a4990e1f337e747e3846f69fe238c9fa), ISC license (see LICENSE).

Only what `ParagonIE_Sodium_Core_Ed25519::verify_detached()` loads on 64-bit PHP is kept. `SahdevCloud\Lib\Cloud\Signature` uses it to check license tokens and release signatures on servers without the PHP sodium extension. With sodium installed, these files are never loaded.

To update: copy the same files from a newer v1.x tag and run `php scratch/test_connector_updater.php`.
