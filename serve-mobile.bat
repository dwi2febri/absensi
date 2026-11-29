@echo off
cd /d "%~dp0"
echo API HP di jaringan yang sama: http://IP-KOMPUTER:8767/api/v1
php -d opcache.enable_cli=0 -S 0.0.0.0:8767 -t public public/router.php
