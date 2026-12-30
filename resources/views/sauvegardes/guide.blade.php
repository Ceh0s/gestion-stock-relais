<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Guide : trouver et importer une sauvegarde') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6 text-sm text-gray-700">

            <p class="px-4 sm:px-0">
                <a href="{{ route('sauvegardes.index') }}" class="text-indigo-600 hover:underline">← Retour aux sauvegardes</a>
            </p>

            <div class="bg-white shadow-sm rounded-lg p-6">
                <h3 class="font-semibold text-gray-800 mb-2">Par où commencer ?</h3>
                <p class="mb-3">Une sauvegarde est une copie de toutes les données du site à un moment précis. Elle sert à revenir en arrière, par exemple après un import raté ou une suppression par erreur.</p>
                <ul class="list-disc list-inside space-y-1">
                    <li><strong>La sauvegarde voulue est dans la liste de la page Sauvegardes :</strong> il n'y a rien à importer, passez directement à l'étape 3.</li>
                    <li><strong>Elle n'y est plus, ou vous avez un fichier sur un PC ou une clé USB :</strong> suivez les étapes 1, 2 puis 3.</li>
                </ul>
            </div>

            <div class="bg-white shadow-sm rounded-lg p-6">
                <h3 class="font-semibold text-gray-800 mb-2">Étape 1 : trouver la sauvegarde</h3>
                <p class="mb-3">
                    Le nom du fichier donne sa date et son heure. Par exemple, <code>gestion_stock_2026-12-07_02-00-00.sql.gz</code>
                    contient les données du 7 décembre 2026 à 2 h, heure universelle (UTC).
                    Pour l'heure française, ajoutez 1 h en hiver et 2 h en été. C'est aussi le cas des heures affichées dans la liste.
                </p>
                <ul class="list-disc list-inside space-y-2">
                    <li><strong>Sur le site :</strong> la page Sauvegardes affiche les 30 dernières. Celles de plus de {{ $conservationJours }} jours sont supprimées automatiquement : seules celles que vous avez téléchargées restent alors utilisables.</li>
                    <li><strong>Sur un PC :</strong> un fichier obtenu avec «&nbsp;Télécharger&nbsp;» est en général dans le dossier <em>Téléchargements</em>. Sinon, cherchez <code>gestion_stock_</code> dans l'Explorateur de fichiers.</li>
                    <li><strong>Sur le serveur (équipe technique) :</strong> les fichiers sont dans <code class="break-all">{{ $dossierServeur }}</code>.</li>
                </ul>
                <p class="mt-3 bg-indigo-50 border border-indigo-200 rounded-md p-3">
                    <strong>Conseil :</strong> téléchargez régulièrement une sauvegarde et gardez-la ailleurs que sur le serveur. Elle contient toutes les données du site : rangez-la dans un endroit protégé.
                </p>
            </div>

            <div class="bg-white shadow-sm rounded-lg p-6">
                <h3 class="font-semibold text-gray-800 mb-2">Étape 2 : importer le fichier</h3>
                <p class="mb-3">L'import ajoute le fichier à la liste. <strong>Il ne modifie aucune donnée du site.</strong></p>
                <ol class="list-decimal list-inside space-y-1">
                    <li>Ouvrez la page <a href="{{ route('sauvegardes.index') }}" class="text-indigo-600 hover:underline">Sauvegardes</a>.</li>
                    <li>Dans le cadre «&nbsp;Revenir à d'anciennes données&nbsp;», choisissez le fichier <code>.sql.gz</code>.</li>
                    <li>Cliquez sur «&nbsp;Importer une sauvegarde&nbsp;» et attendez le message vert.</li>
                    <li>Repérez la nouvelle ligne de la liste, avec la mention «&nbsp;Fichier importé :&nbsp;» suivie du nom de votre fichier.</li>
                </ol>
                <ul class="mt-3 list-disc list-inside space-y-1 text-gray-600">
                    <li>N'ouvrez pas et ne décompressez pas le fichier : il s'importe tel quel.</li>
                    <li>Taille maximale : 100 Mo. Au-delà, demandez à l'équipe technique.</li>
                    <li>La colonne «&nbsp;Date&nbsp;» de cette ligne est la date de l'import. Celle des données est dans le nom du fichier d'origine.</li>
                </ul>
            </div>

            <div class="bg-white shadow-sm rounded-lg p-6">
                <h3 class="font-semibold text-gray-800 mb-2">Étape 3 : restaurer les données</h3>
                <p class="mb-3 bg-red-50 border border-red-200 text-red-700 rounded-md p-3">
                    <strong>Toutes les données actuelles sont remplacées</strong> par celles de la sauvegarde : matériels, photos, mouvements, sites, comptes et mots de passe. Ce qui a été saisi depuis disparaît du site.
                </p>
                <ol class="list-decimal list-inside space-y-1">
                    <li>Prévenez vos collègues, pour que personne ne saisisse de données pendant l'opération.</li>
                    <li>Sur la ligne de la sauvegarde, cliquez sur «&nbsp;Restaurer&nbsp;», puis confirmez.</li>
                    <li>Attendez le message vert sans fermer la page.</li>
                    <li>Vérifiez quelques matériels pour confirmer que ce sont les bonnes données.</li>
                </ol>
            </div>

            <div class="bg-white shadow-sm rounded-lg p-6">
                <h3 class="font-semibold text-gray-800 mb-2">Annuler une restauration</h3>
                <p>L'état du site est sauvegardé automatiquement juste avant chaque restauration. Pour y revenir, cliquez sur «&nbsp;Restaurer&nbsp;» sur la ligne qui porte la mention «&nbsp;Avant restauration de…&nbsp;».</p>
            </div>

            <div class="bg-white shadow-sm rounded-lg p-6 overflow-x-auto">
                <h3 class="font-semibold text-gray-800 mb-4">En cas de message d'erreur</h3>
                <table class="min-w-full divide-y divide-gray-200">
                    <thead>
                        <tr class="text-left text-xs text-gray-500 uppercase">
                            <th class="py-2 pr-4">Message</th>
                            <th class="py-2">Que faire</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <tr class="align-top">
                            <td class="py-2 pr-4">«&nbsp;Le fichier doit être une sauvegarde .sql.gz&nbsp;» ou «&nbsp;Ce fichier n'est pas une sauvegarde&nbsp;»</td>
                            <td class="py-2">Ce n'est pas le bon fichier, ou il a été décompressé. Reprenez le fichier d'origine, dont le nom finit par <code>.sql.gz</code>.</td>
                        </tr>
                        <tr class="align-top">
                            <td class="py-2 pr-4">«&nbsp;Cette sauvegarde est incomplète&nbsp;» ou «&nbsp;Ce fichier .sql.gz est abîmé&nbsp;»</td>
                            <td class="py-2">Le fichier a été mal copié ou mal téléchargé. Copiez-le ou téléchargez-le de nouveau, ou prenez une autre sauvegarde.</td>
                        </tr>
                        <tr class="align-top">
                            <td class="py-2 pr-4">«&nbsp;Fichier manquant&nbsp;», «&nbsp;introuvable&nbsp;» ou «&nbsp;n'est pas disponible&nbsp;»</td>
                            <td class="py-2">Le fichier n'est plus sur le serveur. Si vous l'aviez téléchargé, importez-le. Sinon, prenez une autre sauvegarde.</td>
                        </tr>
                        <tr class="align-top">
                            <td class="py-2 pr-4">«&nbsp;a été modifié ou est corrompu&nbsp;»</td>
                            <td class="py-2">Le fichier a changé sur le serveur depuis sa création. Prenez une autre sauvegarde et prévenez l'équipe technique.</td>
                        </tr>
                        <tr class="align-top">
                            <td class="py-2 pr-4">«&nbsp;La restauration a échoué : les données d'avant ont été remises&nbsp;»</td>
                            <td class="py-2">Aucune donnée n'est perdue. Essayez une autre sauvegarde et prévenez l'équipe technique.</td>
                        </tr>
                        <tr class="align-top">
                            <td class="py-2 pr-4">«&nbsp;l'état d'avant n'a pas pu être remis&nbsp;»</td>
                            <td class="py-2">N'utilisez plus le site et prévenez tout de suite l'équipe technique. Le message donne le nom de la sauvegarde à restaurer.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
