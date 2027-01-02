# Run in a child scope. Only the current process PATH should change in this shell.
& {
    $ErrorActionPreference = 'Stop'
    $ProgressPreference = 'SilentlyContinue'
    $url = 'https://xmuxcpc.cn/tools/submit/xmu-submit-windows-x64.zip'
    $zipHash = '{{zip_sha256}}'
    $exeHash = '{{exe_sha256}}'
    $version = 'XMUOJ submit {{version}}'
    if ([Environment]::OSVersion.Platform -ne [PlatformID]::Win32NT -or
        -not [Environment]::Is64BitOperatingSystem -or !$env:LOCALAPPDATA) {
        throw 'Windows x64 is required.'
    }
    $base = Join-Path $env:LOCALAPPDATA 'XMU-Submit'
    $bin = Join-Path $base 'bin'
    $target = Join-Path $bin 'submit.exe'
    $owner = Join-Path $bin '.xmu-submit'
    foreach ($command in @(Get-Command submit -All -ErrorAction SilentlyContinue)) {
        if ($command.CommandType -ne 'Application' -or $command.Path -ne $target) {
            $conflict = if ($command.Path) { $command.Path } else { $command.Name }
            throw "Another submit command already exists ($conflict). No changes made."
        }
    }
    foreach ($path in @($base, $bin, $target, $owner)) {
        if ((Test-Path -LiteralPath $path) -and ((Get-Item -LiteralPath $path -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw "Unexpected link in the installation path ($path)."
        }
    }
    if ((Test-Path -LiteralPath $target) -or (Test-Path -LiteralPath $owner)) {
        if (!(Test-Path -LiteralPath $target -PathType Leaf) -or !(Test-Path -LiteralPath $owner -PathType Leaf) -or
            (Get-Content -LiteralPath $owner -TotalCount 1) -ne ('xmu-submit ' + (Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash)) {
            throw 'Unrecognized submit installation. No changes made.'
        }
    }
    $tmp = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
    $name = 'xmu-submit-' + [Guid]::NewGuid().ToString('N')
    $work = Join-Path $tmp $name
    $null = New-Item -ItemType Directory -Path $work
    $oldPath = $env:Path
    try {
        $archive = Join-Path $work 'submit.zip'
        Invoke-WebRequest -UseBasicParsing -Uri $url -OutFile $archive -MaximumRedirection 0 -TimeoutSec 90
        if ((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash -ne $zipHash) {
            throw 'Download verification failed. No changes made.'
        }
        Expand-Archive -LiteralPath $archive -DestinationPath $work
        $setup = Join-Path $work 'xmu-submit-windows-x64\submit.exe'
        if ((Get-FileHash -LiteralPath $setup -Algorithm SHA256).Hash -ne $exeHash) {
            throw 'Executable verification failed. No changes made.'
        }
        $check = & $setup --version
        if ($LASTEXITCODE -ne 0 -or $check -ne $version) { throw 'Unexpected submit version.' }
        $null = & $setup --install-user
        if ($LASTEXITCODE -ne 0) { throw 'Installation failed.' }
        if ((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash -ne $exeHash) {
            throw 'Installed executable verification failed.'
        }
        if (($env:Path -split ';') -notcontains $bin) {
            $env:Path = if ($env:Path) { $env:Path + ';' + $bin } else { $bin }
        }
        $found = Get-Command submit
        if ($found.CommandType -ne 'Application' -or $found.Path -ne $target) {
            throw 'Unable to activate submit in this shell.'
        }
        $check = & $target --version
        if ($LASTEXITCODE -ne 0 -or $check -ne $version) { throw 'Version check failed.' }
        Write-Output "$version  |  submit --help"
    } catch {
        $env:Path = $oldPath
        throw
    } finally {
        $item = Get-Item -LiteralPath $work -Force -ErrorAction SilentlyContinue
        if ($item -and $item.FullName -eq [IO.Path]::GetFullPath((Join-Path $tmp $name)) -and
            !($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            Remove-Item -LiteralPath $item.FullName -Recurse -Force -ErrorAction SilentlyContinue
        }
    }
}
