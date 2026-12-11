<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Core\ValidationException;

/**
 * Logo de los correos: uno general y, si se sube, uno por instalación (los
 * correos de un ticket usan el de su instalación; si no hay, el general).
 * Se guardan como PNG recortado y reducido en storage/correo y viajan
 * incrustados en el correo (cid:), así Outlook los muestra sin descargar
 * imágenes externas. Sin tabla: el archivo es la configuración.
 */
final class LogoCorreo
{
    public const CID = 'logo-mesa';
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const LADO = 360;

    public function __construct(private readonly ?string $dir = null)
    {
    }

    private function carpeta(): string
    {
        return $this->dir ?? STORAGE_PATH . '/correo';
    }

    private function archivo(?int $instalacionId): string
    {
        return $this->carpeta() . '/' . ($instalacionId !== null ? 'logo-inst-' . $instalacionId : 'logo-general') . '.png';
    }

    /** Ruta del logo que aplica (el de la instalación o el general), o null si no hay. */
    public function para(?int $instalacionId): ?string
    {
        if ($instalacionId !== null && is_file($this->archivo($instalacionId))) {
            return $this->archivo($instalacionId);
        }
        return is_file($this->archivo(null)) ? $this->archivo(null) : null;
    }

    /** ¿Tiene logo propio (sin contar el general)? */
    public function tiene(?int $instalacionId): bool
    {
        return is_file($this->archivo($instalacionId));
    }

    public function ruta(?int $instalacionId): ?string
    {
        return $this->tiene($instalacionId) ? $this->archivo($instalacionId) : null;
    }

    /**
     * @param array<string, mixed> $upload elemento de $_FILES
     */
    public function guardar(array $upload, ?int $instalacionId, bool $soloSubidas = true): void
    {
        $tmp = (string) ($upload['tmp_name'] ?? '');
        if ((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $tmp === '' || ($soloSubidas && !is_uploaded_file($tmp))) {
            throw new ValidationException(['Elige la imagen del logo.']);
        }
        if ((int) filesize($tmp) > self::MAX_BYTES) {
            throw new ValidationException(['El logo pesa más de 5 MB.']);
        }
        if (!function_exists('imagecreatefromstring')) {
            throw new ValidationException(['El servidor no tiene la extensión GD de PHP; pídela en cPanel › Select PHP Version.']);
        }
        $info = @getimagesize($tmp);
        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new ValidationException(['El logo debe ser una imagen PNG, JPG, GIF o WEBP.']);
        }
        $img = @imagecreatefromstring((string) file_get_contents($tmp));
        if ($img === false) {
            throw new ValidationException(['No se pudo leer la imagen del logo.']);
        }
        // Sobre fondo blanco (las transparencias se ven igual en cualquier cliente).
        $w = imagesx($img);
        $h = imagesy($img);
        $lienzo = imagecreatetruecolor($w, $h);
        imagefill($lienzo, 0, 0, (int) imagecolorallocate($lienzo, 255, 255, 255));
        imagecopy($lienzo, $img, 0, 0, 0, 0, $w, $h);
        imagedestroy($img);
        // Quita el margen blanco sobrante (los logos suelen venir en un cuadro grande).
        $recorte = @imagecropauto($lienzo, IMG_CROP_THRESHOLD, 0.12, 0xFFFFFF);
        if ($recorte !== false) {
            imagedestroy($lienzo);
            $lienzo = $recorte;
        }
        $w = imagesx($lienzo);
        $h = imagesy($lienzo);
        $escala = min(1.0, self::LADO / max($w, $h));
        $nw = max(1, (int) round($w * $escala));
        $nh = max(1, (int) round($h * $escala));
        // Margen blanco pequeño alrededor.
        $m = (int) round(max($nw, $nh) * 0.06);
        $final = imagecreatetruecolor($nw + 2 * $m, $nh + 2 * $m);
        imagefill($final, 0, 0, (int) imagecolorallocate($final, 255, 255, 255));
        imagecopyresampled($final, $lienzo, $m, $m, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($lienzo);

        if (!is_dir($this->carpeta()) && !@mkdir($this->carpeta(), 0755, true) && !is_dir($this->carpeta())) {
            imagedestroy($final);
            throw new ValidationException(['No se pudo crear la carpeta storage/correo (revisa permisos).']);
        }
        $ok = imagepng($final, $this->archivo($instalacionId), 9);
        imagedestroy($final);
        if (!$ok) {
            throw new ValidationException(['No se pudo guardar el logo (revisa permisos de storage/correo).']);
        }
    }

    public function borrar(?int $instalacionId): void
    {
        if (is_file($this->archivo($instalacionId))) {
            @unlink($this->archivo($instalacionId));
        }
    }
}
