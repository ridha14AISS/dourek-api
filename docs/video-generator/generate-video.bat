@echo off
chcp 65001 >nul
title Dourek AI Video Generator
cd /d "%~dp0"

echo ==============================================================
echo   DOUREK AI TUTORIAL VIDEO GENERATOR (Playwright + TTS + MP4)
echo ==============================================================
echo.

if not exist "node_modules" (
    echo [1/2] Installing Node packages, FFmpeg, and Chromium browser (first run only)...
    call npm install
    if errorlevel 1 goto :fail
    call node node_modules\ffmpeg-static\install.js
    if errorlevel 1 goto :fail
    call npx playwright install chromium
    if errorlevel 1 goto :fail
)

echo.
echo [2/2] Generating Arabic AI Voiceover and recording 1080p walkthrough...
call node generate-video.mjs --auto-serve
if errorlevel 1 goto :fail

echo.
echo ==============================================================
echo   SUCCESS! Video saved to:
echo   %~dp0output\dourek-citizen-guide-ar.mp4
echo ==============================================================
pause
exit /b 0

:fail
echo.
echo [!] Generation failed. Check the message above (make sure Laragon MySQL is running).
pause
exit /b 1
