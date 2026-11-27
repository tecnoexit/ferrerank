@echo off
setlocal EnableExtensions
cd /d "%~dp0"

set "ROOT=%~dp0"
set "PHP=%ROOT%php\php.exe"
set "PHPINI=%ROOT%php\php.ini"
set "PHPEXT=%ROOT%php\ext"
set "APP=%ROOT%app"
set "LLAMA=%ROOT%llamacpu\llama-server.exe"
set "MODEL=%ROOT%llamacpu\gguf\LFM2.5-230M-BF16.gguf"
set "LLAMA_PORT=18080"
set "WEB_PORT=18090"
set "LLAMA_BASE_URL=http://127.0.0.1:%LLAMA_PORT%/v1"
set "WEB_URL=http://127.0.0.1:%WEB_PORT%/"

echo ============================================
echo  FerreRank portable - iniciando
echo ============================================

if not exist "%PHP%" ( echo ERROR: falta la carpeta php junto a este .bat. & goto :fin )
if not exist "%LLAMA%" ( echo ERROR: falta llamacpu\llama-server.exe. & goto :fin )
if not exist "%MODEL%" ( echo ERROR: falta el modelo en llamacpu\gguf. & goto :fin )

if not exist "%APP%\storage\index.json" (
  echo Primera ejecucion: construyendo el indice, unos segundos...
  "%PHP%" -c "%PHPINI%" -d "extension_dir=%PHPEXT%" "%APP%\scripts\build_index.php"
  if errorlevel 1 ( echo ERROR: no se pudo construir el indice. & goto :fin )
)

echo Iniciando el modelo LLM en el puerto %LLAMA_PORT%...
start "FerreRank LLM" /min "%LLAMA%" --model "%MODEL%" --fit off --load-mode none --threads 4 --threads-batch 4 --reasoning on --ctx-size 16384 --temp 0.6 --top-p 0.95 --top-k 20 --min-p 0.0 --presence-penalty 1.5 --repeat-penalty 1.0 --cache-type-k q4_0 --cache-type-v q4_0 --parallel 1 --host 127.0.0.1 --port %LLAMA_PORT% --alias LFM2.5-230M-BF16

set "NO_CURL="
where curl.exe >nul 2>nul || set "NO_CURL=1"
if defined NO_CURL (
  echo Sin curl: esperando 20 segundos al LLM...
  ping -n 20 127.0.0.1 >nul
  goto :web_start
)

set /a TRY=0
:wait_llama
curl.exe -s -m 2 -o nul http://127.0.0.1:%LLAMA_PORT%/v1/models
if not errorlevel 1 goto :llama_ready
set /a TRY+=1
if %TRY% GEQ 45 goto :llama_timeout
ping -n 2 127.0.0.1 >nul
goto :wait_llama

:llama_timeout
echo AVISO: el LLM no respondio a tiempo. FerreRank seguira funcionando
echo con busqueda local y sin expansion de palabras clave.
goto :web_start

:llama_ready
echo LLM listo.

:web_start
echo Iniciando el servidor web en el puerto %WEB_PORT%...
start "FerreRank Web" /min "%PHP%" -c "%PHPINI%" -d "extension_dir=%PHPEXT%" -S 127.0.0.1:%WEB_PORT% -t "%APP%"

if defined NO_CURL (
  ping -n 5 127.0.0.1 >nul
  goto :open_browser
)

set /a TRY=0
:wait_web
curl.exe -s -m 2 -o nul http://127.0.0.1:%WEB_PORT%/api/status.php
if not errorlevel 1 goto :open_browser
set /a TRY+=1
if %TRY% GEQ 20 goto :open_browser
ping -n 2 127.0.0.1 >nul
goto :wait_web

:open_browser
echo.
echo ============================================
echo  FerreRank listo: %WEB_URL%
echo  (se abrio en el navegador; si no, abrilo a mano)
echo  Para cerrar todo, ejecuta cierre.bat
echo ============================================
start "" "%WEB_URL%"
if "%FERRERANK_NO_PAUSE%"=="" pause
exit /b 0

:fin
echo.
echo FerreRank no pudo iniciar. Verifica la estructura de la unidad:
echo   app\  llamacpu\  php\  inicio.bat
if "%FERRERANK_NO_PAUSE%"=="" pause
exit /b 1
