{{-- Champs image communs à l'ajout et à la modification. $materiel est null à l'ajout. --}}
<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
    <div>
        <x-input-label for="image_url" value="Lien d'une image (facultatif)" />
        <x-text-input id="image_url" name="image_url" type="url" maxlength="2048" class="mt-1 block w-full" value="{{ old('image_url', $materiel?->image_url) }}" placeholder="http://serveur/photos/pc.jpg" />
        <p class="mt-1 text-xs text-gray-500">L'image ne s'affiche que si le poste qui consulte la fiche a accès à cette adresse.</p>
        <x-input-error class="mt-2" :messages="$errors->get('image_url')" />
    </div>
    <div>
        <x-input-label for="photo" value="{{ $materiel?->photo ? 'Remplacer la photo (facultatif)' : 'Photo (facultatif)' }}" />
        <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" class="mt-2 block w-full text-sm">
        <p class="mt-1 text-xs text-gray-500">JPEG, PNG ou WebP, 10 Mo maximum. Enregistrée dans l'application.</p>
        <x-input-error class="mt-2" :messages="$errors->get('photo')" />
        @if ($materiel?->photo)
            <label class="mt-2 flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" name="supprimer_photo" value="1" @checked(old('supprimer_photo')) class="rounded border-gray-300">
                Supprimer la photo actuelle ({{ $materiel->photo->nom_origine }})
            </label>
        @endif
    </div>
</div>
