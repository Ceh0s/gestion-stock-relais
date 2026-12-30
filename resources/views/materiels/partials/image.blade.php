{{-- Photo enregistrée et/ou lien d'image, ouverts dans une fenêtre de l'application. --}}
<div class="bg-white shadow-sm rounded-lg p-6 text-sm">
    <h3 class="font-semibold text-gray-800 mb-4">Image</h3>
    <div class="flex flex-wrap items-center gap-6">
        @if ($materiel->photo)
            {{-- La version change à chaque modification : le navigateur ne garde pas une ancienne photo. --}}
            @php($adressePhoto = route('materiels.photo', ['materiel' => $materiel, 'v' => $materiel->version]))
            <button type="button" x-data x-on:click="$dispatch('open-modal', 'photo')" title="Agrandir la photo">
                <img src="{{ $adressePhoto }}" alt="Photo de {{ $materiel->reference }}" class="h-32 w-auto max-w-full rounded-md border border-gray-200">
            </button>
            <x-modal name="photo" maxWidth="5xl" focusable>
                <div class="p-4">
                    <img src="{{ $adressePhoto }}" alt="Photo de {{ $materiel->reference }}" class="mx-auto max-w-full max-h-[75vh]">
                    <div class="mt-4 text-right">
                        <x-secondary-button x-on:click="$dispatch('close')">Fermer</x-secondary-button>
                    </div>
                </div>
            </x-modal>
        @endif

        @if ($materiel->image_url)
            {{-- L'image liée n'est demandée qu'au clic : la fiche reste rapide si l'adresse est injoignable. --}}
            <div x-data="{ etat: 'fermee', ouvrir() { this.etat = 'fermee'; this.$nextTick(() => this.etat = 'chargement'); this.$dispatch('open-modal', 'image-liee') } }">
                <x-secondary-button x-on:click="ouvrir()">Voir l'image liée</x-secondary-button>
                <x-modal name="image-liee" maxWidth="5xl" focusable>
                    <div class="p-4">
                        <p x-show="etat === 'chargement'" class="text-gray-500">Chargement de l'image…</p>
                        <div x-show="etat === 'erreur'" class="bg-red-50 border border-red-200 text-red-700 rounded-md p-4">
                            Image inaccessible depuis ce poste. Vérifiez que l'adresse mène bien à une image et que ce poste y a accès.
                        </div>
                        <template x-if="etat === 'chargement' || etat === 'chargee'">
                            <img src="{{ $materiel->image_url }}" alt="Image liée à {{ $materiel->reference }}" referrerpolicy="no-referrer"
                                 class="mx-auto max-w-full max-h-[75vh]" x-on:load="etat = 'chargee'" x-on:error="etat = 'erreur'">
                        </template>
                        <p class="mt-3 text-xs text-gray-500 break-all">{{ $materiel->image_url }}</p>
                        <div class="mt-4 text-right">
                            <x-secondary-button x-on:click="$dispatch('close')">Fermer</x-secondary-button>
                        </div>
                    </div>
                </x-modal>
            </div>
        @endif
    </div>
</div>
