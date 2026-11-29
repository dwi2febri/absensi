@echo off
cd /d "%~dp0"
php -d opcache.enable_cli=0 -S 127.0.0.1:8766 -t public public/router.php
