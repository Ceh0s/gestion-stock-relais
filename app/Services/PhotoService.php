<?php

namespace App\Services;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Prépare une photo envoyée avant de l'enregistrer dans la base : redressée, réduite et
 * réenregistrée en JPEG. L'image est redessinée, donc les métadonnées (dont la position GPS
 * des téléphones) ne sont pas gardées.
 */
class PhotoService
{
    /** Plus grand côté de l'image enregistrée, en pixels. */
    public const COTE_MAX = 1280;

    private const QUALITE_JPEG = 80;

    /**
     * @return array{nom_origine: string, type_mime: string, taille: int, contenu: string} colonnes de la table photos
     *
     * @throws ValidationException si le fichier n'est pas une image lisible
     */
    public function preparer(UploadedFile $fichier): array
    {
        $source = @imagecreatefromstring((string) file_get_contents($fichier->getRealPath()));
        if ($source === false) {
            throw ValidationException::withMessages(['photo' => 'Cette photo est illisible ou abîmée.']);
        }

        // Réduite avant d'être tournée : pivoter une photo de téléphone entière coûte beaucoup de mémoire.
        $image = $this->redresser($this->reduire($source), $fichier);

        ob_start();
        imagejpeg($image, null, self::QUALITE_JPEG);
        $contenu = (string) ob_get_clean();

        return [
            'nom_origine' => Str::limit($fichier->getClientOriginalName(), 200),
            'type_mime' => 'image/jpeg',
            'taille' => strlen($contenu),
            'contenu' => $contenu,
        ];
    }

    private function reduire(GdImage $source): GdImage
    {
        $largeur = imagesx($source);
        $hauteur = imagesy($source);
        $rapport = min(1, self::COTE_MAX / max($largeur, $hauteur));
        $nouvelleLargeur = max(1, (int) round($largeur * $rapport));
        $nouvelleHauteur = max(1, (int) round($hauteur * $rapport));

        // Fond blanc : le JPEG n'a pas de transparence, elle deviendrait noire.
        $image = imagecreatetruecolor($nouvelleLargeur, $nouvelleHauteur);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $nouvelleLargeur, $nouvelleHauteur, $largeur, $hauteur);

        return $image;
    }

    /** Les téléphones enregistrent la photo couchée et notent dans l'EXIF comment la tourner. */
    private function redresser(GdImage $image, UploadedFile $fichier): GdImage
    {
        if (! function_exists('exif_read_data') || $fichier->getMimeType() !== 'image/jpeg') {
            return $image;
        }

        $exif = @exif_read_data($fichier->getRealPath());
        // imagerotate tourne dans le sens inverse des aiguilles d'une montre.
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : imagerotate($image, $angle, 0);
    }
}
