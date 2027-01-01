@if($auth->effective_at)
    {{-- O servidor mostra UTC; o navegador troca pelo horário local. --}}
    <p class="text-xs text-text-secondary mt-1">
        {{ __('Vigência') }}:
        <time data-effective-at datetime="{{ $auth->effective_at->toIso8601String() }}"
              x-data x-text="localDateTime($el.getAttribute('datetime'))">{{ $auth->effective_at->format('d/m/Y H:i') }} UTC</time>
    </p>
@endif
