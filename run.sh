#!/usr/bin/env bash
set -e

echo "================================================================"
echo "              RiHRIS - SaaS HR Platform Runner"
echo "================================================================"
echo ""

# 1. Cek docker compose command
if command -v docker-compose &> /dev/null; then
    COMPOSE="docker-compose"
elif docker compose version &> /dev/null; then
    COMPOSE="docker compose"
else
    echo "[ERROR] Docker / Docker Compose tidak ditemukan!"
    exit 1
fi

echo "[1/6] Tool Docker Compose terdeteksi: $COMPOSE"

# 2. Cek file .env
if [ ! -f ".env" ]; then
    echo "[2/6] Menyalin .env dari .env.example..."
    cp .env.example .env
else
    echo "[2/6] File .env terdeteksi."
fi

# 3. Jalankan container
echo "[3/6] Membangun dan menjalankan kontainer Docker..."
$COMPOSE up -d --build

echo "Menunggu PostgreSQL siap..."
until $COMPOSE exec -T postgres pg_isready -U rihris_user -d rihris_db &> /dev/null; do
    sleep 2
done

# 4. Composer install jika vendor belum ada
echo "[4/6] Memeriksa Composer vendor..."
if [ ! -f "vendor/autoload.php" ]; then
    echo "Menjalankan composer install..."
    $COMPOSE exec -T app composer install --optimize-autoloader
else
    echo "Vendor Composer sudah ada."
fi

# 5. NPM install & build
echo "[5/6] Memeriksa asset frontend..."
if [ ! -d "public/build" ]; then
    echo "Menjalankan npm install & build..."
    $COMPOSE exec -T app npm install
    $COMPOSE exec -T app npm run build
else
    echo "Asset frontend sudah ter-build."
fi

# 6. Inisialisasi Laravel
echo "[6/6] Menjalankan inisialisasi Laravel..."
if ! grep -q "APP_KEY=base64:" .env; then
    $COMPOSE exec -T app php artisan key:generate --force
fi

if [ ! -L "public/storage" ] && [ ! -d "public/storage" ]; then
    $COMPOSE exec -T app php artisan storage:link
else
    echo "Symlink public/storage sudah tersedia."
fi
$COMPOSE exec -T app php artisan migrate --force
$COMPOSE exec -T app php artisan db:seed --force
$COMPOSE exec -T app php artisan optimize:clear
$COMPOSE exec -T nginx nginx -s reload &> /dev/null || true

echo ""
echo "================================================================"
echo "        APLIKASI RIHRIS BERHASIL DIJALANKAN DENGAN SUKSES!      "
echo "================================================================"
echo "Akses Web:"
echo "- Landing Page : http://localhost:8080"
echo "- Login Portal : http://localhost:8080/login"
echo ""
echo "Kredensial Login Demo:"
echo "- Super Admin : superadmin@rihris.id   / Password123#"
echo "- Owner       : owner@solusidigital.id / Password123#"
echo "- HR Manager  : hr@solusidigital.id    / Password123#"
echo "- Employee    : budi@solusidigital.id  / Password123#"
echo "================================================================"
