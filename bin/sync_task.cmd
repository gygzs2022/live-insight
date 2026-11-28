@echo off
rem LiveInsight: 每日同步抖音/快手官方接口（计划任务入口，日志写 storage\logs\sync.log）
rem chcp 65001：控制台与日志统一 UTF-8，避免中文乱码
chcp 65001 >nul
setlocal
set PHP=D:\AIreport\runtime\php\php.exe
set ROOT=D:\AIreport\live
if not exist "%ROOT%\storage\logs" mkdir "%ROOT%\storage\logs"
"%PHP%" "%ROOT%\bin\sync.php" --days=2 >> "%ROOT%\storage\logs\sync.log" 2>&1
echo exit=%ERRORLEVEL% >> "%ROOT%\storage\logs\sync.log"
endlocal
