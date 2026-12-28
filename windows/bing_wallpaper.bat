@echo off
chcp 65001 >nul
setlocal EnableExtensions

set "PATH=%SystemRoot%\System32;%SystemRoot%\System32\WindowsPowerShell\v1.0;%PATH%"
set "WP_URL=https://bing.1949-10-01.top/?q=4k"

set "SILENT=0"
if /i "%~1"=="/silent" set "SILENT=1"
if /i "%~1"=="--silent" set "SILENT=1"
if /i "%~1"=="-silent" set "SILENT=1"

if "%SILENT%"=="0" (
    title Win10 每日必应壁纸自动更换
    echo ============================================
    echo   Win10 每日必应壁纸自动更换 ^(BAT版^)
    echo ============================================
    echo.
)

set "SAVE_DIR=%LOCALAPPDATA%\BingWallpaper"
if not defined LOCALAPPDATA set "SAVE_DIR=%USERPROFILE%\BingWallpaper"
if not exist "%SAVE_DIR%" mkdir "%SAVE_DIR%" >nul 2>&1
if not exist "%SAVE_DIR%" (
    set "ERR_MSG=无法创建保存目录"
    goto :FAIL
)

set "TS="
for /f "usebackq delims=" %%i in (`powershell.exe -NoProfile -Command "Get-Date -Format yyyyMMdd_HHmmss" 2^>nul`) do set "TS=%%i"
if not defined TS set "TS=%RANDOM%_%RANDOM%"

set "WP_PATH=%SAVE_DIR%\bing_%TS%.jpg"
set "PS_DL=%TEMP%\bing_dl_%RANDOM%_%RANDOM%.ps1"
set "PS_SET=%TEMP%\bing_set_%RANDOM%_%RANDOM%.ps1"

if "%SILENT%"=="0" echo [1/3] 正在从 %WP_URL% 获取最新必应壁纸...

where curl.exe >nul 2>&1
if errorlevel 1 goto :PS_DOWNLOAD

curl.exe -fsSL --ssl-no-revoke --connect-timeout 15 --max-time 60 -A "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36" -o "%WP_PATH%" "%WP_URL%"
if not errorlevel 1 if exist "%WP_PATH%" goto :VERIFY_AND_SET

if "%SILENT%"=="0" echo [提示] curl 下载失败，正在切换 PowerShell 重试...

:PS_DOWNLOAD
> "%PS_DL%" echo $ErrorActionPreference = 'Stop'
>>"%PS_DL%" echo try { [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor 3072 -bor 12288 } catch { [Net.ServicePointManager]::SecurityProtocol = 3072 }
>>"%PS_DL%" echo $headers = @{ 'User-Agent' = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36' }
>>"%PS_DL%" echo Invoke-WebRequest -Uri $env:WP_URL -OutFile $env:WP_PATH -UseBasicParsing -MaximumRedirection 10 -TimeoutSec 60 -Headers $headers

powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%PS_DL%"
set "DL_ERR=%errorlevel%"
del /f /q "%PS_DL%" >nul 2>&1
if not "%DL_ERR%"=="0" (
    set "ERR_MSG=下载壁纸失败，请检查网络连接或 URL 是否可访问。"
    goto :FAIL
)

:VERIFY_AND_SET
if "%SILENT%"=="0" echo [2/3] 正在校验图片并调用 Windows API 设置壁纸...

> "%PS_SET%" echo $ErrorActionPreference = 'Stop'
>>"%PS_SET%" echo $p = $env:WP_PATH
>>"%PS_SET%" echo if (-not (Test-Path -LiteralPath $p)) { throw "File not found: $p" }
>>"%PS_SET%" echo $bytes = [IO.File]::ReadAllBytes($p)
>>"%PS_SET%" echo if ($bytes.Length -lt 10240) { throw "Downloaded file too small ($($bytes.Length) bytes), may not be an image." }
>>"%PS_SET%" echo $isJpg = ($bytes[0] -eq 0xFF) -and ($bytes[1] -eq 0xD8) -and ($bytes[2] -eq 0xFF)
>>"%PS_SET%" echo $isPng = ($bytes[0] -eq 0x89) -and ($bytes[1] -eq 0x50) -and ($bytes[2] -eq 0x4E) -and ($bytes[3] -eq 0x47)
>>"%PS_SET%" echo $isBmp = ($bytes[0] -eq 0x42) -and ($bytes[1] -eq 0x4D)
>>"%PS_SET%" echo if (-not ($isJpg -or $isPng -or $isBmp)) { throw "Downloaded content is not a valid JPEG/PNG/BMP image." }
>>"%PS_SET%" echo Set-ItemProperty -Path 'HKCU:\Control Panel\Desktop' -Name WallpaperStyle -Value '10'
>>"%PS_SET%" echo Set-ItemProperty -Path 'HKCU:\Control Panel\Desktop' -Name TileWallpaper -Value '0'
>>"%PS_SET%" echo $null = New-ItemProperty -Path 'HKCU:\Control Panel\Desktop' -Name JPEGImportQuality -Value 100 -PropertyType DWord -Force
>>"%PS_SET%" echo Add-Type -Namespace 'BingWP' -Name 'Win32' -MemberDefinition '[DllImport("user32.dll", CharSet=CharSet.Unicode, SetLastError=true)] public static extern bool SystemParametersInfo(int uAction, int uParam, string lpvParam, int fuWinIni);'
>>"%PS_SET%" echo $ok = [BingWP.Win32]::SystemParametersInfo(20, 0, $p, 3)
>>"%PS_SET%" echo if (-not $ok) { throw "SystemParametersInfo failed, Win32Error=$([Runtime.InteropServices.Marshal]::GetLastWin32Error())" }

powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%PS_SET%"
set "SET_ERR=%errorlevel%"
del /f /q "%PS_SET%" >nul 2>&1
if not "%SET_ERR%"=="0" (
    del /f /q "%WP_PATH%" >nul 2>&1
    set "ERR_MSG=图片校验或设置壁纸失败，请查看上方报错信息。"
    goto :FAIL
)

if "%SILENT%"=="0" echo [3/3] 正在清理旧壁纸缓存...
for %%F in ("%SAVE_DIR%\bing_*.jpg") do (
    if /i not "%%~nxF"=="bing_%TS%.jpg" del /f /q "%%~fF" >nul 2>&1
)

if "%SILENT%"=="1" exit /b 0
echo.
echo [成功] 桌面壁纸已更新！
echo 保存位置: %WP_PATH%
exit /b 0

:FAIL
if "%SILENT%"=="1" exit /b 1
echo.
echo [失败] %ERR_MSG%
echo 窗口将在 5 秒后自动关闭...
timeout /t 5 /nobreak >nul 2>&1
exit /b 1
