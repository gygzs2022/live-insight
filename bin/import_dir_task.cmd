@echo off
rem LiveInsight: 扫描 storage\inbox 并自动导入官方后台导出的 CSV（计划任务入口）
chcp 65001 >nul
setlocal
set PHP=D:\AIreport\runtime\php\php.exe
set ROOT=D:\AIreport\live
if not exist "%ROOT%\storage\logs" mkdir "%ROOT%\storage\logs"
"%PHP%" "%ROOT%\bin\import_dir.php" --dir="%ROOT%\storage\inbox" >> "%ROOT%\storage\logs\import.log" 2>&1
echo exit=%ERRORLEVEL% >> "%ROOT%\storage\logs\import.log"
endlocal
