<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Photo envoyée pour un matériel (une au maximum), déjà réduite par PhotoService.
 * L'image elle-même est dans la colonne "contenu", donc incluse dans les sauvegardes de la base.
 */
#[Fillable(['materiel_id', 'nom_origine', 'type_mime', 'taille', 'contenu'])]
class Photo extends Model
{
    protected $hidden = ['contenu'];

    public function materiel(): BelongsTo
    {
        return $this->belongsTo(Materiel::class);
    }
}
