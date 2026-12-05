# Creates the Sahdev release signing key once (Ed25519), for the connector's Update button.
#
#   powershell -ExecutionPolicy Bypass -File scripts\new-release-signing-key.ps1
#
# - Saves the secret key to Documents\Sahdev release key\release-signing.key (keep a copy offline).
# - Stores it as the GitHub secret SAHDEV_RELEASE_SIGNING_KEY on thekugelblitz/sahdev-connector (gh must be signed in).
# - Prints only the PUBLIC key, which goes into lib/Cloud/ConnectorUpdater.php (RELEASE_KEY).
# The secret key is never printed. Refuses to run if the key file already exists: a new key means every
# install must be updated by hand once, because they trust only the key built into them.
$ErrorActionPreference = 'Stop'
$dir = Join-Path ([Environment]::GetFolderPath('MyDocuments')) 'Sahdev release key'
$file = Join-Path $dir 'release-signing.key'
if (Test-Path $file) {
    Write-Host "A release key already exists: $file. Not replacing it." -ForegroundColor Yellow
    exit 1
}
$secret = php -d extension=sodium -r 'echo base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));'
if ($LASTEXITCODE -ne 0 -or $secret.Length -ne 88) { throw 'PHP with sodium is needed to create the key.' }
New-Item -ItemType Directory -Force -Path $dir | Out-Null
Set-Content -Path $file -Value $secret -NoNewline -Encoding ascii
$secret | gh secret set SAHDEV_RELEASE_SIGNING_KEY -R thekugelblitz/sahdev-connector
if ($LASTEXITCODE -ne 0) { throw "gh could not set the secret. The key is saved in $file; set it with: Get-Content '$file' | gh secret set SAHDEV_RELEASE_SIGNING_KEY -R thekugelblitz/sahdev-connector" }
$public = $secret | php -d extension=sodium -r 'echo base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode(trim(stream_get_contents(STDIN)))));'
Remove-Variable secret
Write-Host "Saved: $file (back it up somewhere offline)."
Write-Host "GitHub secret SAHDEV_RELEASE_SIGNING_KEY is set."
Write-Host "Public key (paste into ConnectorUpdater::RELEASE_KEY):"
Write-Host $public
