<?php

namespace App\Http\Controllers;

use App\Models\Sauvegarde;
use App\Services\SauvegardeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sauvegardes de la base (Algorithme §16), réservées aux administrateurs.
 */
class SauvegardeController extends Controller
{
    public function index(): View
    {
        return view('sauvegardes.index', [
            'sauvegardes' => Sauvegarde::with('utilisateur')->latest()->latest('id')->take(30)->get(),
            'conservationJours' => config('sauvegarde.conservation_jours'),
            'copieExterne' => (bool) config('sauvegarde.disque_externe'),
            // Fichiers réellement présents : une sauvegarde réussie dont le fichier a disparu
            // ne doit pas proposer « Télécharger ».
            'fichiersPresents' => array_flip(Storage::disk('local')->files(config('sauvegarde.dossier'))),
        ]);
    }

    /** Mode d'emploi : trouver une sauvegarde, l'importer, la restaurer. */
    public function guide(): View
    {
        return view('sauvegardes.guide', [
            'conservationJours' => config('sauvegarde.conservation_jours'),
            'dossierServeur' => Storage::disk('local')->path(config('sauvegarde.dossier')),
        ]);
    }

    public function store(Request $request, SauvegardeService $service): RedirectResponse
    {
        $sauvegarde = $service->creer($request->user());

        if (! $sauvegarde->estReussie()) {
            return redirect()->route('sauvegardes.index')->withErrors(['sauvegarde' => $sauvegarde->message]);
        }

        return redirect()->route('sauvegardes.index')
            ->with('status', "Sauvegarde {$sauvegarde->nom_fichier} créée ({$sauvegarde->tailleLisible()}).");
    }

    public function importer(Request $request, SauvegardeService $service): RedirectResponse
    {
        $request->validate([
            // 100 Mo (les photos sont dans la base) : limite d'envoi de PHP sur la VM (deploy/vm/php-gestion-stock.ini).
            'fichier' => ['required', 'file', 'max:102400', function (string $attribut, mixed $valeur, \Closure $echec) {
                if (! str_ends_with(strtolower($valeur->getClientOriginalName()), '.sql.gz')) {
                    $echec('Le fichier doit être une sauvegarde .sql.gz.');
                }
            }],
        ], [], ['fichier' => 'fichier de sauvegarde']);

        try {
            $sauvegarde = $service->importer($request->file('fichier'), $request->user());
        } catch (RuntimeException $e) {
            return redirect()->route('sauvegardes.index')->withErrors(['sauvegarde' => $e->getMessage()]);
        }

        return redirect()->route('sauvegardes.index')
            ->with('status', "Sauvegarde importée sous le nom {$sauvegarde->nom_fichier}. Cliquez sur « Restaurer » sur sa ligne pour remettre ces données.");
    }

    public function restaurer(Request $request, Sauvegarde $sauvegarde, SauvegardeService $service): RedirectResponse
    {
        set_time_limit(1800);

        try {
            $avant = $service->restaurer($sauvegarde, $request->user());
        } catch (RuntimeException $e) {
            return redirect()->route('sauvegardes.index')->withErrors(['sauvegarde' => $e->getMessage()]);
        }

        return redirect()->route('sauvegardes.index')
            ->with('status', "Données restaurées depuis {$sauvegarde->nom_fichier}. L'état d'avant a été sauvegardé dans {$avant->nom_fichier}.");
    }

    public function download(Sauvegarde $sauvegarde): StreamedResponse|RedirectResponse
    {
        if (! $sauvegarde->estReussie() || ! Storage::disk('local')->exists($sauvegarde->chemin())) {
            return redirect()->route('sauvegardes.index')
                ->withErrors(['sauvegarde' => "Le fichier {$sauvegarde->nom_fichier} n'est pas disponible."]);
        }

        return Storage::disk('local')->download($sauvegarde->chemin(), $sauvegarde->nom_fichier);
    }
}
