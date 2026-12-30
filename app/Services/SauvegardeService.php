<?php

namespace App\Services;

use App\Models\Materiel;
use App\Models\Mouvement;
use App\Models\Sauvegarde;
use App\Models\User;
use App\Notifications\SauvegardeEchouee;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Sauvegarde et vérification de restauration de la base (Algorithme §16, tests §21).
 *
 * Le dump est fait par mysqldump (client MySQL/MariaDB) : il doit être installé sur le serveur.
 * Les fichiers vont dans storage/app/private/sauvegardes/, qui n'est jamais servi par le web.
 */
class SauvegardeService
{
    /** Durée maximale d'un dump (mysqldump, restauration) et donc de l'attente du verrou. */
    private const DUREE_MAX_SECONDES = 1800;

    /**
     * Tables qui ne reviennent pas en arrière lors d'une restauration : le journal des sauvegardes
     * doit continuer à décrire les fichiers présents sur le disque, et les sessions et le cache
     * (verrous compris) appartiennent à l'application en cours, pas aux données métier.
     */
    private const TABLES_CONSERVEES = ['sauvegardes', 'sessions', 'cache', 'cache_locks'];

    /**
     * Crée une sauvegarde complète. Ne lève jamais d'exception : un échec est enregistré
     * dans le journal, détaillé dans les logs et signalé aux administrateurs.
     *
     * @param  User|null  $par  null pour une sauvegarde automatique (tâche planifiée)
     */
    public function creer(?User $par = null): Sauvegarde
    {
        // Une seule sauvegarde à la fois (double-clic sur le bouton, manuelle pendant l'automatique) :
        // sans ce verrou, deux sauvegardes de la même seconde écrivaient dans les mêmes fichiers,
        // et celle qui échouait pouvait effacer le fichier de l'autre. La suivante attend son tour.
        // Le même verrou protège la restauration.
        $verrou = Cache::lock('sauvegarde:creer', self::DUREE_MAX_SECONDES * 2);

        try {
            $verrou->block(self::DUREE_MAX_SECONDES);
        } catch (LockTimeoutException) {
            $sauvegarde = Sauvegarde::create([
                'nom_fichier' => $this->nomLibre(),
                'utilisateur_id' => $par?->id,
                'statut' => 'echec',
                'message' => 'Une autre sauvegarde est en cours depuis trop longtemps : celle-ci n\'a pas été lancée.',
            ]);
            $this->alerterAdministrateurs($sauvegarde);

            return $sauvegarde;
        }

        try {
            return $this->creerSansVerrou($par);
        } finally {
            $verrou->release();
        }
    }

    /**
     * Ajoute à la liste une sauvegarde envoyée depuis un poste (téléchargée plus tôt, ou venant
     * d'une autre machine). Rien n'est restauré : l'administrateur la restaure ensuite.
     *
     * @throws RuntimeException avec un message lisible si le fichier n'est pas une sauvegarde complète
     */
    public function importer(UploadedFile $fichier, User $par): Sauvegarde
    {
        $this->controlerArchive($fichier->getRealPath());

        $disque = Storage::disk('local');
        $dossier = config('sauvegarde.dossier');
        $nom = $this->nomLibre('import_');
        $disque->makeDirectory($dossier);
        $disque->putFileAs($dossier, $fichier, $nom);
        $chemin = $disque->path($dossier.'/'.$nom);

        Log::info('Sauvegarde importée', ['fichier' => $nom, 'origine' => $fichier->getClientOriginalName(), 'par' => $par->id]);

        return Sauvegarde::create([
            'nom_fichier' => $nom,
            'utilisateur_id' => $par->id,
            'statut' => 'reussie',
            'taille' => filesize($chemin),
            'empreinte' => hash_file('sha256', $chemin),
            'copie_externe' => false,
            'message' => 'Fichier importé : '.$fichier->getClientOriginalName(),
        ]);
    }

    /**
     * Remplace toutes les données de la base principale par celles de la sauvegarde. L'état actuel
     * est d'abord sauvegardé ; si la restauration échoue, cet état est remis automatiquement.
     *
     * @return Sauvegarde la sauvegarde de l'état d'avant la restauration
     *
     * @throws RuntimeException avec un message lisible si la restauration est refusée ou a échoué
     */
    public function restaurer(Sauvegarde $sauvegarde, User $par): Sauvegarde
    {
        $verrou = Cache::lock('sauvegarde:creer', self::DUREE_MAX_SECONDES * 2);

        try {
            $verrou->block(self::DUREE_MAX_SECONDES);
        } catch (LockTimeoutException) {
            throw new RuntimeException('Une sauvegarde est en cours depuis trop longtemps : réessayez plus tard.');
        }

        try {
            return $this->restaurerSansVerrou($sauvegarde, $par);
        } finally {
            $verrou->release();
        }
    }

    private function restaurerSansVerrou(Sauvegarde $sauvegarde, User $par): Sauvegarde
    {
        // 1. Contrôler le fichier avant de toucher à quoi que ce soit.
        $chemin = $this->cheminControle($sauvegarde);
        $this->controlerArchive($chemin);

        // 2. Sauvegarder l'état actuel, pour pouvoir y revenir.
        $avant = $this->creerSansVerrou($par, "Avant restauration de {$sauvegarde->nom_fichier}.");
        if (! $avant->estReussie()) {
            throw new RuntimeException('La sauvegarde de l\'état actuel a échoué : restauration annulée, aucune donnée n\'a été modifiée.');
        }

        Log::warning('Restauration de la base principale', ['fichier' => $sauvegarde->nom_fichier, 'par' => $par->id, 'sauvegarde_avant' => $avant->nom_fichier]);

        // 3. Mettre de côté ce qui ne doit pas revenir en arrière.
        $conservees = [];
        foreach (self::TABLES_CONSERVEES as $table) {
            $conservees[$table] = DB::table($table)->get()->map(fn ($ligne) => (array) $ligne)->all();
        }

        try {
            // 4. Charger la sauvegarde dans la base principale, puis remettre la base au niveau
            //    de cette version de l'application (sauvegarde d'une version plus ancienne).
            $this->executerSql($this->connexionPrincipale(), $chemin);
            $this->apresChargement($conservees);
        } catch (Throwable $e) {
            Log::error('Restauration de la base échouée', ['fichier' => $sauvegarde->nom_fichier, 'exception' => $e]);

            // 5. Remettre l'état d'avant.
            try {
                $this->executerSql($this->connexionPrincipale(), Storage::disk('local')->path($avant->chemin()));
                $this->apresChargement($conservees);
            } catch (Throwable $e2) {
                Log::critical('Retour à l\'état d\'avant la restauration impossible', ['fichier' => $avant->nom_fichier, 'exception' => $e2]);
                $this->alerterAdministrateurs($this->journalEchec("Restauration de {$sauvegarde->nom_fichier} échouée, et retour à l'état d'avant impossible : restaurez {$avant->nom_fichier}.", $par));

                throw new RuntimeException("La restauration a échoué et l'état d'avant n'a pas pu être remis. Restaurez la sauvegarde {$avant->nom_fichier}. Détail dans storage/logs/laravel.log.");
            }

            $this->alerterAdministrateurs($this->journalEchec("Restauration de {$sauvegarde->nom_fichier} échouée : les données d'avant ont été remises.", $par));

            throw new RuntimeException('La restauration a échoué : les données d\'avant ont été remises. Détail dans storage/logs/laravel.log.');
        }

        Log::warning('Restauration de la base réussie', ['fichier' => $sauvegarde->nom_fichier]);

        return $avant;
    }

    /** Après le chargement d'un dump : migrations éventuelles, puis tables conservées remises. */
    private function apresChargement(array $conservees): void
    {
        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException('Les migrations ont échoué après la restauration : '.Artisan::output());
        }

        foreach ($conservees as $table => $lignes) {
            DB::table($table)->delete();
            foreach (array_chunk($lignes, 500) as $paquet) {
                DB::table($table)->insert($paquet);
            }
        }
    }

    /** Ligne « Échec » du journal, pour qu'une restauration ratée se voie sur la page et le tableau de bord. */
    private function journalEchec(string $message, User $par): Sauvegarde
    {
        return Sauvegarde::create([
            'nom_fichier' => $this->nomLibre(),
            'utilisateur_id' => $par->id,
            'statut' => 'echec',
            'message' => $message,
        ]);
    }

    /** Chemin du fichier d'une sauvegarde réussie, présent et intact (empreinte inchangée). */
    private function cheminControle(Sauvegarde $sauvegarde): string
    {
        if (! $sauvegarde->estReussie()) {
            throw new RuntimeException("La sauvegarde {$sauvegarde->nom_fichier} a échoué : il n'y a rien à restaurer.");
        }

        $chemin = Storage::disk('local')->path($sauvegarde->chemin());
        if (! is_file($chemin)) {
            throw new RuntimeException("Le fichier {$sauvegarde->nom_fichier} est introuvable (supprimé ou déplacé).");
        }
        if (hash_file('sha256', $chemin) !== $sauvegarde->empreinte) {
            throw new RuntimeException("Le fichier {$sauvegarde->nom_fichier} a été modifié ou est corrompu : son empreinte ne correspond plus.");
        }

        return $chemin;
    }

    /**
     * Vérifie qu'un fichier est un dump mysqldump complet compressé en gzip : il commence par
     * l'en-tête de mysqldump et se termine par « -- Dump completed ».
     */
    private function controlerArchive(string $chemin): void
    {
        $flux = @gzopen($chemin, 'rb');
        if ($flux === false) {
            throw new RuntimeException('Ce fichier n\'est pas une sauvegarde lisible (.sql.gz attendu).');
        }

        try {
            $debut = (string) gzread($flux, 1024);
            $fin = $debut;
            while (! gzeof($flux)) {
                $bloc = gzread($flux, 1024 * 1024);
                if ($bloc === false) {
                    throw new RuntimeException('Ce fichier .sql.gz est abîmé : il ne se décompresse pas entièrement.');
                }
                $fin = substr($fin.$bloc, -200);
            }
        } finally {
            gzclose($flux);
        }

        if (! str_contains($debut, '-- MariaDB dump') && ! str_contains($debut, '-- MySQL dump')) {
            throw new RuntimeException('Ce fichier n\'est pas une sauvegarde de la base (en-tête mysqldump absent).');
        }
        if (! str_contains($fin, '-- Dump completed')) {
            throw new RuntimeException('Cette sauvegarde est incomplète (pas de ligne « -- Dump completed ») : elle ne peut pas être restaurée.');
        }
    }

    /**
     * Nom de fichier pas encore utilisé. Les secondes évitent qu'une sauvegarde manuelle écrase
     * l'automatique de la même minute ; un suffixe départage deux sauvegardes de la même seconde.
     */
    private function nomLibre(string $prefixe = 'gestion_stock_'): string
    {
        $disque = Storage::disk('local');
        $base = $prefixe.now()->format('Y-m-d_H-i-s');
        $nom = $base.'.sql.gz';

        for ($n = 2; $disque->exists(config('sauvegarde.dossier').'/'.$nom) || Sauvegarde::where('nom_fichier', $nom)->exists(); $n++) {
            $nom = $base.'_'.$n.'.sql.gz';
        }

        return $nom;
    }

    private function creerSansVerrou(?User $par, ?string $note = null): Sauvegarde
    {
        $disque = Storage::disk('local');
        $dossier = config('sauvegarde.dossier');
        $nom = $this->nomLibre();
        $temporaire = $disque->path($dossier.'/'.$nom.'.tmp.sql');
        $final = $disque->path($dossier.'/'.$nom);

        $journal = [
            'nom_fichier' => $nom,
            'utilisateur_id' => $par?->id,
        ];
        // Le .sql.gz n'est supprimé en cas d'échec que s'il a été écrit par cette exécution :
        // jamais celui d'une autre sauvegarde.
        $finalCree = false;

        try {
            // 1. Créer le dossier de sauvegarde.
            $disque->makeDirectory($dossier);

            // Effectifs au moment du dump, relus par sauvegarde:verifier après restauration.
            $journal += [
                'nombre_materiels' => Materiel::count(),
                'nombre_mouvements' => Mouvement::count(),
                'nombre_utilisateurs' => User::count(),
            ];

            // 2. Exécuter mysqldump.
            $this->dumper($temporaire);

            // 3. Compresser le fichier, puis vérifier qu'il redonne bien tout le dump.
            $finalCree = true;
            $this->compresser($temporaire, $final);

            // 4. Calculer son empreinte.
            $journal['taille'] = filesize($final);
            $journal['empreinte'] = hash_file('sha256', $final);

            // 5. Copier le fichier vers un emplacement externe (si configuré).
            $journal['copie_externe'] = $this->copierVersExterne($final, $nom);
        } catch (Throwable $e) {
            if ($finalCree) {
                @unlink($final);
            }

            // Algorithme §17 : le détail technique va dans les journaux, jamais à l'écran.
            Log::error('Sauvegarde de la base échouée', ['fichier' => $nom, 'exception' => $e]);

            $sauvegarde = Sauvegarde::create($journal + [
                'statut' => 'echec',
                'message' => $this->messageLisible($e),
            ]);

            $this->alerterAdministrateurs($sauvegarde);

            return $sauvegarde;
        } finally {
            @unlink($temporaire);
        }

        // 6. Enregistrer le résultat dans le journal.
        $sauvegarde = Sauvegarde::create($journal + [
            'statut' => 'reussie',
            'message' => trim($note.' '.($journal['copie_externe'] ? '' : 'Pas de copie externe configurée.')) ?: null,
        ]);

        // 7. Supprimer les sauvegardes trop anciennes (après la réussite, jamais avant).
        $this->purger();

        Log::info('Sauvegarde de la base réussie', ['fichier' => $nom, 'taille' => $sauvegarde->taille]);

        return $sauvegarde;
    }

    /**
     * Restaure une sauvegarde dans la base de test et compare les effectifs avec ceux du dump.
     *
     * @return array<string, array{attendu: int, restaure: int}> table => effectifs
     *
     * @throws RuntimeException avec un message lisible si la restauration est impossible
     */
    public function verifier(Sauvegarde $sauvegarde): array
    {
        $chemin = $this->cheminControle($sauvegarde);

        $principale = $this->connexionPrincipale();
        $test = array_merge($principale, array_filter(config('sauvegarde.base_test'), fn ($v) => $v !== null && $v !== ''));

        if (empty(config('sauvegarde.base_test.database'))) {
            throw new RuntimeException('Aucune base de test configurée (SAUVEGARDE_TEST_DB_DATABASE).');
        }
        if ($test['host'] === $principale['host'] && (string) $test['port'] === (string) $principale['port']
            && $test['database'] === $principale['database']) {
            throw new RuntimeException('La base de test est la base principale : restauration refusée pour ne pas écraser les données.');
        }

        try {
            $this->executerSql($test, $chemin);
        } catch (RuntimeException $e) {
            Log::error('Restauration de test échouée', ['fichier' => $sauvegarde->nom_fichier, 'sortie' => $e->getMessage()]);

            throw new RuntimeException('La restauration dans la base de test a échoué. Détail dans storage/logs/laravel.log.');
        }

        config(['database.connections.sauvegarde_test' => $test]);
        DB::purge('sauvegarde_test');
        $connexion = DB::connection('sauvegarde_test');

        $comparaison = [];
        foreach (['materiels' => 'nombre_materiels', 'mouvements' => 'nombre_mouvements', 'users' => 'nombre_utilisateurs'] as $table => $colonne) {
            $comparaison[$table] = [
                'attendu' => (int) $sauvegarde->{$colonne},
                'restaure' => $connexion->table($table)->count(),
            ];
        }
        DB::purge('sauvegarde_test');

        return $comparaison;
    }

    /** Envoie un dump .sql.gz au client mysql sur la base $connexion (décompressé à la volée). */
    private function executerSql(array $connexion, string $chemin): void
    {
        $flux = fopen('compress.zlib://'.$chemin, 'rb');
        try {
            $resultat = Process::env(['MYSQL_PWD' => (string) $connexion['password']])
                ->timeout(self::DUREE_MAX_SECONDES)
                ->input($flux)
                ->run([config('sauvegarde.mysql'), ...$this->optionsConnexion($connexion), $connexion['database']]);
        } finally {
            fclose($flux);
        }

        if ($resultat->failed()) {
            throw new RuntimeException('mysql a échoué (code '.$resultat->exitCode().') : '.trim($resultat->errorOutput()));
        }
    }

    /** Lance mysqldump vers $fichier. Le mot de passe passe par l'environnement, pas par la ligne de commande. */
    private function dumper(string $fichier): void
    {
        $base = $this->connexionPrincipale();

        $resultat = Process::env(['MYSQL_PWD' => (string) $base['password']])
            ->timeout(self::DUREE_MAX_SECONDES)
            ->run([
                config('sauvegarde.mysqldump'),
                ...$this->optionsConnexion($base),
                '--single-transaction', // copie cohérente sans bloquer l'application (InnoDB)
                '--no-tablespaces',     // évite d'exiger le privilège PROCESS, rarement accordé en hébergement
                '--default-character-set=utf8mb4',
                '--hex-blob',           // photos écrites en texte : le dump ne contient aucun octet binaire
                '--result-file='.$fichier,
                $base['database'],
            ]);

        if ($resultat->failed()) {
            throw new RuntimeException('mysqldump a échoué (code '.$resultat->exitCode().') : '.trim($resultat->errorOutput()));
        }
        if (! is_file($fichier) || filesize($fichier) === 0) {
            throw new RuntimeException('mysqldump n\'a produit aucun fichier.');
        }

        // mysqldump termine un dump complet par « -- Dump completed on <date> ». Sans cette ligne,
        // le fichier a été tronqué ou vidé en cours de route : ce n'est pas une sauvegarde.
        $flux = fopen($fichier, 'rb');
        try {
            fseek($flux, -min(200, filesize($fichier)), SEEK_END);
            $fin = (string) stream_get_contents($flux);
        } finally {
            fclose($flux);
        }
        if (! str_contains($fin, '-- Dump completed')) {
            throw new RuntimeException('Le dump est incomplet (pas de ligne « -- Dump completed »).');
        }
    }

    /**
     * Compresse en gzip par blocs de 1 Mo, sans charger tout le dump en mémoire, puis relit
     * l'archive pour vérifier qu'elle redonne autant d'octets que le dump d'origine.
     */
    private function compresser(string $source, string $destination): void
    {
        $attendu = filesize($source);
        $entree = fopen($source, 'rb');
        $sortie = gzopen($destination, 'wb9');

        try {
            while (! feof($entree)) {
                gzwrite($sortie, fread($entree, 1024 * 1024));
            }
        } finally {
            fclose($entree);
            gzclose($sortie);
        }

        $relu = 0;
        $flux = fopen('compress.zlib://'.$destination, 'rb');
        try {
            while (! feof($flux)) {
                $relu += strlen((string) fread($flux, 1024 * 1024));
            }
        } finally {
            fclose($flux);
        }

        if ($relu !== $attendu) {
            throw new RuntimeException("L'archive compressée ne contient pas tout le dump ({$relu} octets sur {$attendu}).");
        }
    }

    private function copierVersExterne(string $fichier, string $nom): bool
    {
        $disque = config('sauvegarde.disque_externe');
        if (! $disque) {
            return false;
        }

        $flux = fopen($fichier, 'rb');
        try {
            if (! Storage::disk($disque)->writeStream($nom, $flux)) {
                throw new RuntimeException("La copie vers le disque externe « {$disque} » a échoué.");
            }
        } finally {
            if (is_resource($flux)) {
                fclose($flux);
            }
        }

        return true;
    }

    /**
     * Supprime fichiers et lignes de journal plus anciens que la durée de conservation.
     * La dernière sauvegarde réussie est toujours gardée, même ancienne : si les sauvegardes
     * automatiques s'arrêtent, on ne doit pas finir sans aucune sauvegarde.
     */
    private function purger(): void
    {
        $derniereReussie = Sauvegarde::where('statut', 'reussie')->latest()->latest('id')->value('id');
        $externe = config('sauvegarde.disque_externe');

        Sauvegarde::where('created_at', '<', now()->subDays(config('sauvegarde.conservation_jours')))
            ->where('id', '!=', $derniereReussie)
            ->get()
            ->each(function (Sauvegarde $ancienne) use ($externe) {
                Storage::disk('local')->delete($ancienne->chemin());
                if ($externe && $ancienne->copie_externe) {
                    Storage::disk($externe)->delete($ancienne->nom_fichier);
                }
                $ancienne->delete();
            });
    }

    private function alerterAdministrateurs(Sauvegarde $sauvegarde): void
    {
        try {
            Notification::send(
                User::where('role', 'administrateur')->where('actif', true)->get(),
                new SauvegardeEchouee($sauvegarde)
            );
        } catch (Throwable $e) {
            // Un serveur mail mal configuré ne doit pas masquer l'échec : il reste dans le journal et sur le tableau de bord.
            Log::error('Alerte de sauvegarde non envoyée', ['exception' => $e]);
        }
    }

    /** Message affiché aux administrateurs (Algorithme §17 : pas de SQLSTATE ni de sortie brute). */
    private function messageLisible(Throwable $e): string
    {
        $detail = $e->getMessage();

        return match (true) {
            str_contains($detail, 'not found') || str_contains($detail, 'No such file') || str_contains($detail, 'code 127') => 'L\'outil mysqldump est introuvable sur le serveur (réglage SAUVEGARDE_MYSQLDUMP).',
            str_contains($detail, 'Access denied') => 'La base de données a refusé l\'accès à mysqldump (identifiants ou droits insuffisants).',
            str_contains($detail, 'disque externe') => $detail,
            default => 'La sauvegarde a échoué. Le détail technique est dans le journal de l\'application.',
        };
    }

    /** @return array{host: string, port: mixed, database: string, username: string, password: mixed, unix_socket?: string} */
    private function connexionPrincipale(): array
    {
        return config('database.connections.'.config('sauvegarde.connexion', config('database.default')));
    }

    /** @return list<string> */
    private function optionsConnexion(array $base): array
    {
        $options = ['--user='.$base['username']];

        if (! empty($base['unix_socket'])) {
            $options[] = '--socket='.$base['unix_socket'];
        } else {
            $options[] = '--host='.$base['host'];
            $options[] = '--port='.$base['port'];
        }

        return $options;
    }
}
