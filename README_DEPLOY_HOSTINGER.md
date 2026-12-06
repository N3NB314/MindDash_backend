# Despliegue de Aura API en Laravel (Hostinger)

## 1. Crear proyecto Laravel base en tu laptop
```bash
composer create-project laravel/laravel aura_backend_laravel
cd aura_backend_laravel
```
Descomprime `aura-laravel-backend.zip` encima de `aura_backend_laravel/` (reemplazando los archivos existentes).

## 2. Configurar `.env` (sin ngrok, solo Hostinger)
```bash
cp .env.example .env
php artisan key:generate
```
Edita `.env` con tus datos de Hostinger (`localhost`, `u105882512_BASEAPP`, SMTP `smtp.hostinger.com:465` y tu `AURA_APP_KEY`).

## 3. Actualizar MySQL en phpMyAdmin (Hostinger)
Ejecuta `database/sql/upgrade_aura_compliance.sql` en `u105882512_BASEAPP`.

## 4. Subir a Hostinger y apuntar el dominio a `public/`
- Copia tu carpeta `uploads/perfiles/` existente dentro de `public/uploads/perfiles/`.
- Apunta tu dominio/subdominio de la API en Hostinger a `public/`.
- Corre en el servidor (o antes de subir):
```bash
composer install --no-dev --optimize-autoloader
php artisan config:cache
php artisan route:cache
php artisan view:cache
```
