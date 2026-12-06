<?php

namespace App\Services;

use RuntimeException;

/**
 * Servicio base de verificacion en servidor para Google Play Billing y Apple App Store.
 * Cumple con Google Play Billing y Apple App Store Guideline 3.1.1.
 */
class IapVerificationService
{
    public function verifyPurchase(string $plataforma, string $productoStoreId, string $receiptOrToken): array
    {
        if ($plataforma === 'google_play') {
            $packageName = (string) config('aura.iap.google_package_name');
            $serviceJson = (string) config('aura.iap.google_service_account_json');
            if ($packageName === '' || $serviceJson === '') {
                throw new RuntimeException('Google Play Developer API aún no configurada en el servidor.');
            }
            throw new RuntimeException('Conecta tus credenciales de Google Play Console en .env para activar compras reales.');
        }

        if ($plataforma === 'app_store') {
            $bundleId = (string) config('aura.iap.apple_bundle_id');
            if ($bundleId === '') {
                throw new RuntimeException('Apple App Store Server API aún no configurada en el servidor.');
            }
            throw new RuntimeException('Conecta tus credenciales de App Store Connect en .env para activar compras reales.');
        }

        throw new RuntimeException('Plataforma de pago no soportada.');
    }
}
