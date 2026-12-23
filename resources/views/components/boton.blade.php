@props(['tipo' => 'principal'])

<button {{ $attributes->merge(['type' => 'submit'])->class([
    'min-h-11 rounded-lg px-4 py-2 font-medium disabled:opacity-50',
    'bg-amber-700 text-white hover:bg-amber-800' => $tipo === 'principal',
    'border border-stone-300 bg-white hover:bg-stone-100' => $tipo === 'secundario',
]) }}>{{ $slot }}</button>
