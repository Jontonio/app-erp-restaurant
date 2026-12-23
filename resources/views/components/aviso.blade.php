@if (session('aviso'))
    <p class="rounded-lg border border-green-300 bg-green-50 px-4 py-3 text-green-900" role="status">{{ session('aviso') }}</p>
@endif
