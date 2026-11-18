@echo off
setlocal
cd /d "%~dp0"
set "NODE_EXE=%USERPROFILE%\.cache\codex-runtimes\codex-primary-runtime\dependencies\node\bin\node.exe"
if not exist "%NODE_EXE%" (
  echo Could not find the bundled Node.js runtime at:
  echo %NODE_EXE%
  echo Install Node.js or update this launcher path.
  pause
  exit /b 1
)
"%NODE_EXE%" server.mjs
