<#
  Which local port the launcher guards, tunnels to and hands the channel server.

  Runs the REAL Get-SettingsEnv and Resolve-LocalPort, lifted out of ..\bin\start-claude.ps1 by the
  parser (the launcher itself is not run: it would open an ssh tunnel), against a scratch profile.

  Run: powershell -NoProfile -File <this> (or pwsh, on any OS).
  Exits 0 when every case passes, 1 otherwise.
#>
$ErrorActionPreference = 'Stop'

$launcher = Join-Path $PSScriptRoot '..\bin\start-claude.ps1'
$tokens = $null; $errors = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile((Resolve-Path $launcher).Path, [ref]$tokens, [ref]$errors)
if ($errors) { throw "start-claude.ps1 does not parse: $($errors[0].Message)" }
foreach ($name in @('Get-SettingsEnv', 'Resolve-LocalPort')) {
  $fn = $ast.Find({ param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq $name }, $true)
  if (-not $fn) { throw "start-claude.ps1 defines no function $name" }
  . ([scriptblock]::Create($fn.Extent.Text))
}

$base = if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [IO.Path]::GetTempPath() }
$env:USERPROFILE = Join-Path $base ('awb-port-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Path (Join-Path $env:USERPROFILE '.claude') -Force | Out-Null
$settings = Join-Path (Join-Path $env:USERPROFILE '.claude') 'settings.local.json'

$with = '{"env":{"BRIDGE_CHANNEL_PORT":"8793"}}'
$cases = @(
  @{ Name = 'nothing set'; Want = 8790 }
  @{ Name = 'BRIDGE_CHANNEL_PORT in the environment'; Bridge = '8792'; Want = 8792 }
  @{ Name = 'BRIDGE_CHANNEL_PORT in settings.local.json'; Settings = $with; Want = 8793 }
  @{ Name = 'the environment before settings.local.json'; Bridge = '8792'; Settings = $with; Want = 8792 }
  @{ Name = 'LOCAL_PORT before both'; Local = '8791'; Bridge = '8792'; Settings = $with; Want = 8791 }
  @{ Name = 'settings.local.json with no port'; Settings = '{"env":{"COORD_AGENT":"impl"}}'; Want = 8790 }
  @{ Name = 'settings.local.json with no env'; Settings = '{}'; Want = 8790 }
  @{ Name = 'settings.local.json that is not JSON'; Settings = '{"env": sample-secret'; Want = 8790; Warns = $true }
)

$failures = @()
foreach ($c in $cases) {
  $env:LOCAL_PORT = $c.Local
  $env:BRIDGE_CHANNEL_PORT = $c.Bridge
  Remove-Item -LiteralPath $settings -ErrorAction SilentlyContinue
  if ($c.Settings) { Set-Content -LiteralPath $settings -Encoding UTF8 -Value $c.Settings }
  try { $out = @(Resolve-LocalPort 3>&1) } catch { $out = @("an error: $($_.Exception.Message)") }
  $warnings = @($out | Where-Object { $_ -is [System.Management.Automation.WarningRecord] })
  $got = @($out | Where-Object { $_ -isnot [System.Management.Automation.WarningRecord] })
  if ($got.Count -ne 1 -or $got[0] -ne $c.Want) { $failures += "$($c.Name): got [$got], want [$($c.Want)]" }
  if ([bool]$warnings.Count -ne [bool]$c.Warns) { $failures += "$($c.Name): $($warnings.Count) warning(s)" }
  if ("$warnings" -match 'sample-secret') { $failures += "$($c.Name): the warning quotes the file" }
}

Remove-Item -LiteralPath $env:USERPROFILE -Recurse -Force -ErrorAction SilentlyContinue
if ($failures) { $failures | ForEach-Object { Write-Host "FAIL: $_" }; exit 1 }
Write-Host "all $($cases.Count) cases pass under $($PSVersionTable.PSEdition) $($PSVersionTable.PSVersion)"
exit 0
