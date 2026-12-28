$ErrorActionPreference = 'Stop'
$project = Split-Path -LiteralPath $PSScriptRoot
Set-Location -LiteralPath $project
$node = (Get-Command node.exe -CommandType Application | Select-Object -First 1).Source

# Prefer active physical XMU campus adapters (DNS 210.34.0.14 / 210.34.0.18), fallback to any active physical adapter.
$xmuDns = @(Get-DnsClientServerAddress -AddressFamily IPv4 | Where-Object {
    ($_.ServerAddresses -contains '210.34.0.14') -or ($_.ServerAddresses -contains '210.34.0.18')
})
$physUp = @(Get-NetAdapter -Physical | Where-Object { $_.Status -eq 'Up' })
$preferredIf = @($physUp | Where-Object { $_.ifIndex -in $xmuDns.InterfaceIndex })
if ($preferredIf.Count -eq 0) { $preferredIf = $physUp }
$ifIndexes = @($preferredIf.ifIndex)

$ipv4List = @(Get-NetIPAddress -AddressFamily IPv4 -AddressState Preferred -ErrorAction SilentlyContinue | Where-Object {
    ($ifIndexes.Count -eq 0 -or $_.InterfaceIndex -in $ifIndexes) -and
    $_.IPAddress -notlike '127.*' -and $_.IPAddress -notlike '169.254.*' -and
    -not $_.SkipAsSource
} | Sort-Object @{Expression={ $_.PrefixOrigin -ne 'Manual' }} | Select-Object -ExpandProperty IPAddress -Unique)

$ipv6List = @(Get-NetIPAddress -AddressFamily IPv6 -AddressState Preferred -ErrorAction SilentlyContinue | Where-Object {
    ($ifIndexes.Count -eq 0 -or $_.InterfaceIndex -in $ifIndexes) -and
    $_.IPAddress -match '^[23][0-9a-fA-F]{3}:' -and
    -not $_.SkipAsSource
} | Sort-Object @{Expression={ $_.SuffixOrigin -eq 'Random' }} | Select-Object -ExpandProperty IPAddress -Unique)

if ($ipv4List.Count -eq 0 -and $ipv6List.Count -eq 0) {
    throw 'No active IPv4 or global IPv6 interface found.'
}
$primaryIp = if ($ipv4List.Count -gt 0) { $ipv4List[0] } else { $ipv6List[0] }

$runtime = Join-Path $project 'runtime'
$marker = Join-Path $runtime 'lan.pid'

# Stop previous lan-bridge.cjs instance managed by runtime/lan.pid before restarting.
if (Test-Path -LiteralPath $marker) {
    $oldPid = (Get-Content -LiteralPath $marker -Raw).Trim()
    Remove-Item -LiteralPath $marker -Force -ErrorAction SilentlyContinue
    if ($oldPid -match '^\d+$') {
        for ($i = 0; $i -lt 30; $i++) {
            if (-not (Get-Process -Id ([int]$oldPid) -ErrorAction SilentlyContinue)) { break }
            Start-Sleep -Milliseconds 150
        }
    }
}

$conflict = Get-NetTCPConnection -State Listen -LocalPort 80 -ErrorAction SilentlyContinue | Select-Object -First 1
if ($conflict) {
    $procName = (Get-Process -Id $conflict.OwningProcess -ErrorAction SilentlyContinue).ProcessName
    throw "Port 80 is already in use by $procName (PID $($conflict.OwningProcess))."
}

wsl.exe -d Ubuntu-24.04 --exec /bin/bash ./scripts/start.sh
if ($LASTEXITCODE) { throw 'DOMserver failed to start.' }
wsl.exe -d Ubuntu-24.04 --exec /bin/bash ./scripts/lan.sh start $primaryIp
if ($LASTEXITCODE) { throw 'Public/Campus web backend failed to start.' }

[void][IO.Directory]::CreateDirectory($runtime)
$bridge = Start-Process -FilePath $node -WorkingDirectory $project -ArgumentList @('scripts/lan-bridge.cjs', '80', '8080') -WindowStyle Hidden -PassThru

$probeUrl = if ($ipv4List.Count -gt 0) { "http://$($ipv4List[0])/" } else { "http://[$($ipv6List[0])]/" }
$ok = $false
for ($i = 0; $i -lt 25; $i++) {
    if ($bridge.HasExited) { throw 'lan-bridge exited unexpectedly. See runtime/lan-error.log.' }
    $status = curl.exe --noproxy '*' --max-time 4 -s -o NUL -w '%{http_code}' $probeUrl
    if ($status -eq '200') { $ok = $true; break }
    Start-Sleep -Milliseconds 300
}
if (-not $ok) { throw 'DOMjudge endpoint did not respond.' }

$listeners = @(Get-NetTCPConnection -State Listen -OwningProcess $bridge.Id -ErrorAction SilentlyContinue)
Write-Host 'XMU Judge uses HTTP on all bound interfaces. Use dedicated training accounts.'
Write-Host 'Use the local admin URL http://127.0.0.1:3188/jury'
foreach ($listener in $listeners) {
    $port = $listener.LocalPort
    $suffix = if ($port -eq 80) { '/' } else { ":$port/" }
    if ($listener.LocalAddress -eq '0.0.0.0') {
        foreach ($ip4 in $ipv4List) { Write-Host "  IPv4 ($port)  http://$ip4$suffix" }
    } elseif ($listener.LocalAddress -eq '::') {
        foreach ($ip6 in $ipv6List) { Write-Host "  IPv6 ($port)  http://[$ip6]$suffix" }
    }
}
if ($listeners.Count -eq 0) { Write-Host "Verified address  $probeUrl" }
