<?php

namespace Tests\Feature;

use App\Exports\MaterielsExport;
use App\Imports\MaterielsImport;
use App\Models\Emplacement;
use App\Models\Materiel;
use App\Models\Mouvement;
use App\Models\Photo;
use App\Models\Site;
use App\Models\User;
use App\Services\PhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Image d'un matériel (cahier des charges : « Photo ou document : facultatif ») :
 * lien http(s) et/ou photo envoyée, gardée dans la base.
 */
class ImageMaterielTest extends TestCase
{
    use RefreshDatabase;

    private const LIEN = 'http://nas.local/photos/pc.jpg';

    private User $gestionnaire;

    private Emplacement $emplacement;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gestionnaire = User::factory()->create(['role' => 'gestionnaire_stock']);
        $this->emplacement = Emplacement::create(['site_id' => Site::create(['nom' => 'Site 1'])->id, 'nom' => 'Réserve']);
    }

    private function fiche(array $valeurs = []): array
    {
        return array_merge([
            'type_materiel' => 'PC', 'marque' => 'Dell', 'modele' => 'Latitude 5420', 'condition_stock' => 'neuf',
        ], $valeurs);
    }

    private function creer(array $valeurs = []): Materiel
    {
        $this->actingAs($this->gestionnaire)->post('/materiels', $this->fiche($valeurs + [
            'reference' => 'PC-1', 'statut' => 'disponible', 'emplacement_id' => $this->emplacement->id,
        ]))->assertSessionHasNoErrors();

        return Materiel::sole();
    }

    private function modifier(Materiel $materiel, array $valeurs)
    {
        return $this->actingAs($this->gestionnaire)->put("/materiels/{$materiel->id}", $this->fiche($valeurs));
    }

    public function test_l_image_est_facultative(): void
    {
        $materiel = $this->creer();

        $this->assertNull($materiel->image_url);
        $this->assertSame(0, Photo::count());
        $this->get("/materiels/{$materiel->id}")->assertOk()->assertDontSee('Voir l\'image liée', false);
        $this->get("/materiels/{$materiel->id}/photo")->assertNotFound();
    }

    public function test_le_lien_est_enregistre_et_propose_sur_la_fiche(): void
    {
        $materiel = $this->creer(['image_url' => self::LIEN]);

        $this->assertSame(self::LIEN, $materiel->image_url);
        $this->get("/materiels/{$materiel->id}")->assertSee('Voir l\'image liée', false)->assertSee(self::LIEN);
    }

    public function test_un_lien_qui_n_est_pas_http_est_refuse(): void
    {
        $materiel = $this->creer();

        foreach (['javascript:alert(1)', 'data:image/png;base64,AAAA', 'file:///etc/passwd', 'pc.jpg'] as $lien) {
            $this->modifier($materiel, ['image_url' => $lien])->assertSessionHasErrors('image_url');
        }
        $this->assertNull($materiel->fresh()->image_url);
    }

    public function test_la_photo_est_reduite_et_visible_par_tous_les_roles(): void
    {
        $materiel = $this->creer(['photo' => UploadedFile::fake()->image('pc.png', 3000, 1500)]);

        $photo = Photo::sole();
        $this->assertSame('pc.png', $photo->nom_origine);
        [$largeur, $hauteur, $type] = getimagesizefromstring($photo->contenu);
        $this->assertSame([PhotoService::COTE_MAX, 640, IMAGETYPE_JPEG], [$largeur, $hauteur, $type]);

        foreach (['administrateur', 'gestionnaire_stock', 'technicien', 'consultation', 'auditeur'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->get("/materiels/{$materiel->id}")->assertOk()->assertSee("/materiels/{$materiel->id}/photo", false);
            $reponse = $this->get("/materiels/{$materiel->id}/photo")->assertOk()
                ->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertSame($photo->contenu, $reponse->getContent());
        }

        auth()->logout();
        $this->get("/materiels/{$materiel->id}/photo")->assertRedirect('/login');
    }

    public function test_une_photo_de_telephone_est_redressee(): void
    {
        // Image couchée 40 x 20, avec un EXIF « Orientation = 6 » (à tourner d'un quart de tour).
        $modele = UploadedFile::fake()->image('x.jpg', 40, 20);
        $jpeg = file_get_contents($modele->getRealPath());
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $jpeg = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

        $photo = app(PhotoService::class)->preparer(UploadedFile::fake()->createWithContent('tel.jpg', $jpeg));

        $this->assertSame([20, 40], array_slice(getimagesizefromstring($photo['contenu']), 0, 2));
        $this->assertStringNotContainsString('Exif', $photo['contenu']);
    }

    public function test_un_fichier_qui_n_est_pas_une_photo_acceptee_est_refuse(): void
    {
        $materiel = $this->creer();
        $png = UploadedFile::fake()->image('x.png', 50, 50);
        $fichiers = [
            UploadedFile::fake()->createWithContent('faux.jpg', '<?php echo 1;'),
            UploadedFile::fake()->createWithContent('dessin.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>'),
            UploadedFile::fake()->image('lourde.jpg')->size(10241),
            // En-tête PNG correct mais contenu coupé : passe la validation, pas le décodage.
            UploadedFile::fake()->createWithContent('coupee.png', substr(file_get_contents($png->getRealPath()), 0, 40)),
        ];

        foreach ($fichiers as $fichier) {
            $this->modifier($materiel, ['photo' => $fichier])->assertSessionHasErrors('photo');
        }
        $this->assertSame(0, Photo::count());
    }

    public function test_remplacer_puis_supprimer_la_photo_est_trace_dans_l_historique(): void
    {
        $materiel = $this->creer(['photo' => UploadedFile::fake()->image('avant.jpg')]);

        $this->modifier($materiel, ['photo' => UploadedFile::fake()->image('apres.jpg')])->assertSessionHasNoErrors();
        $this->assertSame('apres.jpg', Photo::sole()->nom_origine);
        $this->assertSame(['photo' => ['avant.jpg', 'apres.jpg']], $materiel->mouvements()->first()->modifications);

        $this->modifier($materiel, ['supprimer_photo' => '1', 'image_url' => self::LIEN])->assertSessionHasNoErrors();
        $this->assertSame(0, Photo::count());
        $this->assertEquals(['image_url' => [null, self::LIEN], 'photo' => ['apres.jpg', null]], $materiel->mouvements()->first()->modifications);
        $this->assertSame($materiel->version + 2, $materiel->fresh()->version);

        // Rien à supprimer : aucun mouvement de plus.
        $nombre = Mouvement::count();
        $this->modifier($materiel, ['supprimer_photo' => '1', 'image_url' => self::LIEN])->assertSessionHas('status', 'Aucune modification.');
        $this->assertSame($nombre, Mouvement::count());
    }

    public function test_une_fiche_modifiee_entre_temps_garde_sa_photo(): void
    {
        $materiel = $this->creer(['photo' => UploadedFile::fake()->image('avant.jpg')]);
        $materiel->fresh()->update(['version' => 9]);

        $this->modifier($materiel, ['version' => 1, 'supprimer_photo' => '1'])->assertSessionHasErrors('version');
        $this->assertSame('avant.jpg', Photo::sole()->nom_origine);
    }

    public function test_seuls_les_gestionnaires_modifient_l_image(): void
    {
        $materiel = $this->creer();

        foreach (['technicien', 'consultation', 'auditeur'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))
                ->put("/materiels/{$materiel->id}", $this->fiche(['photo' => UploadedFile::fake()->image('x.jpg')]))
                ->assertForbidden();
        }
        $this->assertSame(0, Photo::count());
    }

    public function test_supprimer_le_materiel_supprime_sa_photo(): void
    {
        $materiel = $this->creer(['photo' => UploadedFile::fake()->image('pc.jpg')]);

        $this->actingAs(User::factory()->create(['role' => 'administrateur']))->delete("/materiels/{$materiel->id}");

        $this->assertSame(0, Materiel::count());
        $this->assertSame(0, Photo::count());
    }

    public function test_le_lien_est_exporte_puis_reimporte(): void
    {
        $this->creer(['image_url' => self::LIEN]);
        $export = new MaterielsExport;
        $ligne = $export->collection()->first();
        $this->assertSame($export->headings(), array_keys($ligne));

        Materiel::sole()->delete();
        $import = new MaterielsImport;
        $import->collection(collect([$ligne]));

        $this->assertSame([], $import->erreurs);
        $this->assertSame(self::LIEN, Materiel::sole()->image_url);
    }

    public function test_un_lien_invalide_rejette_tout_l_import(): void
    {
        $ligne = $this->fiche(['reference' => 'PC-1', 'statut' => 'disponible', 'site' => 'Site 1', 'emplacement' => 'Réserve']);

        $import = new MaterielsImport;
        $import->collection(collect([$ligne, ['reference' => 'PC-2', 'image_url' => 'javascript:alert(1)'] + $ligne]));

        $this->assertCount(1, $import->erreurs);
        $this->assertStringStartsWith('Ligne 3 : le lien d\'image "javascript:alert(1)" est invalide', $import->erreurs[0]);
        $this->assertSame(0, Materiel::count());
    }
}
