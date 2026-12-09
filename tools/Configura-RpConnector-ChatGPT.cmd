@echo off
setlocal
set "RPSUITE_CONFIG_EXIT=1"
for /d %%D in ("%~dp0runtime\windows-x64-*") do (
    if exist "%%~fD\python.exe" (
        "%%~fD\python.exe" -B "%~dp0configure_chatgpt.py" "%~dp0..\RpConnector-ChatGPT.zip"
        goto :result
    )
)
echo Runtime RpSuite mancante. Estrai tutta la cartella scaricata da GitHub.
goto :finish
:result
set "RPSUITE_CONFIG_EXIT=%ERRORLEVEL%"
:finish
echo.
pause
exit /b %RPSUITE_CONFIG_EXIT%
