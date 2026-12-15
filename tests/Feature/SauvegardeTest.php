<?php

namespace Tests\Feature;

use App\Models\Sauvegarde;
use App\Models\User;
use App\Notifications\SauvegardeEchouee;
use App\Services\SauvegardeService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * Sauvegardes de la base (Algorithme §16, tests §21 « Créer une sauvegarde »).
 * Les tests tournent sur SQLite : mysqldump est simulé avec Process::fake(). La restauration
 * réelle (sauvegarde:verifier) se vérifie sur MariaDB, voir le README.
 */
class SauvegardeTest extends TestCase
{
    use RefreshDatabase;

    private const DUMP = "-- MariaDB dump\nCREATE TABLE `materiels` (`id` int);\nINSERT INTO `materiels` VALUES (1);\n-- Dump completed on 2026-12-07 10:00:00\n";

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Notification::fake();

        config([
            'sauvegarde.connexion' => 'mysql',
            'database.connections.mysql.database' => 'gestion_stock',
            'database.connections.mysql.username' => 'laravel',
            'database.connections.mysql.password' => 'mot-de-passe-secret',
            'database.connections.mysql.unix_socket' => '',
            'sauvegarde.disque_externe' => null,
        ]);

        $this->admin = User::factory()->create(['role' => 'administrateur']);
    }

    /** Simule un mysqldump qui réussit : il écrit le dump dans le fichier de --result-file. */
    private function mysqldumpReussi(): void
    {
        Process::fake(function (PendingProcess $process) {
            foreach ($process->command as $argument) {
                if (str_starts_with($argument, '--result-file=')) {
                    file_put_contents(substr($argument, strlen('--result-file=')), self::DUMP);
                }
            }

            return Process::result();
        });
    }

    /** Simule un mysqldump qui « réussit » mais laisse un fichier tronqué (cas du double-clic). */
    private function mysqldumpTronque(): void
    {
        Process::fake(function (PendingProcess $process) {
            foreach ($process->command as $argument) {
                if (str_starts_with($argument, '--result-file=')) {
                    file_put_contents(substr($argument, strlen('--result-file=')), "-- MariaDB dump\nCREATE TABLE `materiels`");
                }
            }

            return Process::result();
        });
    }

    private function mysqldumpEnEchec(): void
    {
        Process::fake(fn () => Process::result(
            errorOutput: "mysqldump: Got error: 1045: \"Access denied for user 'laravel'@'localhost'\"",
            exitCode: 2,
        ));
    }

    public function test_creer_une_sauvegarde(): void
    {
        $this->mysqldumpReussi();

        $sauvegarde = app(SauvegardeService::class)->creer($this->admin);

        $this->assertTrue($sauvegarde->estReussie());
        Storage::disk('local')->assertExists($sauvegarde->chemin());
        $chemin = Storage::disk('local')->path($sauvegarde->chemin());

        // Le fichier est un gzip qui redonne exactement le dump.
        $this->assertSame(self::DUMP, gzdecode(file_get_contents($chemin)));
        $this->assertSame(hash_file('sha256', $chemin), $sauvegarde->empreinte);
        $this->assertSame(filesize($chemin), $sauvegarde->taille);
        $this->assertSame(1, $sauvegarde->nombre_utilisateurs);
        $this->assertSame(0, $sauvegarde->nombre_materiels);
        $this->assertSame($this->admin->id, $sauvegarde->utilisateur_id);

        // Le .sql temporaire non compressé ne reste pas sur le disque.
        $this->assertSame([$sauvegarde->chemin()], Storage::disk('local')->allFiles('sauvegardes'));
        Notification::assertNothingSent();
    }

    public function test_le_mot_de_passe_ne_passe_pas_par_la_ligne_de_commande(): void
    {
        $this->mysqldumpReussi();

        app(SauvegardeService::class)->creer();

        Process::assertRan(function (PendingProcess $process) {
            return $process->command[0] === 'mysqldump'
                && in_array('gestion_stock', $process->command, true)
                && in_array('--single-transaction', $process->command, true)
                && ! str_contains(implode(' ', $process->command), 'mot-de-passe-secret')
                && $process->environment['MYSQL_PWD'] === 'mot-de-passe-secret';
        });
    }

    /** Bug du double-clic : deux sauvegardes de la même seconde partageaient le même fichier. */
    public function test_deux_sauvegardes_de_la_meme_seconde_ont_chacune_leur_fichier(): void
    {
        $this->mysqldumpReussi();
        $this->freezeSecond();

        $premiere = app(SauvegardeService::class)->creer($this->admin);
        $seconde = app(SauvegardeService::class)->creer($this->admin);

        $this->assertTrue($premiere->estReussie());
        $this->assertTrue($seconde->estReussie());
        $this->assertNotSame($premiere->nom_fichier, $seconde->nom_fichier);
        $this->assertStringEndsWith('_2.sql.gz', $seconde->nom_fichier);
        foreach ([$premiere, $seconde] as $sauvegarde) {
            Storage::disk('local')->assertExists($sauvegarde->chemin());
            $this->assertSame($sauvegarde->empreinte, hash_file('sha256', Storage::disk('local')->path($sauvegarde->chemin())));
        }
    }

    /** Capture de la VM : une sauvegarde de 20 o (gzip vide) était marquée « Réussie ». */
    public function test_un_dump_tronque_est_un_echec(): void
    {
        $this->mysqldumpTronque();

        $sauvegarde = app(SauvegardeService::class)->creer($this->admin);

        $this->assertSame('echec', $sauvegarde->statut);
        $this->assertSame([], Storage::disk('local')->allFiles('sauvegardes'));
        Notification::assertSentTo($this->admin, SauvegardeEchouee::class);
    }

    public function test_un_fichier_disparu_n_est_plus_propose_au_telechargement(): void
    {
        $this->mysqldumpReussi();
        $sauvegarde = app(SauvegardeService::class)->creer($this->admin);

        $this->actingAs($this->admin)->get('/sauvegardes')->assertSee('Télécharger')->assertDontSee('Fichier manquant');

        Storage::disk('local')->delete($sauvegarde->chemin());

        $this->actingAs($this->admin)->get('/sauvegardes')->assertDontSee('Télécharger')->assertSee('Fichier manquant');
    }

    public function test_une_sauvegarde_bloquee_par_une_autre_est_signalee(): void
    {
        $this->mysqldumpReussi();
        $verrou = Mockery::mock(Lock::class);
        $verrou->shouldReceive('block')->andThrow(new LockTimeoutException);
        Cache::shouldReceive('lock')->with('sauvegarde:creer', Mockery::any())->andReturn($verrou);

        $sauvegarde = app(SauvegardeService::class)->creer($this->admin);

        $this->assertSame('echec', $sauvegarde->statut);
        $this->assertStringContainsString('Une autre sauvegarde est en cours', $sauvegarde->message);
        Process::assertNothingRan();
        Notification::assertSentTo($this->admin, SauvegardeEchouee::class);
    }

    public function test_le_bouton_se_desactive_au_clic(): void
    {
        $this->actingAs($this->admin)->get('/sauvegardes')
            ->assertSee('x-bind:disabled="envoi"', false)
            ->assertSee('Sauvegarde en cours…');
    }

    public function test_un_echec_est_journalise_et_signale_aux_administrateurs(): void
    {
        $this->mysqldumpEnEchec();
        $adminInactif = User::factory()->create(['role' => 'administrateur', 'actif' => false]);
        $gestionnaire = User::factory()->create(['role' => 'gestionnaire_stock']);

        $sauvegarde = app(SauvegardeService::class)->creer();

        $this->assertSame('echec', $sauvegarde->statut);
        $this->assertNull($sauvegarde->utilisateur_id);
        // Message compréhensible, sans la sortie brute de mysqldump (Algorithme §17).
        $this->assertStringContainsString('refusé l\'accès', $sauvegarde->message);
        $this->assertStringNotContainsString('1045', $sauvegarde->message);
        $this->assertSame([], Storage::disk('local')->allFiles('sauvegardes'));

        Notification::assertSentTo($this->admin, SauvegardeEchouee::class);
        Notification::assertNotSentTo([$adminInactif, $gestionnaire], SauvegardeEchouee::class);

        $this->actingAs($this->admin)->get('/dashboard')->assertSee('La dernière sauvegarde de la base a échoué.');
        $this->actingAs($gestionnaire)->get('/dashboard')->assertDontSee('La dernière sauvegarde de la base a échoué.');
    }

    public function test_les_sauvegardes_trop_anciennes_sont_supprimees(): void
    {
        $this->mysqldumpReussi();
        config(['sauvegarde.conservation_jours' => 30]);
        $service = app(SauvegardeService::class);

        $this->travelTo(now()->subDays(40));
        $ancienne = $service->creer();
        $this->travelBack();
        $this->travelTo(now()->subDays(10));
        $recente = $service->creer();
        $this->travelBack();

        $nouvelle = $service->creer();

        $this->assertModelMissing($ancienne);
        Storage::disk('local')->assertMissing($ancienne->chemin());
        $this->assertModelExists($recente);
        Storage::disk('local')->assertExists($recente->chemin());
        $this->assertModelExists($nouvelle);
    }

    public function test_la_derniere_sauvegarde_reussie_est_gardee_meme_ancienne(): void
    {
        config(['sauvegarde.conservation_jours' => 30]);
        $service = app(SauvegardeService::class);

        $this->mysqldumpReussi();
        $this->travelTo(now()->subDays(60));
        $seuleReussie = $service->creer();
        $this->travelBack();

        // Les sauvegardes suivantes échouent : on ne doit pas perdre la seule copie valide.
        $this->mysqldumpEnEchec();
        $service->creer();

        $this->assertModelExists($seuleReussie);
        Storage::disk('local')->assertExists($seuleReussie->chemin());
    }

    public function test_la_sauvegarde_est_copiee_vers_le_disque_externe(): void
    {
        $this->mysqldumpReussi();
        Storage::fake('externe');
        config(['sauvegarde.disque_externe' => 'externe']);

        $sauvegarde = app(SauvegardeService::class)->creer();

        $this->assertTrue($sauvegarde->copie_externe);
        Storage::disk('externe')->assertExists($sauvegarde->nom_fichier);
        $this->assertSame(self::DUMP, gzdecode(Storage::disk('externe')->get($sauvegarde->nom_fichier)));
    }

    public function test_l_administrateur_lance_et_telecharge_une_sauvegarde(): void
    {
        $this->mysqldumpReussi();

        $this->actingAs($this->admin)->get('/sauvegardes')->assertOk()->assertSee('Aucune sauvegarde.');
        $this->actingAs($this->admin)->post('/sauvegardes')
            ->assertRedirect(route('sauvegardes.index'))
            ->assertSessionHas('status');

        $sauvegarde = Sauvegarde::sole();
        $this->actingAs($this->admin)->get('/sauvegardes')->assertSee($this->admin->nomComplet());

        $reponse = $this->actingAs($this->admin)->get(route('sauvegardes.download', $sauvegarde));
        $reponse->assertOk()->assertDownload($sauvegarde->nom_fichier);
    }

    public function test_un_echec_lance_depuis_la_page_affiche_un_message_lisible(): void
    {
        $this->mysqldumpEnEchec();

        $this->actingAs($this->admin)->post('/sauvegardes')
            ->assertRedirect(route('sauvegardes.index'))
            ->assertSessionHasErrors('sauvegarde');

        // Une sauvegarde en échec n'a pas de fichier à télécharger.
        $this->actingAs($this->admin)->get(route('sauvegardes.download', Sauvegarde::sole()))
            ->assertRedirect(route('sauvegardes.index'));
    }

    public function test_le_guide_est_accessible_depuis_la_page_des_sauvegardes(): void
    {
        config(['sauvegarde.conservation_jours' => 45]);

        $this->actingAs($this->admin)->get('/sauvegardes')->assertSee(route('sauvegardes.guide'));
        $this->actingAs($this->admin)->get('/sauvegardes/guide')
            ->assertOk()
            ->assertSee('Étape 2 : importer le fichier')
            ->assertSee('plus de 45 jours');
    }

    public function test_seul_l_administrateur_accede_aux_sauvegardes(): void
    {
        $this->mysqldumpReussi();
        $sauvegarde = app(SauvegardeService::class)->creer();

        foreach (['gestionnaire_stock', 'technicien', 'consultation', 'auditeur'] as $role) {
            $utilisateur = User::factory()->create(['role' => $role]);

            $this->actingAs($utilisateur)->get('/sauvegardes')->assertForbidden();
            $this->actingAs($utilisateur)->get('/sauvegardes/guide')->assertForbidden();
            $this->actingAs($utilisateur)->post('/sauvegardes')->assertForbidden();
            $this->actingAs($utilisateur)->get(route('sauvegardes.download', $sauvegarde))->assertForbidden();
        }

        $this->assertSame(1, Sauvegarde::count());
    }

/** mysqldump réussit ; mysql (restauration) réussit ou échoue selon $mysqlReussit. */
    private function mysqlFake(bool $mysqlReussit = true): void
    {
        Process::fake(function (PendingProcess $process) use ($mysqlReussit) {
            if ($process->command[0] === 'mysql') {
                return $mysqlReussit ? Process::result() : Process::result(errorOutput: 'ERROR 1064 (42000) at line 3', exitCode: 1);
            }
            foreach ($process->command as $argument) {
                if (str_starts_with($argument, '--result-file=')) {
                    file_put_contents(substr($argument, strlen('--result-file=')), self::DUMP);
                }
            }

            return Process::result();
        });
    }

    private function fichierEnvoye(string $contenu, string $nom = 'ma_sauvegarde.sql.gz'): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'sauv');
        file_put_contents($chemin, $contenu);

        return new UploadedFile($chemin, $nom, 'application/gzip', null, true);
    }

    public function test_restaurer_sauvegarde_l_etat_actuel_puis_charge_la_sauvegarde(): void
    {
        $this->mysqlFake();
        $sauvegarde = app(SauvegardeService::class)->creer($this->admin);

        $this->actingAs($this->admin)->post(route('sauvegardes.restaurer', $sauvegarde))
            ->assertRedirect(route('sauvegardes.index'))
            ->assertSessionHas('status');

        $avant = Sauvegarde::latest('id')->first();
        $this->assertTrue($avant->estReussie());
        $this->assertStringContainsString("Avant restauration de {$sauvegarde->nom_fichier}", $avant->message);
        Storage::disk('local')->assertExists($avant->chemin());

        Process::assertRan(fn (PendingProcess $p) => $p->command[0] === 'mysql'
            && end($p->command) === 'gestion_stock'
            && $p->environment['MYSQL_PWD'] === 'mot-de-passe-secret');
        // Le journal des sauvegardes est conservé.
        $this->assertSame(2, Sauvegarde::count());
    }

    public function test_si_le_retour_a_l_etat_d_avant_echoue_aussi_l_admin_est_prevenu(): void
    {
        $this->mysqlFake(mysqlReussit: false);
        $sauvegarde = app(SauvegardeService::class)->creer($this->admin);

        $this->actingAs($this->admin)->post(route('sauvegardes.restaurer', $sauvegarde))
            ->assertSessionHasErrors(['sauvegarde' => 'La restauration a échoué et l\'état d\'avant n\'a pas pu être remis. Restaurez la sauvegarde '.Sauvegarde::where('message', 'like', 'Avant%')->value('nom_fichier').'. Détail dans storage/logs/laravel.log.']);

        // mysql a été lancé deux fois : la sauvegarde demandée, puis l'état d'avant.
        Process::assertRanTimes(fn (PendingProcess $p) => $p->command[0] === 'mysql', 2);
        Notification::assertSentTo($this->admin, SauvegardeEchouee::class);
    }

    public function test_une_restauration_ratee_puis_retour_reussi_le_dit(): void
    {
        $appels = 0;
        Process::fake(function (PendingProcess $process) use (&$appels) {
            if ($process->command[0] === 'mysql') {
                return ++$appels === 1 ? Process::result(exitCode: 1) : Process::result();
            }
            foreach ($process->command as $argument) {
                if (str_starts_with($argument, '--result-file=')) {
                    file_put_contents(substr($argument, strlen('--result-file=')), self::DUMP);
                }
            }

            return Process::result();
        });
        $sauvegarde = app(SauvegardeService::class)->creer($this->admin);

        $this->actingAs($this->admin)->post(route('sauvegardes.restaurer', $sauvegarde))
            ->assertSessionHasErrors(['sauvegarde' => 'La restauration a échoué : les données d\'avant ont été remises. Détail dans storage/logs/laravel.log.']);
        $this->assertSame('echec', Sauvegarde::latest('id')->first()->statut);
    }

    public function test_une_sauvegarde_modifiee_ou_absente_n_est_pas_restauree(): void
    {
        $this->mysqlFake();
        $modifiee = app(SauvegardeService::class)->creer($this->admin);
        $absente = app(SauvegardeService::class)->creer($this->admin);
        Storage::disk('local')->put($modifiee->chemin(), gzencode('autre chose'));
        Storage::disk('local')->delete($absente->chemin());

        $this->actingAs($this->admin)->post(route('sauvegardes.restaurer', $modifiee))->assertSessionHasErrors('sauvegarde');
        $this->actingAs($this->admin)->post(route('sauvegardes.restaurer', $absente))->assertSessionHasErrors('sauvegarde');

        Process::assertNotRan(fn (PendingProcess $p) => $p->command[0] === 'mysql');
        $this->assertSame(2, Sauvegarde::count());
    }

    public function test_importer_une_sauvegarde_l_ajoute_a_la_liste(): void
    {
        $this->actingAs($this->admin)->post(route('sauvegardes.importer'), ['fichier' => $this->fichierEnvoye(gzencode(self::DUMP))])
            ->assertRedirect(route('sauvegardes.index'))
            ->assertSessionHas('status');

        $importee = Sauvegarde::sole();
        $this->assertTrue($importee->estReussie());
        $this->assertStringStartsWith('import_', $importee->nom_fichier);
        $this->assertStringContainsString('ma_sauvegarde.sql.gz', $importee->message);
        $this->assertSame(self::DUMP, gzdecode(Storage::disk('local')->get($importee->chemin())));
        $this->assertSame(hash('sha256', Storage::disk('local')->get($importee->chemin())), $importee->empreinte);

        $this->actingAs($this->admin)->get('/sauvegardes')->assertSee(route('sauvegardes.restaurer', $importee));
    }

    public function test_importer_refuse_un_fichier_qui_n_est_pas_une_sauvegarde(): void
    {
        foreach ([
            $this->fichierEnvoye('pas du gzip'),
            $this->fichierEnvoye(gzencode("CREATE TABLE x (id int);\n")),
            $this->fichierEnvoye(gzencode("-- MariaDB dump\nCREATE TABLE x")),
            $this->fichierEnvoye(gzencode(self::DUMP), 'sauvegarde.zip'),
        ] as $fichier) {
            $this->actingAs($this->admin)->post(route('sauvegardes.importer'), ['fichier' => $fichier])
                ->assertSessionHasErrors();
        }

        $this->assertSame(0, Sauvegarde::count());
        $this->assertSame([], Storage::disk('local')->allFiles('sauvegardes'));
    }

    public function test_seul_l_administrateur_importe_et_restaure(): void
    {
        $this->mysqlFake();
        $sauvegarde = app(SauvegardeService::class)->creer();

        foreach (['gestionnaire_stock', 'technicien', 'consultation', 'auditeur'] as $role) {
            $utilisateur = User::factory()->create(['role' => $role]);

            $this->actingAs($utilisateur)->post(route('sauvegardes.restaurer', $sauvegarde))->assertForbidden();
            $this->actingAs($utilisateur)->post(route('sauvegardes.importer'), ['fichier' => $this->fichierEnvoye(gzencode(self::DUMP))])->assertForbidden();
        }

        Process::assertNotRan(fn (PendingProcess $p) => $p->command[0] === 'mysql');
        $this->assertSame(1, Sauvegarde::count());
    }

    public function test_la_commande_renvoie_une_erreur_en_cas_d_echec(): void
    {
        $this->mysqldumpEnEchec();
        $this->artisan('sauvegarde:creer')->assertFailed();

        $this->mysqldumpReussi();
        $this->artisan('sauvegarde:creer')->assertSuccessful();
    }

    public function test_la_sauvegarde_automatique_est_planifiee_chaque_nuit(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('sauvegarde:creer')->assertSuccessful();
    }
}
