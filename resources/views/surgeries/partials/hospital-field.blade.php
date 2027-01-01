<div class="flex flex-col gap-2">
    <label for="hospital_organization_id" class="text-sm font-bold text-text-secondary">Hospital</label>
    <select id="hospital_organization_id" name="hospital_organization_id" class="w-full bg-surface border border-border rounded-xl px-4 py-3 text-sm focus:ring-2 focus:ring-primary outline-none">
        <option value="">{{ __('Cadastrar novo hospital') }}</option>
        @foreach($hospitals as $hospital)
            <option value="{{ $hospital->id }}" @selected((string) $selected === (string) $hospital->id)>{{ $hospital->name }}</option>
        @endforeach
    </select>
    @error('hospital_organization_id') <p class="text-xs text-danger font-bold mt-1">{{ $message }}</p> @enderror

    <label for="hospital" class="text-sm font-bold text-text-secondary">{{ __('Nome do novo hospital') }}</label>
    <input id="hospital" type="text" name="hospital" value="{{ $newName }}" maxlength="255" class="w-full bg-surface border border-border rounded-xl px-4 py-3 text-sm focus:ring-2 focus:ring-primary outline-none">
    <p class="text-xs text-text-secondary">{{ __('Preencha apenas se o hospital não estiver na lista.') }}</p>
    @error('hospital') <p class="text-xs text-danger font-bold mt-1">{{ $message }}</p> @enderror
</div>
