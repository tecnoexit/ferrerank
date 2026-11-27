@echo off
setlocal EnableExtensions
cd /d "%~dp0"
set "ROOT=%~dp0"
echo Cerrando procesos de FerreRank iniciados desde esta unidad...
powershell -NoProfile -ExecutionPolicy Bypass -Command "Get-CimInstance Win32_Process | Where-Object { ($_.Name -eq 'llama-server.exe' -or $_.Name -eq 'php.exe') -and $_.ExecutablePath -like \"$env:ROOT*\" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force; Write-Host ('  detenido: ' + $_.Name + ' (PID ' + $_.ProcessId + ')') }"
echo Listo.
if "%FERRERANK_NO_PAUSE%"=="" pause
exit /b 0
