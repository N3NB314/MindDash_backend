<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use RuntimeException;

class AvatarService
{
    /**
     * Re-codifica obligatoriamente la imagen a cuadrado 400x400 WebP/JPG con GD.
     * Al re-codificar desde cero se eliminan todos los metadatos EXIF y GPS
     * (requisito clave de privacidad en App Store y Google Play).
     */
    public function processAndSave(UploadedFile $file, int $usuarioId): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('La extensión GD no está disponible para sanitizar imágenes.');
        }

        $tmpPath = $file->getRealPath();
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);

        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('Formato no permitido. Usa JPG, PNG o WEBP.');
        }

        $info = @getimagesize($tmpPath);
        if (! $info || empty($info[0]) || empty($info[1])) {
            throw new RuntimeException('Archivo de imagen inválido o corrupto.');
        }

        if ($info[0] > 4096 || $info[1] > 4096) {
            throw new RuntimeException('La resolución de la imagen excede el máximo permitido (4096x4096).');
        }

        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmpPath),
            'image/png' => @imagecreatefrompng($tmpPath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmpPath) : false,
            default => false,
        };

        if (! $src) {
            throw new RuntimeException('No se pudo decodificar la imagen.');
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        $side = min($srcW, $srcH);
        $srcX = (int) (($srcW - $side) / 2);
        $srcY = (int) (($srcH - $side) / 2);

        $targetSize = 400;
        $dst = imagecreatetruecolor($targetSize, $targetSize);
        if (! $dst) {
            imagedestroy($src);
            throw new RuntimeException('No se pudo crear el lienzo de imagen.');
        }

        $uploadDir = public_path('uploads/perfiles');
        if (! is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $baseName = 'avatar_' . $usuarioId . '_' . bin2hex(random_bytes(8));
        $useWebp = function_exists('imagewebp');

        if ($useWebp) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefilledrectangle($dst, 0, 0, $targetSize, $targetSize, $transparent);
        } else {
            $bg = imagecolorallocate($dst, 18, 18, 22);
            imagefilledrectangle($dst, 0, 0, $targetSize, $targetSize, $bg);
        }

        imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $targetSize, $targetSize, $side, $side);

        if ($useWebp) {
            $fileName = $baseName . '.webp';
            $saved = @imagewebp($dst, $uploadDir . DIRECTORY_SEPARATOR . $fileName, 80);
        } else {
            $fileName = $baseName . '.jpg';
            $saved = @imagejpeg($dst, $uploadDir . DIRECTORY_SEPARATOR . $fileName, 82);
        }

        imagedestroy($src);
        imagedestroy($dst);

        if (! $saved) {
            throw new RuntimeException('No se pudo guardar la imagen procesada.');
        }

        return 'uploads/perfiles/' . $fileName;
    }

    public function deleteIfLocal(?string $relativePath): void
    {
        if (! is_string($relativePath) || ! str_starts_with($relativePath, 'uploads/perfiles/')) {
            return;
        }
        $safeBase = realpath(public_path('uploads/perfiles'));
        $fullPath = realpath(public_path($relativePath));
        if ($safeBase && $fullPath && str_starts_with($fullPath, $safeBase) && is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}
