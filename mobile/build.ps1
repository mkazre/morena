# Builds the Morena app in Expo's cloud (EAS Build).
#   .\mobile\build.ps1                     -> Android test APK (install directly on phones)
#   .\mobile\build.ps1 -Profile production -> Play Store bundle (.aab)
#   .\mobile\build.ps1 -Platform ios       -> needs an Apple Developer account (EAS will ask for it)
#
# Needs an Expo access token in the EXPO_TOKEN environment variable (expo.dev -> Account settings ->
# Access tokens). It is never written to a file:   $env:EXPO_TOKEN = "paste-token-here"
#
# Why the copy: EAS uploads the whole Git repository, and the Laravel backend's storage symlink can't be
# recreated on Windows. Building from a copy of just this folder (packages linked, not copied) avoids that.
param(
  [ValidateSet('preview', 'production')] [string]$Profile = 'preview',
  [ValidateSet('android', 'ios', 'all')] [string]$Platform = 'android'
)
$ErrorActionPreference = 'Stop'
if (-not $env:EXPO_TOKEN) { throw 'Set $env:EXPO_TOKEN first (expo.dev -> Account settings -> Access tokens).' }

$src = $PSScriptRoot
$stage = Join-Path $env:TEMP 'morena-mobile-build'
if (Test-Path $stage) { cmd /c rmdir /s /q "`"$stage`"" | Out-Null }
New-Item -ItemType Directory $stage | Out-Null
robocopy $src $stage /E /NFL /NDL /NJH /NJS /NP /XD node_modules .expo dist .claude android ios | Out-Null
if ($LASTEXITCODE -ge 8) { throw "copy failed ($LASTEXITCODE)" }
cmd /c mklink /J "`"$stage\node_modules`"" "`"$src\node_modules`"" | Out-Null

Push-Location $stage
try {
  $env:EAS_NO_VCS = '1'
  npx --yes eas-cli@latest build --platform $Platform --profile $Profile --non-interactive --no-wait
} finally {
  Pop-Location
}
Write-Host "Started. Follow progress at https://expo.dev/accounts/khuphukiles-team/projects/morena-crm/builds"
