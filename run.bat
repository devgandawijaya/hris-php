@echo off
setlocal enabledelayedexpansion

title RiHRIS - All-in-One Docker Runner

echo ================================================================
echo               RiHRIS - SaaS HR Platform Runner
echo ================================================================
echo.

:: 1. Cek ketersediaan perintah Docker & Docker Compose
set "COMPOSE="
where docker-compose >nul 2>&1
if %ERRORLEVEL% EQU 0 (
    set "COMPOSE=docker-compose"
) else (
    where docker >nul 2>&1
    if %ERRORLEVEL% EQU 0 (
        set "COMPOSE=docker compose"
    )
)

if "%COMPOSE%"=="" (
    echo [ERROR] Docker atau Docker Compose tidak ditemukan!
    echo Pastikan Docker Desktop sudah di-install dan sedang berjalan.
    echo.
    pause
    exit /b 1
)

echo [1/6] Tool Docker Compose terdeteksi: %COMPOSE%
echo.

:: 2. Pastikan file .env ada
if not exist ".env" (
    echo [2/6] File .env belum ada, menyalin dari .env.example...
    copy .env.example .env >nul
) else (
    echo [2/6] File .env terdeteksi.
)
echo.

:: 3. Jalankan container Docker
echo [3/6] Membangun dan menjalankan container Docker...
%COMPOSE% up -d --build
if %ERRORLEVEL% NEQ 0 (
    echo.
    echo [ERROR] Gagal menjalankan container Docker!
    echo Pastikan Docker Desktop sedang aktif (running).
    echo.
    pause
    exit /b 1
)
echo Semua service kontainer aktif (app, nginx, postgres, redis, queue, scheduler).
echo.

:: Tunggu postgres siap menerima koneksi
echo Menunggu PostgreSQL siap...
set /a attempt=1
:wait_postgres
%COMPOSE% exec -T postgres pg_isready -U rihris_user -d rihris_db >nul 2>&1
if %ERRORLEVEL% NEQ 0 (
    if !attempt! LEQ 15 (
        timeout /t 2 /nobreak >nul
        set /a attempt+=1
        goto :wait_postgres
    )
)

:: 4. Install Composer Vendor jika belum ada
echo [4/6] Memeriksa dependensi PHP Composer (vendor)...
if not exist "vendor\autoload.php" (
    echo Direktori vendor belum ada. Menjalankan composer install di container app...
    %COMPOSE% exec -T app composer install --optimize-autoloader
    if %ERRORLEVEL% NEQ 0 (
        echo [ERROR] Gagal menjalankan composer install.
        pause
        exit /b 1
    )
) else (
    echo Dependensi Composer sudah terpasang.
)
echo.

:: 5. Install NPM & Build Vite Assets jika belum ada
echo [5/6] Memeriksa asset frontend (Tailwind CSS, Alpine.js)...
if not exist "public\build" (
    echo Asset frontend belum di-build. Menjalankan npm install ^& npm run build...
    %COMPOSE% exec -T app npm install
    %COMPOSE% exec -T app npm run build
) else (
    echo Asset frontend sudah ter-build.
)
echo.

:: 6. Setup Laravel (Key, Storage Link, Migrasi, Seeder, Clear Cache)
echo [6/6] Menjalankan inisialisasi Laravel...

:: Generate key jika belum terisi
findstr /C:"APP_KEY=base64:" .env >nul 2>&1
if %ERRORLEVEL% NEQ 0 (
    echo Mengenerate APP_KEY...
    %COMPOSE% exec -T app php artisan key:generate --force
)

echo Membuat symlink storage...
%COMPOSE% exec -T app php artisan storage:link >nul 2>&1

echo Menjalankan database migration...
%COMPOSE% exec -T app php artisan migrate --force

echo Menjalankan database seeder...
%COMPOSE% exec -T app php artisan db:seed --force

echo Membersihkan cache Laravel...
%COMPOSE% exec -T app php artisan optimize:clear

echo.
echo ================================================================
echo         APLIKASI RIHRIS BERHASIL DIJALANKAN DENGAN SUKSES!
echo ================================================================
echo.
echo URL Akses Web:
echo - Landing Page : http://localhost:8080
echo - Login Portal : http://localhost:8080/login
echo.
echo Kredensial Login Demo:
echo - Super Admin : superadmin@rihris.id   / Password123#
echo - Owner       : owner@solusidigital.id / Password123#
echo - HR Manager  : hr@solusidigital.id    / Password123#
echo - Employee    : budi@solusidigital.id  / Password123#
echo.
echo Perintah Berguna:
echo - Matikan kontainer : %COMPOSE% down
echo - Cek log antrean   : %COMPOSE% logs -f queue
echo ================================================================
echo.

:: Otomatis buka browser ke localhost:8080
start http://localhost:8080

pause
