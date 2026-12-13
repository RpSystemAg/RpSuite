@echo off
setlocal
where py >nul 2>nul
if %ERRORLEVEL% EQU 0 (
    py -3 -B "%~dp0configure_chatgpt.py" "%~dp0..\RpConnector-ChatGPT.zip"
    exit /b
)
where python >nul 2>nul
if %ERRORLEVEL% EQU 0 (
    python -B "%~dp0configure_chatgpt.py" "%~dp0..\RpConnector-ChatGPT.zip"
    exit /b
)
echo Python 3 non disponibile. Configura il server MCP direttamente in ChatGPT oppure installa Python 3.
exit /b 1
