Write-Host "Starting The Lens Development Server..." -ForegroundColor Green
$env:PHP_CLI_SERVER_WORKERS = 4
php -d upload_max_filesize=35M -d post_max_size=38M -S 127.0.0.1:8000 -t public vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php

